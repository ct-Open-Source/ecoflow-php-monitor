# Datensicherung

[← Übersicht](../../README.de.md) · [English](../en/backup.md)

`backup.sh` sichert die Messdaten auf ein zweites Laufwerk:

1. **Datenbank:** konsistente Kopie mit dem Backup-Befehl von SQLite (funktioniert auch, während der Logger schreibt), Prüfung mit `PRAGMA integrity_check`, Komprimierung mit gzip, Ablage als `database/ecoflow-JJJJ-MM-TT.sqlite.gz`. Stände älter als 30 Tage werden gelöscht.
2. **Dateien:** Exporte, Logs, Konfiguration (einschließlich `config.php`) und Code werden nach `files/` gespiegelt. Symlinks auf das Datenverzeichnis werden dabei aufgelöst. Gelöscht wird dort nichts.
3. **Status:** Das Ergebnis landet in `dashboard/cache/backup-status.json` und wird im Dashboard angezeigt.

Eine einfache Kopie der Datei `ecoflow.sqlite` reicht nicht: SQLite schreibt Änderungen im WAL-Modus zunächst in eine Zusatzdatei, eine Kopie im falschen Moment wäre unvollständig.

## Einrichten

Ziel festlegen, zum Beispiel eine zweite SSD unter `/mnt/backup`. Probelauf als Benutzer `ecoflow`:

```bash
sudo -u ecoflow env ECOFLOW_BACKUP_DIR=/mnt/backup/ecoflow-backup bash /opt/ecoflow/backup.sh
```

Für den nächtlichen Lauf das Ziel in `systemd/ecoflow-backup.service` an zwei Stellen eintragen – `Environment=ECOFLOW_BACKUP_DIR=…` und `ReadWritePaths=-…` (die Abschottung erlaubt sonst keinen Schreibzugriff) – und den Timer aktivieren:

```bash
sudo cp systemd/ecoflow-backup.service systemd/ecoflow-backup.timer /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now ecoflow-backup.timer
sudo systemctl start ecoflow-backup.service   # sofort einmal sichern
cat dashboard/cache/backup-status.json
```

| Variable | Bedeutung | Standard |
| --- | --- | --- |
| `ECOFLOW_BACKUP_DIR` | Zielordner | `/mnt/backup/ecoflow-backup` |
| `ECOFLOW_BACKUP_KEEP` | Aufbewahrung der Datenbank-Stände in Tagen | `30` |

## Schutz vor Sicherung auf das falsche Laufwerk

Liegt das Ziel unter `/media/…` oder `/mnt/…`, prüft das Skript, ob das Laufwerk tatsächlich eingebunden ist. Wird ein USB-Laufwerk erst beim Desktop-Login eingebunden, kann es nach einem Neustart kurz fehlen; dann bricht die Sicherung ab, statt in den leeren Ordner auf der System-SSD zu schreiben. Der Dienst versucht es bis zu sechsmal im Abstand von zehn Minuten erneut. Verpasste Läufe (Rechner war aus) holt der Timer beim nächsten Start nach.

Dauerhaft lässt sich ein Laufwerk über `/etc/fstab` einbinden; dann ist es unabhängig vom Desktop-Login verfügbar.

## Welcher Benutzer sichert?

Die Vorlage lässt die Sicherung als `ecoflow` laufen. Ist das Ziel ein NTFS- oder exFAT-Laufwerk, das beim Desktop-Login für einen bestimmten Benutzer eingebunden wird (etwa `/media/BENUTZER/LAUFWERK`), kann nur dieser Benutzer dort schreiben. Dann in der Dienstdatei `User=` auf diesen Benutzer setzen und ihn in die Gruppe `ecoflow` aufnehmen (`sudo usermod -aG ecoflow BENUTZER`), damit er die Datenbank lesen und den Status schreiben darf.

## Wiederherstellen

```bash
sudo systemctl stop ecoflow-monitor.service ecoflow-dashboard.service
cd /var/lib/ecoflow/database
sudo -u ecoflow cp ecoflow.sqlite ecoflow.sqlite.alt          # bisherigen Stand aufheben
zcat /mnt/backup/ecoflow-backup/database/ecoflow-JJJJ-MM-TT.sqlite.gz | sudo -u ecoflow tee ecoflow.sqlite >/dev/null
sudo rm -f ecoflow.sqlite-wal ecoflow.sqlite-shm
sudo -u ecoflow sqlite3 ecoflow.sqlite "PRAGMA integrity_check; SELECT COUNT(*) FROM measurements;"
sudo find /var/lib/ecoflow/cache -type f -delete                # Zwischenspeicher neu aufbauen
sudo systemctl start ecoflow-monitor.service ecoflow-dashboard.service
```
