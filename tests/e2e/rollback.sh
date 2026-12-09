#!/usr/bin/env bash
# End-to-end check of the health journal, lameco:rollback and the production hold with a real `dep deploy` of the
# Craft recipe against localhost. The "server" is a directory; the database is a SQLite file with Craft's own
# tables, read by the real host probe through CRAFT_DB_DSN; craft, composer and crontab are fakes, and the fake
# `craft migrate/all` writes a real migration row into that database.
# Usage: bash tests/e2e/rollback.sh (after composer install). DEP=/path/to/dep runs it with another Deployer.
set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
dep="${DEP:-$root/vendor/bin/dep}"
tmp="$(mktemp -d)"
host="$tmp/host"
db="$tmp/craft.sqlite"
secret="fake-secret-e2e-7Qw3"
failed=0

check() { # description pass|stop expected-substring command...
  local description="$1" outcome="$2" expected="$3" output status
  shift 3
  output="$("$@" 2>&1)"
  status=$?
  printf '%s\n' "$output" >> "$tmp/all-output.log"
  if { [ "$outcome" = pass ] && [ "$status" -eq 0 ]; } || { [ "$outcome" = stop ] && [ "$status" -ne 0 ]; }; then
    if printf '%s' "$output" | grep -qF -- "$expected"; then
      echo "ok: $description"
      return
    fi
  fi
  echo "FAIL: $description (expected $outcome with [$expected], got exit $status)"
  printf '%s\n' "$output" | tail -n 12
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

# lameco:journal:last prints Deployer's task lines too; the entry is the line that starts with `{`. Read once per
# journal change (refresh), since every dep run costs seconds.
refresh() { last_json="$("$dep" lameco:journal:last production 2>/dev/null | grep '^{')"; }

last_field() { # field -> value of that field in the entry read by the last refresh
  printf '%s' "$last_json" | php -r '
    $entry = json_decode(stream_get_contents(STDIN), true);
    $value = $entry[$argv[1]] ?? null;
    echo is_bool($value) ? ($value ? "true" : "false") : (is_scalar($value) ? $value : json_encode($value, JSON_UNESCAPED_SLASHES));
  ' "$1"
}

current() { basename "$(readlink "$host/current")"; }

sql() { php -r '$pdo = new PDO("sqlite:" . $argv[1]); $pdo->exec($argv[2]);' "$db" "$1"; }

# Craft's tables, as the host probe reads them.
sql "CREATE TABLE migrations (id INTEGER PRIMARY KEY, track TEXT, name TEXT);
  INSERT INTO migrations (track, name) VALUES ('craft', 'm241001_000000_x');
  CREATE TABLE info (id INTEGER PRIMARY KEY, schemaVersion TEXT);
  INSERT INTO info (schemaVersion) VALUES ('5.0.0.20');
  CREATE TABLE plugins (id INTEGER PRIMARY KEY, handle TEXT, schemaVersion TEXT);
  INSERT INTO plugins (handle, schemaVersion) VALUES ('formie', '2.1.0');
  CREATE TABLE projectconfig (path TEXT PRIMARY KEY, value TEXT);
  INSERT INTO projectconfig (path, value) VALUES ('system.name', 'Site');
  CREATE TABLE elements (id INTEGER PRIMARY KEY, dateUpdated TEXT);
  INSERT INTO elements (id, dateUpdated) VALUES (1, '2026-12-09 10:00:00');"

# Fakes. Not on PATH: vendor/bin/dep itself runs on `php`.
mkdir -p "$tmp/bin"
cat > "$tmp/craft-php" << SH
#!/usr/bin/env bash
case "\$*" in
  *lameco-host-probe.php*) exec php "\$@" ;;
