#!/usr/bin/env bash
# ===========================================================================
#  ARAD ERP - installer for a new server (Debian / Ubuntu + Virtualmin)
#
#  1. Download the installation package (Administration -> System -> "Installation
#     package") and, to move an existing system, a backup (.erpbak).
#  2. Copy both to the new server, then as root:
#        tar xzf arad-erp-*.tar.gz
#        sudo bash arad-erp/install.sh [/path/to/backup.erpbak]
#  3. Answer the questions. The installer checks and installs the packages,
#     creates the Virtualmin server (if needed), database, .env, queue worker,
#     cron and the SSL certificate, and restores the backup (or starts empty).
#
#  Answers can be given in advance (unattended run): ERP_DOMAIN, ERP_BACKUP,
#  ERP_BACKUP_PASSWORD, ERP_DB_NAME, ERP_ADMIN_EMAIL, ERP_ADMIN_NAME, ERP_YES=1.
# ===========================================================================
set -euo pipefail
umask 022

SRC="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib-env.sh
. "${SRC}/scripts/lib-env.sh"
PHP_VER="${PHP_VER:-8.4}"
PHP="php${PHP_VER}"
LOG_FILE="/root/arad-erp-install-$(date +%Y%m%d-%H%M%S).log"

B='\033[1m'; G='\033[32m'; R='\033[31m'; Y='\033[33m'; N='\033[0m'
step() { printf "\n${B}== %s${N}\n" "$*"; }
ok() { printf "   ${G}✓${N} %s\n" "$*"; }
bad() { printf "   ${R}✗${N} %s\n" "$*"; }
warn() { printf "   ${Y}!${N} %s\n" "$*"; }
fail() { printf "\n${R}${B}STOP:${N} %s\n" "$*" >&2; exit 1; }

# ask VAR "Question" "default" [regex]
ask() {
    local var="$1" q="$2" def="${3:-}" re="${4:-}" v
    if [[ -n "${!var:-}" ]]; then return; fi
    while true; do
        read -r -p "$(printf "${B}?${N} %s%s: " "${q}" "${def:+ [${def}]}")" v
        v="${v:-${def}}"
        if [[ -z "${re}" || "${v}" =~ ${re} ]]; then break; fi
        echo "   Not valid, try again."
    done
    printf -v "${var}" '%s' "${v}"
}
yesno() {   # yesno "Question" Y|N  -> 0 = yes
    local q="$1" def="${2:-Y}" v
    [[ "${ERP_YES:-0}" == "1" ]] && { [[ "${def}" == "Y" ]]; return; }
    read -r -p "$(printf "${B}?${N} %s [%s]: " "${q}" "$([[ ${def} == Y ]] && echo 'Y/n' || echo 'y/N')")" v
    v="${v:-${def}}"
    [[ "${v}" =~ ^[YyTt] ]]
}
gen_pw() { head -c 96 /dev/urandom | base64 -w0 | tr -dc 'A-Za-z0-9' | cut -c1-"${1:-32}"; }

[[ ${EUID} -eq 0 ]] || fail "Run as root: sudo bash $0"
[[ -f "${SRC}/artisan" ]] || fail "Run install.sh from the unpacked installation package."
install -m 600 /dev/null "${LOG_FILE}"
exec > >(tee -a "${LOG_FILE}") 2>&1

. /etc/os-release
VERSION_INFO="$(grep -E '^(commit|title)=' "${SRC}/VERSION" 2>/dev/null | cut -d= -f2- | paste -sd' ' || echo '')"
printf "${B}ARAD ERP installer${N}  –  package %s\nServer: %s, %s\nLog: %s\n" "${VERSION_INFO:-?}" "$(hostname -f 2>/dev/null || hostname)" "${PRETTY_NAME}" "${LOG_FILE}"
[[ "${ID}" == "debian" || "${ID}" == "ubuntu" || "${ID_LIKE:-}" == *debian* ]] || fail "Only Debian / Ubuntu are supported."

