# EcoFlow PHP Monitor

**English:** [README.md](README.md)

Ein kleiner, selbst betriebener Logger mit Dashboard für den **EcoFlow STREAM Microinverter** (Balkonkraftwerk). Er empfängt die Live-Telemetrie per MQTT aus der EcoFlow-Cloud, schreibt daraus eine saubere Zeitreihe im Minutenraster als CSV, JSON, JSONL und SQLite und zeigt aktuelle Werte und Langzeitauswertungen in einem Web-Dashboard im Heimnetz – einschließlich des Tagesmaximums, das die Hersteller-App nicht anzeigt.

Das Projekt ist für den Raspberry Pi geschrieben und begleitet einen Artikel in der c't, in dem ein Balkonkraftwerk mit KI-Hilfe ausgelesen wird.

![Live-Ansicht](docs/images/live.png)

> **Kein offizielles Projekt.** Es besteht keine Verbindung zu EcoFlow, das Projekt wird von EcoFlow weder unterstützt noch empfohlen. „EcoFlow“ und „STREAM“ sind Marken ihres jeweiligen Inhabers.
>
> **KI-generierter Code.** Sämtlicher Code wurde mit Hilfe eines KI-Modells (Claude) erzeugt und nicht Zeile für Zeile von einem Menschen überprüft. Er steht als Beispiel zur Verfügung; für Funktion, Sicherheit, Vollständigkeit und Eignung übernehmen wir keine Garantie.

## Funktionen

- **Logger** (`mqtt.php`): abonniert das Topic des Geräts, führt unvollständige MQTT-Nachrichten in einem Status-Cache zusammen und speichert einen Messpunkt pro Minute. Zu jedem Wert wird sein Alter mitgespeichert, sodass gemessene und fortgeschriebene Werte unterscheidbar bleiben. Lücken werden nie aufgefüllt.
- **Ausgaben:** CSV pro Tag für Excel, `latest.json` für andere Programme, ein JSONL-Rohdatenarchiv und eine SQLite-Datenbank für Abfragen und Berichte.
- **Dashboard** (nur im Heimnetz, nur lesend): Live-Werte, Tag, Monat, Jahr, ein blätterbarer Zwei-Monats-Verlauf, der typische Tagesverlauf je Monat und eine Leistungsverteilung. Jede Ansicht lässt sich als Lesezeichen speichern, etwa `#day/2026-09-02`.
- **Datenqualität sichtbar:** Fortgeschriebene Werte sind gestrichelt, Tage mit wenigen frischen Messwerten markiert. Die Tagesenergie wird nach strengen Regeln berechnet (Trapezregel, nur exakt 60-Sekunden-Intervalle).
- **Warnungen** im Dashboard, wenn tagsüber keine Daten kommen, wenn ein Modul nichts liefert, während das andere erzeugt, oder wenn die Datensicherung fehlt oder fehlgeschlagen ist.
- **Nächtliche Datensicherung** der Datenbank (konsistente SQLite-Sicherung, Integritätsprüfung, komprimiert, 30 Stände) auf ein zweites Laufwerk.
- **Berichte** auf der Kommandozeile zu Abdeckung, Lücken, Messintervallen, Datenqualität und zum Vergleich mit den Werten aus der EcoFlow-App.

| Tag | Monat | Verlauf |
| --- | --- | --- |
| ![Tagesansicht](docs/images/day.png) | ![Monatsansicht](docs/images/month.png) | ![Verlauf](docs/images/history.png) |

## Voraussetzungen

