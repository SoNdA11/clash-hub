#!/usr/bin/env bash
# Runs every test suite against the local Docker stack (docker compose up -d first).
#   tests/run.sh                 all suites + CLI checks
#   tests/run.sh security        one suite (api | security | permissions | concurrency | persistence | avatars | realtime | cli | browser)
#
# The suites create users and data: use a disposable/local database, never production.
# Against another instance (e.g. staging), run a suite directly:
#   php tests/security_test.php https://staging.example <admin-user> <admin-password>
set -uo pipefail
cd "$(dirname "$0")/.."

BASE="${BASE_URL:-http://localhost:8080}"
# Credentials of a LOCAL test admin, from the environment (never stored in the repo):
#   ADMIN_USER=me ADMIN_PASS='my-local-password' tests/run.sh
ADMIN_USER="${ADMIN_USER:?Set ADMIN_USER and ADMIN_PASS (a local test admin)}"
ADMIN_PASS="${ADMIN_PASS:?Set ADMIN_USER and ADMIN_PASS (a local test admin)}"
ONLY="${1:-all}"
dc() { docker compose exec -T "$@"; }

# The suites deliberately fail logins (throttling tests). Failures are counted per IP for 15 minutes,
# so clear them between suites or the admin login itself gets throttled on the next run.
reset_throttle() { dc db mariadb -uclashhub -pclashhub clashhub -e "DELETE FROM login_attempts" >/dev/null 2>&1; }

failed=()
suite() { # name, command...
  local name=$1; shift
  [[ "$ONLY" != all && "$ONLY" != "$name" ]] && return
  printf '\n\033[1m== %s ==\033[0m\n' "$name"
  reset_throttle
  "$@" || failed+=("$name")
}

cli_checks() {
  local ok=0
  echo "Migrations from scratch (empty database)"
  dc db mariadb -uroot -proot -e "DROP DATABASE IF EXISTS clashhub_schema_check; CREATE DATABASE clashhub_schema_check CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;" >/dev/null
  local env=(-e DB_NAME=clashhub_schema_check -e DB_USER=root -e DB_PASS=root)
  if dc "${env[@]}" app php bin/migrate.php >/dev/null && dc "${env[@]}" app php bin/migrate.php | grep -q 'Nothing to migrate'; then
    echo "  ✓ all migrations apply to an empty database, and a second run changes nothing"
  else
    echo "  ✗ migrations failed on an empty database"; ok=1
  fi
  local pending
  pending=$(dc "${env[@]}" app php bin/migrate.php --status | grep -c '^\[ \]')
  [[ "$pending" == 0 ]] && echo "  ✓ no pending migrations after migrate" || { echo "  ✗ $pending pending"; ok=1; }
  dc db mariadb -uroot -proot -e "DROP DATABASE clashhub_schema_check" >/dev/null

  echo "Backup"
  if dc app php bin/backup.php | grep -q 'Backup written' && dc app sh -c 'f=$(ls -t storage/backups/clash-hub-*.json | head -1); php -r "\$d=json_decode(file_get_contents(\"$f\"),true); exit(isset(\$d[\"compositions\"],\$d[\"users\"]) && !str_contains(json_encode(\$d),\"password_hash\") ? 0 : 1);" && [ "$(stat -c %a "$f")" = 600 ]'; then
    echo "  ✓ backup writes a readable JSON export (no password hashes, file mode 600)"
  else
    echo "  ✗ backup failed"; ok=1
  fi
  return $ok
}

suite api          php tests/api_test.php "$BASE" "$ADMIN_USER" "$ADMIN_PASS"
suite security     php tests/security_test.php "$BASE" "$ADMIN_USER" "$ADMIN_PASS"
suite permissions  php tests/permissions_test.php "$BASE" "$ADMIN_USER" "$ADMIN_PASS"
suite concurrency  php tests/concurrency_test.php "$BASE" "$ADMIN_USER" "$ADMIN_PASS"
suite persistence  php tests/persistence_test.php "$BASE" "$ADMIN_USER" "$ADMIN_PASS"
suite avatars      php tests/avatar_test.php "$BASE" "$ADMIN_USER" "$ADMIN_PASS"
suite realtime     php tests/realtime_signing_test.php
suite cli          cli_checks
# Browser tests need Node + Playwright (cd tests/browser && npm install && npx playwright install chromium).
if [[ "$ONLY" == browser || ( "$ONLY" == all && -d tests/browser/node_modules ) ]]; then
  ONLY_SAVED=$ONLY; ONLY=browser
  suite browser      bash -c 'cd tests/browser && BASE_URL="$0" ADMIN_USER="$1" ADMIN_PASS="$2" npm test --silent' "$BASE" "$ADMIN_USER" "$ADMIN_PASS"
  ONLY=$ONLY_SAVED
elif [[ "$ONLY" == all ]]; then
  echo; echo "(browser tests skipped: run 'npm install' in tests/browser to enable them)"
fi
reset_throttle

echo
if ((${#failed[@]})); then
  printf '\033[31mFailed suites: %s\033[0m\n' "${failed[*]}"
  exit 1
fi
printf '\033[32mAll suites passed.\033[0m\n'