# ===========================================================================
step "1/10 Backup to restore"
# ===========================================================================
ERP_BACKUP="${ERP_BACKUP:-${1:-}}"
if [[ -z "${ERP_BACKUP}" && "${ERP_YES:-0}" != "1" ]]; then
    echo "   To MOVE an existing system give the backup file (.erpbak) made in Administration -> System."
    echo "   Leave empty for a NEW, empty system."
    ask ERP_BACKUP "Backup file" "" ""
fi
MANIFEST=""
if [[ -n "${ERP_BACKUP}" ]]; then
    [[ -f "${ERP_BACKUP}" ]] || fail "File not found: ${ERP_BACKUP}"
    command -v openssl >/dev/null || apt-get install -y openssl >/dev/null
    for i in 1 2 3; do
        if [[ -z "${ERP_BACKUP_PASSWORD:-}" ]]; then
            read -r -s -p "$(printf "${B}?${N} Backup password: ")" ERP_BACKUP_PASSWORD; echo
        fi
        export ERP_BACKUP_PASSWORD
        MANIFEST="$(decrypt_stream < "${ERP_BACKUP}" 2>/dev/null | tar -xOf - ./manifest.json 2>/dev/null || true)"
        [[ "${MANIFEST}" == *arad-erp-backup* ]] && break
        bad "Wrong password or not an ARAD ERP backup."
        unset ERP_BACKUP_PASSWORD
        [[ ${i} -eq 3 ]] && fail "Could not open the backup."
    done
    mf() { printf '%s' "${MANIFEST}" | sed -nE "s/.*\"$1\": *\"?([^\",}]*)\"?.*/\1/p" | head -1; }
    ok "Backup of $(mf created_at) from $(mf app_url), version $(mf git_commit)"
    ok "$(mf users) users, $(mf items) items, $(mf employees) employees; files: $([[ "$(mf files)" == 1 ]] && echo yes || echo no)"
    PKG_COMMIT="$(sed -n 's/^commit=//p' "${SRC}/VERSION" 2>/dev/null || true)"
    if [[ -n "${PKG_COMMIT}" && "$(mf git_commit)" != "unknown" && "${PKG_COMMIT}" != "$(mf git_commit)" ]]; then
        warn "The package is version ${PKG_COMMIT}, the backup was made with $(mf git_commit)."
        warn "Use the installation package downloaded together with the backup (same version or newer)."
        yesno "Continue anyway?" N || exit 1
    fi
    OWNER_ROLE="$(mf owner)"; APP_ROLE="$(mf app_role)"; NEED_PG="$(mf dump_major)"
    OLD_HOST="$(mf app_url | sed -E 's#^https?://##; s#/.*##')"
else
    OWNER_ROLE="erp_owner"; APP_ROLE="erp_app"; NEED_PG=""; OLD_HOST=""
fi

# ===========================================================================
step "2/10 Settings"
# ===========================================================================
ask ERP_DOMAIN "Domain of the ERP (without https://)" "${OLD_HOST}" '^[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?)+$'
ERP_DOMAIN="${ERP_DOMAIN,,}"
command -v virtualmin >/dev/null || fail "Virtualmin is not installed. Install it first: https://www.virtualmin.com/download/"

VM_EXISTS=0
virtualmin list-domains --name-only 2>/dev/null | grep -qxF "${ERP_DOMAIN}" && VM_EXISTS=1
if [[ ${VM_EXISTS} -eq 1 ]]; then
    VM_INFO="$(virtualmin list-domains --domain "${ERP_DOMAIN}" --multiline)"
    U="$(printf '%s\n' "${VM_INFO}" | sed -nE 's/^ *Username: *//p' | head -1)"
    UHOME="$(printf '%s\n' "${VM_INFO}" | sed -nE 's/^ *Home directory: *//p' | head -1)"
    ok "Virtualmin server ${ERP_DOMAIN} exists (user ${U}, ${UHOME})"
