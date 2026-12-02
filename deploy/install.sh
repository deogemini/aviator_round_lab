#!/usr/bin/env bash
# Aviator Round Lab — first install on a provisioned server (run setup-server.sh first).
#
#   sudo bash deploy/install.sh lab.example.com you@example.com
#
# Creates the database and backend/.env (only if missing), installs dependencies, migrates,
# adds an Apache site, Supervisor programs and a cron entry, then requests a Let's Encrypt
# certificate. Running certbot means you accept the Let's Encrypt Subscriber Agreement.
# Safe to re-run: existing .env, database and keys are kept.
set -euo pipefail

if [[ $EUID -ne 0 ]]; then
    echo "Run as root: sudo bash $0 <domain> <email>" >&2
    exit 1
fi

DOMAIN="${1:-}"
EMAIL="${2:-}"
if [[ -z "$DOMAIN" || -z "$EMAIL" ]]; then
    echo "Usage: sudo bash $0 <domain> <email-for-lets-encrypt>" >&2
    exit 1
fi

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
BACKEND="$APP_DIR/backend"
OWNER="$(stat -c '%U' "$APP_DIR")"
PHP_VERSION="${PHP_VERSION:-8.3}"
PHP_FPM_SOCK="/run/php/php${PHP_VERSION}-fpm.sock"
DB_NAME="aviator_lab"
DB_USER="aviator_lab"
SITE="aviator-lab"

# The code owner runs Composer and edits .env; www-data (PHP-FPM, workers) runs the app.
# umask 002 keeps anything either creates in storage/ group-writable.
as_owner() { sudo -u "$OWNER" -H sh -c 'umask 002 && exec "$@"' sh "$@"; }
artisan() { sudo -u www-data sh -c 'umask 002 && exec php "$@"' sh "$BACKEND/artisan" "$@"; }

echo "==> App directory: $APP_DIR (owner: $OWNER)"
[[ -f "$BACKEND/artisan" ]] || { echo "backend/artisan not found under $APP_DIR" >&2; exit 1; }

php -r 'exit(version_compare(PHP_VERSION, "8.3.0", ">=") ? 0 : 1);' || { echo "PHP 8.3+ required." >&2; exit 1; }
for ext in pdo_pgsql bcmath mbstring xml curl; do
    php -m | grep -qi "^${ext}$" || { echo "Missing PHP extension: $ext (run setup-server.sh)" >&2; exit 1; }
done
[[ -S "$PHP_FPM_SOCK" ]] || { echo "PHP-FPM socket not found at $PHP_FPM_SOCK" >&2; exit 1; }

echo "==> Database"
db_password=""
if ! sudo -u postgres psql -tAc "SELECT 1 FROM pg_roles WHERE rolname='${DB_USER}'" | grep -q 1; then
    db_password="$(openssl rand -hex 24)"
    sudo -u postgres psql -v ON_ERROR_STOP=1 -c "CREATE ROLE ${DB_USER} LOGIN PASSWORD '${db_password}';"
fi
if ! sudo -u postgres psql -tAc "SELECT 1 FROM pg_database WHERE datname='${DB_NAME}'" | grep -q 1; then
    sudo -u postgres psql -v ON_ERROR_STOP=1 -c "CREATE DATABASE ${DB_NAME} OWNER ${DB_USER};"
fi

echo "==> backend/.env"
if [[ ! -f "$BACKEND/.env" ]]; then
    if [[ -z "$db_password" ]]; then
        echo "Database role ${DB_USER} already exists but backend/.env is missing." >&2
        echo "Create backend/.env from deploy/env.production.example with that role's password, then re-run." >&2
        exit 1
    fi
    sed -e "s#__DOMAIN__#${DOMAIN}#g" -e "s#__DB_PASSWORD__#${db_password}#g" \
        "$APP_DIR/deploy/env.production.example" > "$BACKEND/.env"
    echo "    created (database password generated and stored only in backend/.env)"
else
    echo "    kept existing file"
fi
chown "$OWNER:www-data" "$BACKEND/.env"
chmod 640 "$BACKEND/.env"

