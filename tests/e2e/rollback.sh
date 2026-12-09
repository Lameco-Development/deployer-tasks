#!/usr/bin/env bash
# End-to-end check of the journal, lameco:rollback and the production hold with real `dep deploy` runs of the Craft,
# Symfony and Laravel recipes against localhost. The "server" is a directory per project; php, composer, crontab,
# sudo and supervisorctl are fakes. The fake php prints what each framework prints for its migration step, as set
# in $dir/migrate-mode: none (default), applied, garbled or fail.
# Usage: bash tests/e2e/rollback.sh (after composer install). DEP=/path/to/dep runs it with another Deployer.
set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
dep="${DEP:-$root/vendor/bin/dep}"
tmp="$(mktemp -d)"
failed=0

check() { # description pass|stop expected-substring command...
  local description="$1" outcome="$2" expected="$3" status
  shift 3
  "$@" > "$tmp/last-output.log" 2>&1
  status=$?
  # grep reads a file, not a pipe: with pipefail, `printf | grep -q` fails on SIGPIPE when grep stops reading early.
  if { [ "$outcome" = pass ] && [ "$status" -eq 0 ]; } || { [ "$outcome" = stop ] && [ "$status" -ne 0 ]; }; then
    if grep -qF -- "$expected" "$tmp/last-output.log"; then
      echo "ok: $description"
      return
    fi
  fi
  echo "FAIL: $description (expected $outcome with [$expected], got exit $status)"
  tail -n 15 "$tmp/last-output.log"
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

# lameco:journal:last prints Deployer's task lines too; the line is the one that starts with `{`.
last_field() { # field -> that field of the last journal line
  "$dep" lameco:journal:last production 2>/dev/null | grep '^{' | php -r '
    $line = json_decode(stream_get_contents(STDIN), true);
    $value = $line[$argv[1]] ?? null;
    echo is_bool($value) ? ($value ? "true" : "false") : (is_scalar($value) ? $value : json_encode($value));
  ' "$1"
}

current() { basename "$(readlink "$host/current")"; }

setup() { # craftcms|symfony|laravel -> a project in $tmp/<type>; sets dir, host and the working directory
  local type="$1" recipe
  dir="$tmp/$type"
  host="$dir/host"
  mkdir -p "$dir/bin" "$dir/app" "$host/shared"
  cat > "$dir/php" << SH
#!/usr/bin/env bash
echo "\$*" >> "$dir/php.log"
mode="\$(cat "$dir/migrate-mode" 2>/dev/null || echo none)"
case "\$*" in
  *migrate/all*|*doctrine:migrations:migrate*|*artisan\ migrate*)
    if [ -f "$dir/hold-during-deploy" ]; then
      mkdir -p "$host/shared/.dep" && printf '{"reason":"set during deploy"}' > "$host/shared/.dep/production-hold"
    fi
    case "$type:\$mode" in
      *:fail) echo "Migration failed. The rest of the migrations are canceled." ; exit 1 ;;
      *:garbled) echo "Something unexpected happened" ;;
      craftcms:applied) printf 'Total 1 new Craft migration to be applied:\n\n1 migration was applied.\n\nMigrated up successfully.\n' ;;
      craftcms:none) echo "No new migrations found. Your system is up to date." ;;
      symfony:applied) echo " [OK] Successfully migrated to version: DoctrineMigrations\\Version20261209120000" ;;
      symfony:none) echo ' [OK] Already at the latest version ("DoctrineMigrations\\Version20261201000000")' ;;
      laravel:applied) printf '   INFO  Running migrations.\n\n  2026_12_09_000000_create_x_table ... DONE\n' ;;
      laravel:none) echo "   INFO  Nothing to migrate." ;;
    esac ;;
  *artisan\ --version*) echo "Laravel Framework 11.0.0" ;;
  *console\ --version*) echo "Symfony 7.2.0 (env: prod, debug: false)" ;;
esac
SH
  printf '#!/usr/bin/env bash\nif [ "${1:-}" = "-l" ]; then cat "%s/crontab" 2>/dev/null; else cp "$1" "%s/crontab"; fi\n' "$dir" "$dir" > "$dir/bin/crontab"
  printf '#!/usr/bin/env bash\necho "sudo $*" >> "%s/services.log"\n' "$dir" > "$dir/bin/sudo"
  printf '#!/usr/bin/env bash\necho "supervisorctl $*" >> "%s/services.log"\n' "$dir" > "$dir/bin/supervisorctl"
  chmod +x "$dir/php" "$dir/bin/"*
  export PATH="$dir/bin:$base_path"

  # The repository that deploy:update_code archives, with the file each recipe and the type detection look for.
  git init -q "$dir/repo"
  case "$type" in
    craftcms) recipe=craftcms; touch "$dir/repo/craft" "$dir/app/craft" ;;
    symfony) recipe=symfony; mkdir -p "$dir/repo/bin" "$dir/app/bin" "$dir/app/src"
      touch "$dir/repo/bin/console" "$dir/app/bin/console" "$dir/app/src/Kernel.php" ;;
    laravel) recipe=laravel; touch "$dir/repo/artisan" "$dir/app/artisan" ;;
  esac
  git -C "$dir/repo" add -A
  git -C "$dir/repo" -c user.name=e2e -c user.email=e2e@example.com commit -q -m init
  printf 'APP_ENV=prod\n' > "$host/shared/.env"

  cat > "$dir/app/deploy.php" << PHP
