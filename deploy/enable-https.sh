#!/usr/bin/env bash
# WGAD Flow: get a free Let's Encrypt certificate for the site, or move the site to another address. Run as root.
#
#   bash enable-https.sh <domain> [email]
#
# If Let's Encrypt refuses the VPS hostname (srvXXXX.hstgr.cloud), use the free sslip.io name of the VPS's IP
# address instead: for IP 203.0.113.5 that is 203-0-113-5.sslip.io. Later, a domain you buy works the same way
# (point its A record at the VPS IP first). The app's .env addresses are updated to match.
set -euo pipefail

DOMAIN="${1:-}"
EMAIL="${2:-}"
APP_DIR=/var/www/wgad
ENV_FILE="$APP_DIR/backend/.env"

if [[ $EUID -ne 0 ]]; then echo "Run this as root."; exit 1; fi
if [[ -z "$DOMAIN" ]]; then echo "Usage: bash enable-https.sh <domain> [email]"; exit 1; fi

echo "$DOMAIN" > /etc/wgad/domain

# Point Nginx at the new name (Certbot then adds the HTTPS server block and the HTTP -> HTTPS redirect).
sed -i -E "s/^(\s*server_name)\s+[^;]+;/\1 ${DOMAIN};/" /etc/nginx/sites-available/wgad
nginx -t && systemctl reload nginx

# The address must reach this server before Let's Encrypt can check it.
MY_IP="$(curl -4 -s https://api.ipify.org || true)"
DNS_IP="$(getent ahostsv4 "$DOMAIN" | awk 'NR==1 {print $1}' || true)"
if [[ -n "$MY_IP" && "$DNS_IP" != "$MY_IP" ]]; then
    echo "Warning: $DOMAIN points to '${DNS_IP:-nothing}', but this VPS is $MY_IP. The certificate will likely fail."
fi

if [[ -n "$EMAIL" ]]; then
    CONTACT=(-m "$EMAIL")
else
    CONTACT=(--register-unsafely-without-email)
fi

if certbot --nginx -d "$DOMAIN" --non-interactive --agree-tos "${CONTACT[@]}" --redirect; then
    echo "HTTPS is on: https://$DOMAIN (renews automatically)."
else
    echo
    echo "Let's Encrypt did not issue a certificate for $DOMAIN."
    if [[ -n "$MY_IP" ]]; then
        echo "Try the free sslip.io address of this VPS instead:"
        echo "    bash /var/www/wgad/deploy/enable-https.sh ${MY_IP//./-}.sslip.io $EMAIL"
    fi
    exit 1
fi

# Keep the app's addresses in step with the site address (sign-in cookies only work on that exact address).
if [[ -f "$ENV_FILE" ]]; then
    sed -i -E \
        -e "s#^APP_URL=.*#APP_URL=https://${DOMAIN}#" \
        -e "s#^FRONTEND_URL=.*#FRONTEND_URL=https://${DOMAIN}#" \
        -e "s#^SANCTUM_STATEFUL_DOMAINS=.*#SANCTUM_STATEFUL_DOMAINS=${DOMAIN}#" \
        "$ENV_FILE"
    sudo -u wgad php "$APP_DIR/backend/artisan" optimize >/dev/null
    supervisorctl restart 'wgad-worker:*' >/dev/null 2>&1 || true
    echo "App addresses updated to https://$DOMAIN"
fi
