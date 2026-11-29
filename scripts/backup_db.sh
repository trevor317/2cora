#!/usr/bin/env bash
# Nightly database backup for CORA.
#
# Reads the same DB_* variables the application uses, so it works on any host
# without editing anything:
#
#   DB_HOST=127.0.0.1 DB_NAME=cora_db DB_USER=cora DB_PASS=secret ./scripts/backup_db.sh
#
# Cron (daily at 02:15, keep 14 days):
#   15 2 * * * cd /var/www/cora && ./scripts/backup_db.sh >> /var/log/cora-backup.log 2>&1
#
# The dump is written to BACKUP_DIR (default ./storage/backups), gzipped, and
# older files are pruned. Exit code is non-zero if the dump failed or is empty,
# so a scheduler alert will notice.

set -euo pipefail

DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-3306}"
DB_NAME="${DB_NAME:-cora_db}"
DB_USER="${DB_USER:-root}"
DB_PASS="${DB_PASS:-}"
BACKUP_DIR="${BACKUP_DIR:-$(cd "$(dirname "$0")/.." && pwd)/storage/backups}"
KEEP_DAYS="${KEEP_DAYS:-14}"
# Allow a non-PATH mysqldump (XAMPP on Windows keeps it beside mysql.exe).
MYSQLDUMP="${MYSQLDUMP:-mysqldump}"

mkdir -p "$BACKUP_DIR"
STAMP="$(date +%Y%m%d-%H%M%S)"
OUT="$BACKUP_DIR/cora-$STAMP.sql.gz"

# Never leave a half-written dump behind for someone to trust later.
cleanup_partial() { [ -f "$OUT" ] && [ "${DUMP_OK:-0}" != "1" ] && rm -f "$OUT"; }
trap cleanup_partial EXIT

# MYSQL_PWD keeps the password off the command line (no ps/shell history leak).
export MYSQL_PWD="$DB_PASS"

"$MYSQLDUMP" \
    --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USER" \
    --single-transaction --quick --routines --triggers \
    --default-character-set=utf8mb4 \
    "$DB_NAME" | gzip -9 > "$OUT"

SIZE="$(wc -c < "$OUT")"
if [ "$SIZE" -lt 2048 ]; then
    echo "FAILED: $OUT is only ${SIZE} bytes — dump looks empty" >&2
    rm -f "$OUT"
    exit 1
fi

# A dump you never test is a rumour. Confirm it is readable and contains the
# audit table, which every deployment must have.
# grep -c reads the whole stream: with `set -o pipefail`, grep -q would exit at
# the first match, hand gzip a SIGPIPE, and fail the pipeline on a good dump.
TABLE_HITS="$(gzip -dc "$OUT" | grep -c 'CREATE TABLE .activity_log.' || true)"
if [ "${TABLE_HITS:-0}" -lt 1 ]; then
    echo "FAILED: $OUT does not contain activity_log" >&2
    exit 1
fi

find "$BACKUP_DIR" -name 'cora-*.sql.gz' -type f -mtime "+$KEEP_DAYS" -delete

DUMP_OK=1
echo "$(date '+%Y-%m-%d %H:%M:%S')  wrote $OUT ($(numfmt --to=iec "$SIZE" 2>/dev/null || echo "${SIZE}B"))"
