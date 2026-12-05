#!/usr/bin/env bash
# ---------------------------------------------------------------------------
# ARAD ERP - restore a backup on a NEW server (moving test VPS -> final VPS).
#
# Prerequisites on the new server (see docs/02-PRZENIESIENIE-VPS.md):
#   01-server-packages.sh, 02-create-database.sh (empty DB, same role names),
#   03-install-app.sh already run, Git repository pulled to the same commit.
#
# Run as the domain user:
#   bash scripts/restore.sh /path/erp-YYYYmmdd-HHMMSS.tar --domain erp.newdomain.com
# The old APP_KEY is kept (needed for encrypted data); DB passwords and
# APP_URL come from the new server.
# ---------------------------------------------------------------------------
set -euo pipefail

PHP="${PHP:-php8.4}"
APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ARCHIVE="${1:?Usage: restore.sh BACKUP.tar [--domain new.domain]}"
shift
NEW_DOMAIN=""
[[ "${1:-}" == "--domain" ]] && NEW_DOMAIN="${2:-}"

env_get() { grep -E "^$1=" "$2" | tail -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//'; }

WORK="$(mktemp -d)"
trap 'rm -rf "${WORK}"' EXIT
tar -C "${WORK}" -xf "${ARCHIVE}"
SRC="$(find "${WORK}" -mindepth 1 -maxdepth 1 -type d -name 'erp-*' | head -1)"
[[ -f "${SRC}/database.dump" ]] || { echo "Not an ARAD ERP backup: ${ARCHIVE}" >&2; exit 1; }

NEW_ENV="${APP_DIR}/.env"
DB_HOST="$(env_get DB_HOST "${NEW_ENV}")"; DB_PORT="$(env_get DB_PORT "${NEW_ENV}")"
DB_NAME="$(env_get DB_DATABASE "${NEW_ENV}")"
OWNER="$(env_get DB_OWNER_USERNAME "${NEW_ENV}")"; OWNER_PW="$(env_get DB_OWNER_PASSWORD "${NEW_ENV}")"
APP_ROLE="$(env_get DB_USERNAME "${NEW_ENV}")"
psql_owner() { PGPASSWORD="${OWNER_PW}" psql -h "${DB_HOST}" -p "${DB_PORT}" -U "${OWNER}" -d "${DB_NAME}" -v ON_ERROR_STOP=1 -q "$@"; }

echo ">> The database '${DB_NAME}' on this server will be REPLACED by the backup."
read -r -p "Type YES to continue: " answer
[[ "${answer}" == "YES" ]] || exit 1

"${PHP}" artisan down || true

echo ">> Dropping current tables"
psql_owner <<'SQL'
DO $$
DECLARE r record;
BEGIN
    FOR r IN SELECT format('%I.%I', schemaname, viewname) AS n FROM pg_views WHERE schemaname = 'public' LOOP
        EXECUTE 'DROP VIEW IF EXISTS ' || r.n || ' CASCADE';
    END LOOP;
    FOR r IN SELECT format('%I.%I', schemaname, tablename) AS n FROM pg_tables WHERE schemaname = 'public' LOOP
        EXECUTE 'DROP TABLE IF EXISTS ' || r.n || ' CASCADE';
    END LOOP;
    FOR r IN SELECT format('%I.%I', sequence_schema, sequence_name) AS n FROM information_schema.sequences WHERE sequence_schema = 'public' LOOP
        EXECUTE 'DROP SEQUENCE IF EXISTS ' || r.n || ' CASCADE';
    END LOOP;
    FOR r IN SELECT p.oid::regprocedure AS n FROM pg_proc p JOIN pg_namespace ns ON ns.oid = p.pronamespace
              LEFT JOIN pg_depend d ON d.objid = p.oid AND d.deptype = 'e'
             WHERE ns.nspname = 'public' AND d.objid IS NULL LOOP
        EXECUTE 'DROP FUNCTION IF EXISTS ' || r.n || ' CASCADE';
    END LOOP;
END $$;
SQL

# Default privileges would give the app role full DML on every restored table and
# pg_dump does not record the later REVOKEs, so switch them off during the restore.
default_privileges() {
    psql_owner -v app="${APP_ROLE}" -v action="$1" -v dir="$2" <<'SQL'
ALTER DEFAULT PRIVILEGES IN SCHEMA public :action SELECT, INSERT, UPDATE, DELETE ON TABLES :dir :"app";
ALTER DEFAULT PRIVILEGES IN SCHEMA public :action USAGE, SELECT ON SEQUENCES :dir :"app";
ALTER DEFAULT PRIVILEGES IN SCHEMA public :action EXECUTE ON FUNCTIONS :dir :"app";
SQL
}
default_privileges REVOKE FROM

echo ">> Restoring database"
PGPASSWORD="${OWNER_PW}" pg_restore -h "${DB_HOST}" -p "${DB_PORT}" -U "${OWNER}" -d "${DB_NAME}" \
    --no-comments --exit-on-error --single-transaction \
    --use-list=<(pg_restore -l "${SRC}/database.dump" | grep -vE ' (EXTENSION|SCHEMA|DEFAULT ACL) ') \
    "${SRC}/database.dump"

default_privileges GRANT TO

echo ">> Restoring files"
tar -C "${APP_DIR}" -xzf "${SRC}/storage.tar.gz"

echo ">> Keeping APP_KEY from the backup"
OLD_KEY="$(env_get APP_KEY "${SRC}/env")"
sed -i -E "s|^APP_KEY=.*|APP_KEY=${OLD_KEY}|" "${NEW_ENV}"
if [[ -n "${NEW_DOMAIN}" ]]; then
    sed -i -E "s|^APP_URL=.*|APP_URL=https://${NEW_DOMAIN}|" "${NEW_ENV}"
fi

"${PHP}" artisan optimize:clear >/dev/null
"${PHP}" artisan migrate --database=pgsql_owner --force
"${PHP}" artisan erp:sync
"${PHP}" artisan optimize
"${PHP}" artisan queue:restart
"${PHP}" artisan up
echo ">> Restore finished. Backup was made from commit: $(cat "${SRC}/git-commit" 2>/dev/null || echo unknown)"
