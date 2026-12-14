#!/usr/bin/env bash
# Run ON THE SERVER after new code arrives (git pull, or automatically by bin/deploy.sh):
#   cd ~/clash-hub && git pull && bash bin/server-update.sh
# Safe to re-run: migrations apply once, the champion sync only adds/updates.
set -euo pipefail
cd "$(dirname "$0")/.."

mkdir -p storage/logs storage/backups storage/avatars
chmod 700 storage storage/logs storage/backups storage/avatars

if [ ! -f .env ]; then
  cp .env.example .env && chmod 600 .env
  echo
  echo "!! Created $(pwd)/.env from the example."
  echo "!! Edit it (nano .env): APP_URL, DB_* and PUSHER_*. Then run this script again."
  exit 0
fi
chmod 600 .env

php bin/migrate.php
php bin/sync-champions.php || echo "(champion sync failed: retry later from Settings)"
php bin/check-host.php || true