<?php
namespace Deployer;
require 'recipe/$recipe.php';
require '$root/src/tasks.php';
set('repository', '$dir/repo');
set('writable_dirs', []);
set('bin/php', '$dir/php');
set('bin/composer', 'true');
set('bin/crontab', '$dir/bin/crontab');
// A non-login shell, so the fakes on PATH win over /usr/bin (sudo).
localhost('production')->set('deploy_path', '$host')->set('keep_releases', 10)->set('shell', 'bash -s');
task('lameco:verify_deploy_branch', function () {});
task('lameco:build_assets', function () {});
task('lameco:upload_assets', function () {});
after('deploy:failed', 'deploy:unlock');
// A project's own cron job, added in a crontab:sync hook.
task('e2e:cron_hook', function () { run('touch $dir/project-cron-hook'); });
before('crontab:sync', 'e2e:cron_hook');
// Holds a deploy between its last hold check and the switch, for the overlap test.
task('e2e:pause_before_switch', function () {
    if (file_exists('$dir/pause-before-switch')) {
        touch('$dir/paused');
        for (\$i = 0; \$i < 600 && ! file_exists('$dir/resume'); \$i++) {
            usleep(100000);
        }
    }
});
after('lameco:hold:recheck', 'e2e:pause_before_switch');
PHP
  cd "$dir/app" || exit 1
}

migrate_mode() { printf '%s' "$1" > "$dir/migrate-mode"; }

common_cases() { # craftcms|symfony|laravel, with $aftercare: a command the rollback must run for that type
  local type="$1" aftercare="$2"
  setup "$type"
  echo "--- $type"
  check "$type: release 1 deploys" pass "successfully deployed" "$dep" deploy production
  check "$type: release 2 deploys" pass "successfully deployed" "$dep" deploy production
  assert "$type: release 2 is journaled without migrations" "$(last_field migrations)" = no
  assert "$type: release 2 has its revision" -n "$(last_field sha)"

  rm -f "$dir/php.log" "$dir/services.log" "$dir/project-cron-hook"
  check "$type: rollback without migrations succeeds" pass "Rolled back to release 1" "$dep" lameco:rollback production
  assert "$type: current points at release 1" "$(current)" = 1
  assert "$type: release 2 is marked bad" -f "$host/releases/2/BAD_RELEASE"
  assert "$type: aftercare ran $aftercare" -n "$(grep -F -- "$aftercare" "$dir/php.log" 2>/dev/null)"
  assert "$type: php-fpm was restarted" -n "$(grep -F 'sudo systemctl restart' "$dir/services.log" 2>/dev/null)"
  assert "$type: supervisor was restarted" -n "$(grep -F 'supervisorctl' "$dir/services.log" 2>/dev/null)"
  assert "$type: crontab:sync ran the project's own hook" -f "$dir/project-cron-hook"
  assert "$type: the rollback is journaled" "$(last_field event)" = rollback
  assert "$type: the rollback leaves no lock" ! -f "$host/.dep/deploy.lock"

  migrate_mode applied
  check "$type: release 3 deploys with migrations" pass "successfully deployed" "$dep" deploy production
  assert "$type: release 3 is journaled with migrations" "$(last_field migrations)" = yes
  check "$type: rollback after migrations is refused" stop "release 3 applied database migrations" "$dep" lameco:rollback production
  assert "$type: current still points at release 3" "$(current)" = 3
  assert "$type: the refused rollback leaves no lock" ! -f "$host/.dep/deploy.lock"
  migrate_mode none
}

base_path="$PATH"

common_cases symfony "bin/console cache:clear"
common_cases laravel "artisan optimize:clear"
common_cases craftcms "craft clear-caches/compiled-templates"
assert "craftcms: aftercare cleared the data caches" -n "$(grep -F 'clear-caches/data' "$dir/php.log")"

