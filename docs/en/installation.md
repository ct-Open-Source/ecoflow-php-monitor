# Installation

[← Overview](../../README.md) · [Deutsch](../de/installation.md)

This guide covers a Raspberry Pi running Raspberry Pi OS (Debian 13 "Trixie", PHP 8.4). It works the same on other Debian or Ubuntu systems with PHP 8.3 or newer.

## 1. Request credentials

Sign in to the [EcoFlow developer portal](https://developer-eu.ecoflow.com) with your EcoFlow account and apply for developer access. Once approved (this can take several weeks) you will find an **access key** and a **secret key** there. You also need the inverter's **serial number**; it is shown in the device settings of the EcoFlow app and on the type plate.

## 2. Install packages

```bash
sudo apt update
sudo apt install php-cli php-curl php-sqlite3 php-mbstring composer git sqlite3 rsync
php -v        # must be 8.3 or newer
```

`sqlite3` and `rsync` are only needed for direct queries and the backup.

## 3. Get the code and install dependencies

```bash
git clone https://github.com/ll-ct/ecoflow-php-monitor.git ~/ecoflow
cd ~/ecoflow
composer install --no-dev
composer check-platform-reqs
```

## 4. Configure

```bash
cp config.example.php config.php
chmod 600 config.php
nano config.php
```

Enter `accessKey`, `secretKey` and `serial`. All settings are explained in [configuration](configuration.md).

## 5. Test

```bash
php tests/run-tests.php
```

The tests only use artificial series in memory and access neither MQTT nor the database. A successful run ends with `Bestanden: 34, Fehlgeschlagen: 0` (passed / failed – console output is in German).

Then start the logger in the foreground:

```bash
php mqtt.php
```

After a short while, lines like `Messpunkt … gespeichert | PV 120.4 W | … | Writer: 4/4` ("data point saved") should appear. The inverter sends no data at night, so the output stays quiet then. Stop with Ctrl+C.

## 6. Permanent operation with systemd

The `systemd/` folder contains four files:

| File | Purpose |
| --- | --- |
| `ecoflow-monitor.service` | logger, runs permanently and restarts after errors |
| `ecoflow-dashboard.service` | web dashboard on port 8080 |
| `ecoflow-backup.service` | one-off backup run |
| `ecoflow-backup.timer` | starts the backup every night at 02:37 |

The files assume the user `ll` and the project folder `/home/ll/ecoflow`. Adapt them for your user and folder first:

```bash
cd ~/ecoflow
sed -i "s#/home/ll/ecoflow#$PWD#g; s#^User=ll#User=$USER#" systemd/*.service
grep -E "^(User|WorkingDirectory|ExecStart|Environment)=" systemd/*.service
```

`ecoflow-backup.service` also contains the backup target (`ECOFLOW_BACKUP_DIR`), see [backup](backup.md).

Install and start:

```bash
sudo cp systemd/ecoflow-*.service systemd/ecoflow-backup.timer /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now ecoflow-monitor.service ecoflow-dashboard.service ecoflow-backup.timer
```

Check:

```bash
systemctl status ecoflow-monitor.service
journalctl -u ecoflow-monitor.service -n 50 --no-pager
systemctl list-timers ecoflow-backup.timer
```

The dashboard is now available at `http://<raspberry-pi>:8080/`.

> Never start the logger manually while the service is running – both would write to the same files.

## Updating

```bash
cd ~/ecoflow
git pull
composer install --no-dev
php tests/run-tests.php
sudo systemctl restart ecoflow-monitor.service ecoflow-dashboard.service
```

Restarting the dashboard is necessary because the PHP web server caches compiled code (OPcache) and would otherwise pick up changed classes only later.

If files in `systemd/` changed, copy them to `/etc/systemd/system/` again and run `sudo systemctl daemon-reload`.

## Troubleshooting

| Problem | Cause and fix |
| --- | --- |
| `composer check-platform-reqs` reports missing extensions | install the packages from step 2, check the PHP version |
| logger reports an authentication error | check access key, secret key and serial number; has developer access been approved? |
| no data points although the sun is shining | is the inverter online in the app? check `journalctl -u ecoflow-monitor.service` |
| dashboard not reachable | `systemctl status ecoflow-dashboard.service`; is port 8080 free? firewall? |
| dashboard shows "Noch keine Datensicherung" (no backup yet) | timer enabled? backup drive mounted? see [backup](backup.md) |
