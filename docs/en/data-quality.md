# Data processing and data quality

[← Overview](../../README.md) · [Deutsch](../de/datenqualitaet.md)

This page explains how cloud telemetry becomes a time series – and why every value has to show how fresh it is.

## From the device to the database

1. Using EcoFlow's REST API, the logger obtains the credentials for the MQTT broker and subscribes to the device topic.
2. Many MQTT messages contain only a single field (delta messages); larger records (snapshots) arrive in between. Storing every message directly does not produce a usable series.
3. A **state cache** keeps the last known value of every field **and the time it was received**.
4. A scheduler stores the known state every minute. If no message arrives for a longer period (at most 20 minutes), no further data points are created; the gap remains a gap.
5. After a reconnect, storing resumes only once a new, real message has arrived.

A stored one-minute value therefore does not mean that the inverter measured exactly in that minute, but: this was the known state at that time. The age of every value is stored in the database (`pv1PowerAgeSeconds` etc.).

## Power and control values

The directly reported PV power is the primary value. Voltage × current is used only as a cross-check, because the three values are often transmitted at different times. Two properties are stored separately:

- **Data quality** (`good`, `limited`, `poor`, `unknown`): how well do power and the cross-check agree?
- **Freshness** (`fresh`, `aging`, `stale`): how old are the values?

A value can be plausible but old – or fresh and still suspicious.

## Energy calculation

Daily energy uses the trapezoidal rule:

```
energy in Wh = (previous power + current power) / 2 × time in hours
```

An interval counts only if

- two existing data points are **exactly 60 seconds** apart,
- PV power is present at both ends, and
- the age of the power values is known and at most 20 minutes, and
- a carried-over value was later confirmed by a new report.

The last condition concerns the end of a series: when the inverter switches off at dusk or the connection drops, the logger keeps writing the last known value for up to 20 minutes, although the actual power may have dropped long before. Values are therefore only carried over between two real reports; trailing values without a later report are excluded with the reason `trailing_carry_over`. For the current day, the most recent minutes are thus left out provisionally until the next report arrives.

Larger gaps are not bridged, so no energy that was never produced appears overnight. The integrated energy is additionally split by whether it is based on fresh, aging or longer-cached values. Reports and dashboard use the same classes (`EnergyIntegrationPolicy`, `EnergyCalculator`) and therefore always agree.

## Comparison with the app

The calculation method of the EcoFlow app is unknown. The local calculation is therefore **not** adjusted to match the app; deviations are only reported. Over roughly 80 comparison days the overall deviation was about −0.2 %. On days with very small yields the dashboard shows the difference in watt-hours instead of percent.

## Measurement density

How often new values arrive varies a lot, independent of the yield: in some weeks almost every minute brings a new power value, in others there is only a snapshot every 15 minutes followed by a change message a few seconds later. The cause lies on EcoFlow's side and is unknown.

The dashboard therefore shows the **measurement density** for every day (share of production minutes with a new power value), draws carried-over sections dashed and highlights days below 25 %. A striking pattern of a short spike followed by a long flat section is not an overshoot of the inverter, but two real measurements in quick succession followed by a carried-over value.

## Known limitations

- The inverter reports practically the same value for grid power as for PV power. An efficiency figure cannot be derived from this.
- Temperature is stored but is 0 (no value) at night and is not evaluated in the dashboard.
- All data comes from the EcoFlow cloud. If the cloud or developer access fails, no data arrives.
