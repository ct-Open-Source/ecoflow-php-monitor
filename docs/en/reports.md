# Command-line reports

[← Overview](../../README.md) · [Deutsch](../de/berichte.md)

All reports open the database with `PRAGMA query_only = ON` and change neither data nor the running logger. Without a date, today is evaluated. Report output is in German.

| Command | Purpose |
| --- | --- |
| `php report.php [YYYY-MM-DD]` | daily report: data points, coverage, gaps, energy, freshness and data quality |
| `php interval-report.php [YYYY-MM-DD]` | spacing between data points, deviations from the 60-second grid |
| `php coverage-report.php YYYY-MM-DD [YYYY-MM-DD]` | period overview: data points, integrable intervals, exclusions, gaps |
| `php pv-null-report.php [YYYY-MM-DD]` | indications that unknown PV values were stored as 0 W |
| `php diagnostic-consistency-report.php [YYYY-MM-DD]` | data quality and freshness considered separately |
| `php volatility-report.php YYYY-MM-DD [W] [%] [max]` | fast power changes (defaults: 100 W, 30 %, 100 time windows) |
| `php app-reference-report.php [YYYY-MM-DD]` | comparison with the values in `config/app-references.php` |

Examples:

```bash
php report.php 2026-08-16
php coverage-report.php 2026-08-11 2026-08-17
php volatility-report.php 2026-08-16 150 40 50
```

## Direct queries with sqlite3

```bash
sqlite3 -header -column database/ecoflow.sqlite "
PRAGMA query_only = ON;
SELECT datetime, pv1Power, pv2Power, pvTotalPower
FROM measurements ORDER BY timestamp DESC LIMIT 10;"
```

## Development

```bash
php tests/run-tests.php         # automated tests (no network, no database)
php -l src/EnergyCalculator.php # syntax check of a single file
composer dump-autoload          # after adding classes under src/
```