else
    warn "There is no Virtualmin server ${ERP_DOMAIN} yet – the installer creates it."
    DEF_USER="$(printf '%s' "${ERP_DOMAIN%%.*}" | tr -cd 'a-z0-9' | cut -c1-20)"
    ask ERP_USER "Linux user of the server" "${DEF_USER:-erp}" '^[a-z][a-z0-9]{1,30}$'
    U="${ERP_USER}"
    id "${U}" >/dev/null 2>&1 && fail "The Linux user ${U} already exists – choose another one."
    ask ERP_VM_EMAIL "E-mail of the server owner (Let's Encrypt, Virtualmin)" "admin@${ERP_DOMAIN}" '^[^@ ]+@[^@ ]+\.[^@ ]+$'
    UHOME="/home/${U}"
fi
APP_DIR="${UHOME}/erp"
[[ -e "${APP_DIR}/artisan" ]] && fail "${APP_DIR} already contains an installation. Remove it or use another domain."

ask ERP_DB_NAME "Database name" "erp" '^[a-z][a-z0-9_]{1,40}$'
if [[ -z "${ERP_BACKUP}" ]]; then
    ask ERP_OWNER_ROLE "Database owner role" "${OWNER_ROLE}" '^[a-z][a-z0-9_]{1,40}$'; OWNER_ROLE="${ERP_OWNER_ROLE}"
    ask ERP_APP_ROLE "Database application role" "${APP_ROLE}" '^[a-z][a-z0-9_]{1,40}$'; APP_ROLE="${ERP_APP_ROLE}"
else
    ok "Database roles from the backup: ${OWNER_ROLE} / ${APP_ROLE}"
fi

if [[ -z "${ERP_BACKUP}" ]]; then
    ask ERP_ADMIN_EMAIL "E-mail of the first Super Admin (login)" "" '^[^@ ]+@[^@ ]+\.[^@ ]+$'
    ask ERP_ADMIN_NAME "Name of the first Super Admin" "Administrator" '.+'
fi

MY_IPS="$(hostname -I 2>/dev/null || true) $(curl -fsS -4 --max-time 5 https://api.ipify.org 2>/dev/null || true)"
DNS_IP="$( (getent ahostsv4 "${ERP_DOMAIN}" 2>/dev/null || true) | awk 'NR==1{print $1}')"
LE_DEFAULT=N
if [[ -n "${DNS_IP}" && " ${MY_IPS} " == *" ${DNS_IP} "* ]]; then
    ok "DNS: ${ERP_DOMAIN} -> ${DNS_IP} (this server)"; LE_DEFAULT=Y
else
    warn "DNS: ${ERP_DOMAIN} -> ${DNS_IP:-not found}, not this server (${MY_IPS// / }). SSL certificate later, after the DNS change."
fi
WANT_LE=0; yesno "Get a Let's Encrypt SSL certificate now?" "${LE_DEFAULT}" && WANT_LE=1

echo
printf "${B}Summary${N}\n"
printf "   Domain:        %s (%s)\n" "${ERP_DOMAIN}" "$([[ ${VM_EXISTS} -eq 1 ]] && echo 'existing Virtualmin server' || echo "new Virtualmin server, user ${U}")"
printf "   Application:   %s\n" "${APP_DIR}"
printf "   Database:      %s (roles %s / %s)\n" "${ERP_DB_NAME}" "${OWNER_ROLE}" "${APP_ROLE}"
printf "   Data:          %s\n" "${ERP_BACKUP:-new empty system, Super Admin ${ERP_ADMIN_EMAIL:-}}"
printf "   SSL:           %s\n" "$([[ ${WANT_LE} -eq 1 ]] && echo "Let's Encrypt now" || echo later)"
yesno "Start the installation?" Y || exit 1

