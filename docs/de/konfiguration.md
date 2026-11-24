# Konfiguration

[← Übersicht](../../README.de.md) · [English](../en/configuration.md)

## config.php

Vorlage ist `config.example.php`. Die Datei `config.php` enthält Zugangsdaten und gehört nicht in ein Repository (sie steht in `.gitignore`). Im empfohlenen Aufbau gehört sie dem Benutzer `ecoflow` mit den Rechten `0600` und wird mit `sudoedit` bearbeitet.

| Schlüssel | Bedeutung | Standard |
| --- | --- | --- |
| `host` | Adresse der EcoFlow-API | `https://api.ecoflow.com` |
| `accessKey` | Access Key aus dem Entwicklerportal | – |
| `secretKey` | Secret Key aus dem Entwicklerportal | – |
| `serial` | Seriennummer des Wechselrichters | – |
| `debug` | ausführliche Ausgabe der API-Kommunikation | `false` |
| `verifySSL` | TLS-Zertifikate prüfen (nur zur Fehlersuche abschalten) | `true` |
| `csvInterval` | Speicherintervall in Sekunden | `60` |
| `maxSnapshotAge` | maximales Alter des letzten vollständigen MQTT-Datensatzes, damit ein Messpunkt gespeichert wird (0 = keine Prüfung) | `10` |

> `csvInterval` sollte bei 60 bleiben: Die Energieberechnung und das Dashboard gehen von einem Minutenraster aus und integrieren nur exakt 60 Sekunden lange Intervalle.

## config/fields.php

Ordnet die Felder der MQTT-Nachrichten den Spalten in CSV, JSON und Datenbank zu. Für den STREAM Microinverter:

| Spalte | MQTT-Feld | Einheit |
| --- | --- | --- |
| `pv1Power` / `pv2Power` | `powGetPv` / `powGetPv2` | W |
| `pvTotalPower` | berechnet (PV1 + PV2) | W |
| `gridPower` | `gridConnectionPower` | W |
| `gridVoltage` / `gridCurrent` / `gridFrequency` | `gridConnectionVol` / `gridConnectionAmp` / `gridConnectionFreq` | V / A / Hz |
| `pv1Voltage` / `pv1Current` | `plugInInfoPvVol` / `plugInInfoPvAmp` | V / A |
| `pv2Voltage` / `pv2Current` | `plugInInfoPv2Vol` / `plugInInfoPv2Amp` | V / A |
| `temperature` | `invNtcTemp3` | °C |
| `wifiRssi` | `moduleWifiRssi` | dBm |
| `status` | `gridConnectionSta` | – |

Für andere Geräte müssen die MQTT-Feldnamen angepasst werden. Welche Felder ein Gerät sendet, zeigt der Logger mit `'debug' => true` in `config.php`.

## config/app-references.php

Optional: Tageserträge aus der EcoFlow-App, um die eigene Berechnung damit zu vergleichen (`app-reference-report.php` und Dashboard). Die Werte werden von Hand eingetragen, in kWh und als Zeichenkette:

```php
return [
    '2026-08-11' => '3.1',
    '2026-08-12' => '3.19',
];
```

Die mitgelieferten Einträge sind Beispiele und sollten durch eigene Werte ersetzt oder gelöscht werden. Ändert sich die Datei, baut das Dashboard seinen Zwischenspeicher automatisch neu auf.

## Verzeichnisse zur Laufzeit

Im empfohlenen Aufbau sind diese Ordner Symlinks nach `/var/lib/ecoflow/` (siehe [Installation](installation.md)).

| Ordner | Inhalt |
| --- | --- |
| `database/` | `ecoflow.sqlite` (mit `-wal`/`-shm` im WAL-Modus) |
| `exports/` | `JJJJ-MM-TT.csv`, `history-JJJJ-MM-TT.jsonl`, `latest.json` |
| `logs/` | `JJJJ-MM-TT.log` |
| `dashboard/cache/` | Zwischenspeicher und Status der Datensicherung; kann jederzeit gelöscht werden |

Ohne Symlinks werden die Ordner bei Bedarf automatisch im Projektordner angelegt.
