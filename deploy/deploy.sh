#!/usr/bin/env bash
# WGAD Flow: install or update the app on the VPS, run as root. upload.ps1 (on your laptop) uploads a release and
# runs this for you; by hand:
#
#   bash deploy.sh /tmp/wgad-release
#
# The release folder holds backend/ (with the built React app in backend/public/spa) and deploy/.
# Kept between updates: backend/.env, backend/storage (uploaded proposals, graded files, logs) and the database.
set -euo pipefail

SRC="${1:-$(cd "$(dirname "$0")/.." && pwd)}"
APP_DIR=/var/www/wgad
B="$APP_DIR/backend"

step() { printf '\n\033[1;32m==> %s\033[0m\n' "$*"; }
as_app() { sudo -u wgad -H "$@"; }

if [[ $EUID -ne 0 ]]; then echo "Run this as root."; exit 1; fi
if [[ ! -f /etc/wgad/setup-done ]]; then
    echo "The server is not set up yet. Run first:  bash $SRC/deploy/setup-server.sh <domain> [email]"
    exit 1
fi
if [[ ! -f "$SRC/backend/artisan" || ! -f "$SRC/backend/public/spa/index.html" ]]; then
    echo "$SRC is not a WGAD release (backend/artisan or the built app backend/public/spa is missing)."
    exit 1
fi
DOMAIN="$(cat /etc/wgad/domain)"
# First install until the database is seeded (so a failed first run is simply run again).
FIRST_INSTALL=0
[[ -f /etc/wgad/installed ]] || FIRST_INSTALL=1

if [[ $FIRST_INSTALL -eq 0 ]]; then
    step "Maintenance mode on"
    as_app php "$B/artisan" down --retry=15 || true
    # Whatever happens next, the site comes back up.
    trap 'as_app php "$B/artisan" up >/dev/null 2>&1 || true' EXIT
fi

step "Copying the new code"
rsync -a --delete \
    --exclude=/backend/.env \
    --exclude=/backend/storage/ \
    --exclude=/backend/vendor/ \
    --exclude=/backend/bootstrap/cache/ \
    "$SRC"/ "$APP_DIR"/
mkdir -p "$B"/storage/app/private "$B"/storage/app/public "$B"/storage/framework/cache/data \
    "$B"/storage/framework/sessions "$B"/storage/framework/views "$B"/storage/logs "$B"/bootstrap/cache
chown -R wgad:www-data "$APP_DIR"

if [[ ! -f "$B/.env" ]]; then
    step "Creating the production .env"
    sed -e "s/__DOMAIN__/${DOMAIN}/g" -e "s/__DB_PASSWORD__/$(cat /etc/wgad/db-password)/" \
        "$APP_DIR/deploy/env.production.example" > "$B/.env"
    chown wgad:wgad "$B/.env"
    chmod 600 "$B/.env"
fi

step "PHP packages (Composer)"
as_app composer install --working-dir="$B" --no-dev --optimize-autoloader --no-interaction --no-progress

grep -q '^APP_KEY=.\+' "$B/.env" || as_app php "$B/artisan" key:generate --force
grep -q '^JWT_SECRET=.\+' "$B/.env" || as_app php "$B/artisan" jwt:secret --force

step "Database"
as_app php "$B/artisan" migrate --force
if [[ $FIRST_INSTALL -eq 1 ]]; then
    as_app php "$B/artisan" db:seed --force
    as_app php "$APP_DIR/deploy/initial-accounts.php" "$B" > /root/wgad-initial-accounts.txt
    chmod 600 /root/wgad-initial-accounts.txt
    touch /etc/wgad/installed
fi

step "File permissions (only the app account can read .env and the proposals)"
find "$APP_DIR" -type d -exec chmod 750 {} +
find "$APP_DIR" -type f -exec chmod 640 {} +
chmod 600 "$B/.env"
chmod -R u+rwX,g-w,o-rwx "$B/storage" "$B/bootstrap/cache"

step "Caching configuration, routes and views"
as_app php "$B/artisan" optimize

step "Restarting PHP and the queue worker"
systemctl reload php8.3-fpm
supervisorctl reread >/dev/null
supervisorctl update >/dev/null
supervisorctl restart 'wgad-worker:*' >/dev/null 2>&1 || supervisorctl start 'wgad-worker:*' || true

if [[ $FIRST_INSTALL -eq 0 ]]; then
    as_app php "$B/artisan" up
    trap - EXIT
fi

step "Checking the site"
CODE="$(curl -s -o /dev/null -w '%{http_code}' "https://${DOMAIN}/" || true)"
if [[ "$CODE" == "200" ]]; then
    echo "OK: https://${DOMAIN} answers (HTTP 200)."
else
    echo "https://${DOMAIN} answered '${CODE:-no response}'. If HTTPS is not set up yet: bash $APP_DIR/deploy/enable-https.sh <domain> [email]"
    echo "App log: tail -n 50 $B/storage/logs/laravel-$(date +%F).log"
fi
supervisorctl status 'wgad-worker:*' || true

if [[ $FIRST_INSTALL -eq 1 ]]; then
    echo
    echo "First install done. The three starting accounts have new random passwords (changed at the first sign-in):"
    echo "    cat /root/wgad-initial-accounts.txt"
    echo "Then add your Gemini key to $B/.env (WGAD_AI_API_KEY=...) and run:  bash $APP_DIR/deploy/apply-env.sh"
fi