esac
echo "\$*" >> "$tmp/php.log"
case "\$*" in
  *migrate/all*)
    if [ -f "$tmp/migrate-writes" ]; then
      php -r '\$p = new PDO("sqlite:$db"); \$p->exec("INSERT INTO migrations (track, name) VALUES (\"content\", \"m261209_" . uniqid() . "\")");'
    fi
    if [ -f "$tmp/hold-during-deploy" ]; then
      mkdir -p "$host/shared/.dep" && printf '{"reason":"set during deploy"}' > "$host/shared/.dep/production-hold"
    fi
    ;;
  *project-config/apply*) if [ -f "$tmp/fail-apply" ]; then echo "apply failed" >&2; exit 1; fi ;;
esac
SH
cat > "$tmp/bin/crontab" << SH
#!/usr/bin/env bash
if [ "\${1:-}" = "-l" ]; then cat "$tmp/crontab" 2>/dev/null; else cp "\$1" "$tmp/crontab"; fi
SH
chmod +x "$tmp/bin/"* "$tmp/craft-php"
export PATH="$tmp/bin:$PATH"

# The repository that deploy:update_code archives.
git init -q "$tmp/repo"
touch "$tmp/repo/craft"
git -C "$tmp/repo" add craft
git -C "$tmp/repo" -c user.name=e2e -c user.email=e2e@example.com commit -q -m init

mkdir -p "$host/shared/storage/logs" "$tmp/app"
printf '%s\n' '2026-12-09 13:59:00 [web.ERROR] [TypeError] TypeError: x for jan@example.com in /h/releases/9/modules/A.php:3' > "$host/shared/storage/logs/web-2026-12-09.log"
good_env="CRAFT_DB_DSN=sqlite:$db
CRAFT_DB_USER=craft
CRAFT_DB_PASSWORD=$secret
"
printf '%s' "$good_env" > "$host/shared/.env"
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
// A project that wants automatic rollback leaves craft:gc out of its deploy; E2E_WITH_GC=1 keeps the recipe's.
if (getenv('E2E_WITH_GC') !== '1') {
    task('deploy', ['deploy:prepare', 'deploy:vendors', 'craft:clear-caches/compiled-classes', 'craft:migrate/all',
        'craft:project-config/apply', 'craft:clear-caches/all', 'deploy:publish']);
}
after('deploy:failed', 'deploy:unlock');
// A project's own cron job, added in a crontab:sync hook (like the Feed Me job of celsian-website).
task('e2e:cron_hook', function () { run('touch $tmp/project-cron-hook'); });
before('crontab:sync', 'e2e:cron_hook');
task('e2e:after_symlink', function () {
    if (file_exists('$tmp/fail-after-symlink')) {
        throw new \RuntimeException('failed after the switch');
    }
});
after('deploy:symlink', 'e2e:after_symlink');
add('lameco_journal_allowed_tasks', ['e2e:*']);
PHP
touch craft # deployer-tasks detects the project type from this file

# --- Journal and secrets.
check "release 1 deploys verbosely" pass "successfully deployed" "$dep" deploy production -vvv
assert "the journal exists" -f "$host/.dep/journal"
refresh
assert "release 1, the first deploy, has no measured state before migrations" "$(last_field write)" = unknown
assert "release 1 records the log baseline" -n "$(last_field logs | grep -F 'TypeError @ releases/*/modules/A.php:3')"
assert "the log baseline holds no log text" -z "$(last_field logs | grep -F 'example.com')"
assert "release 1 measured the content watermark" -n "$(last_field db_after | grep -F '"content":{"count":1')"
check "release 2 deploys" pass "successfully deployed" "$dep" deploy production
refresh
assert "release 2 names release 1 as previous" "$(last_field previous_release)" = 1
assert "release 2 records the git revision" -n "$(last_field sha)"
assert "release 2 has no write" "$(last_field write)" = none
assert "the rollback target survives keep_releases=1" -d "$host/releases/1"

