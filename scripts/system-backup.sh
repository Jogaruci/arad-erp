#!/usr/bin/env bash
# ---------------------------------------------------------------------------
# ARAD ERP - full system backup for moving to another server (one encrypted file).
#
#   ERP_BACKUP_PASSWORD='...' bash scripts/system-backup.sh OUTPUT.erpbak [--no-files]
#
# Contents (AES-256, key from the password):
#   manifest.json   version, date, domain, database roles, PostgreSQL version, APP_KEY
#   database.dump   pg_dump (custom format) of the whole database
#   files.tar.gz    storage/app (documents, photos, datasheets ...), unless --no-files
#   SHA256SUMS      checksums, checked before restoring
# Used by Administration -> System (Super Admin) and by install.sh / system-restore.sh.
# ---------------------------------------------------------------------------
set -euo pipefail
umask 077

APP_DIR="${APP_DIR:-$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)}"
# shellcheck source=lib-env.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib-env.sh"

OUT="${1:?Usage: system-backup.sh OUTPUT.erpbak [--no-files]}"
WITH_FILES=1
[[ "${2:-}" == "--no-files" ]] && WITH_FILES=0
[[ -n "${ERP_BACKUP_PASSWORD:-}" ]] || die "Set the password in ERP_BACKUP_PASSWORD."
[[ ${#ERP_BACKUP_PASSWORD} -ge 10 ]] || die "The password must have at least 10 characters."
[[ -f "${APP_DIR}/.env" ]] || die "No .env in ${APP_DIR}"
for t in pg_dump psql openssl tar gzip sha256sum; do command -v "${t}" >/dev/null || die "Program missing: ${t}"; done

DB_HOST="$(env_get DB_HOST)"; DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="$(env_get DB_PORT)"; DB_PORT="${DB_PORT:-5432}"
DB_NAME="$(env_get DB_DATABASE)"
OWNER="$(env_get DB_OWNER_USERNAME)"
APP_ROLE="$(env_get DB_USERNAME)"
export PGPASSWORD; PGPASSWORD="$(env_get DB_OWNER_PASSWORD)"
[[ -n "${DB_NAME}" && -n "${OWNER}" ]] || die "DB_DATABASE / DB_OWNER_USERNAME missing in .env"

WORK="$(mktemp -d "${TMPDIR:-/tmp}/erp-backup.XXXXXX")"
trap 'rm -rf "${WORK}"; rm -f "${OUT}.part"' EXIT

log "Database ${DB_NAME} (pg_dump)"
SERVER_NUM="$(psql -h "${DB_HOST}" -p "${DB_PORT}" -U "${OWNER}" -d "${DB_NAME}" -XAtqc 'SHOW server_version_num')"
pg_dump -h "${DB_HOST}" -p "${DB_PORT}" -U "${OWNER}" -d "${DB_NAME}" -Fc -Z 6 -f "${WORK}/database.dump"
q() { psql -h "${DB_HOST}" -p "${DB_PORT}" -U "${OWNER}" -d "${DB_NAME}" -XAtqc "$1" 2>/dev/null || true; }
N_USERS="$(q 'SELECT count(*) FROM users')"
N_ITEMS=0
[[ -n "$(q "SELECT to_regclass('inv_items')")" ]] && N_ITEMS="$(q 'SELECT count(*) FROM inv_items')"
N_EMP=0
[[ -n "$(q "SELECT to_regclass('hr_employees')")" ]] && N_EMP="$(q 'SELECT count(*) FROM hr_employees')"
LAST_MIG="$(q 'SELECT migration FROM migrations ORDER BY id DESC LIMIT 1')"

if [[ ${WITH_FILES} -eq 1 && -d "${APP_DIR}/storage/app" ]]; then
    log "Files (storage/app)"
    tar -C "${APP_DIR}" -czf "${WORK}/files.tar.gz" \
        --exclude='storage/app/system-backups' --exclude='storage/app/private/hr/import-tmp' --exclude='storage/app/hr/import-tmp' \
        storage/app
fi

log "Manifest"
COMMIT="$(git -C "${APP_DIR}" rev-parse --short HEAD 2>/dev/null || echo unknown)"
TITLE="$(git -C "${APP_DIR}" log -1 --format=%s 2>/dev/null || echo '')"
php_json() { printf '%s' "$1" | sed -e 's/\\/\\\\/g' -e 's/"/\\"/g'; }
cat > "${WORK}/manifest.json" <<JSON
{
  "format": "arad-erp-backup",
  "format_version": 1,
  "created_at": "$(date -Is)",
  "app_url": "$(php_json "$(env_get APP_URL)")",
  "app_name": "$(php_json "$(env_get APP_NAME)")",
  "app_key": "$(php_json "$(env_get APP_KEY)")",
  "git_commit": "$(php_json "${COMMIT}")",
  "git_title": "$(php_json "${TITLE}")",
  "db": {"name": "$(php_json "${DB_NAME}")", "owner": "$(php_json "${OWNER}")", "app_role": "$(php_json "${APP_ROLE}")",
         "server_version_num": ${SERVER_NUM:-0}, "dump_major": $(pg_tool_major pg_dump)},
  "files": ${WITH_FILES},
  "counts": {"users": ${N_USERS:-0}, "items": ${N_ITEMS:-0}, "employees": ${N_EMP:-0}, "last_migration": "$(php_json "${LAST_MIG}")"}
}
JSON
(cd "${WORK}" && sha256sum -- * > SHA256SUMS)

log "Encrypting"
mkdir -p "$(dirname "${OUT}")"
tar -C "${WORK}" -cf - . | encrypt_stream > "${OUT}.part"
mv "${OUT}.part" "${OUT}"
log "DONE $(du -h "${OUT}" | cut -f1) ${OUT}"
