# Installation

[← Overview](../../README.md) · [Deutsch](../de/installation.md)

This guide covers a Raspberry Pi running Raspberry Pi OS (Debian 13 "Trixie", PHP 8.4). It works the same on other Debian or Ubuntu systems with PHP 8.3 or newer.

## Layout

For permanent operation we recommend separating code, data and privileges:

| What | Location | Owner and mode |
| --- | --- | --- |
| Code | `/opt/ecoflow` | admin user (e.g. `pi`), world-readable; the services may not write here |
| Credentials | `/opt/ecoflow/config.php` | `ecoflow`, `0600` |
| Data | `/var/lib/ecoflow/` (database, exports, logs, cache) | `ecoflow:ecoflow`, `2770` |
| Services | logger, dashboard, backup | system user `ecoflow`, no login and no sudo, with systemd sandboxing |

The application uses paths relative to the project folder. `database/`, `exports/`, `logs/` and `dashboard/cache/` in `/opt/ecoflow` are therefore **symlinks** to `/var/lib/ecoflow/`. Do not replace them with real directories, or the data ends up in the code tree again.

Why bother? A service running as your own user can do everything that user can if something goes wrong – on a Raspberry Pi often including passwordless sudo. The `ecoflow` user, in contrast, can only write its own data, and systemd restricts the services further (no access to home directories, read-only system, no privilege escalation).

