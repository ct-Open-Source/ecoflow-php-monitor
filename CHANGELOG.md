# Changelog

## 1.6.4 – 2026-11-27

- Dashboard live view: if no report has arrived for more than 5 minutes, the tiles for power, modules, grid and Wi-Fi are greyed out and show the time of the last report ("Stand 26.11., 16:05 Uhr"). Previously only the main tile indicated this, so module voltages from the previous evening looked like current values. The main tile is then labelled "Leistung zuletzt" instead of "Leistung jetzt".

## 1.6.3 – 2026-11-25

- `backup.sh`: detects a missing backup drive by comparing device IDs instead of using `mountpoint`. With `ReadWritePaths=` in the systemd unit, the target folder is bind-mounted inside the service, so `mountpoint` reported it as mounted even when the drive was not connected. The backup then failed with a misleading "cannot create target folder" error instead of "backup drive is not mounted".

## 1.6.2 – 2026-11-24

- Recommended layout for permanent operation: code in `/opt/ecoflow`, data in `/var/lib/ecoflow` (linked via symlinks), services as the unprivileged system user `ecoflow`
- systemd templates with sandboxing (`ProtectSystem=strict`, `ProtectHome`, `NoNewPrivileges`, system call filter, no network for the backup)
- `backup.sh`: follows symlinks when mirroring files, so exports and logs in `/var/lib/ecoflow` are included again
- Installation, backup and restore guides rewritten for the new layout, including migration from older installations
- Runtime folders removed from the repository (created automatically or linked)

## 1.6.1 – 2026-11-20

- Energy calculation: carried-over power values are only counted if a new report follows later in the same series (`trailing_carry_over`). Previously, the last value before the inverter switched off or the connection dropped was counted for up to 20 minutes.
- Dashboard: live view, status line and the "no data" warning are based on the time of the last real report instead of the last stored data point.
- Dashboard: daily energy is returned with 0.1 Wh resolution.
- Three additional tests (34 in total).

## 1.6.0 – 2026-11-20

First public release.

- Web dashboard (live, day, month, year, history, daily profile, power distribution) with direct links
- Carried-over values drawn dashed; daily measurement density shown
- Warnings for missing data, a module delivering no power and missing or failed backups
- Nightly backup (`backup.sh`) with systemd service and timer
- Cache for completed days in the dashboard
- systemd units for logger, dashboard and backup
- `config.example.php`, `.gitignore`, documentation in English and German
- Removed development leftovers

## 1.5.4 – 2026-08

Logger, state cache, minute scheduler, CSV/JSON/JSONL/SQLite writers, energy integration policy, command-line reports and tests (not published separately).