# ===========================================================================
step "3/10 Checking packages"
# ===========================================================================
export DEBIAN_FRONTEND=noninteractive
MISSING=()
need_pkg() { dpkg -s "$1" >/dev/null 2>&1 && ok "$1" || { bad "$1"; MISSING+=("$1"); }; }
apt-get update -qq || warn "apt-get update failed"

if ! apt-cache policy "php${PHP_VER}-cli" 2>/dev/null | grep -q 'Candidate: [0-9]'; then
    bad "PHP ${PHP_VER} is not available in the package sources of ${PRETTY_NAME}."
    if [[ "${ID}" == "debian" ]] && yesno "Add the PHP repository packages.sury.org (Debian)?" Y; then
        apt-get install -y -qq ca-certificates curl gnupg lsb-release >/dev/null
        curl -fsSL https://packages.sury.org/php/apt.gpg -o /usr/share/keyrings/deb.sury.org-php.gpg
        echo "deb [signed-by=/usr/share/keyrings/deb.sury.org-php.gpg] https://packages.sury.org/php/ ${VERSION_CODENAME} main" > /etc/apt/sources.list.d/php-sury.list
        apt-get update -qq
    elif [[ "${ID}" == "ubuntu" ]] && yesno "Add the PHP PPA ondrej/php (Ubuntu)?" Y; then
        apt-get install -y -qq software-properties-common >/dev/null && add-apt-repository -y ppa:ondrej/php && apt-get update -qq
    else
        fail "PHP ${PHP_VER} is needed."
    fi
fi
for p in cli fpm pgsql intl mbstring xml zip gd bcmath curl opcache readline redis igbinary; do need_pkg "php${PHP_VER}-${p}"; done
if dpkg -s postgresql >/dev/null 2>&1 || ls /usr/lib/postgresql/*/bin/postgres >/dev/null 2>&1; then
    ok "postgresql ($(ls /usr/lib/postgresql | sort -n | tail -1))"
else
    bad "postgresql"; MISSING+=(postgresql postgresql-contrib)
fi
if dpkg -s redis-server >/dev/null 2>&1 || dpkg -s valkey-server >/dev/null 2>&1; then ok "redis / valkey"
elif apt-cache show redis-server >/dev/null 2>&1; then bad "redis-server"; MISSING+=(redis-server)
else bad "valkey-server"; MISSING+=(valkey-server); fi
for p in git unzip curl openssl tar gzip composer nodejs npm acl; do need_pkg "${p}"; done

if [[ ${#MISSING[@]} -gt 0 ]]; then
    echo "   Missing: ${MISSING[*]}"
    yesno "Install the missing packages now (apt-get install)?" Y || fail "The packages above are needed."
    apt-get install -y "${MISSING[@]}"
fi
command -v "${PHP}" >/dev/null || fail "${PHP} not found after the installation."

# versions
NODE_OK="$(node -e 'const [a,b]=process.versions.node.split(".").map(Number);process.stdout.write((a>22||(a===22&&b>=12)||(a===20&&b>=19))?"yes":"no")' 2>/dev/null || echo no)"
if [[ "${NODE_OK}" == "yes" ]]; then ok "Node.js $(node -v)"; else
    bad "Node.js $(node -v 2>/dev/null) is too old (needs 20.19+ or 22.12+; needed for updates)."
    if yesno "Install Node.js 22 from NodeSource?" Y; then
        curl -fsSL https://deb.nodesource.com/setup_22.x | bash - && apt-get install -y nodejs
    else warn "Updates (npm run build) will not work until Node.js is updated."; fi
fi
PG_BIN_MAJOR="$(pg_tool_major pg_restore)"
if [[ -n "${NEED_PG}" && -n "${PG_BIN_MAJOR}" && "${PG_BIN_MAJOR}" -lt "${NEED_PG}" ]]; then
    fail "The backup is from PostgreSQL ${NEED_PG}; this server has ${PG_BIN_MAJOR}. Install PostgreSQL ${NEED_PG} (https://www.postgresql.org/download/linux/debian/) and run install.sh again."
fi
ok "PostgreSQL tools ${PG_BIN_MAJOR}"
systemctl enable --now postgresql >/dev/null 2>&1 || true
systemctl enable --now redis-server >/dev/null 2>&1 || systemctl enable --now valkey-server >/dev/null 2>&1 || true
redis-cli ping 2>/dev/null | grep -q PONG && ok "Redis answers" || warn "Redis does not answer on 127.0.0.1:6379"
MODS="$(${PHP} -m | tr 'A-Z' 'a-z')"
for m in pdo_pgsql intl mbstring dom simplexml xmlwriter zip gd bcmath curl redis fileinfo openssl tokenizer ctype; do
    grep -qx "${m}" <<< "${MODS}" && ok "PHP ${m}" || fail "PHP extension ${m} missing in ${PHP}."
done

# ===========================================================================
step "4/10 PHP settings"
# ===========================================================================
for sapi in fpm cli; do
    [[ -d "/etc/php/${PHP_VER}/${sapi}/conf.d" ]] || continue
    cat > "/etc/php/${PHP_VER}/${sapi}/conf.d/90-arad-erp.ini" <<'INI'
; ARAD ERP
memory_limit = 256M
upload_max_filesize = 50M
post_max_size = 55M
max_execution_time = 120
expose_php = Off
opcache.enable = 1
opcache.memory_consumption = 192
opcache.max_accelerated_files = 20000
opcache.validate_timestamps = 1
opcache.revalidate_freq = 2
INI
done
sed -i 's/^memory_limit = .*/memory_limit = 512M/' "/etc/php/${PHP_VER}/cli/conf.d/90-arad-erp.ini" 2>/dev/null || true
systemctl restart "php${PHP_VER}-fpm" 2>/dev/null || true
ok "/etc/php/${PHP_VER}/*/conf.d/90-arad-erp.ini"

