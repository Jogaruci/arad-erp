#!/usr/bin/env bash
# ---------------------------------------------------------------------------
# ARAD ERP - restore a system backup (.erpbak from Administration -> System or
# system-backup.sh). REPLACES the database and the files of this installation.
#
#   ERP_BACKUP_PASSWORD='...' bash scripts/system-restore.sh FILE.erpbak [--yes] [--no-files] [--no-artisan]
#
# Kept from this server: database passwords, APP_URL, mail and server settings of .env.
# Taken from the backup:   database, storage/app files, APP_KEY (needed for encrypted data).
# The database role names must be the same as on the old server (install.sh takes care of it).
# ---------------------------------------------------------------------------
set -euo pipefail
umask 077

APP_DIR="${APP_DIR:-$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)}"
# shellcheck source=lib-env.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib-env.sh"
PHP="${PHP:-php8.4}"
command -v "${PHP}" >/dev/null 2>&1 || PHP=php

FILE="${1:?Usage: system-restore.sh FILE.erpbak [--yes] [--no-files] [--no-artisan] [--safety-backup]}"
shift
YES=0; WITH_FILES=1; ARTISAN=1; SAFETY=0
for a in "$@"; do
    case "${a}" in
        --yes) YES=1 ;;
        --no-files) WITH_FILES=0 ;;
        --no-artisan) ARTISAN=0 ;;
        --safety-backup) SAFETY=1 ;;
        *) die "Unknown option ${a}" ;;
    esac
done
[[ -f "${FILE}" ]] || die "File not found: ${FILE}"
[[ -n "${ERP_BACKUP_PASSWORD:-}" ]] || die "Set the backup password in ERP_BACKUP_PASSWORD."
[[ -f "${APP_DIR}/.env" ]] || die "No .env in ${APP_DIR}"
for t in pg_restore psql openssl tar sha256sum; do command -v "${t}" >/dev/null || die "Program missing: ${t}"; done

DB_HOST="$(env_get DB_HOST)"; DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="$(env_get DB_PORT)"; DB_PORT="${DB_PORT:-5432}"
DB_NAME="$(env_get DB_DATABASE)"
OWNER="$(env_get DB_OWNER_USERNAME)"
APP_ROLE="$(env_get DB_USERNAME)"
export PGPASSWORD; PGPASSWORD="$(env_get DB_OWNER_PASSWORD)"
psql_owner() { psql -h "${DB_HOST}" -p "${DB_PORT}" -U "${OWNER}" -d "${DB_NAME}" -X -v ON_ERROR_STOP=1 -q "$@"; }

WORK="$(mktemp -d "${TMPDIR:-/tmp}/erp-restore.XXXXXX")"
WENT_DOWN=0
cleanup() {
    rm -rf "${WORK}"
    if [[ ${WENT_DOWN} -eq 1 && ${ARTISAN} -eq 1 ]]; then (cd "${APP_DIR}" && "${PHP}" artisan up >/dev/null 2>&1) || true; fi
}
trap cleanup EXIT

log "Decrypting $(basename "${FILE}")"
if ! decrypt_stream < "${FILE}" 2>/dev/null | tar -C "${WORK}" -xf - 2>/dev/null; then
    die "Wrong password or damaged file."
fi
[[ -f "${WORK}/manifest.json" && -f "${WORK}/database.dump" ]] || die "Wrong password or not an ARAD ERP backup."
(cd "${WORK}" && sha256sum -c --quiet SHA256SUMS) || die "Checksums do not match – the file is damaged."

mget() { sed -nE "s/.*\"$1\": *\"?([^\",}]*)\"?.*/\1/p" "${WORK}/manifest.json" | head -1; }
B_OWNER="$(mget owner)"; B_APP="$(mget app_role)"; B_MAJOR="$(mget dump_major)"; B_KEY="$(mget app_key)"
log "Backup of $(mget created_at), $(mget app_url), version $(mget git_commit) – $(mget git_title)"
[[ "$(mget format)" == "arad-erp-backup" ]] || die "Not an ARAD ERP backup."
[[ "${B_OWNER}" == "${OWNER}" && "${B_APP}" == "${APP_ROLE}" ]] \
    || die "Database roles differ: backup ${B_OWNER}/${B_APP}, this server ${OWNER}/${APP_ROLE}. Install with the same role names (install.sh does it)."
MY_MAJOR="$(pg_tool_major pg_restore)"
[[ -z "${B_MAJOR}" || -z "${MY_MAJOR}" || "${MY_MAJOR}" -ge "${B_MAJOR}" ]] \
    || die "The backup was made with PostgreSQL ${B_MAJOR}; this server has pg_restore ${MY_MAJOR}. Install postgresql-client-${B_MAJOR} or newer."