# --- Craft: unknown results.
check "release 4 deploys" pass "successfully deployed" "$dep" deploy production
migrate_mode garbled
check "release 5 deploys with unrecognised migration output" pass "successfully deployed" "$dep" deploy production
assert "release 5 is journaled as unknown" "$(last_field migrations)" = unknown
check "rollback after an unknown result is refused" stop "unknown whether the deploy of release 5" "$dep" lameco:rollback production
migrate_mode fail
check "release 6 fails in its migration step" stop "deploy:failed" "$dep" deploy production
assert "release 6 is journaled as failed" "$(last_field status)" = failed
assert "release 6 is journaled as unknown" "$(last_field migrations)" = unknown
migrate_mode none
check "release 7 deploys" pass "successfully deployed" "$dep" deploy production
check "release 8 deploys" pass "successfully deployed" "$dep" deploy production
mv "$host/.dep/journal" "$host/.dep/journal.bak"
check "rollback without a journal entry is refused" stop "release 8 is not in the journal" "$dep" lameco:rollback production
mv "$host/.dep/journal.bak" "$host/.dep/journal"
check "rollback across the failed attempt is refused" stop "deploy of release 6" "$dep" lameco:rollback production -o rollback_to=5
touch "$host/releases/7/BAD_RELEASE"
check "rollback onto a release marked BAD_RELEASE is refused" stop "marked BAD_RELEASE" "$dep" lameco:rollback production -o rollback_to=7
rm -f "$host/releases/7/BAD_RELEASE"
echo other-run > "$host/.dep/deploy.lock"
check "rollback while another run holds the lock is refused" stop "locked" "$dep" lameco:rollback production
assert "the other run's lock stays" "$(cat "$host/.dep/deploy.lock" 2>/dev/null)" = other-run
rm -f "$host/.dep/deploy.lock"

# --- Craft: security deploys.
check "release 9 is a security deploy" pass "successfully deployed" "$dep" deploy production -o lane=security
assert "release 9 is journaled as security" "$(last_field security)" = true
check "release 10 deploys" pass "successfully deployed" "$dep" deploy production
check "rollback onto the security release itself succeeds" pass "Rolled back to release 9" "$dep" lameco:rollback production
check "rollback past the security release is refused" stop "release 9 is a security deploy" "$dep" lameco:rollback production -o rollback_to=8
check "release 11 marks a security fix" pass "successfully deployed" "$dep" deploy production -o security_boundary=1
assert "security_boundary=1 is journaled as security" "$(last_field security)" = true

# --- Craft: the production hold.
check "the hold is set" pass "Production hold set" "$dep" lameco:hold:set production -o hold_reason="release 11 broke {{deploy_path}}"
check "a normal deploy is refused under hold" stop "Production hold is set: release 11 broke" "$dep" deploy production
assert "the refused deploy leaves no lock" ! -f "$host/.dep/deploy.lock"
check "a security deploy passes the hold" pass "successfully deployed" "$dep" deploy production -o lane=security
check "a revert deploy passes the hold" pass "successfully deployed" "$dep" deploy production -o lane=revert
check "an approved override passes the hold" pass "successfully deployed" "$dep" deploy production -o override_hold=1
assert "the hold stays" -f "$host/shared/.dep/production-hold"
check "the hold is cleared" pass "Production hold cleared" "$dep" lameco:hold:clear production

live="$(current)"
touch "$dir/hold-during-deploy"
check "a hold set during the deploy stops publication" stop "The release was not published" "$dep" deploy production
rm -f "$dir/hold-during-deploy"
assert "the live release is unchanged" "$(current)" = "$live"
assert "the stopped deploy leaves no lock" ! -f "$host/.dep/deploy.lock"
assert "the stopped deploy leaves no publication mutex" ! -e "$host/shared/.dep/production-hold.lock"
assert "the stopped deploy is journaled as failed" "$(last_field status)" = failed
check "that hold is cleared" pass "Production hold cleared" "$dep" lameco:hold:clear production

# Two processes: a hold set while a deploy is between its last hold check and the switch.
touch "$dir/pause-before-switch"
"$dep" deploy production > "$tmp/overlap-deploy.log" 2>&1 &
deploy_pid=$!
for _ in $(seq 1 600); do [ -f "$dir/paused" ] && break; sleep 0.1; done
assert "the deploy pauses between its hold check and the switch" -f "$dir/paused"
"$dep" lameco:hold:set production -o hold_reason="set during the switch" > "$tmp/overlap-hold.log" 2>&1 &
hold_pid=$!
sleep 4
assert "hold:set waits while the deploy holds the publication mutex" ! -f "$host/shared/.dep/production-hold"
touch "$dir/resume"
wait "$deploy_pid"
deploy_status=$?
wait "$hold_pid"
hold_status=$?
rm -f "$dir/pause-before-switch" "$dir/paused" "$dir/resume"
assert "the paused deploy publishes" "$deploy_status" -eq 0
assert "hold:set succeeds after the switch" "$hold_status" -eq 0
check "the next normal deploy is refused" stop "set during the switch" "$dep" deploy production
check "the overlap hold is cleared" pass "Production hold cleared" "$dep" lameco:hold:clear production

if [ "$failed" -eq 0 ]; then
  rm -rf "$tmp"
else
  echo "Output kept in $tmp"
fi
exit "$failed"