# ===========================================================================
step "5/10 Virtualmin server ${ERP_DOMAIN}"
# ===========================================================================
if [[ ${VM_EXISTS} -eq 0 ]]; then
    VM_PASS="$(gen_pw 16)"
    virtualmin create-domain --domain "${ERP_DOMAIN}" --user "${U}" --pass "${VM_PASS}" --email "${ERP_VM_EMAIL}" \
        --desc "ARAD ERP" --default-features || fail "virtualmin create-domain failed (see above)."
    VM_INFO="$(virtualmin list-domains --domain "${ERP_DOMAIN}" --multiline)"
    UHOME="$(printf '%s\n' "${VM_INFO}" | sed -nE 's/^ *Home directory: *//p' | head -1)"
    APP_DIR="${UHOME}/erp"
    ok "Created (user ${U}, password of the Virtualmin account: ${VM_PASS})"
fi
id "${U}" >/dev/null 2>&1 || fail "Linux user ${U} not found."
virtualmin modify-web --domain "${ERP_DOMAIN}" --mode fpm >/dev/null 2>&1 || true
virtualmin modify-web --domain "${ERP_DOMAIN}" --php-version "${PHP_VER}" >/dev/null 2>&1 \
    && ok "PHP ${PHP_VER} (FPM) for the domain" || warn "Set PHP ${PHP_VER} for the domain in Virtualmin -> Web Configuration -> PHP Options."
for kv in upload_max_filesize=50M post_max_size=55M memory_limit=256M max_execution_time=120; do
    virtualmin modify-php-ini --domain "${ERP_DOMAIN}" --ini-name "${kv%%=*}" --ini-value "${kv#*=}" >/dev/null 2>&1 || true
done

as_user() { runuser -u "${U}" -- env HOME="${UHOME}" PATH="/usr/local/bin:/usr/bin:/bin" bash -c "cd '${APP_DIR}' && $1"; }

