#!/usr/bin/env bash
# WGAD Flow: daily backup of the database and backend/storage/app (proposals, graded workbooks, reviewed files).
# Installed as /usr/local/bin/wgad-backup; run it by hand any time: sudo wgad-backup
# Copy /var/backups/wgad off the VPS now and then (e.g. scp to your laptop): a backup on the same server
# does not survive losing the server.
set -euo pipefail

DEST=/var/backups/wgad
KEEP_DAYS=14
STAMP="$(date +%Y%m%d-%H%M)"

mkdir -p "$DEST"
chmod 700 "$DEST"

mysqldump --single-transaction --routines --no-tablespaces wgad_laravel | gzip > "$DEST/db-$STAMP.sql.gz"
tar -czf "$DEST/files-$STAMP.tar.gz" -C /var/www/wgad/backend/storage app
chmod 600 "$DEST"/*-"$STAMP".*

find "$DEST" -type f -mtime +"$KEEP_DAYS" -delete
echo "$(date '+%F %T') backup ok: db-$STAMP.sql.gz files-$STAMP.tar.gz"
