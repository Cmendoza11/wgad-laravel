#!/usr/bin/env bash
# WGAD Flow: one-time setup of a fresh Hostinger VPS (Ubuntu 24.04), run as root.
#
#   bash setup-server.sh <domain> [email]
#
#   <domain>  the address people will open, e.g. srv123456.hstgr.cloud (the VPS's free hostname)
#   [email]   optional, for Let's Encrypt expiry notices. Passing it means you accept the Let's Encrypt terms.
#
# Installs Nginx, PHP 8.3-FPM (with OPcache), MySQL 8, Composer, Supervisor (queue worker), cron (scheduler),
# a firewall, and a free HTTPS certificate. Safe to run again: steps that are already done are skipped.
set -euo pipefail

DOMAIN="${1:-}"
EMAIL="${2:-}"
APP_USER=wgad
APP_DIR=/var/www/wgad
HERE="$(cd "$(dirname "$0")" && pwd)"

if [[ $EUID -ne 0 ]]; then echo "Run this as root (ssh root@your-vps-ip)."; exit 1; fi
if [[ -z "$DOMAIN" ]]; then echo "Usage: bash setup-server.sh <domain> [email]"; exit 1; fi
if ! grep -q '24.04' /etc/os-release; then echo "Warning: written for Ubuntu 24.04; continuing anyway."; fi

step() { printf '\n\033[1;32m==> %s\033[0m\n' "$*"; }

step "System packages"
export DEBIAN_FRONTEND=noninteractive
timedatectl set-timezone Asia/Manila || true
apt-get update -y
apt-get upgrade -y
apt-get install -y nginx mysql-server supervisor cron rsync unzip curl ufw fail2ban unattended-upgrades \
    certbot python3-certbot-nginx composer \
    php8.3-fpm php8.3-cli php8.3-mysql php8.3-mbstring php8.3-xml php8.3-zip php8.3-curl php8.3-bcmath \
    php8.3-intl php8.3-gd php8.3-opcache
dpkg-reconfigure -f noninteractive unattended-upgrades || true

step "Swap (helps Composer on a small VPS)"
if ! swapon --show | grep -q .; then
    fallocate -l 2G /swapfile && chmod 600 /swapfile && mkswap /swapfile && swapon /swapfile
    grep -q '/swapfile' /etc/fstab || echo '/swapfile none swap sw 0 0' >> /etc/fstab
fi

step "Firewall: only SSH, HTTP and HTTPS"
ufw allow OpenSSH
ufw allow 'Nginx Full'
ufw --force enable

step "App account and folder"
id "$APP_USER" &>/dev/null || useradd --system --create-home --home-dir /home/$APP_USER --shell /bin/bash "$APP_USER"
mkdir -p "$APP_DIR"
chown "$APP_USER":www-data "$APP_DIR"
chmod 750 "$APP_DIR"
mkdir -p /etc/wgad
chmod 700 /etc/wgad
echo "$DOMAIN" > /etc/wgad/domain

step "Database (MySQL): database wgad_laravel, account wgad"
if [[ ! -f /etc/wgad/db-password ]]; then
    openssl rand -base64 33 | tr -d '/+=\n' | cut -c1-32 > /etc/wgad/db-password
    chmod 600 /etc/wgad/db-password
fi
DB_PASS="$(cat /etc/wgad/db-password)"
mysql <<SQL
CREATE DATABASE IF NOT EXISTS wgad_laravel CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'wgad'@'localhost' IDENTIFIED BY '${DB_PASS}';
ALTER USER 'wgad'@'localhost' IDENTIFIED BY '${DB_PASS}';
GRANT ALL PRIVILEGES ON wgad_laravel.* TO 'wgad'@'localhost';
FLUSH PRIVILEGES;
SQL
# MySQL listens on localhost only (Ubuntu default); the firewall blocks 3306 as well.

step "PHP-FPM pool running as the app account"
install -m 644 "$HERE/php-fpm-wgad.conf" /etc/php/8.3/fpm/pool.d/wgad.conf
install -m 644 "$HERE/php-wgad.ini" /etc/php/8.3/fpm/conf.d/99-wgad.ini
install -m 644 "$HERE/php-wgad.ini" /etc/php/8.3/cli/conf.d/99-wgad.ini
sed -i 's/^opcache.validate_timestamps=0/opcache.validate_timestamps=1/' /etc/php/8.3/cli/conf.d/99-wgad.ini
systemctl enable --now php8.3-fpm
systemctl restart php8.3-fpm

step "Nginx site"
sed "s/__DOMAIN__/${DOMAIN}/g" "$HERE/nginx-wgad.conf" > /etc/nginx/sites-available/wgad
ln -sf /etc/nginx/sites-available/wgad /etc/nginx/sites-enabled/wgad
rm -f /etc/nginx/sites-enabled/default
sed -i 's/# server_tokens off;/server_tokens off;/' /etc/nginx/nginx.conf
nginx -t
systemctl enable --now nginx
systemctl reload nginx

step "Queue worker (Supervisor) and scheduler (cron)"
install -m 644 "$HERE/supervisor-wgad.conf" /etc/supervisor/conf.d/wgad.conf
install -m 644 "$HERE/cron-wgad" /etc/cron.d/wgad
install -m 750 "$HERE/backup.sh" /usr/local/bin/wgad-backup
systemctl enable --now supervisor cron
# The worker starts once the app is deployed (deploy.sh).

step "HTTPS certificate"
bash "$HERE/enable-https.sh" "$DOMAIN" "$EMAIL" || echo "HTTPS is not set up yet; see the message above."

touch /etc/wgad/setup-done
step "Server ready. Next: deploy the app (deploy.sh), which upload.ps1 runs for you."
