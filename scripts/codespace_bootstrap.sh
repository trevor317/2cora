#!/usr/bin/env bash
# First-run setup for a GitHub Codespace (or any fresh container).
#
# The schema has no seeded users — it is structure only — so nothing can sign in
# until an administrator exists. This waits for MariaDB, then creates one and
# prints the credentials in the terminal.
set -euo pipefail

cd "$(dirname "$0")/.."

DEMO_EMAIL="${DEMO_EMAIL:-admin@cora.local}"
DEMO_PASSWORD="${DEMO_PASSWORD:-CoraDemo123456}"
DEMO_NAME="${DEMO_NAME:-Platform Administrator}"
DEMO_COMPANY="${DEMO_COMPANY:-Platform}"

echo "Waiting for the database…"
for i in $(seq 1 60); do
    if php -r '
        require "config/database.php";
        try { getDbConnection($config)->query("SELECT 1"); exit(0); }
        catch (Throwable $e) { exit(1); }
    ' 2>/dev/null; then
        break
    fi
    sleep 2
    if [ "$i" -eq 60 ]; then
        echo "Database never became reachable — check the db service." >&2
        exit 1
    fi
done

echo "Database is up."

if php -r '
    require "config/database.php";
    $n = getDbConnection($config)->query("SELECT COUNT(*) FROM `USER`")->fetchColumn();
    exit((int)$n > 0 ? 0 : 1);
' 2>/dev/null; then
    echo "Users already exist — leaving them alone."
else
    php scripts/create_super_admin.php "$DEMO_EMAIL" "$DEMO_PASSWORD" "$DEMO_NAME" "$DEMO_COMPANY"
fi

cat <<BANNER

  CORA is running. Open the forwarded port 8080.

    Sign in:  ${DEMO_EMAIL}
    Password: ${DEMO_PASSWORD}

  This is a demo account on a throwaway database. Do not reuse that password
  anywhere, and do not put real client data in a Codespace.

BANNER
