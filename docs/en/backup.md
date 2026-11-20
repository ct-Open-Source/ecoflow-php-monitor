# Backup

[← Overview](../../README.md) · [Deutsch](../de/datensicherung.md)

`backup.sh` copies the measurement data to a second drive:

1. **Database:** consistent copy using SQLite's backup command (works while the logger is writing), checked with `PRAGMA integrity_check`, compressed with gzip and stored as `database/ecoflow-YYYY-MM-DD.sqlite.gz`. Versions older than 30 days are deleted.
2. **Files:** exports, logs, configuration (including `config.php`) and code are mirrored to `files/`. Nothing is deleted there.
3. **Status:** the result is written to `dashboard/cache/backup-status.json` and shown in the dashboard.

Simply copying `ecoflow.sqlite` is not enough: in WAL mode SQLite first writes changes to a separate file, and a copy taken at the wrong moment would be incomplete.

## Setup

Choose a target, for example a second SSD at `/media/ll/kioxia`:

```bash
ECOFLOW_BACKUP_DIR=/media/ll/kioxia/ecoflow-backup bash backup.sh
```

For the nightly run, set the target in `systemd/ecoflow-backup.service` (`Environment=ECOFLOW_BACKUP_DIR=…`) and enable the timer:

```bash
sudo cp systemd/ecoflow-backup.service systemd/ecoflow-backup.timer /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now ecoflow-backup.timer
sudo systemctl start ecoflow-backup.service   # back up once right away
cat dashboard/cache/backup-status.json
```

| Variable | Meaning | Default |
| --- | --- | --- |
| `ECOFLOW_BACKUP_DIR` | target folder | `/media/ll/kioxia/ecoflow-backup` |
| `ECOFLOW_BACKUP_KEEP` | days to keep database versions | `30` |

## Protection against backing up to the wrong drive

If the target is below `/media/…`, the script checks that the drive is actually mounted. A USB drive that is only mounted at desktop login may be missing for a short time after a reboot; the backup then aborts instead of writing to the empty folder on the system SSD. The service retries up to six times at ten-minute intervals. Missed runs (machine was off) are caught up by the timer at the next boot.

To make a drive permanently available independent of the desktop login, mount it via `/etc/fstab`.

## Restore

```bash
cd ~/ecoflow
sudo systemctl stop ecoflow-monitor.service ecoflow-dashboard.service
cp database/ecoflow.sqlite database/ecoflow.sqlite.old     # keep the current state
zcat /media/ll/kioxia/ecoflow-backup/database/ecoflow-YYYY-MM-DD.sqlite.gz > database/ecoflow.sqlite
rm -f database/ecoflow.sqlite-wal database/ecoflow.sqlite-shm
sqlite3 database/ecoflow.sqlite "PRAGMA integrity_check; SELECT COUNT(*) FROM measurements;"
rm -rf dashboard/cache
sudo systemctl start ecoflow-monitor.service ecoflow-dashboard.service
```