echo "==> File permissions"
chown -R "$OWNER:www-data" "$APP_DIR"
find "$BACKEND/storage" "$BACKEND/bootstrap/cache" -type d -exec chmod 2775 {} +
find "$BACKEND/storage" "$BACKEND/bootstrap/cache" -type f -exec chmod 664 {} +

echo "==> Composer dependencies"
as_owner composer install --working-dir="$BACKEND" --no-dev --optimize-autoloader --no-interaction --no-progress

echo "==> Keys, migrations and caches"
as_owner php "$BACKEND/artisan" lab:generate-reverb-keys   # writes .env, which www-data may only read
artisan migrate --force
artisan optimize
artisan storage:link >/dev/null 2>&1 || true

echo "==> Apache site"
a2enmod rewrite headers setenvif proxy proxy_fcgi proxy_http proxy_wstunnel >/dev/null
sed -e "s#__DOMAIN__#${DOMAIN}#g" -e "s#__APP_DIR__#${APP_DIR}#g" -e "s#__PHP_FPM_SOCK__#${PHP_FPM_SOCK}#g" \
    "$APP_DIR/deploy/apache/aviator-lab.conf" > "/etc/apache2/sites-available/${SITE}.conf"
a2ensite "$SITE" >/dev/null
apache2ctl configtest
systemctl reload apache2

echo "==> Supervisor (Reverb, queue worker, demo feed)"
sed -e "s#__APP_DIR__#${APP_DIR}#g" "$APP_DIR/deploy/supervisor/aviator-lab.conf" > /etc/supervisor/conf.d/aviator-lab.conf
supervisorctl reread
supervisorctl update
supervisorctl restart aviator-reverb aviator-queue aviator-demo || true

echo "==> Scheduler (cron)"
sed -e "s#__APP_DIR__#${APP_DIR}#g" "$APP_DIR/deploy/cron/aviator-lab" > /etc/cron.d/aviator-lab
chmod 644 /etc/cron.d/aviator-lab

BASE="https://${DOMAIN}"
CURL_EXTRA=()
if [[ "${LAB_SKIP_CERTBOT:-0}" == "1" ]]; then
    echo "==> HTTPS certificate skipped (LAB_SKIP_CERTBOT=1); testing over plain HTTP on this machine"
    BASE="http://127.0.0.1"
    CURL_EXTRA=(-H "Host: ${DOMAIN}")
else
    echo "==> HTTPS certificate (Let's Encrypt)"
    if certbot --apache -d "$DOMAIN" -m "$EMAIL" --agree-tos --no-eff-email --redirect --non-interactive; then
        systemctl reload apache2
    else
        echo "    certbot failed. Check that $DOMAIN points at this server and ports 80/443 are open, then run:" >&2
        echo "    sudo certbot --apache -d $DOMAIN -m $EMAIL --redirect" >&2
    fi
fi

echo "==> Smoke test"
sleep 3
code="$(curl -s -o /dev/null -w '%{http_code}' "${CURL_EXTRA[@]}" "${BASE}/up" || true)"
echo "    ${BASE}/up -> ${code:-no response} (200 expected)"
code="$(curl -s -o /dev/null -w '%{http_code}' "${CURL_EXTRA[@]}" -H 'Accept: application/json' "${BASE}/api/v1/platforms" || true)"
echo "    ${BASE}/api/v1/platforms without a token -> ${code:-no response} (401 expected)"
app_key="$(grep -E '^REVERB_APP_KEY=' "$BACKEND/.env" | cut -d= -f2-)"
code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 4 --http1.1 "${CURL_EXTRA[@]}" \
    -H 'Connection: Upgrade' -H 'Upgrade: websocket' -H 'Sec-WebSocket-Version: 13' \
    -H 'Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==' \
    "${BASE}/app/${app_key}?protocol=7&client=curl&version=1.0" || true)"
echo "    ${BASE}/app/… WebSocket handshake -> ${code:-no response} (101 expected)"
supervisorctl status aviator-reverb aviator-queue aviator-demo || true

echo
echo "Installed. In the app, set the server address to https://${DOMAIN} and create the first account"
echo "(it becomes the administrator). Then consider LAB_REGISTRATION_OPEN=false in backend/.env"
echo "followed by: sudo bash deploy/deploy.sh"
