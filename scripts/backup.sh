#!/usr/bin/env bash
# ---------------------------------------------------------------------------
# ARAD ERP - backup: database dump + uploaded files + .env
# Run as the domain user. Default target: <domain home>/backups, keeps 14 days.
#   bash scripts/backup.sh [target_dir]
# ---------------------------------------------------------------------------
set -euo pipefail

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
TARGET_ROOT="${1:-$(dirname "${APP_DIR}")/backups}"
KEEP_DAYS="${KEEP_DAYS:-14}"
STAMP="$(date +%Y%m%d-%H%M%S)"
TARGET="${TARGET_ROOT}/erp-${STAMP}"

env_get() { grep -E "^$1=" "${APP_DIR}/.env" | tail -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//'; }

umask 077
mkdir -p "${TARGET}"

PGPASSWORD="$(env_get DB_OWNER_PASSWORD)" pg_dump \
    -h "$(env_get DB_HOST)" -p "$(env_get DB_PORT)" \
    -U "$(env_get DB_OWNER_USERNAME)" -d "$(env_get DB_DATABASE)" \
    -Fc -Z 6 -f "${TARGET}/database.dump"

tar -C "${APP_DIR}" -czf "${TARGET}/storage.tar.gz" storage/app
cp "${APP_DIR}/.env" "${TARGET}/env"
git -C "${APP_DIR}" rev-parse HEAD > "${TARGET}/git-commit" 2>/dev/null || true

# one-file archive, easy to copy to another VPS
tar -C "${TARGET_ROOT}" -cf "${TARGET}.tar" "erp-${STAMP}"
rm -rf "${TARGET}"

find "${TARGET_ROOT}" -maxdepth 1 -name 'erp-*.tar' -mtime +"${KEEP_DAYS}" -delete
echo "Backup: ${TARGET}.tar ($(du -h "${TARGET}.tar" | cut -f1))"
