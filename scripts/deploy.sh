#!/usr/bin/env bash
# ---------------------------------------------------------------------------
# ARAD ERP - update the application from Git. Run as the domain user:
#   bash ~/domains/erp.example.com/erp/scripts/deploy.sh [branch]
# ---------------------------------------------------------------------------
set -euo pipefail

PHP="${PHP:-php8.4}"
APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
BRANCH="${1:-main}"
cd "${APP_DIR}"

echo ">> Backup before update"
bash scripts/backup.sh

"${PHP}" artisan down --retry=15 || true
trap '"${PHP}" artisan up' EXIT

echo ">> Pull ${BRANCH}"
git fetch --prune origin
git checkout -q "${BRANCH}"
git pull --ff-only origin "${BRANCH}"

echo ">> Dependencies"
"${PHP}" "$(command -v composer)" install --no-dev --optimize-autoloader --no-interaction
npm ci
npm run build

echo ">> Database"
"${PHP}" artisan migrate --database=pgsql_owner --force
"${PHP}" artisan erp:sync

echo ">> Caches and workers"
"${PHP}" artisan optimize:clear >/dev/null
"${PHP}" artisan optimize
"${PHP}" artisan queue:restart

echo ">> Deployed $(git rev-parse --short HEAD)"