> For a quick try, the [quick start](../../README.md#quick-start) in your home directory is enough.

## 1. Request credentials

Sign in to the [EcoFlow developer portal](https://developer-eu.ecoflow.com) with your EcoFlow account and apply for developer access. Once approved (this can take several weeks) you will find an **access key** and a **secret key** there. You also need the inverter's **serial number**; it is shown in the device settings of the EcoFlow app and on the type plate.

## 2. Install packages

```bash
sudo apt update
sudo apt install php-cli php-curl php-sqlite3 php-mbstring composer git sqlite3 rsync
php -v        # must be 8.3 or newer
```

## 3. Create user, folders and code

```bash
# system user without login
sudo useradd --system --no-create-home --home-dir /var/lib/ecoflow \
     --shell /usr/sbin/nologin ecoflow

# data directory
sudo mkdir -p /var/lib/ecoflow/{database,exports,logs,cache}
sudo chown -R ecoflow:ecoflow /var/lib/ecoflow
sudo chmod -R 2770 /var/lib/ecoflow

# code
sudo mkdir /opt/ecoflow
sudo chown "$USER:$USER" /opt/ecoflow
git clone https://github.com/ct-Open-Source/ecoflow-php-monitor.git /opt/ecoflow
cd /opt/ecoflow
composer install --no-dev
composer check-platform-reqs

# link the runtime folders
for d in database exports logs; do rm -rf "$d"; ln -s "/var/lib/ecoflow/$d" "$d"; done
rm -rf dashboard/cache; ln -s /var/lib/ecoflow/cache dashboard/cache

# add your own user to the ecoflow group so reports and queries work
# without sudo (log in again afterwards)
sudo usermod -aG ecoflow "$USER"
```

## 4. Configure

```bash
cd /opt/ecoflow
sudo install -o ecoflow -g ecoflow -m 600 config.example.php config.php
sudoedit config.php
```

Enter `accessKey`, `secretKey` and `serial`. The file is readable by `ecoflow` only; edit it with `sudoedit`. All settings are explained in [configuration](configuration.md).

## 5. Test

```bash
php tests/run-tests.php
```

The tests only use artificial series in memory and access neither MQTT nor the database. A successful run ends with `Bestanden: 34, Fehlgeschlagen: 0` (passed / failed – console output is in German).

Then start the logger in the foreground as `ecoflow`:

```bash
sudo -u ecoflow php /opt/ecoflow/mqtt.php
```

After a short while, lines like `Messpunkt … gespeichert | PV 120.4 W | … | Writer: 4/4` ("data point saved") should appear. The inverter sends no data at night; then the output stays at `Warte auf Daten...` ("waiting for data"). Stop with Ctrl+C.

## 6. Permanent operation with systemd

The `systemd/` folder contains templates for the layout described above:

| File | Purpose |
| --- | --- |
| `ecoflow-monitor.service` | logger, runs permanently and restarts after errors |
| `ecoflow-dashboard.service` | web dashboard on port 8080 |
| `ecoflow-backup.service` | one-off backup run |
| `ecoflow-backup.timer` | starts the backup every night at 02:37 |

Set the backup target in `ecoflow-backup.service` (`ECOFLOW_BACKUP_DIR` and `ReadWritePaths`), see [backup](backup.md). If the code is not in `/opt/ecoflow`, adapt the paths in all three files.

Install and start:

```bash
cd /opt/ecoflow
sudo cp systemd/ecoflow-*.service systemd/ecoflow-backup.timer /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now ecoflow-monitor.service ecoflow-dashboard.service ecoflow-backup.timer
```

Check:

```bash
systemctl status ecoflow-monitor.service
journalctl -u ecoflow-monitor.service -n 50 --no-pager
systemctl list-timers ecoflow-backup.timer
systemd-analyze security ecoflow-monitor.service   # rating of the sandboxing
```

The dashboard is now available at `http://<raspberry-pi>:8080/`.

> Never start the logger manually while the service is running – both would write to the same files.

## Reports and queries

Members of the `ecoflow` group can run the reports directly:

```bash
cd /opt/ecoflow
php report.php
sqlite3 database/ecoflow.sqlite "PRAGMA query_only=ON; SELECT COUNT(*) FROM measurements;"
```

## Updating

```bash
cd /opt/ecoflow
git pull
composer install --no-dev
php tests/run-tests.php
sudo systemctl restart ecoflow-monitor.service ecoflow-dashboard.service
```

Restarting the dashboard is necessary because the PHP web server caches compiled code (OPcache) and would otherwise pick up changed classes only later.

If files in `systemd/` changed, carry over your own adjustments (backup target, user), copy them to `/etc/systemd/system/` again and run `sudo systemctl daemon-reload`.

## Migrating from an older installation

Up to version 1.6.1 everything ran as your own user in the home directory (e.g. `/home/pi/ecoflow`). To move to the new layout:

```bash
sudo systemctl stop ecoflow-monitor.service ecoflow-dashboard.service ecoflow-backup.timer
# run steps 3 and 4, then take over the data:
sudo cp -a ~/ecoflow/database/. /var/lib/ecoflow/database/
sudo cp -a ~/ecoflow/exports/.  /var/lib/ecoflow/exports/
sudo cp -a ~/ecoflow/logs/.     /var/lib/ecoflow/logs/
sudo chown -R ecoflow:ecoflow /var/lib/ecoflow
sudo chmod -R u+rwX,g+rwX,o-rwx /var/lib/ecoflow
sudo install -o ecoflow -g ecoflow -m 600 ~/ecoflow/config.php /opt/ecoflow/config.php
# run step 6; delete the old installation only once everything works.
```

## Troubleshooting

| Problem | Cause and fix |
| --- | --- |
| `composer check-platform-reqs` reports missing extensions | install the packages from step 2, check the PHP version |
| logger reports an authentication error | check access key, secret key and serial number; has developer access been approved? |
| `Permission denied` on `config.php` or `database/` | set owner and mode as in steps 3 and 4; does the service run as `ecoflow`? |
| reports say "database not found" or lack permissions | is your user in the `ecoflow` group and logged in again? (`id`) |
| no data points although the sun is shining | is the inverter online in the app? check `journalctl -u ecoflow-monitor.service` |
| dashboard not reachable | `systemctl status ecoflow-dashboard.service`; is port 8080 free? firewall? |
| dashboard shows "Noch keine Datensicherung" (no backup yet) | timer enabled? backup drive mounted? see [backup](backup.md) |
