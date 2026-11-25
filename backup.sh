#!/usr/bin/env bash
#
# EcoFlow PHP Monitor - nächtliche Sicherung
#
# Sichert die SQLite-Datenbank konsistent (sqlite3 .backup, auch während
# der Logger schreibt), prüft die Kopie und legt sie komprimiert ab.
# Exporte, Logs und Konfiguration werden zusätzlich gespiegelt.
#
# Ziel:  $ECOFLOW_BACKUP_DIR  (Standard: /mnt/backup/ecoflow-backup)
# Status: dashboard/cache/backup-status.json (wird im Dashboard angezeigt)
#
# Aufruf: bash backup.sh
#

set -uo pipefail

PROJECT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
TARGET="${ECOFLOW_BACKUP_DIR:-/mnt/backup/ecoflow-backup}"
KEEP_DAYS="${ECOFLOW_BACKUP_KEEP:-30}"
STATUS_DIR="$PROJECT_DIR/dashboard/cache"
STATUS_FILE="$STATUS_DIR/backup-status.json"
DB="$PROJECT_DIR/database/ecoflow.sqlite"
STAMP="$(date +%Y-%m-%d)"
TMP="$(mktemp -d)"

trap 'rm -rf "$TMP"' EXIT

write_status() {
    # $1 = ok|error, $2 = Meldung, $3 = Datei, $4 = Größe in Byte
    mkdir -p "$STATUS_DIR"
    local msg="${2//\"/\'}"
    printf '{"ok":%s,"time":%s,"message":"%s","file":"%s","bytes":%s,"target":"%s"}\n' \
        "$([ "$1" = ok ] && echo true || echo false)" "$(date +%s)" \
        "$msg" "${3:-}" "${4:-0}" "$TARGET" > "$STATUS_FILE.tmp" \
        && mv "$STATUS_FILE.tmp" "$STATUS_FILE"
}

fail() {
    echo "FEHLER: $1" >&2
    write_status error "$1"
    exit 1
}

# Zielverzeichnis vorhanden und beschreibbar? Liegt das Ziel unter /media
# oder /mnt, muss dort ein Laufwerk eingebunden sein - sonst würde die
# Sicherung im leeren Ordner auf der System-SSD landen.
# Geprüft wird über die Geräte-ID, nicht mit mountpoint: ReadWritePaths= in
# der systemd-Unit legt den Ordner als Bind-Mount an, sodass mountpoint ihn
# auch ohne eingestecktes Laufwerk für eingebunden hält.
TARGET_PARENT="$(dirname "$TARGET")"
if [ ! -d "$TARGET_PARENT" ]; then
    fail "Sicherungslaufwerk nicht gefunden: $TARGET_PARENT"
fi
if [[ "$TARGET_PARENT" == /media/* || "$TARGET_PARENT" == /mnt/* ]] \
   && [ "$(stat -c %d "$TARGET_PARENT")" = "$(stat -c %d /)" ]; then
    fail "Sicherungslaufwerk ist nicht eingebunden: $TARGET_PARENT"
fi
mkdir -p "$TARGET/database" "$TARGET/files" || fail "Zielordner nicht anlegbar: $TARGET"

[ -f "$DB" ] || fail "Datenbank nicht gefunden: $DB"

# 1. Konsistente Kopie der Datenbank
sqlite3 "$DB" ".timeout 10000" ".backup '$TMP/ecoflow.sqlite'" \
    || fail "sqlite3 .backup fehlgeschlagen"

check="$(sqlite3 "$TMP/ecoflow.sqlite" 'PRAGMA integrity_check;' 2>&1)"
[ "$check" = "ok" ] || fail "Integritätsprüfung der Kopie fehlgeschlagen: $check"

rows="$(sqlite3 "$TMP/ecoflow.sqlite" 'SELECT COUNT(*) FROM measurements;')"

gzip -6 "$TMP/ecoflow.sqlite" || fail "Komprimieren fehlgeschlagen"
DEST="$TARGET/database/ecoflow-$STAMP.sqlite.gz"
cp "$TMP/ecoflow.sqlite.gz" "$DEST.part" && mv -f "$DEST.part" "$DEST" \
    || fail "Kopieren auf das Sicherungslaufwerk fehlgeschlagen"
gzip -t "$DEST" || fail "Gesicherte Datei ist beschädigt: $DEST"
size="$(stat -c %s "$DEST")"

# 2. Exporte, Logs, Konfiguration und Code spiegeln (ohne Löschen)
#    NTFS kennt keine Unix-Rechte, daher nur Inhalte und Zeiten.
#    -L folgt Symlinks: exports/ und logs/ können auf ein Datenverzeichnis
#    wie /var/lib/ecoflow zeigen (siehe Installationsanleitung).
rsync -rtL --modify-window=2 \
    --exclude 'vendor/' --exclude 'database/' --exclude 'dashboard/cache/' \
    "$PROJECT_DIR/" "$TARGET/files/" \
    || fail "Spiegeln der Dateien fehlgeschlagen"

# 3. Alte Datenbank-Sicherungen aufräumen
find "$TARGET/database" -name 'ecoflow-*.sqlite.gz' -type f -mtime +"$KEEP_DAYS" -delete

count="$(find "$TARGET/database" -name 'ecoflow-*.sqlite.gz' -type f | wc -l)"
write_status ok "$rows Messpunkte gesichert, $count Datenbank-Stände vorhanden" "$DEST" "$size"
echo "Sicherung ok: $DEST ($size Byte, $rows Messpunkte, $count Stände)"
