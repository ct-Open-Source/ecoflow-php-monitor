# Dashboard

[← Overview](../../README.md) · [Deutsch](../de/dashboard.md)

The dashboard is a single web page (`dashboard/public/index.html`) with a small data API (`dashboard/public/api.php`). It runs on PHP's built-in web server; Apache or Nginx are not required. The user interface is in German.

```bash
php -S 0.0.0.0:8080 -t dashboard/public                  # to try it out
sudo systemctl enable --now ecoflow-dashboard.service    # permanent operation as user ecoflow
```

Open `http://<raspberry-pi>:8080/`.

**Security:** the dashboard has no login and is meant for your home network only. It opens the database read-only and serves only the `dashboard/public` folder; `config.php`, the database and the exports are not reachable via HTTP. Requests are not logged (`php -q`).

## Views

| View (German label) | Contents |
| --- | --- |
| **Live** | current total and per-module power (with a "last value from …" note once the inverter has not reported for more than five minutes), today's yield, daily peak with time, grid voltage and frequency, Wi-Fi signal; today's curve. Refreshes every minute. |
| **Tag** (day) | power curve per module, yield with app comparison, peak, production period, coverage, measurement density |
| **Monat** (month) | daily yields (app values as markers) and daily peaks, always 31 slots |
| **Jahr** (year) | monthly yields, average per measured day, peak per month, table |
| **Verlauf** (history) | totals; daily yields and peaks for two months at a time, scrollable month by month; table |
| **Tagesprofil** (daily profile) | average power per quarter hour, per month |
| **Leistung** (power) | operating hours per 50 W band, overall peak |

Clicking a bar opens that day or month.

![Month view](../images/month.png)

## Direct links

Every view can be opened directly and bookmarked:

| Address | View |
| --- | --- |
| `#live` | live |
| `#day/2026-09-02` | a specific day |
| `#month/2026-09` | a specific month |
| `#year/2026` | a specific year |
| `#history/2026-10` | history with October as the last month |
| `#profile`, `#distribution` | daily profile, power distribution |

## How data quality is shown

- **Dashed lines** in daily curves: the inverter did not report a new value in that minute; the last known value is shown. Dots mark where real measurements start or end. The tooltip says "gemessen" (measured) or "fortgeschrieben, Wert von …" (carried over, value from …).
- **Lighter bars** in month and history: days with low measurement density (fewer than 25 % of production minutes with a new power value).
- **Deviation from the app:** shown in percent from 1 kWh, below that as a difference in watt-hours – with small yields, one or two watt-hours already amount to several percent.

Background: [data quality](data-quality.md).

## Warnings

A notice appears above all views when

| Warning | Condition |
| --- | --- |
| no data | no new report from the inverter for more than 30 minutes during daytime (carried-over values do not count); the typical time window is derived from the first and last data points of the past seven days (no location needed, no false alarms at night) |
| no data for more than a day | always |
| module delivers no power | one module delivers less than 1 W while the other produces at least 20 W (in at least 90 % of at least ten data points of the last day with data); if there is almost no voltage at the input, the notice names a disconnected module or broken cable as the likely cause |
| backup | backup never ran, failed or is older than 36 hours |

## API

`api.php` returns JSON and is read-only:

| Request | Contents |
| --- | --- |
| `api.php?action=live` | `latest.json`, today's summary and curve, warnings |
| `api.php?action=day&date=YYYY-MM-DD` | summary and per-minute values of a day |
| `api.php?action=days` | summaries of all days |
| `api.php?action=profile` | daily profile per month |
| `api.php?action=distribution` | power distribution per month |

Completed days are cached in `dashboard/cache/` (in the recommended layout a symlink to `/var/lib/ecoflow/cache`); only the current day is recalculated. The files in it can be deleted at any time.
