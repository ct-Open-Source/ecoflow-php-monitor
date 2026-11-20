# Berichte auf der Kommandozeile

[← Übersicht](../../README.de.md) · [English](../en/reports.md)

Alle Berichte öffnen die Datenbank mit `PRAGMA query_only = ON` und verändern weder Messwerte noch den laufenden Logger. Ohne Datum wird der heutige Tag ausgewertet.

| Befehl | Aufgabe |
| --- | --- |
| `php report.php [JJJJ-MM-TT]` | Tagesbericht: Messpunkte, Abdeckung, Lücken, Energie, Frische und Datenqualität |
| `php interval-report.php [JJJJ-MM-TT]` | Abstände zwischen Messpunkten, Abweichungen vom 60-Sekunden-Raster |
| `php coverage-report.php JJJJ-MM-TT [JJJJ-MM-TT]` | Zeitraum: Messpunkte, integrierbare Intervalle, Ausschlüsse, Lücken |
| `php pv-null-report.php [JJJJ-MM-TT]` | Hinweise, dass unbekannte PV-Werte als 0 W gespeichert wurden |
| `php diagnostic-consistency-report.php [JJJJ-MM-TT]` | Datenqualität und Frische getrennt betrachtet |
| `php volatility-report.php JJJJ-MM-TT [W] [%] [Max]` | schnelle Leistungsänderungen (Standard: 100 W, 30 %, 100 Zeitfenster) |
| `php app-reference-report.php [JJJJ-MM-TT]` | Vergleich mit den Werten aus `config/app-references.php` |

Beispiele:

```bash
php report.php 2026-08-16
php coverage-report.php 2026-08-11 2026-08-17
php volatility-report.php 2026-08-16 150 40 50
```

## Direkte Abfragen mit sqlite3

```bash
sqlite3 -header -column database/ecoflow.sqlite "
PRAGMA query_only = ON;
SELECT datetime, pv1Power, pv2Power, pvTotalPower
FROM measurements ORDER BY timestamp DESC LIMIT 10;"
```

## Entwicklung

```bash
php tests/run-tests.php        # automatische Tests (ohne Netzwerk und Datenbank)
php -l src/EnergyCalculator.php # Syntaxprüfung einer Datei
composer dump-autoload          # nach neuen Klassen unter src/
```