# --- Rollback refusals and the lock.
check "rollback without rollback_from is refused" stop "rollback_from" "$dep" lameco:rollback production
check "rollback from a release that is not active is refused" stop "is not active" "$dep" lameco:rollback production -o rollback_from=1
assert "a refused rollback leaves no lock" ! -f "$host/.dep/deploy.lock"
echo other-run > "$host/.dep/deploy.lock"
check "rollback while another run holds the lock is refused" stop "locked" "$dep" lameco:rollback production -o rollback_from=2
assert "the other run's lock stays" "$(cat "$host/.dep/deploy.lock" 2>/dev/null)" = other-run
rm -f "$host/.dep/deploy.lock"

# --- A write-free rollback, under hold.
check "the hold is set" pass "Production hold set" "$dep" lameco:hold:set production -o hold_reason="release 2 broke {{deploy_path}}"
assert "the hold mutex is released" ! -d "$host/shared/.dep/production-hold.lock"
rm -f "$tmp/project-cron-hook"
check "rollback of a write-free deploy succeeds under hold" pass "Rolled back to release 1" "$dep" lameco:rollback production -o rollback_from=2 -vvv
assert "current points at release 1" "$(current)" = 1
assert "release 2 is marked bad" -f "$host/releases/2/BAD_RELEASE"
assert "compiled templates were cleared" -n "$(grep 'clear-caches/compiled-templates' "$tmp/php.log")"
assert "crontab:sync ran the project's own hook" -f "$tmp/project-cron-hook"
refresh
assert "the rollback is journaled" "$(last_field type)" = rollback
assert "the lock is released" ! -f "$host/.dep/deploy.lock"
assert "the hold stays after a rollback" -f "$host/shared/.dep/production-hold"
check "the hold is cleared" pass "Production hold cleared" "$dep" lameco:hold:clear production
check "a second rollback is refused" stop "refused" "$dep" lameco:rollback production -o rollback_from=1

# --- Writes.
touch "$tmp/migrate-writes"
check "release 3 deploys with a migration" pass "successfully deployed" "$dep" deploy production
refresh
assert "release 3 is a write" "$(last_field write)" = yes
check "rollback after a write is refused" stop "database write work" "$dep" lameco:rollback production -o rollback_from=3
assert "current still points at release 3" "$(current)" = 3

touch "$tmp/fail-apply"
check "release 4 migrates and then fails before the switch" stop "apply failed" "$dep" deploy production
rm -f "$tmp/migrate-writes" "$tmp/fail-apply"
assert "release 3 stays live" "$(current)" = 3
refresh
assert "the failed attempt is journaled as failed" "$(last_field status)" = failed
check "release 5 deploys without writing" pass "successfully deployed" "$dep" deploy production
refresh
assert "release 5 has no write of its own" "$(last_field write)" = none
check "rollback over the failed migration attempt is refused" stop "release 3 never ran on it" "$dep" lameco:rollback production -o rollback_from="$(current)"

check "the next release deploys" pass "successfully deployed" "$dep" deploy production
sql "INSERT INTO elements (id, dateUpdated) VALUES (2, '2026-12-09 10:05:00')"
check "rollback after content was written since publication is refused" stop "content" "$dep" lameco:rollback production -o rollback_from="$(current)"

# --- Failures around the switch.
touch "$tmp/fail-after-symlink"
check "a deploy that fails after the switch" stop "failed after the switch" "$dep" deploy production
rm -f "$tmp/fail-after-symlink"
after_switch="$(current)"
refresh
assert "the failed release is live" "$(last_field release)" = "$after_switch"
assert "it is journaled as published and failed" "$(last_field published)/$(last_field status)" = true/failed
check "rollback of a deploy that failed after the switch is refused" stop "unknown write work" "$dep" lameco:rollback production -o rollback_from="$after_switch"

touch "$tmp/hold-during-deploy"
check "a hold set during the deploy stops publication" stop "The release was not published" "$dep" deploy production
rm -f "$tmp/hold-during-deploy"
assert "the live release is unchanged" "$(current)" = "$after_switch"
assert "the stopped deploy leaves no lock" ! -f "$host/.dep/deploy.lock"
refresh
assert "the stopped deploy is journaled as failed" "$(last_field status)" = failed
check "the hold set during the deploy is cleared" pass "Production hold cleared" "$dep" lameco:hold:clear production

