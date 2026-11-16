#!/usr/bin/env bash
# WGAD Flow: install one release on Hostinger web hosting. The deploy workflow (.github/workflows/deploy.yml) uploads
# the built app and runs this over SSH; it is never run by hand.
#
#   bash release.sh <release-id> <domain>
#
# Layout in the hosting account's home folder:
#   ~/wgad/releases/<id>/   one folder per deploy (the last 3 are kept, so a bad deploy can be undone)
#   ~/wgad/current          link to the live release
#   ~/wgad/shared/          kept between deploys: .env, storage/ (uploaded proposals, graded files, logs), app keys
#   ~/domains/<domain>/public_html  -> ~/wgad/current/public   (only the public folder is reachable from the web)
set -euo pipefail
umask 027

RELEASE_ID="${1:?release id}"
DOMAIN="${2:?domain}"
APP="$HOME/wgad"
INCOMING="$APP/incoming"
SHARED="$APP/shared"
RELEASE="$APP/releases/$RELEASE_ID"
DOCROOT="$HOME/domains/$DOMAIN/public_html"

step() { printf '\n==> %s\n' "$*"; }

# PHP 8.2+ for the command line (on Hostinger, plain `php` may be another version than the website's).
find_php() {
    for candidate in /opt/alt/php83/usr/bin/php /opt/alt/php84/usr/bin/php /usr/bin/php8.3 /usr/bin/php8.4 php8.3 php83 php; do
        if command -v "$candidate" >/dev/null 2>&1 && "$candidate" -r 'exit(version_compare(PHP_VERSION, "8.2", ">=") ? 0 : 1);' 2>/dev/null; then
            echo "$candidate"
            return 0
        fi
    done
    return 1
}
PHP="$(find_php)" || { echo "No PHP 8.2+ found. In hPanel > Advanced > PHP Configuration choose PHP 8.3."; exit 1; }
echo "PHP: $PHP ($("$PHP" -r 'echo PHP_VERSION;'))"

step "Shared folders"
mkdir -p "$SHARED"/storage/app/private "$SHARED"/storage/app/public "$SHARED"/storage/framework/cache/data \
    "$SHARED"/storage/framework/sessions "$SHARED"/storage/framework/views "$SHARED"/storage/logs "$APP/releases"

# Generated once, kept forever: changing APP_KEY would sign everyone out and make encrypted data unreadable.
if [[ ! -f "$SHARED/app-keys" ]]; then
    {
        echo "APP_KEY=base64:$(head -c 32 /dev/urandom | base64 | tr -d '\n')"
        echo "JWT_SECRET=$(head -c 48 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 64)"
    } > "$SHARED/app-keys"
    chmod 600 "$SHARED/app-keys"
fi

step "Unpacking release $RELEASE_ID"
rm -rf "$RELEASE"
mkdir -p "$RELEASE"
tar -xzf "$INCOMING/release.tar.gz" -C "$RELEASE"
rm -rf "$RELEASE/storage"
# The web server runs as another user: it may pass through the folders above public/ (711: no listing) and read
# public/. Source code, vendor, .env and storage stay private to this account (PHP itself runs as this account).
chmod 711 "$APP" "$APP/releases" "$RELEASE"
chmod -R u=rwX,go=rX "$RELEASE/public"
ln -s "$SHARED/storage" "$RELEASE/storage"
mkdir -p "$RELEASE/bootstrap/cache"

# .env: the rendered settings from GitHub secrets + the kept keys.
{
    grep -v -E '^(APP_KEY|JWT_SECRET)=' "$INCOMING/env.next"
    cat "$SHARED/app-keys"
} > "$SHARED/.env"
chmod 600 "$SHARED/.env"
rm -f "$INCOMING/env.next"
ln -s "$SHARED/.env" "$RELEASE/.env"

cd "$RELEASE"
LIVE_BEFORE="$(readlink "$APP/current" 2>/dev/null || true)"
if [[ -n "$LIVE_BEFORE" ]]; then
    "$PHP" "$APP/current/artisan" down --retry=15 >/dev/null 2>&1 || true
fi
# If anything below fails, the previous release stays live.
trap '[[ -n "$LIVE_BEFORE" ]] && "$PHP" "$LIVE_BEFORE/artisan" up >/dev/null 2>&1; echo "Deploy failed; the previous release is still live."' ERR

step "Database"
"$PHP" artisan migrate --force
if [[ ! -f "$SHARED/installed" ]]; then
    "$PHP" artisan db:seed --force
    # The seeded accounts' passwords are public in the source code: replace them with random ones that must be
    # changed at the first sign-in. Read them once over SSH:  cat ~/wgad/shared/initial-accounts.txt
    "$PHP" "$INCOMING/initial-accounts.php" "$RELEASE" > "$SHARED/initial-accounts.txt"
    chmod 600 "$SHARED/initial-accounts.txt"
    touch "$SHARED/installed"
fi

step "Caching configuration, routes and views"
"$PHP" artisan optimize

step "Going live"
ln -sfn "$RELEASE" "$APP/current.next"
mv -Tf "$APP/current.next" "$APP/current"

# The website's folder points at the app's public folder. Hostinger's default public_html is kept as a backup.
if [[ ! -L "$DOCROOT" ]]; then
    if [[ -e "$DOCROOT" ]]; then
        mv "$DOCROOT" "$DOCROOT.bak-$(date +%Y%m%d%H%M%S)"
    fi
    mkdir -p "$(dirname "$DOCROOT")"
    ln -s "$APP/current/public" "$DOCROOT"
    echo "public_html now points at the app (old folder kept as public_html.bak-*)."
fi

"$PHP" artisan up >/dev/null 2>&1 || true
"$PHP" artisan queue:restart
trap - ERR

step "Cleaning up old releases (keeping 3)"
cd "$APP/releases"
ls -1t | tail -n +4 | xargs -r rm -rf
rm -f "$INCOMING/release.tar.gz"

step "Checking the site"
CODE="$(curl -s -o /dev/null -w '%{http_code}' "https://$DOMAIN/up" || true)"
echo "https://$DOMAIN/up answered HTTP ${CODE:-nothing}"

cat <<EOF

Cron job (hPanel > Advanced > Cron Jobs, once, "every minute"), needed for the WGAD Assistant and e-mails:
    $PHP $APP/current/artisan schedule:run
EOF
[[ "$CODE" == "200" ]]
