#!/usr/bin/env bash
# ---------------------------------------------------------------------------
# ARAD ERP - installation package of THIS version (code, PHP libraries, built
# front-end, install.sh) for a new server. No data, no .env, no passwords.
#
#   bash scripts/system-package.sh OUTPUT.tar.gz
#
# On the new server:  tar xzf arad-erp-*.tar.gz && sudo bash arad-erp/install.sh
# ---------------------------------------------------------------------------
set -euo pipefail

APP_DIR="${APP_DIR:-$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)}"
# shellcheck source=lib-env.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib-env.sh"
OUT="${1:?Usage: system-package.sh OUTPUT.tar.gz}"
[[ -f "${APP_DIR}/artisan" && -f "${APP_DIR}/install.sh" ]] || die "Not an ARAD ERP directory: ${APP_DIR}"

COMMIT="$(git -C "${APP_DIR}" rev-parse --short HEAD 2>/dev/null || echo unknown)"
log "Packing version ${COMMIT}"
WORK="$(mktemp -d "${TMPDIR:-/tmp}/erp-package.XXXXXX")"
trap 'rm -rf "${WORK}"; rm -f "${OUT}.part"' EXIT

{
    echo "commit=${COMMIT}"
    echo "title=$(git -C "${APP_DIR}" log -1 --format=%s 2>/dev/null || true)"
    echo "date=$(date -Is)"
} > "${WORK}/VERSION"

mkdir -p "$(dirname "${OUT}")"
tar -C "$(dirname "${APP_DIR}")" -czf "${OUT}.part" \
    --transform "s,^$(basename "${APP_DIR}")\(/\|$\),arad-erp\1," \
    --exclude="$(basename "${APP_DIR}")/.env" --exclude="$(basename "${APP_DIR}")/.env.*" \
    --exclude="$(basename "${APP_DIR}")/node_modules" \
    --exclude="$(basename "${APP_DIR}")/storage/app/*" --exclude="$(basename "${APP_DIR}")/storage/app-before-restore-*" \
    --exclude="$(basename "${APP_DIR}")/storage/logs/*" --exclude="$(basename "${APP_DIR}")/storage/framework/cache/*" \
    --exclude="$(basename "${APP_DIR}")/storage/framework/sessions/*" --exclude="$(basename "${APP_DIR}")/storage/framework/views/*" \
    --exclude="$(basename "${APP_DIR}")/bootstrap/cache/*.php" --exclude="$(basename "${APP_DIR}")/public/storage" \
    --exclude="$(basename "${APP_DIR}")/public/hot" \
    "$(basename "${APP_DIR}")" \
    -C "${WORK}" --transform "s,^VERSION,arad-erp/VERSION," VERSION
mv "${OUT}.part" "${OUT}"
log "DONE $(du -h "${OUT}" | cut -f1) ${OUT}"
