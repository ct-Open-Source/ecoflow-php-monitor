# Dashboard

[← Übersicht](../../README.de.md) · [English](../en/dashboard.md)

Das Dashboard ist eine einzelne Webseite (`dashboard/public/index.html`) mit einer kleinen Datenschnittstelle (`dashboard/public/api.php`). Es läuft mit dem in PHP eingebauten Webserver; Apache oder Nginx sind nicht nötig.

```bash
php -S 0.0.0.0:8080 -t dashboard/public            # zum Ausprobieren
sudo systemctl enable --now ecoflow-dashboard.service   # Dauerbetrieb als Benutzer ecoflow
```

Aufruf: `http://<raspberry-pi>:8080/`

**Sicherheit:** Das Dashboard hat keine Anmeldung und ist nur für das Heimnetz gedacht. Es öffnet die Datenbank ausschließlich lesend und liefert nur den Ordner `dashboard/public` aus; `config.php`, Datenbank und Exporte sind über HTTP nicht erreichbar. Seitenaufrufe werden nicht protokolliert (`php -q`).

## Ansichten

| Ansicht | Inhalt |
| --- | --- |
| **Live** | aktuelle Leistung gesamt und je Modul (mit Hinweis „letzter Wert von …“, sobald der Wechselrichter länger als fünf Minuten nichts gemeldet hat), heutiger Ertrag, Tagesmaximum mit Uhrzeit, Netzspannung und -frequenz, WLAN-Signal; Tageskurve. Aktualisiert sich jede Minute. |
| **Tag** | Leistungskurve je Modul, Ertrag mit App-Vergleich, Maximum, Erzeugungszeitraum, Abdeckung, Messdichte |
| **Monat** | Tageserträge (mit App-Werten als Markierung) und Tagesmaxima, immer 31 Plätze |
| **Jahr** | Monatserträge, Durchschnitt je gemessenem Tag, Höchstleistung je Monat, Tabelle |
| **Verlauf** | Gesamtwerte; Tageserträge und -maxima für jeweils zwei Monate, monatsweise blätterbar; Tabelle |
| **Tagesprofil** | durchschnittliche Leistung je Viertelstunde, getrennt nach Monat |
| **Leistung** | Betriebsstunden je 50-W-Bereich, Höchstwert insgesamt |

Ein Klick auf einen Balken öffnet den jeweiligen Tag oder Monat.

![Monatsansicht](../images/month.png)

## Direktadressen

Jede Ansicht lässt sich direkt aufrufen und als Lesezeichen speichern:

| Adresse | Ansicht |
| --- | --- |
| `#live` | Live |
| `#day/2026-09-02` | ein bestimmter Tag |
| `#month/2026-09` | ein bestimmter Monat |
| `#year/2026` | ein bestimmtes Jahr |
| `#history/2026-10` | Verlauf mit Oktober als letztem Monat |
| `#profile`, `#distribution` | Tagesprofil, Leistungsverteilung |

## Darstellung der Datenqualität

- **Gestrichelte Linien** in Tageskurven: Der Wechselrichter hat in dieser Minute keinen neuen Wert gemeldet, gezeigt wird der zuletzt bekannte. Punkte markieren, wo echte Messungen beginnen oder enden. Der Tooltip nennt für jeden Wert „gemessen“ oder „fortgeschrieben, Wert von …“.
- **Hellere Balken** in Monat und Verlauf: Tage mit geringer Messdichte (weniger als 25 % der Erzeugungsminuten mit neuem Leistungswert).
- **Abweichung zur App:** ab 1 kWh in Prozent, darunter als Differenz in Wattstunden – bei kleinen Erträgen machen schon ein, zwei Wattstunden mehrere Prozent aus.

Hintergründe: [Datenqualität](datenqualitaet.md).

## Warnungen

Oberhalb aller Ansichten erscheinen Hinweise, wenn

| Warnung | Bedingung |
| --- | --- |
| Keine Messwerte | tagsüber seit mehr als 30 Minuten keine neue Meldung des Wechselrichters (fortgeschriebene Werte zählen nicht); das typische Zeitfenster wird aus den ersten und letzten Messpunkten der vergangenen sieben Tage ermittelt (keine Standortdaten nötig, kein Fehlalarm nachts) |
| Keine Messwerte seit über einem Tag | immer |
| Modul liefert keinen Strom | ein Modul liefert unter 1 W, während das andere mindestens 20 W erzeugt (in mindestens 90 % von mindestens zehn Messpunkten des letzten Tages mit Daten); liegt am Eingang fast keine Spannung an, nennt der Hinweis ein fehlendes Modul oder unterbrochenes Kabel als Ursache |
| Datensicherung | Sicherung noch nie gelaufen, fehlgeschlagen oder älter als 36 Stunden |

## Schnittstelle

`api.php` liefert JSON und greift nur lesend zu:

| Aufruf | Inhalt |
| --- | --- |
| `api.php?action=live` | `latest.json`, Tageszusammenfassung und -kurve von heute, Warnungen |
| `api.php?action=day&date=JJJJ-MM-TT` | Zusammenfassung und Minutenwerte eines Tages |
| `api.php?action=days` | Zusammenfassungen aller Tage |
| `api.php?action=profile` | Tagesprofil je Monat |
| `api.php?action=distribution` | Leistungsverteilung je Monat |

Abgeschlossene Tage werden in `dashboard/cache/` zwischengespeichert (im empfohlenen Aufbau ein Symlink nach `/var/lib/ecoflow/cache`), neu berechnet wird nur der laufende Tag. Die Dateien darin können jederzeit gelöscht werden.