# ===========================================================================
step "6/10 Database ${ERP_DB_NAME}"
# ===========================================================================
OWNER_PW="$(gen_pw)"; APP_PW="$(gen_pw)"
if sudo -u postgres psql -XAtqc "SELECT 1 FROM pg_database WHERE datname='${ERP_DB_NAME}'" | grep -q 1; then
    fail "The database ${ERP_DB_NAME} already exists. Choose another name or drop it: sudo -u postgres dropdb ${ERP_DB_NAME}"
fi
for r in "${OWNER_ROLE}" "${APP_ROLE}"; do
    if sudo -u postgres psql -XAtqc "SELECT 1 FROM pg_roles WHERE rolname='${r}'" | grep -q 1; then
        warn "Role ${r} exists – it gets a new password."
    fi
done
sudo -u postgres psql -X -q -v ON_ERROR_STOP=1 -v db="${ERP_DB_NAME}" -v owner="${OWNER_ROLE}" -v app="${APP_ROLE}" \
    -v owner_pw="${OWNER_PW}" -v app_pw="${APP_PW}" <<'SQL'
SELECT format('CREATE ROLE %I LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE', :'owner') WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = :'owner') \gexec
SELECT format('CREATE ROLE %I LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE', :'app') WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = :'app') \gexec
ALTER ROLE :"owner" LOGIN PASSWORD :'owner_pw';
ALTER ROLE :"app" LOGIN PASSWORD :'app_pw';
CREATE DATABASE :"db" OWNER :"owner" ENCODING 'UTF8' TEMPLATE template0;
REVOKE ALL ON DATABASE :"db" FROM PUBLIC;
GRANT CONNECT, TEMPORARY ON DATABASE :"db" TO :"app";
SQL
sudo -u postgres psql -X -q -v ON_ERROR_STOP=1 -d "${ERP_DB_NAME}" -v owner="${OWNER_ROLE}" -v app="${APP_ROLE}" <<'SQL'
CREATE EXTENSION IF NOT EXISTS ltree;
CREATE EXTENSION IF NOT EXISTS pg_trgm;
CREATE EXTENSION IF NOT EXISTS unaccent;
ALTER SCHEMA public OWNER TO :"owner";
REVOKE ALL ON SCHEMA public FROM PUBLIC;
GRANT USAGE ON SCHEMA public TO :"app";
ALTER DEFAULT PRIVILEGES FOR ROLE :"owner" IN SCHEMA public GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO :"app";
ALTER DEFAULT PRIVILEGES FOR ROLE :"owner" IN SCHEMA public GRANT USAGE, SELECT ON SEQUENCES TO :"app";
ALTER DEFAULT PRIVILEGES FOR ROLE :"owner" IN SCHEMA public GRANT EXECUTE ON FUNCTIONS TO :"app";
ALTER ROLE :"app" SET statement_timeout = '30s';
ALTER ROLE :"app" SET idle_in_transaction_session_timeout = '60s';
SQL
ok "Database, roles and extensions (passwords only in ${APP_DIR}/.env)"

# ===========================================================================
step "7/10 Application files"
# ===========================================================================
mkdir -p "${APP_DIR}"
cp -a "${SRC}/." "${APP_DIR}/"
rm -f "${APP_DIR}/.env"
mkdir -p "${APP_DIR}"/storage/{app/private,app/public,framework/cache/data,framework/sessions,framework/views,logs} "${APP_DIR}/bootstrap/cache"
chown -R "${U}:$(id -gn "${U}")" "${APP_DIR}"
chmod -R ug+rwX "${APP_DIR}/storage" "${APP_DIR}/bootstrap/cache"

