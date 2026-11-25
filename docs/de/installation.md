# Installation

[← Übersicht](../../README.de.md) · [English](../en/installation.md)

Die Anleitung beschreibt die Einrichtung auf einem Raspberry Pi mit Raspberry Pi OS (Debian 13 „Trixie“, PHP 8.4). Auf anderen Debian- oder Ubuntu-Systemen mit PHP 8.3 oder neuer funktioniert sie genauso.

## Aufbau

Für den Dauerbetrieb empfehlen wir eine Trennung von Code, Daten und Rechten:

| Was | Ort | Besitzer und Rechte |
| --- | --- | --- |
| Code | `/opt/ecoflow` | Admin-Benutzer (z. B. `pi`), für alle lesbar; die Dienste dürfen hier nicht schreiben |
| Zugangsdaten | `/opt/ecoflow/config.php` | `ecoflow`, `0600` |
| Daten | `/var/lib/ecoflow/` (database, exports, logs, cache) | `ecoflow:ecoflow`, `2770` |
| Dienste | Logger, Dashboard, Datensicherung | Systembenutzer `ecoflow`, ohne Anmeldung und ohne sudo, mit systemd-Abschottung |

Das Programm verwendet Pfade relativ zum Projektordner. `database/`, `exports/`, `logs/` und `dashboard/cache/` in `/opt/ecoflow` sind deshalb **Symlinks** nach `/var/lib/ecoflow/`. Diese Symlinks nicht durch echte Ordner ersetzen, sonst landen die Daten wieder im Code-Verzeichnis.

Warum der Aufwand? Ein Dienst, der unter dem eigenen Benutzer läuft, kann im Fehlerfall alles, was dieser Benutzer kann – auf einem Raspberry Pi oft einschließlich sudo ohne Passwort. Der Benutzer `ecoflow` darf dagegen nur seine Daten schreiben, und systemd schränkt die Dienste zusätzlich ein (kein Zugriff auf Home-Verzeichnisse, schreibgeschütztes System, keine Rechteausweitung).

