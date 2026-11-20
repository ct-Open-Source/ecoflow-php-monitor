# Installation

[← Übersicht](../../README.de.md) · [English](../en/installation.md)

Die Anleitung beschreibt die Einrichtung auf einem Raspberry Pi mit Raspberry Pi OS (Debian 13 „Trixie“, PHP 8.4). Auf anderen Debian- oder Ubuntu-Systemen mit PHP 8.3 oder neuer funktioniert sie genauso.

## 1. Zugangsdaten beantragen

Im [EcoFlow-Entwicklerportal](https://developer-eu.ecoflow.com) mit dem EcoFlow-Konto anmelden und Entwicklerzugang beantragen. Nach der Freischaltung, die mehrere Wochen dauern kann, stehen dort ein **Access Key** und ein **Secret Key**. Außerdem wird die **Seriennummer** des Wechselrichters benötigt; sie steht in der EcoFlow-App in den Geräteeinstellungen und auf dem Typenschild.

## 2. Pakete installieren

```bash
sudo apt update
sudo apt install php-cli php-curl php-sqlite3 php-mbstring composer git sqlite3 rsync
php -v        # muss 8.3 oder neuer sein
```

`sqlite3` und `rsync` werden nur für direkte Abfragen und die Datensicherung gebraucht.

## 3. Code holen und Abhängigkeiten installieren

```bash
git clone https://github.com/ll-ct/ecoflow-php-monitor.git ~/ecoflow
cd ~/ecoflow
composer install --no-dev
composer check-platform-reqs
```

## 4. Konfigurieren

```bash
cp config.example.php config.php
chmod 600 config.php
nano config.php
```

`accessKey`, `secretKey` und `serial` eintragen. Alle Einstellungen erklärt die [Konfiguration](konfiguration.md).

## 5. Testen

```bash
php tests/run-tests.php
```

Die Tests arbeiten nur mit künstlichen Messreihen im Speicher und greifen weder auf MQTT noch auf die Datenbank zu. Ein erfolgreicher Lauf endet mit `Bestanden: 34, Fehlgeschlagen: 0`.

Danach den Logger probeweise im Vordergrund starten:

```bash
php mqtt.php
```

Nach kurzer Zeit sollten Zeilen wie `Messpunkt … gespeichert | PV 120.4 W | … | Writer: 4/4` erscheinen. Nachts sendet der Wechselrichter keine Daten; dann bleibt die Ausgabe ruhig. Mit Strg+C beenden.

## 6. Dauerbetrieb mit systemd

Im Ordner `systemd/` liegen vier Dateien:

| Datei | Aufgabe |
| --- | --- |
| `ecoflow-monitor.service` | Logger, läuft dauerhaft und startet nach Fehlern neu |
| `ecoflow-dashboard.service` | Web-Dashboard auf Port 8080 |
| `ecoflow-backup.service` | einmalige Datensicherung |
| `ecoflow-backup.timer` | startet die Datensicherung jede Nacht um 02:37 Uhr |

Die Dateien gehen vom Benutzer `ll` und vom Projektordner `/home/ll/ecoflow` aus. Für einen anderen Benutzer und Ordner vorher anpassen:

```bash
cd ~/ecoflow
sed -i "s#/home/ll/ecoflow#$PWD#g; s#^User=ll#User=$USER#" systemd/*.service
grep -E "^(User|WorkingDirectory|ExecStart|Environment)=" systemd/*.service
```

In `ecoflow-backup.service` steht außerdem das Sicherungsziel (`ECOFLOW_BACKUP_DIR`), siehe [Datensicherung](datensicherung.md).

Installieren und starten:

```bash
sudo cp systemd/ecoflow-*.service systemd/ecoflow-backup.timer /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now ecoflow-monitor.service ecoflow-dashboard.service ecoflow-backup.timer
```

Kontrolle:

```bash
systemctl status ecoflow-monitor.service
journalctl -u ecoflow-monitor.service -n 50 --no-pager
systemctl list-timers ecoflow-backup.timer
```

Das Dashboard ist jetzt unter `http://<raspberry-pi>:8080/` erreichbar.

> Den Logger nie zusätzlich von Hand starten, während der Dienst läuft – beide würden in dieselben Dateien schreiben.

## Aktualisieren

```bash
cd ~/ecoflow
git pull
composer install --no-dev
php tests/run-tests.php
sudo systemctl restart ecoflow-monitor.service ecoflow-dashboard.service
```

Der Neustart des Dashboards ist nötig, weil der PHP-Webserver Programmcode zwischenspeichert (OPcache) und geänderte Klassen sonst erst später lädt.

Wurden Dateien in `systemd/` geändert, diese erneut nach `/etc/systemd/system/` kopieren und `sudo systemctl daemon-reload` ausführen.

## Fehlersuche

| Problem | Ursache und Abhilfe |
| --- | --- |
| `composer check-platform-reqs` meldet fehlende Erweiterungen | Pakete aus Schritt 2 installieren, PHP-Version prüfen |
| Logger meldet Fehler bei der Anmeldung | Access Key, Secret Key und Seriennummer prüfen; ist der Entwicklerzugang schon freigeschaltet? |
| Keine Messpunkte, obwohl die Sonne scheint | Ist der Wechselrichter in der App online? `journalctl -u ecoflow-monitor.service` prüfen |
| Dashboard nicht erreichbar | `systemctl status ecoflow-dashboard.service`; Port 8080 frei? Firewall? |
| Dashboard zeigt „Noch keine Datensicherung“ | Timer aktiviert? Sicherungslaufwerk eingebunden? Siehe [Datensicherung](datensicherung.md) |