ENV="${APP_DIR}/.env"
cp "${APP_DIR}/.env.example" "${ENV}"
chown "${U}:$(id -gn "${U}")" "${ENV}"; chmod 600 "${ENV}"
env_set APP_NAME '"ARAD ERP"' "${ENV}"
env_set APP_ENV production "${ENV}"
env_set APP_DEBUG false "${ENV}"
env_set APP_URL "https://${ERP_DOMAIN}" "${ENV}"
env_set APP_TIMEZONE Asia/Kolkata "${ENV}"
env_set LOG_LEVEL warning "${ENV}"
env_set DB_CONNECTION pgsql "${ENV}"
env_set DB_HOST 127.0.0.1 "${ENV}"
env_set DB_PORT 5432 "${ENV}"
env_set DB_DATABASE "${ERP_DB_NAME}" "${ENV}"
env_set DB_USERNAME "${APP_ROLE}" "${ENV}"
env_set DB_PASSWORD "${APP_PW}" "${ENV}"
env_set DB_OWNER_USERNAME "${OWNER_ROLE}" "${ENV}"
env_set DB_OWNER_PASSWORD "${OWNER_PW}" "${ENV}"
env_set SESSION_DRIVER redis "${ENV}"
env_set SESSION_LIFETIME 480 "${ENV}"
env_set SESSION_SECURE_COOKIE true "${ENV}"
env_set CACHE_STORE redis "${ENV}"
env_set QUEUE_CONNECTION redis "${ENV}"
env_set REDIS_CLIENT phpredis "${ENV}"
env_set REDIS_PREFIX "arad_erp_${U}_" "${ENV}"
ok ".env written"

if [[ ! -f "${APP_DIR}/vendor/autoload.php" ]]; then
    echo "   PHP libraries (composer install)…"
    as_user "${PHP} \$(command -v composer) install --no-dev --optimize-autoloader --no-interaction"
else
    as_user "${PHP} \$(command -v composer) dump-autoload -o --no-interaction >/dev/null"
fi
ok "PHP libraries"
if [[ ! -f "${APP_DIR}/public/build/manifest.json" ]]; then
    echo "   Front-end (npm ci, npm run build)…"
    as_user "npm ci --no-audit --no-fund && npm run build"
elif [[ "${NODE_OK}" == "yes" && ! -d "${APP_DIR}/node_modules" ]]; then
    echo "   Node modules for later updates (npm ci)…"
    as_user "npm ci --no-audit --no-fund >/dev/null 2>&1" || warn "npm ci failed – run it later before the first update."
fi
ok "Front-end"
as_user "${PHP} artisan key:generate --force >/dev/null"

if [[ ! -d "${APP_DIR}/.git" ]]; then
    as_user "git init -q -b main && git add -A && git -c user.name='ARAD ERP' -c user.email='erp@${ERP_DOMAIN}' commit -q -m 'Installation $(date +%F)'" || true
fi

# web root -> erp/public
if [[ -d "${UHOME}/public_html" && ! -L "${UHOME}/public_html" ]]; then
    mv "${UHOME}/public_html" "${UHOME}/public_html.virtualmin-default-$(date +%s)"
fi
ln -sfn "${APP_DIR}/public" "${UHOME}/public_html"
chown -h "${U}:$(id -gn "${U}")" "${UHOME}/public_html"
ok "Web root ${UHOME}/public_html -> ${APP_DIR}/public"

# ===========================================================================
step "8/10 Data"
# ===========================================================================
if [[ -n "${ERP_BACKUP}" ]]; then
    mkdir -p "${APP_DIR}/storage/app/system-backups"
    BK="${APP_DIR}/storage/app/system-backups/$(basename "${ERP_BACKUP}")"
    cp "${ERP_BACKUP}" "${BK}"
    chown -R "${U}:$(id -gn "${U}")" "${APP_DIR}/storage/app/system-backups"
    # the password goes through the environment, never through the command line
    export ERP_BACKUP_PASSWORD
    runuser -u "${U}" -- env HOME="${UHOME}" PATH="/usr/local/bin:/usr/bin:/bin" PHP="${PHP}" \
        bash "${APP_DIR}/scripts/system-restore.sh" "${BK}" --yes || fail "Restore failed (see above)."
    unset ERP_BACKUP_PASSWORD
    ok "Backup restored"