> Nur zum Ausprobieren reicht der [Schnellstart](../../README.de.md#schnellstart) im eigenen Home-Verzeichnis.

## 1. Zugangsdaten beantragen

Im [EcoFlow-Entwicklerportal](https://developer-eu.ecoflow.com) mit dem EcoFlow-Konto anmelden und Entwicklerzugang beantragen. Nach der Freischaltung, die mehrere Wochen dauern kann, stehen dort ein **Access Key** und ein **Secret Key**. Außerdem wird die **Seriennummer** des Wechselrichters benötigt; sie steht in der EcoFlow-App in den Geräteeinstellungen und auf dem Typenschild.

## 2. Pakete installieren

```bash
sudo apt update
sudo apt install php-cli php-curl php-sqlite3 php-mbstring composer git sqlite3 rsync
php -v        # muss 8.3 oder neuer sein
```

## 3. Benutzer, Ordner und Code anlegen

```bash
# Systembenutzer ohne Anmeldung
sudo useradd --system --no-create-home --home-dir /var/lib/ecoflow \
     --shell /usr/sbin/nologin ecoflow

# Datenverzeichnis
sudo mkdir -p /var/lib/ecoflow/{database,exports,logs,cache}
sudo chown -R ecoflow:ecoflow /var/lib/ecoflow
sudo chmod -R 2770 /var/lib/ecoflow

# Code
sudo mkdir /opt/ecoflow
sudo chown "$USER:$USER" /opt/ecoflow
git clone https://github.com/ct-Open-Source/ecoflow-php-monitor.git /opt/ecoflow
cd /opt/ecoflow
composer install --no-dev
composer check-platform-reqs

# Laufzeitordner per Symlink einbinden
for d in database exports logs; do rm -rf "$d"; ln -s "/var/lib/ecoflow/$d" "$d"; done
rm -rf dashboard/cache; ln -s /var/lib/ecoflow/cache dashboard/cache

# Eigenen Benutzer in die Gruppe ecoflow aufnehmen, damit Berichte und
# Abfragen ohne sudo funktionieren (danach neu anmelden)
sudo usermod -aG ecoflow "$USER"
```

## 4. Konfigurieren

```bash
cd /opt/ecoflow
sudo install -o ecoflow -g ecoflow -m 600 config.example.php config.php
sudoedit config.php
```

`accessKey`, `secretKey` und `serial` eintragen. Die Datei ist nur für `ecoflow` lesbar; bearbeitet wird sie mit `sudoedit`. Alle Einstellungen erklärt die [Konfiguration](konfiguration.md).

## 5. Testen

```bash
php tests/run-tests.php
```

Die Tests arbeiten nur mit künstlichen Messreihen im Speicher und greifen weder auf MQTT noch auf die Datenbank zu. Ein erfolgreicher Lauf endet mit `Bestanden: 34, Fehlgeschlagen: 0`.

Danach den Logger probeweise im Vordergrund als `ecoflow` starten:

```bash
sudo -u ecoflow php /opt/ecoflow/mqtt.php
```

Nach kurzer Zeit sollten Zeilen wie `Messpunkt … gespeichert | PV 120.4 W | … | Writer: 4/4` erscheinen. Nachts sendet der Wechselrichter keine Daten; dann bleibt es bei `Warte auf Daten...`. Mit Strg+C beenden.

## 6. Dauerbetrieb mit systemd

Im Ordner `systemd/` liegen Vorlagen für den beschriebenen Aufbau:

| Datei | Aufgabe |
| --- | --- |
| `ecoflow-monitor.service` | Logger, läuft dauerhaft und startet nach Fehlern neu |
| `ecoflow-dashboard.service` | Web-Dashboard auf Port 8080 |
| `ecoflow-backup.service` | einmalige Datensicherung |
| `ecoflow-backup.timer` | startet die Datensicherung jede Nacht um 02:37 Uhr |

In `ecoflow-backup.service` das Sicherungsziel eintragen (`ECOFLOW_BACKUP_DIR` und `ReadWritePaths`), siehe [Datensicherung](datensicherung.md). Liegt der Code woanders als in `/opt/ecoflow`, die Pfade in allen drei Dateien anpassen.

Installieren und starten:

```bash
cd /opt/ecoflow
sudo cp systemd/ecoflow-*.service systemd/ecoflow-backup.timer /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now ecoflow-monitor.service ecoflow-dashboard.service ecoflow-backup.timer
```

Kontrolle:

```bash
systemctl status ecoflow-monitor.service
journalctl -u ecoflow-monitor.service -n 50 --no-pager
systemctl list-timers ecoflow-backup.timer
systemd-analyze security ecoflow-monitor.service   # Bewertung der Abschottung
```

Das Dashboard ist jetzt unter `http://<raspberry-pi>:8080/` erreichbar.

> Den Logger nie zusätzlich von Hand starten, während der Dienst läuft – beide würden in dieselben Dateien schreiben.

## Berichte und Abfragen

Wer in der Gruppe `ecoflow` ist, kann die Berichte direkt aufrufen:

```bash
cd /opt/ecoflow
php report.php
sqlite3 database/ecoflow.sqlite "PRAGMA query_only=ON; SELECT COUNT(*) FROM measurements;"
```

## Aktualisieren

```bash
cd /opt/ecoflow
git pull
composer install --no-dev
php tests/run-tests.php
sudo systemctl restart ecoflow-monitor.service ecoflow-dashboard.service
```

Der Neustart des Dashboards ist nötig, weil der PHP-Webserver Programmcode zwischenspeichert (OPcache) und geänderte Klassen sonst erst später lädt.

Wurden Dateien in `systemd/` geändert, die eigenen Anpassungen (Sicherungsziel, Benutzer) übernehmen, die Dateien erneut nach `/etc/systemd/system/` kopieren und `sudo systemctl daemon-reload` ausführen.

## Umzug von einer älteren Installation

Bis Version 1.6.1 lief alles unter dem eigenen Benutzer im Home-Verzeichnis (z. B. `/home/pi/ecoflow`). Umzug in den neuen Aufbau:

```bash
sudo systemctl stop ecoflow-monitor.service ecoflow-dashboard.service ecoflow-backup.timer
# Schritte 3 und 4 ausführen, dann die Daten übernehmen:
sudo cp -a ~/ecoflow/database/. /var/lib/ecoflow/database/
sudo cp -a ~/ecoflow/exports/.  /var/lib/ecoflow/exports/
sudo cp -a ~/ecoflow/logs/.     /var/lib/ecoflow/logs/
sudo chown -R ecoflow:ecoflow /var/lib/ecoflow
sudo chmod -R u+rwX,g+rwX,o-rwx /var/lib/ecoflow
sudo install -o ecoflow -g ecoflow -m 600 ~/ecoflow/config.php /opt/ecoflow/config.php
# Schritt 6 ausführen; die alte Installation erst löschen, wenn alles läuft.
```

## Fehlersuche

| Problem | Ursache und Abhilfe |
| --- | --- |
| `composer check-platform-reqs` meldet fehlende Erweiterungen | Pakete aus Schritt 2 installieren, PHP-Version prüfen |
| Logger meldet Fehler bei der Anmeldung | Access Key, Secret Key und Seriennummer prüfen; ist der Entwicklerzugang schon freigeschaltet? |
| `Permission denied` auf `config.php` oder `database/` | Besitzer und Rechte wie in Schritt 3 und 4 setzen; läuft der Dienst als `ecoflow`? |
| Berichte melden „Datenbank nicht gefunden“ oder keine Rechte | Ist der eigene Benutzer in der Gruppe `ecoflow` und neu angemeldet? (`id`) |
| Keine Messpunkte, obwohl die Sonne scheint | Ist der Wechselrichter in der App online? `journalctl -u ecoflow-monitor.service` prüfen |
| Dashboard nicht erreichbar | `systemctl status ecoflow-dashboard.service`; Port 8080 frei? Firewall? |
| Dashboard zeigt „Noch keine Datensicherung“ | Timer aktiviert? Sicherungslaufwerk eingebunden? Siehe [Datensicherung](datensicherung.md) |
