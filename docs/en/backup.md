# Backup

[← Overview](../../README.md) · [Deutsch](../de/datensicherung.md)

`backup.sh` copies the measurement data to a second drive:

1. **Database:** consistent copy using SQLite's backup command (works while the logger is writing), checked with `PRAGMA integrity_check`, compressed with gzip and stored as `database/ecoflow-YYYY-MM-DD.sqlite.gz`. Versions older than 30 days are deleted.
2. **Files:** exports, logs, configuration (including `config.php`) and code are mirrored to `files/`. Symlinks to the data directory are resolved. Nothing is deleted there.
3. **Status:** the result is written to `dashboard/cache/backup-status.json` and shown in the dashboard.

Simply copying `ecoflow.sqlite` is not enough: in WAL mode SQLite first writes changes to a separate file, and a copy taken at the wrong moment would be incomplete.

## Setup

Choose a target, for example a second SSD at `/mnt/backup`. Test run as user `ecoflow`:

```bash
sudo -u ecoflow env ECOFLOW_BACKUP_DIR=/mnt/backup/ecoflow-backup bash /opt/ecoflow/backup.sh
```

For the nightly run, set the target in `systemd/ecoflow-backup.service` in two places – `Environment=ECOFLOW_BACKUP_DIR=…` and `ReadWritePaths=-…` (the sandbox does not allow writing otherwise) – and enable the timer:

```bash
sudo cp systemd/ecoflow-backup.service systemd/ecoflow-backup.timer /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now ecoflow-backup.timer
sudo systemctl start ecoflow-backup.service   # back up once right away
cat dashboard/cache/backup-status.json
```

| Variable | Meaning | Default |
| --- | --- | --- |
| `ECOFLOW_BACKUP_DIR` | target folder | `/mnt/backup/ecoflow-backup` |
| `ECOFLOW_BACKUP_KEEP` | days to keep database versions | `30` |

## Protection against backing up to the wrong drive

If the target is below `/media/…` or `/mnt/…`, the script checks that the drive is actually mounted. A USB drive that is only mounted at desktop login may be missing for a short time after a reboot; the backup then aborts instead of writing to the empty folder on the system SSD. The service retries up to six times at ten-minute intervals. Missed runs (machine was off) are caught up by the timer at the next boot.

To make a drive permanently available independent of the desktop login, mount it via `/etc/fstab`.

## Which user runs the backup?

The template runs the backup as `ecoflow`. If the target is an NTFS or exFAT drive mounted at desktop login for a specific user (e.g. `/media/USER/DRIVE`), only that user can write there. In that case set `User=` in the service file to that user and add them to the `ecoflow` group (`sudo usermod -aG ecoflow USER`) so they can read the database and write the status.

## Restore

```bash
sudo systemctl stop ecoflow-monitor.service ecoflow-dashboard.service
cd /var/lib/ecoflow/database
sudo -u ecoflow cp ecoflow.sqlite ecoflow.sqlite.old          # keep the current state
zcat /mnt/backup/ecoflow-backup/database/ecoflow-YYYY-MM-DD.sqlite.gz | sudo -u ecoflow tee ecoflow.sqlite >/dev/null
sudo rm -f ecoflow.sqlite-wal ecoflow.sqlite-shm
sudo -u ecoflow sqlite3 ecoflow.sqlite "PRAGMA integrity_check; SELECT COUNT(*) FROM measurements;"
sudo find /var/lib/ecoflow/cache -type f -delete                # rebuild the cache
sudo systemctl start ecoflow-monitor.service ecoflow-dashboard.service
```
