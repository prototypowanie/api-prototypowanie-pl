#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
PLESK_HOST="${PLESK_HOST:-plesk}"
VHOST_ROOT="${VHOST_ROOT:-/var/www/vhosts/prototypowanie.pl}"
HTTPDOCS_DIR="${VHOST_ROOT}/api.prototypowanie.pl"
ADMIN_HTTPDOCS_DIR="${VHOST_ROOT}/admin.prototypowanie.pl"
APP_LIB_DIR="${VHOST_ROOT}/api-prototypowanie-app/lib"
APP_CFG_DIR="${VHOST_ROOT}/api-prototypowanie-app/config"
PRIVATE_DIR="${VHOST_ROOT}/api-prototypowanie-private"
USER_OWNER="${USER_OWNER:-prototypowanie.pl_ymow6xy66gp:psacln}"
VHOST_OWNER="${VHOST_OWNER:-prototypowanie.pl_ymow6xy66gp:psaserv}"

RSYNC_OPTS=(-rlvz --no-owner --no-group --omit-dir-times --delete)

echo "=== 1. Ensuring Plesk api.prototypowanie.pl & admin.prototypowanie.pl directories exist ==="
ssh -o BatchMode=yes "${PLESK_HOST}" "mkdir -p ${APP_LIB_DIR} ${APP_CFG_DIR} ${HTTPDOCS_DIR} ${ADMIN_HTTPDOCS_DIR} ${PRIVATE_DIR} && chown ${USER_OWNER} ${PRIVATE_DIR} && chmod 700 ${PRIVATE_DIR}"

echo "=== 2. Syncing router libs & configs -> ${VHOST_ROOT}/api-prototypowanie-app/ ==="
rsync "${RSYNC_OPTS[@]}" "${ROOT_DIR}/app/lib/" "${PLESK_HOST}:${APP_LIB_DIR}/"
rsync "${RSYNC_OPTS[@]}" "${ROOT_DIR}/config/" "${PLESK_HOST}:${APP_CFG_DIR}/"

echo "=== 3. Syncing public API & admin controllers ==="
rsync "${RSYNC_OPTS[@]}" --exclude='.php-ini' --exclude='.php-version' --exclude='index.html' "${ROOT_DIR}/app/public/" "${PLESK_HOST}:${HTTPDOCS_DIR}/"
rsync "${RSYNC_OPTS[@]}" --exclude='.php-ini' --exclude='.php-version' --exclude='index.html' "${ROOT_DIR}/app/admin/" "${PLESK_HOST}:${ADMIN_HTTPDOCS_DIR}/"

echo "=== 4. Enforcing ownership & PHP syntax check ==="
ssh -o BatchMode=yes "${PLESK_HOST}" "
  rm -f ${HTTPDOCS_DIR}/index.html ${ADMIN_HTTPDOCS_DIR}/index.html
  chown ${VHOST_OWNER} ${HTTPDOCS_DIR} ${ADMIN_HTTPDOCS_DIR}
  chmod 750 ${HTTPDOCS_DIR} ${ADMIN_HTTPDOCS_DIR}
  chown -R ${USER_OWNER} ${VHOST_ROOT}/api-prototypowanie-app ${HTTPDOCS_DIR}/*.php ${ADMIN_HTTPDOCS_DIR}/*.php
  if [ -d ${HTTPDOCS_DIR}/client ]; then chown -R ${USER_OWNER} ${HTTPDOCS_DIR}/client; fi
  find ${VHOST_ROOT}/api-prototypowanie-app ${HTTPDOCS_DIR} ${ADMIN_HTTPDOCS_DIR} -type f ! -name '.php-*' -exec chmod 644 {} +
  find ${VHOST_ROOT}/api-prototypowanie-app ${HTTPDOCS_DIR} ${ADMIN_HTTPDOCS_DIR} -mindepth 1 -type d -exec chmod 755 {} +
  PHP_BIN=/opt/plesk/php/8.4/bin/php
  if [ ! -x \"\${PHP_BIN}\" ]; then PHP_BIN=/opt/plesk/php/8.3/bin/php; fi
  for f in ${APP_LIB_DIR}/*.php ${HTTPDOCS_DIR}/*.php ${ADMIN_HTTPDOCS_DIR}/*.php; do \"\${PHP_BIN}\" -l \"\$f\"; done
"

echo "=== 5. Checking DNS & endpoint status ==="
AUTH_IP="$(dig +short @apollo.ns.cloudflare.com A api.prototypowanie.pl | head -n 1 || true)"
if [ "${AUTH_IP}" = "217.160.250.222" ]; then
  curl -4 --resolve "api.prototypowanie.pl:443:217.160.250.222" --max-time 10 -sf "https://api.prototypowanie.pl/api.php?op=healthz"
  echo ""
  curl -4 --resolve "api.prototypowanie.pl:443:217.160.250.222" --max-time 10 -sf "https://api.prototypowanie.pl/api.php?op=company/providers" | python3 -c "import sys,json; d=json.load(sys.stdin); assert d['ok'] and len(d['providers'])>=5; print('company_providers:', [p['id'] for p in d['providers']])"
else
  echo "NOTICE: api.prototypowanie.pl lacks Cloudflare DNS A=217.160.250.222; verifying vhost via --resolve -k (Plesk default cert):"
  curl -4 -k --resolve "api.prototypowanie.pl:443:217.160.250.222" --max-time 10 -sf "https://api.prototypowanie.pl/api.php?op=healthz"
  echo ""
fi

ADMIN_IP="$(dig +short @apollo.ns.cloudflare.com A admin.prototypowanie.pl | head -n 1 || true)"
if [ "${ADMIN_IP}" = "217.160.250.222" ]; then
  curl -4 --resolve "admin.prototypowanie.pl:443:217.160.250.222" --max-time 10 -sf "https://admin.prototypowanie.pl/api.php?op=healthz"
  echo ""
  ADMIN_ROOT_CODE="$(curl -4 --resolve "admin.prototypowanie.pl:443:217.160.250.222" --max-time 10 -s -o /dev/null -w '%{http_code}' "https://admin.prototypowanie.pl/")"
  echo "admin_root_http=${ADMIN_ROOT_CODE}"
  test "${ADMIN_ROOT_CODE}" = "401"
else
  echo "NOTICE: admin.prototypowanie.pl lacks Cloudflare DNS A=217.160.250.222 yet (provision with ensure_plesk_domain_tls.py --apply)."
fi
echo "=== Published api.prototypowanie.pl & admin.prototypowanie.pl successfully ==="
