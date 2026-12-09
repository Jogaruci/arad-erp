# shellcheck shell=bash
# Shared helpers of the ARAD ERP system scripts (backup, restore, package, install).

# value of KEY in an .env file (quotes removed)
env_get() {
    local key="$1" file="${2:-${APP_DIR}/.env}"
    grep -E "^${key}=" "${file}" 2>/dev/null | tail -1 | cut -d= -f2- | sed -e 's/^"\(.*\)"$/\1/' -e "s/^'\(.*\)'$/\1/"
}

# set KEY=VALUE in an .env file (replaces or appends)
env_set() {
    local key="$1" value="$2" file="${3:-${APP_DIR}/.env}"
    local tmp
    tmp="$(mktemp)"
    if grep -qE "^#?\s*${key}=" "${file}" 2>/dev/null; then
        awk -v k="${key}" -v v="${value}" 'BEGIN{done=0} $0 ~ "^#?[[:space:]]*"k"=" { if(!done){print k"="v; done=1}; next } {print}' "${file}" > "${tmp}"
    else
        cat "${file}" > "${tmp}" 2>/dev/null || true
        printf '%s=%s\n' "${key}" "${value}" >> "${tmp}"
    fi
    cat "${tmp}" > "${file}"
    rm -f "${tmp}"
}

# major version from "pg_dump (PostgreSQL) 17.2 (Debian ...)"
pg_tool_major() { "$1" --version 2>/dev/null | sed -nE 's/.*\) ([0-9]+)(\.[0-9]+)?.*/\1/p' | head -1; }

# AES-256 with a key derived from the password (PBKDF2, 200 000 rounds); password in ERP_BACKUP_PASSWORD
encrypt_stream() { openssl enc -aes-256-cbc -pbkdf2 -iter 200000 -md sha256 -salt -pass env:ERP_BACKUP_PASSWORD; }
decrypt_stream() { openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -md sha256 -pass env:ERP_BACKUP_PASSWORD; }

log() { printf '[%s] %s\n' "$(date +%H:%M:%S)" "$*"; }
die() { printf '[%s] ERROR: %s\n' "$(date +%H:%M:%S)" "$*" >&2; exit 1; }
