#!/usr/bin/env bash
# Aviator Round Lab — deploy an update (after install.sh has run once).
#
#   sudo bash deploy/deploy.sh            # pulls from git if this is a git checkout
#   sudo bash deploy/deploy.sh --no-pull  # code was copied another way (rsync/scp)
#
# Briefly puts the API into maintenance mode, installs dependencies, migrates, rebuilds caches and
# restarts the workers. Data and backend/.env are never touched.
set -euo pipefail

if [[ $EUID -ne 0 ]]; then
    echo "Run as root: sudo bash $0" >&2
    exit 1
fi

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
BACKEND="$APP_DIR/backend"
OWNER="$(stat -c '%U' "$APP_DIR")"
PHP_VERSION="${PHP_VERSION:-8.3}"
PULL=1
[[ "${1:-}" == "--no-pull" ]] && PULL=0

as_owner() { sudo -u "$OWNER" -H sh -c 'umask 002 && exec "$@"' sh "$@"; }
artisan() { sudo -u www-data sh -c 'umask 002 && exec php "$@"' sh "$BACKEND/artisan" "$@"; }

[[ -f "$BACKEND/.env" ]] || { echo "backend/.env missing — run install.sh first." >&2; exit 1; }

if [[ $PULL -eq 1 && -d "$APP_DIR/.git" ]]; then
    echo "==> git pull"
    as_owner git -C "$APP_DIR" pull --ff-only
fi

echo "==> Maintenance mode on"
artisan down --retry=15 || true
trap 'artisan up >/dev/null 2>&1 || true' EXIT

echo "==> Permissions"
chown -R "$OWNER:www-data" "$APP_DIR"
find "$BACKEND/storage" "$BACKEND/bootstrap/cache" -type d -exec chmod 2775 {} +

echo "==> Dependencies"
as_owner composer install --working-dir="$BACKEND" --no-dev --optimize-autoloader --no-interaction --no-progress

echo "==> Migrations and caches"
artisan migrate --force
artisan optimize:clear >/dev/null
artisan optimize

echo "==> Restart workers"
artisan queue:restart
supervisorctl restart aviator-reverb aviator-demo || true
systemctl reload "php${PHP_VERSION}-fpm"

echo "==> Maintenance mode off"
artisan up
trap - EXIT

supervisorctl status aviator-reverb aviator-queue aviator-demo || true
echo "Deployed."