else
    as_user "${PHP} artisan migrate --database=pgsql_owner --force && ${PHP} artisan db:seed --force && ${PHP} artisan erp:sync"
    ok "Empty database prepared"
    echo "   Password of the Super Admin ${ERP_ADMIN_EMAIL} (min. 12 characters):"
    runuser -u "${U}" -- env HOME="${UHOME}" bash -c "cd '${APP_DIR}' && ${PHP} artisan erp:create-admin '${ERP_ADMIN_EMAIL}' '${ERP_ADMIN_NAME//\'/}'"
fi
as_user "${PHP} artisan optimize >/dev/null"

# ===========================================================================
step "9/10 Queue worker, scheduler, nightly backup"
# ===========================================================================
SVC="arad-erp-queue"
[[ "${U}" != "erp" ]] && SVC="arad-erp-queue-${U}"
cat > "/etc/systemd/system/${SVC}.service" <<EOF
[Unit]
Description=ARAD ERP queue worker (${ERP_DOMAIN})
After=network.target redis-server.service valkey-server.service postgresql.service

[Service]
User=${U}
Group=${U}
WorkingDirectory=${APP_DIR}
ExecStart=/usr/bin/${PHP} ${APP_DIR}/artisan queue:work redis --sleep=3 --tries=3 --max-time=3600
Restart=always
RestartSec=5
NoNewPrivileges=true
PrivateTmp=true

[Install]
WantedBy=multi-user.target
EOF
cat > "/etc/cron.d/arad-erp-${U}" <<EOF
# ARAD ERP (${ERP_DOMAIN}): scheduler and nightly backup
* * * * * ${U} cd ${APP_DIR} && /usr/bin/${PHP} artisan schedule:run >> /dev/null 2>&1
30 2 * * * ${U} bash ${APP_DIR}/scripts/backup.sh >> ${APP_DIR}/storage/logs/backup.log 2>&1
EOF
chmod 644 "/etc/cron.d/arad-erp-${U}"
systemctl daemon-reload
systemctl enable --now "${SVC}.service" >/dev/null 2>&1 && ok "${SVC}.service running" || warn "${SVC}.service did not start: journalctl -u ${SVC}"
ok "/etc/cron.d/arad-erp-${U}"

# ===========================================================================
step "10/10 SSL and check"
# ===========================================================================
if [[ ${WANT_LE} -eq 1 ]]; then
    virtualmin generate-letsencrypt-cert --domain "${ERP_DOMAIN}" >/dev/null 2>&1 \
        && ok "Let's Encrypt certificate" \
        || warn "Certificate not issued – later: Virtualmin -> Server Configuration -> SSL Certificate -> Let's Encrypt."
fi
systemctl reload apache2 2>/dev/null || systemctl reload nginx 2>/dev/null || true
CODE="$(curl -sk -o /dev/null -w '%{http_code}' --resolve "${ERP_DOMAIN}:443:127.0.0.1" "https://${ERP_DOMAIN}/up" || echo 000)"
[[ "${CODE}" == "200" ]] && ok "https://${ERP_DOMAIN}/up answers 200" || warn "https://${ERP_DOMAIN}/up answered ${CODE} – check the web configuration in Virtualmin."

cat <<EOF

=====================================================================
 ARAD ERP is installed:  https://${ERP_DOMAIN}
   Application:  ${APP_DIR}   (Linux user ${U})
   Updates:      as ${U}: bash ~/update-krokNN/apply.sh   (APP_DIR=${APP_DIR})
   Log:          ${LOG_FILE}
$( [[ -n "${ERP_BACKUP}" ]] && echo "   Data:         restored from $(basename "${ERP_BACKUP}") – log in with the old accounts." || echo "   Log in as:    ${ERP_ADMIN_EMAIL}" )
 Next:
   - if the DNS still points to the old server: change it, then get the SSL
     certificate in Virtualmin (Let's Encrypt);
   - Administration -> E-mail (SMTP) if the mail server changed;
   - Aster Data: change the address to https://${ERP_DOMAIN}/api/v1 (same token).
=====================================================================
EOF
