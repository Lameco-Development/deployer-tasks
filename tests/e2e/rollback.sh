#!/usr/bin/env bash
# End-to-end check of the health journal, lameco:rollback and the production hold with a real `dep deploy` of the
# Craft recipe against localhost. The "server" is a directory; mariadb, php, composer and crontab are fakes on PATH,
# and the fake mariadb serves the DB state from a file that the fake `craft migrate/all` can change.
# Usage: bash tests/e2e/rollback.sh (after composer install)
set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
dep="$root/vendor/bin/dep"
tmp="$(mktemp -d)"
host="$tmp/host"
failed=0

check() { # description pass|stop expected-substring command...
  local description="$1" outcome="$2" expected="$3" output status
  shift 3
  output="$("$@" 2>&1)"
  status=$?
  if { [ "$outcome" = pass ] && [ "$status" -eq 0 ]; } || { [ "$outcome" = stop ] && [ "$status" -ne 0 ]; }; then
    if printf '%s' "$output" | grep -qF -- "$expected"; then
      echo "ok: $description"
      return
    fi
  fi
  echo "FAIL: $description (expected $outcome with [$expected], got exit $status)"
  printf '%s\n' "$output" | tail -n 8
  failed=1
}

assert() { # description test-arguments...
  local description="$1"
  shift
  if test "$@"; then
    echo "ok: $description"
  else
    echo "FAIL: $description"
    failed=1
  fi
}

last_field() { # field -> value of that field in lameco:journal:last
  "$dep" lameco:journal:last production 2>/dev/null | grep '^{' | php -r '
    $entry = json_decode(stream_get_contents(STDIN), true);
    $value = $entry[$argv[1]] ?? null;
    echo is_bool($value) ? ($value ? "true" : "false") : (is_scalar($value) ? $value : json_encode($value, JSON_UNESCAPED_SLASHES));
  ' "$1"
}

# Fakes.
mkdir -p "$tmp/bin"
cat > "$tmp/bin/mariadb" << SH
#!/usr/bin/env bash
cat "$tmp/dbstate"
SH
# Not on PATH: vendor/bin/dep itself runs on `php`.
cat > "$tmp/craft-php" << SH
#!/usr/bin/env bash
echo "\$*" >> "$tmp/php.log"
case "\$*" in
  *migrate/all*) if [ -f "$tmp/migrate-writes" ]; then printf 'migration\tcontent\t1\tm261209_000000_new\n' >> "$tmp/dbstate"; fi ;;
esac
SH
cat > "$tmp/bin/crontab" << SH
#!/usr/bin/env bash
if [ "\${1:-}" = "-l" ]; then cat "$tmp/crontab" 2>/dev/null; else cp "\$1" "$tmp/crontab"; fi
SH
chmod +x "$tmp/bin/"* "$tmp/craft-php"
export PATH="$tmp/bin:$PATH"
printf 'migration\tcraft\t300\tm241001_000000_x\ncraft\t5.0.0.20\nplugin\tformie\t2.1.0\nprojectconfig\tabc\n' > "$tmp/dbstate"

# The repository that deploy:update_code archives.
git init -q "$tmp/repo"
touch "$tmp/repo/craft"
git -C "$tmp/repo" add craft
git -C "$tmp/repo" -c user.name=e2e -c user.email=e2e@example.com commit -q -m init

mkdir -p "$host/shared" "$tmp/app"
mkdir -p "$host/shared/storage/logs"
printf '%s\n' '2026-12-09 13:59:00 [web.ERROR] [TypeError] TypeError: x in /h/releases/9/modules/A.php:3' > "$host/shared/storage/logs/web-2026-12-09.log"
printf 'CRAFT_DB_USER=craft\nCRAFT_DB_PASSWORD=secret\nCRAFT_DB_DATABASE=craft\n' > "$host/shared/.env"
cd "$tmp/app" || exit 1
cat > deploy.php << PHP
<?php
namespace Deployer;
require 'recipe/craftcms.php';
require '$root/src/tasks.php';
set('repository', '$tmp/repo');
set('writable_dirs', []);
set('bin/php', '$tmp/craft-php');
set('bin/composer', 'true');
set('bin/crontab', '$tmp/bin/crontab');
localhost('production')->set('deploy_path', '$host')->set('keep_releases', 1)
    ->set('lameco_restart_php', false)->set('lameco_restart_supervisor', false);
