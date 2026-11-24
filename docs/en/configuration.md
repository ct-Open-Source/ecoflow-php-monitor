# Configuration

[← Overview](../../README.md) · [Deutsch](../de/konfiguration.md)

## config.php

The template is `config.example.php`. `config.php` contains credentials and must not be committed (it is listed in `.gitignore`). In the recommended layout it is owned by user `ecoflow` with mode `0600` and edited with `sudoedit`.

| Key | Meaning | Default |
| --- | --- | --- |
| `host` | EcoFlow API address | `https://api.ecoflow.com` |
| `accessKey` | access key from the developer portal | – |
| `secretKey` | secret key from the developer portal | – |
| `serial` | serial number of the inverter | – |
| `debug` | verbose output of the API communication | `false` |
| `verifySSL` | verify TLS certificates (disable for troubleshooting only) | `true` |
| `csvInterval` | storage interval in seconds | `60` |
| `maxSnapshotAge` | maximum age of the last complete MQTT snapshot for a data point to be stored (0 = no check) | `10` |

> Keep `csvInterval` at 60: the energy calculation and the dashboard assume a one-minute grid and only integrate intervals of exactly 60 seconds.

## config/fields.php

Maps the fields of the MQTT messages to the columns in CSV, JSON and the database. For the STREAM Microinverter:

| Column | MQTT field | Unit |
| --- | --- | --- |
| `pv1Power` / `pv2Power` | `powGetPv` / `powGetPv2` | W |
| `pvTotalPower` | calculated (PV1 + PV2) | W |
| `gridPower` | `gridConnectionPower` | W |
| `gridVoltage` / `gridCurrent` / `gridFrequency` | `gridConnectionVol` / `gridConnectionAmp` / `gridConnectionFreq` | V / A / Hz |
| `pv1Voltage` / `pv1Current` | `plugInInfoPvVol` / `plugInInfoPvAmp` | V / A |
| `pv2Voltage` / `pv2Current` | `plugInInfoPv2Vol` / `plugInInfoPv2Amp` | V / A |
| `temperature` | `invNtcTemp3` | °C |
| `wifiRssi` | `moduleWifiRssi` | dBm |
| `status` | `gridConnectionSta` | – |

Other devices need different MQTT field names. To see which fields a device sends, run the logger with `'debug' => true` in `config.php`.

## config/app-references.php

Optional: daily yields from the EcoFlow app to compare your own calculation against (`app-reference-report.php` and the dashboard). Values are entered by hand, in kWh, as strings:

```php
return [
    '2026-08-11' => '3.1',
    '2026-08-12' => '3.19',
];
```

The included entries are examples; replace or delete them. When the file changes, the dashboard rebuilds its cache automatically.

## Runtime folders

In the recommended layout these folders are symlinks to `/var/lib/ecoflow/` (see [installation](installation.md)).

| Folder | Contents |
| --- | --- |
| `database/` | `ecoflow.sqlite` (plus `-wal`/`-shm` in WAL mode) |
| `exports/` | `YYYY-MM-DD.csv`, `history-YYYY-MM-DD.jsonl`, `latest.json` |
| `logs/` | `YYYY-MM-DD.log` |
| `dashboard/cache/` | cache and backup status; can be deleted at any time |

Without symlinks, the folders are created automatically in the project folder when needed.

> The CSV files use German number formatting (semicolon as separator, comma as decimal mark), and labels, log messages and the dashboard are in German.
