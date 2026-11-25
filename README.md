# EcoFlow PHP Monitor

**Deutsch:** [README.de.md](README.de.md)

A small, self-hosted logger and dashboard for the **EcoFlow STREAM Microinverter** (balcony solar). It receives the live telemetry from the EcoFlow cloud via MQTT, writes a clean one-minute time series to CSV, JSON, JSONL and SQLite, and shows current values and long-term statistics in a web dashboard on your local network – including the daily peak power that the official app does not show.

It was written for a Raspberry Pi and accompanies an article in c't magazine about reading out a balcony power plant with the help of AI.

![Live view](docs/images/live.png)

> **Unofficial project.** Not affiliated with, endorsed or supported by EcoFlow. "EcoFlow" and "STREAM" are trademarks of their respective owner.
>
> **AI-generated code.** All code in this repository was created with the help of an AI model (Claude) and has not been reviewed line by line by a human. It is provided as an example, without any warranty regarding function, security, completeness or fitness for a particular purpose.

## Features

- **Logger** (`mqtt.php`): subscribes to the device topic, merges partial MQTT messages in a state cache and stores one data point per minute. The age of every value is stored alongside it, so you can always tell measured from carried-over values. Data gaps are never interpolated.
- **Outputs:** daily CSV for Excel (German number format), `latest.json` for other tools, a JSONL raw archive and a SQLite database for queries and reports.
- **Dashboard** (local network only, read-only): live values, day / month / year views, a scrollable two-month history, typical daily profile per month and a power distribution. Views can be bookmarked (e.g. `#day/2026-09-02`).
- **Data quality made visible:** carried-over values are drawn dashed, days with few fresh measurements are marked, and daily energy is calculated with strict rules (trapezoidal rule, exactly 60-second intervals only).
- **Warnings** in the dashboard when no data arrives during daytime, when one solar module delivers nothing while the other one produces, or when the backup is missing or failed.
- **Nightly backup** of the database (consistent SQLite backup, integrity check, compressed, 30 versions) to a second drive.
- **Reports** on the command line for coverage, gaps, intervals, data quality and comparison with values from the EcoFlow app.

| Day | Month | History |
| --- | --- | --- |
| ![Day view](docs/images/day.png) | ![Month view](docs/images/month.png) | ![History](docs/images/history.png) |

## Requirements

- EcoFlow STREAM Microinverter (tested). Other EcoFlow devices with MQTT telemetry may work after adapting `config/fields.php`.
- Developer credentials (access key and secret key) from the [EcoFlow developer portal](https://developer-eu.ecoflow.com). Approval can take several weeks.
- A Linux machine that runs permanently, e.g. a Raspberry Pi with Raspberry Pi OS based on Debian 13.
- PHP 8.3 or newer with the extensions `curl`, `json`, `pdo_sqlite` and `mbstring`, plus Composer.

## Quick start

```bash
sudo apt install php-cli php-curl php-sqlite3 php-mbstring composer git sqlite3 rsync
git clone https://github.com/ct-Open-Source/ecoflow-php-monitor.git ~/ecoflow
cd ~/ecoflow
composer install --no-dev
cp config.example.php config.php
nano config.php          # enter accessKey, secretKey and the serial number
php tests/run-tests.php  # 34 tests, no network access
php mqtt.php             # start the logger in the foreground (Ctrl+C to stop)
```

In a second terminal: `php -S 0.0.0.0:8080 -t dashboard/public`, then open `http://<raspberry-pi>:8080/`.

This is fine for trying it out. For permanent operation, the [installation guide](docs/en/installation.md) sets up code in `/opt/ecoflow`, data in `/var/lib/ecoflow` and a dedicated system user `ecoflow` for the sandboxed systemd services.

## Documentation

| Topic | English | Deutsch |
| --- | --- | --- |
| Installation and systemd services | [installation.md](docs/en/installation.md) | [installation.md](docs/de/installation.md) |
| Configuration, MQTT fields, app reference values | [configuration.md](docs/en/configuration.md) | [konfiguration.md](docs/de/konfiguration.md) |
| Dashboard and warnings | [dashboard.md](docs/en/dashboard.md) | [dashboard.md](docs/de/dashboard.md) |
| Backup and restore | [backup.md](docs/en/backup.md) | [datensicherung.md](docs/de/datensicherung.md) |
| How the data is processed and how reliable it is | [data-quality.md](docs/en/data-quality.md) | [datenqualitaet.md](docs/de/datenqualitaet.md) |
| Command-line reports | [reports.md](docs/en/reports.md) | [berichte.md](docs/de/berichte.md) |

## Project layout

```
mqtt.php                 logger (runs permanently)
*-report.php, report.php command-line reports (read-only)
src/                     PHP classes (namespace EcoFlow)
config/fields.php        mapping of MQTT fields to columns
config/app-references.php daily values from the EcoFlow app (optional)
config.example.php       template for config.php (credentials)
dashboard/               web dashboard (only dashboard/public is served)
backup.sh                nightly backup
systemd/                 service and timer units
tests/run-tests.php      automated tests
database/ exports/ logs/ runtime data (not in the repository; symlinks to
                         /var/lib/ecoflow in the recommended layout)
```

## Security notes

- `config.php` contains your EcoFlow credentials and the device serial number. It is excluded via `.gitignore` – never commit or publish it. In the recommended layout only the service user can read it.
- Logger, dashboard and backup run as the unprivileged system user `ecoflow` with systemd sandboxing (read-only system, no access to home directories, no privilege escalation).
- The dashboard uses PHP's built-in web server and has no login. Use it in your home network only and do not expose port 8080 to the internet.
- The dashboard opens the database read-only and only serves the `dashboard/public` folder.

## License

[GNU General Public License v3.0](LICENSE). The dependency [php-mqtt/client](https://github.com/php-mqtt/client), installed via Composer, is MIT-licensed.