if [[ ${YES} -ne 1 ]]; then
    echo ">> The database '${DB_NAME}'$( [[ ${WITH_FILES} -eq 1 ]] && echo ' and the files') of this installation will be REPLACED."
    read -r -p "Type YES to continue: " answer
    [[ "${answer}" == "YES" ]] || die "Cancelled."
fi

if [[ ${SAFETY} -eq 1 ]]; then
    log "Safety copy of the current state (scripts/backup.sh)"
    bash "${APP_DIR}/scripts/backup.sh" || die "The safety copy failed – nothing was changed."
fi

if [[ ${ARTISAN} -eq 1 ]]; then
    (cd "${APP_DIR}" && "${PHP}" artisan down --retry=30 >/dev/null 2>&1) || true
    WENT_DOWN=1
fi

log "Removing the current database objects"
psql_owner <<'SQL'
DO $$
DECLARE r record;
BEGIN
    FOR r IN SELECT format('%I.%I', schemaname, viewname) AS n FROM pg_views WHERE schemaname = 'public' LOOP
        EXECUTE 'DROP VIEW IF EXISTS ' || r.n || ' CASCADE';
    END LOOP;
    FOR r IN SELECT format('%I.%I', schemaname, matviewname) AS n FROM pg_matviews WHERE schemaname = 'public' LOOP
        EXECUTE 'DROP MATERIALIZED VIEW IF EXISTS ' || r.n || ' CASCADE';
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
        EXECUTE 'DROP ROUTINE IF EXISTS ' || r.n || ' CASCADE';
    END LOOP;
END $$;
SQL

# Default privileges would give the app role full rights on every restored table, while the
# backup holds the exact (narrower) grants – switch them off during the restore.
default_privileges() {
    psql_owner -v app="${APP_ROLE}" -v action="$1" -v dir="$2" <<'SQL'
ALTER DEFAULT PRIVILEGES IN SCHEMA public :action SELECT, INSERT, UPDATE, DELETE ON TABLES :dir :"app";
ALTER DEFAULT PRIVILEGES IN SCHEMA public :action USAGE, SELECT ON SEQUENCES :dir :"app";
ALTER DEFAULT PRIVILEGES IN SCHEMA public :action EXECUTE ON FUNCTIONS :dir :"app";
SQL
}
default_privileges REVOKE FROM
trap 'default_privileges GRANT TO >/dev/null 2>&1 || true; cleanup' EXIT

log "Restoring the database"
pg_restore -l "${WORK}/database.dump" | grep -vE ' (EXTENSION|SCHEMA|DEFAULT ACL) ' > "${WORK}/restore.list"
pg_restore -h "${DB_HOST}" -p "${DB_PORT}" -U "${OWNER}" -d "${DB_NAME}" \
    --no-comments --exit-on-error --single-transaction --use-list="${WORK}/restore.list" "${WORK}/database.dump"
default_privileges GRANT TO
trap cleanup EXIT

if [[ ${WITH_FILES} -eq 1 && -f "${WORK}/files.tar.gz" ]]; then
    log "Restoring files (storage/app)"
    STAMP="$(date +%Y%m%d-%H%M%S)"
    rm -rf "${APP_DIR}"/storage/app-before-restore-*
    if [[ -d "${APP_DIR}/storage/app" ]]; then
        mv "${APP_DIR}/storage/app" "${APP_DIR}/storage/app-before-restore-${STAMP}"
    fi
    tar -C "${APP_DIR}" -xzf "${WORK}/files.tar.gz"
    mkdir -p "${APP_DIR}/storage/app/private" "${APP_DIR}/storage/app/public"
    if [[ -d "${APP_DIR}/storage/app-before-restore-${STAMP}/system-backups" ]]; then
        mv "${APP_DIR}/storage/app-before-restore-${STAMP}/system-backups" "${APP_DIR}/storage/app/system-backups"
    fi
    chmod -R u+rwX,g+rwX "${APP_DIR}/storage/app" 2>/dev/null || true
fi

if [[ -n "${B_KEY}" && "${B_KEY}" != "$(env_get APP_KEY)" ]]; then
    log "APP_KEY taken from the backup (encrypted data stays readable; everybody logs in again)"
    env_set APP_KEY "${B_KEY}"
fi

if [[ ${ARTISAN} -eq 1 ]]; then
    log "Migrations and permissions"
    cd "${APP_DIR}"
    "${PHP}" artisan optimize:clear >/dev/null
    "${PHP}" artisan migrate --database=pgsql_owner --force
    "${PHP}" artisan erp:sync
    "${PHP}" artisan optimize >/dev/null
    "${PHP}" artisan queue:restart >/dev/null 2>&1 || true
    "${PHP}" artisan up >/dev/null
    WENT_DOWN=0
fi
log "DONE – restored backup of $(mget created_at)"
