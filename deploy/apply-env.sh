#!/usr/bin/env bash
# WGAD Flow: apply changes made to /var/www/wgad/backend/.env (Gemini key, mail settings, ...). Run as root:
#
#   nano /var/www/wgad/backend/.env      # edit, then Ctrl+O Enter to save, Ctrl+X to close
#   bash /var/www/wgad/deploy/apply-env.sh
set -euo pipefail
B=/var/www/wgad/backend

if [[ $EUID -ne 0 ]]; then echo "Run this as root."; exit 1; fi
chown wgad:wgad "$B/.env"
chmod 600 "$B/.env"
sudo -u wgad -H php "$B/artisan" optimize
systemctl reload php8.3-fpm
supervisorctl restart 'wgad-worker:*'
echo "Settings applied."