// No local checkout and nothing to build here; tests/e2e/verify-deploy-branch.sh covers the branch check.
task('lameco:verify_deploy_branch', function () {});
task('lameco:build_assets', function () {});
task('lameco:upload_assets', function () {});
PHP
touch craft # deployer-tasks detects the project type from this file

check "release 1 deploys" pass "successfully deployed" "$dep" deploy production
assert "the journal exists" -f "$host/.dep/journal"
assert "release 1 has no write" "$(last_field write)" = none
assert "release 1 records the log baseline" -n "$(last_field logs | grep -F 'TypeError @ releases/*/modules/A.php:3')"
check "release 2 deploys" pass "successfully deployed" "$dep" deploy production
assert "release 2 names release 1 as previous" "$(last_field previous_release)" = 1
assert "release 2 records the git revision" -n "$(last_field sha)"
assert "the rollback target survives keep_releases=1" -d "$host/releases/1"

check "rollback without rollback_from is refused" stop "rollback_from" "$dep" lameco:rollback production
check "rollback from a release that is not active is refused" stop "is not active" "$dep" lameco:rollback production -o rollback_from=1
assert "a refused rollback leaves no lock" ! -f "$host/.dep/deploy.lock"
check "rollback of a write-free deploy succeeds" pass "Rolled back to release 1" "$dep" lameco:rollback production -o rollback_from=2
assert "current points at release 1" "$host/current" -ef "$host/releases/1"
assert "release 2 is marked bad" -f "$host/releases/2/BAD_RELEASE"
assert "compiled templates were cleared" -n "$(grep 'clear-caches/compiled-templates' "$tmp/php.log")"
assert "the rollback is journaled" "$(last_field type)" = rollback
assert "the lock is released" ! -f "$host/.dep/deploy.lock"
check "a second rollback is refused" stop "refused" "$dep" lameco:rollback production -o rollback_from=1

touch "$tmp/migrate-writes"
check "release 3 deploys with a migration" pass "successfully deployed" "$dep" deploy production
rm "$tmp/migrate-writes"
assert "release 3 is a write" "$(last_field write)" = yes
check "rollback after a write is refused" stop "database write work" "$dep" lameco:rollback production -o rollback_from=3
assert "current still points at release 3" "$host/current" -ef "$host/releases/3"

check "the hold is set" pass "Production hold set" "$dep" lameco:hold:set production -o hold_reason="release 3 broke"
check "a normal deploy is refused under hold" stop "Production hold is set: release 3 broke" "$dep" deploy production
assert "the refused deploy created no release" ! -d "$host/releases/4"
assert "the refused deploy leaves no lock" ! -f "$host/.dep/deploy.lock"
check "a security deploy passes the hold" pass "successfully deployed" "$dep" deploy production -o lane=security
assert "the hold stays after a security deploy" -f "$host/shared/.dep/production-hold"
assert "release 4 is a security release" "$(last_field security)" = true
check "rollback of a security release is refused" stop "security fix" "$dep" lameco:rollback production -o rollback_from=4
check "an overridden deploy passes the hold" pass "successfully deployed" "$dep" deploy production -o override_hold=1
check "the hold is cleared" pass "Production hold cleared" "$dep" lameco:hold:clear production
check "rollback onto the security release itself succeeds" pass "Rolled back to release 4" "$dep" lameco:rollback production -o rollback_from=5

rm -rf "$tmp"
exit "$failed"
