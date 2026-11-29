#!/usr/bin/env bash
# Restore a CORA dump — the other half of scripts/backup_db.sh.
#
#   ./scripts/restore_db.sh storage/backups/cora-20261129-020000.sql.gz
#   ./scripts/restore_db.sh dump.sql --force      # overwrite an existing book
#
# It reads the same DB_* variables as the app, so restoring onto a new machine
# is: set the variables (or config/database.local.php), run this, sign in.
#
# Safety: it refuses to touch a database that already holds customers unless you
# pass --force, because a restore drops the tables it finds.
set -euo pipefail

DUMP="${1:-}"
FORCE="${2:-}"

if [ -z "$DUMP" ] || [ ! -f "$DUMP" ]; then
    echo "Usage: $0 <dumpfile.sql|dumpfile.sql.gz> [--force]" >&2
    exit 1
fi

DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-3306}"
DB_NAME="${DB_NAME:-cora_db}"
DB_USER="${DB_USER:-root}"
DB_PASS="${DB_PASS:-}"
MYSQL="${MYSQL:-mysql}"

export MYSQL_PWD="$DB_PASS"

# How many customers does the target already have? (0 when it is empty/new.)
EXISTING="$("$MYSQL" --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USER" --silent --skip-column-names \
    -e "SELECT COUNT(*) FROM CUSTOMER" "$DB_NAME" 2>/dev/null || echo 0)"

if [ "${EXISTING:-0}" -gt 0 ] && [ "$FORCE" != "--force" ]; then
    echo "Refusing to restore: $DB_NAME already has $EXISTING customers." >&2
    echo "This would drop the existing tables. Re-run with --force if that is what you want." >&2
    exit 1
fi

read_dump() {
    case "$DUMP" in
        *.gz) gzip -dc "$DUMP" ;;
        *)    cat "$DUMP" ;;
    esac
}

# grep -c rather than -q: -q exits at the first match, gzip gets SIGPIPE, and
# `set -o pipefail` then fails the check on a perfectly good dump.
HITS="$(read_dump | grep -c 'CREATE TABLE .customer.' || true)"
if [ "${HITS:-0}" -lt 1 ]; then
    echo "That file does not look like a CORA dump (no CREATE TABLE customer)." >&2
    exit 1
fi

echo "Restoring $DUMP into $DB_NAME on $DB_HOST…"
read_dump | "$MYSQL" --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USER" "$DB_NAME"

RESTORED="$("$MYSQL" --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USER" --silent --skip-column-names \
    -e "SELECT COUNT(*) FROM CUSTOMER" "$DB_NAME")"
USERS="$("$MYSQL" --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USER" --silent --skip-column-names \
    -e "SELECT COUNT(*) FROM \`USER\`" "$DB_NAME")"

echo "Done: $RESTORED customers, $USERS users."
echo "Sign in with an account from that database."