- EcoFlow STREAM Microinverter (getestet). Andere EcoFlow-Geräte mit MQTT-Telemetrie funktionieren möglicherweise nach Anpassung von `config/fields.php`.
- Entwickler-Zugangsdaten (Access Key und Secret Key) aus dem [EcoFlow-Entwicklerportal](https://developer-eu.ecoflow.com). Die Freischaltung kann mehrere Wochen dauern.
- Ein ständig laufender Linux-Rechner, etwa ein Raspberry Pi mit Raspberry Pi OS auf Basis von Debian 13.
- PHP 8.3 oder neuer mit den Erweiterungen `curl`, `json`, `pdo_sqlite` und `mbstring` sowie Composer.

## Schnellstart

```bash
sudo apt install php-cli php-curl php-sqlite3 php-mbstring composer git sqlite3 rsync
git clone https://github.com/ct-Open-Source/ecoflow-php-monitor.git ~/ecoflow
cd ~/ecoflow
composer install --no-dev
cp config.example.php config.php
nano config.php          # accessKey, secretKey und Seriennummer eintragen
php tests/run-tests.php  # 34 Tests, ohne Netzwerkzugriff
php mqtt.php             # Logger im Vordergrund starten (Strg+C beendet)
```

In einem zweiten Terminal: `php -S 0.0.0.0:8080 -t dashboard/public`, dann im Browser `http://<raspberry-pi>:8080/` öffnen.

Das reicht zum Ausprobieren. Für den Dauerbetrieb richtet die [Installationsanleitung](docs/de/installation.md) den Code in `/opt/ecoflow`, die Daten in `/var/lib/ecoflow` und einen eigenen Systembenutzer `ecoflow` für die abgeschotteten systemd-Dienste ein.

## Dokumentation

| Thema | Deutsch | English |
| --- | --- | --- |
| Installation und systemd-Dienste | [installation.md](docs/de/installation.md) | [installation.md](docs/en/installation.md) |
| Konfiguration, MQTT-Felder, App-Vergleichswerte | [konfiguration.md](docs/de/konfiguration.md) | [configuration.md](docs/en/configuration.md) |
| Dashboard und Warnungen | [dashboard.md](docs/de/dashboard.md) | [dashboard.md](docs/en/dashboard.md) |
| Datensicherung und Wiederherstellung | [datensicherung.md](docs/de/datensicherung.md) | [backup.md](docs/en/backup.md) |
| Wie die Daten verarbeitet werden und wie verlässlich sie sind | [datenqualitaet.md](docs/de/datenqualitaet.md) | [data-quality.md](docs/en/data-quality.md) |
| Berichte auf der Kommandozeile | [berichte.md](docs/de/berichte.md) | [reports.md](docs/en/reports.md) |

## Aufbau

```
mqtt.php                  Logger (läuft dauerhaft)
*-report.php, report.php  Berichte (nur lesend)
src/                      PHP-Klassen (Namespace EcoFlow)
config/fields.php         Zuordnung der MQTT-Felder zu Spalten
config/app-references.php Tageswerte aus der EcoFlow-App (optional)
config.example.php        Vorlage für config.php (Zugangsdaten)
dashboard/                Web-Dashboard (ausgeliefert wird nur dashboard/public)
backup.sh                 nächtliche Datensicherung
systemd/                  Dienst- und Timer-Dateien
tests/run-tests.php       automatische Tests
database/ exports/ logs/  Laufzeitdaten (nicht im Repository; im empfohlenen
                          Aufbau Symlinks nach /var/lib/ecoflow)
```

## Sicherheitshinweise

- `config.php` enthält die EcoFlow-Zugangsdaten und die Seriennummer des Geräts. Die Datei ist per `.gitignore` ausgeschlossen – niemals einchecken oder weitergeben. Im empfohlenen Aufbau kann nur der Dienstbenutzer sie lesen.
- Logger, Dashboard und Datensicherung laufen als unprivilegierter Systembenutzer `ecoflow` mit systemd-Abschottung (schreibgeschütztes System, kein Zugriff auf Home-Verzeichnisse, keine Rechteausweitung).
- Das Dashboard nutzt den eingebauten PHP-Webserver und hat keine Anmeldung. Es ist nur für das Heimnetz gedacht; Port 8080 nicht ins Internet freigeben.
- Das Dashboard öffnet die Datenbank nur lesend und liefert ausschließlich den Ordner `dashboard/public` aus.

## Lizenz

[GNU General Public License v3.0](LICENSE). Die per Composer installierte Bibliothek [php-mqtt/client](https://github.com/php-mqtt/client) steht unter der MIT-Lizenz.
