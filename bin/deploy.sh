#!/usr/bin/env bash
# Deploys Clash Hub to alwaysdata over SSH by uploading your local copy. Run from YOUR machine:
# (Alternative: git clone/pull from GitHub on the server, see docs/DEPLOYMENT.md.)
#   bin/deploy.sh <alwaysdata-account>        e.g.  bin/deploy.sh clashhub
# SSH asks for your password (or uses your SSH key). No secret is stored in this repo.
# First run creates ~/clash-hub/.env on the server from .env.example: edit it, then run again.
set -euo pipefail

ACCOUNT="${1:?Usage: bin/deploy.sh <alwaysdata-account>}"
HOST="${DEPLOY_HOST:-ssh-$ACCOUNT.alwaysdata.net}"
REMOTE_DIR="${REMOTE_DIR:-clash-hub}"
cd "$(dirname "$0")/.."

SOCK="$(mktemp -u "${TMPDIR:-/tmp}/clashhub-ssh-XXXXXX")"
SSH=(ssh -o ControlMaster=auto -o ControlPath="$SOCK" -o ControlPersist=120 "$ACCOUNT@$HOST")
trap 'ssh -o ControlPath="$SOCK" -O exit "$ACCOUNT@$HOST" 2>/dev/null || true' EXIT

echo "→ Running local checks"
php tests/realtime_signing_test.php >/dev/null

echo "→ Uploading to $ACCOUNT@$HOST:~/$REMOTE_DIR"
tar czf - \
  --exclude='storage/logs/*' --exclude='storage/backups/*' \
  public src config database bin storage docs README.md .env.example \
  | "${SSH[@]}" "mkdir -p '$REMOTE_DIR' && tar xzf - -C '$REMOTE_DIR'"

"${SSH[@]}" "cd '$REMOTE_DIR' && bash bin/server-update.sh"
echo "✓ Deploy finished"
