# Datensicherung

[← Übersicht](../../README.de.md) · [English](../en/backup.md)

`backup.sh` sichert die Messdaten auf ein zweites Laufwerk:

1. **Datenbank:** konsistente Kopie mit dem Backup-Befehl von SQLite (funktioniert auch, während der Logger schreibt), Prüfung mit `PRAGMA integrity_check`, Komprimierung mit gzip, Ablage als `database/ecoflow-JJJJ-MM-TT.sqlite.gz`. Stände älter als 30 Tage werden gelöscht.
2. **Dateien:** Exporte, Logs, Konfiguration (einschließlich `config.php`) und Code werden nach `files/` gespiegelt. Gelöscht wird dort nichts.
3. **Status:** Das Ergebnis landet in `dashboard/cache/backup-status.json` und wird im Dashboard angezeigt.

Eine einfache Kopie der Datei `ecoflow.sqlite` reicht nicht: SQLite schreibt Änderungen im WAL-Modus zunächst in eine Zusatzdatei, eine Kopie im falschen Moment wäre unvollständig.

## Einrichten

Ziel festlegen, zum Beispiel eine zweite SSD unter `/media/ll/kioxia`:

```bash
ECOFLOW_BACKUP_DIR=/media/ll/kioxia/ecoflow-backup bash backup.sh
```

Für den nächtlichen Lauf das Ziel in `systemd/ecoflow-backup.service` eintragen (`Environment=ECOFLOW_BACKUP_DIR=…`) und den Timer aktivieren:

```bash
sudo cp systemd/ecoflow-backup.service systemd/ecoflow-backup.timer /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now ecoflow-backup.timer
sudo systemctl start ecoflow-backup.service   # sofort einmal sichern
cat dashboard/cache/backup-status.json
```

| Variable | Bedeutung | Standard |
| --- | --- | --- |
| `ECOFLOW_BACKUP_DIR` | Zielordner | `/media/ll/kioxia/ecoflow-backup` |
| `ECOFLOW_BACKUP_KEEP` | Aufbewahrung der Datenbank-Stände in Tagen | `30` |

## Schutz vor Sicherung auf das falsche Laufwerk

Liegt das Ziel unter `/media/…`, prüft das Skript, ob das Laufwerk tatsächlich eingebunden ist. Wird ein USB-Laufwerk erst beim Desktop-Login eingebunden, kann es nach einem Neustart kurz fehlen; dann bricht die Sicherung ab, statt in den leeren Ordner auf der System-SSD zu schreiben. Der Dienst versucht es bis zu sechsmal im Abstand von zehn Minuten erneut. Verpasste Läufe (Rechner war aus) holt der Timer beim nächsten Start nach.

Dauerhaft lässt sich ein Laufwerk über `/etc/fstab` einbinden; dann ist es unabhängig vom Desktop-Login verfügbar.

## Wiederherstellen

```bash
cd ~/ecoflow
sudo systemctl stop ecoflow-monitor.service ecoflow-dashboard.service
cp database/ecoflow.sqlite database/ecoflow.sqlite.alt     # bisherigen Stand aufheben
zcat /media/ll/kioxia/ecoflow-backup/database/ecoflow-JJJJ-MM-TT.sqlite.gz > database/ecoflow.sqlite
rm -f database/ecoflow.sqlite-wal database/ecoflow.sqlite-shm
sqlite3 database/ecoflow.sqlite "PRAGMA integrity_check; SELECT COUNT(*) FROM measurements;"
rm -rf dashboard/cache
sudo systemctl start ecoflow-monitor.service ecoflow-dashboard.service
```