# --- Rollback target marked bad, and a failing step after the switch.
check "a release deploys" pass "successfully deployed" "$dep" deploy production
target="$(current)"
check "the next release deploys" pass "successfully deployed" "$dep" deploy production
bad="$(current)"
touch "$host/releases/$target/BAD_RELEASE"
check "rollback onto a release marked BAD_RELEASE is refused" stop "BAD_RELEASE" "$dep" lameco:rollback production -o rollback_from="$bad"
rm -f "$host/releases/$target/BAD_RELEASE"
templates_before="$(grep -c 'clear-caches/compiled-templates' "$tmp/php.log")"
chmod a-w "$host/releases/$bad"
check "a failing step after the switch still recovers" stop "Rolled back to release $target, but" "$dep" lameco:rollback production -o rollback_from="$bad"
chmod u+w "$host/releases/$bad"
assert "current points at the target" "$(current)" = "$target"
assert "caches were cleared after the failing step" "$(grep -c 'clear-caches/compiled-templates' "$tmp/php.log")" -gt "$templates_before"
refresh
assert "the partial rollback is journaled" "$(last_field type)" = rollback
assert "the partial rollback leaves no lock" ! -f "$host/.dep/deploy.lock"

# --- Hold and security boundaries.
check "the hold is set again" pass "Production hold set" "$dep" lameco:hold:set production -o hold_reason="broke again"
check "a normal deploy is refused under hold" stop "Production hold is set: broke again" "$dep" deploy production
assert "the refused deploy leaves no lock" ! -f "$host/.dep/deploy.lock"
check "a security deploy passes the hold" pass "successfully deployed" "$dep" deploy production -o lane=security
assert "the hold stays after a security deploy" -f "$host/shared/.dep/production-hold"
refresh
assert "the security deploy is a security boundary" "$(last_field security)" = true
check "rollback of a security release is refused" stop "security fix" "$dep" lameco:rollback production -o rollback_from="$(current)"
check "a route-W release with a security fix stays held" stop "Production hold is set" "$dep" deploy production -o security_boundary=1
check "an overridden route-W security release passes" pass "successfully deployed" "$dep" deploy production -o override_hold=1 -o security_boundary=1
boundary="$(current)"
refresh
assert "it is journaled as a security boundary" "$(last_field security)" = true
check "the hold is cleared" pass "Production hold cleared" "$dep" lameco:hold:clear production
check "a normal release deploys" pass "successfully deployed" "$dep" deploy production
check "rollback onto the security release itself succeeds" pass "Rolled back to release $boundary" "$dep" lameco:rollback production -o rollback_from="$(current)"

# --- An unreachable database and the recipe's craft:gc.
printf 'CRAFT_DB_DSN="mysql:host=127.0.0.1;port=1;dbname=craft"\nCRAFT_DB_USER=craft\nCRAFT_DB_PASSWORD=%s\n' "$secret" > "$host/shared/.env"
check "a deploy with an unreachable database still succeeds" pass "DB state not measured: connection failed" "$dep" deploy production -vvv
refresh
assert "its write work is unknown" "$(last_field write)" = unknown
printf '%s' "$good_env" > "$host/shared/.env"
check "a deploy with the recipe's craft:gc succeeds" pass "successfully deployed" env E2E_WITH_GC=1 "$dep" deploy production
refresh
assert "craft:gc makes its write work unknown" -n "$(last_field write_reasons | grep -F 'craft:gc')"

assert "the DB password never appears in any output" -z "$(grep -F "$secret" "$tmp/all-output.log")"

chmod -R u+w "$tmp" 2>/dev/null
rm -rf "$tmp"
exit "$failed"
