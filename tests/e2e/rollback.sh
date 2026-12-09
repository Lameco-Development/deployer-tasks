#!/usr/bin/env bash
# End-to-end check of the journal, lameco:rollback and the production hold with real `dep deploy` runs of the Craft,
# Symfony and Laravel recipes against localhost. The "server" is a directory per project; php, composer, crontab,
# sudo and supervisorctl are fakes. Migrations are migration files committed to the project's repository
# (add_migration); the fake php only fails the migration command when $dir/migrate-mode says "fail". Symfony and
# Laravel deploy over a fake ssh (it runs the command in bash on this machine, with HOME set to the project
# directory) to '~/host', a path the remote shell must expand, as on Laméco hosts.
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

setup() { # craftcms|symfony|laravel absolute|home -> a project in $tmp/<type>; sets dir, host and the working directory
  local type="$1" style="$2" recipe deploy_path
  dir="$tmp/$type"
  host="$dir/host"
  local host_definition
  if [ "$style" = home ]; then
    host_definition="host('production')->setHostname('e2e-host')->set('ssh_multiplexing', false)->set('deploy_path', '~/host')"
  else
    host_definition="localhost('production')->set('deploy_path', '$host')"
  fi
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
    if [ "\$mode" = fail ]; then echo "Migration failed. The rest of the migrations are canceled."; exit 1; fi
    echo "No new migrations found." ;;
  *artisan\ --version*) echo "Laravel Framework 11.0.0" ;;
  *console\ --version*) echo "Symfony 7.2.0 (env: prod, debug: false)" ;;
esac
SH
  # ssh [options] host command: the command (": id; bash -s") runs here, reading the script from stdin.
  printf '#!/usr/bin/env bash\nexport HOME="%s"\nexec bash -c "${@: -1}"\n' "$dir" > "$dir/bin/ssh"
  printf '#!/usr/bin/env bash\nif [ "${1:-}" = "-l" ]; then cat "%s/crontab" 2>/dev/null; else cp "$1" "%s/crontab"; fi\n' "$dir" "$dir" > "$dir/bin/crontab"
  printf '#!/usr/bin/env bash\n[ -f "%s/fail-sudo" ] && exit 1\necho "sudo $*" >> "%s/services.log"\n' "$dir" "$dir" > "$dir/bin/sudo"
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
$host_definition->set('keep_releases', 10)->set('shell', 'bash -s')
    ->setLabels(['stage' => 'production']);
task('lameco:verify_deploy_branch', function () {});
task('lameco:build_assets', function () {});
task('lameco:upload_assets', function () {});
after('deploy:failed', 'deploy:unlock');
// A project's own cron job, added in a crontab:sync hook.
task('e2e:cron_hook', function () { run('touch $dir/project-cron-hook'); });
before('crontab:sync', 'e2e:cron_hook');
// A cron hook for another host, which neither a deploy nor a rollback on production may run.
task('e2e:staging_cron_hook', function () { run('touch $dir/staging-cron-hook'); })->select('stage=staging');
before('crontab:sync', 'e2e:staging_cron_hook');
// As a Symfony project whose own task uses {{bin/console}} before the migrations, and after the switch.
task('e2e:console_about', function () { run('{{bin/console}} about'); });
task('e2e:console_after_switch', function () { run('{{bin/console}} debug:container --env-vars'); });
if (has('bin/console')) {
    before('database:migrate', 'e2e:console_about');
    after('deploy:symlink', 'e2e:console_after_switch');
}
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

add_migration() { # path in the repository
  mkdir -p "$dir/repo/$(dirname "$1")"
  printf '<?php\n' > "$dir/repo/$1"
  git -C "$dir/repo" add -A
  git -C "$dir/repo" -c user.name=e2e -c user.email=e2e@example.com commit -q -m "migration $1"
}

next_release() { echo $(( $(cat "$host/.dep/latest_release") + 1 )); }

leaves_nothing() { # description: no lock or mutex left in .dep or shared/.dep
  local left
  left="$(cd "$host" && find .dep shared/.dep -maxdepth 1 \( -name '*.lock' -o -name '*.takeover' -o -name 'migration-output' \) 2>/dev/null)"
  assert "$1 leaves no lock behind${left:+ ($left)}" -z "$left"
}

common_cases() { # craftcms|symfony|laravel, deploy_path style, migration file, aftercare command the rollback must run
  local type="$1" style="$2" migration="$3" aftercare="$4"
  setup "$type" "$style"
  echo "--- $type ($style deploy_path)"
  check "$type: release 1 deploys" pass "successfully deployed" "$dep" deploy production
  assert "$type: release 1, with no live release to compare with, is journaled as unknown" "$(last_field migrations)" = unknown
  check "$type: release 2 deploys" pass "successfully deployed" "$dep" deploy production
  assert "$type: release 2 is journaled without migrations" "$(last_field migrations)" = no
  assert "$type: release 2 is journaled as published" "$(last_field published)" = true
  assert "$type: release 2 has its revision" -n "$(last_field sha)"
  leaves_nothing "$type: a deploy"
  assert "$type: no cron hook of another host ran" ! -f "$dir/staging-cron-hook"

  rm -f "$dir/php.log" "$dir/services.log" "$dir/project-cron-hook"
  check "$type: rollback without migrations succeeds" pass "Rolled back to release 1" "$dep" lameco:rollback production
  assert "$type: current points at release 1" "$(current)" = 1
  assert "$type: release 2 is marked bad" -f "$host/releases/2/BAD_RELEASE"
  assert "$type: aftercare ran $aftercare" -n "$(grep -F -- "$aftercare" "$dir/php.log" 2>/dev/null)"
  assert "$type: php-fpm was restarted" -n "$(grep -F 'sudo systemctl restart' "$dir/services.log" 2>/dev/null)"
  assert "$type: supervisor was restarted" -n "$(grep -F 'supervisorctl' "$dir/services.log" 2>/dev/null)"
  assert "$type: crontab:sync ran the project's own hook" -f "$dir/project-cron-hook"
  assert "$type: crontab:sync skipped the hook selected for another host" ! -f "$dir/staging-cron-hook"
  assert "$type: the rollback is journaled" "$(last_field event)" = rollback
  leaves_nothing "$type: the rollback"

  add_migration "$migration"
  check "$type: release 3 deploys with a new migration file" pass "successfully deployed" "$dep" deploy production
  assert "$type: release 3 is journaled with migrations" "$(last_field migrations)" = yes
  check "$type: rollback after migrations is refused" stop "release 3 applied database migrations" "$dep" lameco:rollback production
  assert "$type: current still points at release 3" "$(current)" = 3
  leaves_nothing "$type: the refused rollback"
}

base_path="$PATH"

common_cases symfony home "migrations/Version20261209120000.php" "bin/console cache:clear"
assert "symfony: the project's bin/console task ran before the migrations" -n "$(grep -F 'bin/console about' "$dir/php.log" 2>/dev/null)"
assert "symfony: bin/console after the switch ran unchanged" -n "$(grep -F 'bin/console debug:container --env-vars' "$dir/php.log" 2>/dev/null)"
check "symfony: release 4 deploys" pass "successfully deployed" "$dep" deploy production
assert "symfony: release 4, with the migrations of release 3, is journaled without migrations" "$(last_field migrations)" = no
common_cases laravel home "vendor/spatie/laravel-permission/database/migrations/2026_12_09_000000_create_permission_tables.php" "artisan view:clear"
assert "laravel: aftercare cleared the application cache" -n "$(grep -F 'artisan cache:clear' "$dir/php.log")"
assert "laravel: aftercare left the release's own config cache alone" -z "$(grep -F 'optimize:clear' "$dir/php.log")"
common_cases craftcms absolute "vendor/verbb/formie/src/migrations/m261209_000000_x.php" "craft clear-caches/compiled-templates"
assert "craftcms: aftercare cleared the data caches" -n "$(grep -F 'clear-caches/data' "$dir/php.log")"

# --- Craft: unknown results and the refusal rules (current is release 3).
check "release 4 deploys" pass "successfully deployed" "$dep" deploy production
migrate_mode fail
check "release 5 fails in its migration step, before the migration files are compared" stop "deploy:failed" "$dep" deploy production
assert "release 5 is journaled as failed" "$(last_field status)" = failed
assert "release 5 is journaled as unknown" "$(last_field migrations)" = unknown
assert "release 5 is journaled as not published" "$(last_field published)" = false
leaves_nothing "a failed deploy"
migrate_mode none
check "release 6 deploys" pass "successfully deployed" "$dep" deploy production
check "release 7 deploys" pass "successfully deployed" "$dep" deploy production
mv "$host/.dep/journal" "$host/.dep/journal.bak"
check "rollback without journal entries is refused" stop "no earlier release that was live" "$dep" lameco:rollback production
mv "$host/.dep/journal.bak" "$host/.dep/journal"
check "rollback across the failed attempt is refused" stop "deploy of release 5" "$dep" lameco:rollback production -o rollback_to=4
check "rollback onto the release that never went live is refused" stop "release 5 was never live" "$dep" lameco:rollback production -o rollback_to=5
touch "$host/releases/6/BAD_RELEASE"
check "rollback onto a release marked BAD_RELEASE is refused" stop "marked BAD_RELEASE" "$dep" lameco:rollback production -o rollback_to=6
rm -f "$host/releases/6/BAD_RELEASE"
echo other-run > "$host/.dep/deploy.lock"
check "rollback while another run holds the lock is refused" stop "locked" "$dep" lameco:rollback production
assert "the other run's lock stays" "$(cat "$host/.dep/deploy.lock" 2>/dev/null)" = other-run
rm -f "$host/.dep/deploy.lock"

# A deploy holds the publication mutex while it publishes; the rollback waits for it.
mkdir -p "$host/shared/.dep" && echo other-run > "$host/shared/.dep/production-hold.lock"
"$dep" lameco:rollback production > "$tmp/mutex-rollback.log" 2>&1 &
rollback_pid=$!
sleep 4
assert "the rollback waits while another run holds the publication mutex" "$(current)" = 7
rm -f "$host/shared/.dep/production-hold.lock"
wait "$rollback_pid"
assert "the rollback goes on once the publication mutex is free" "$?" -eq 0
assert "the rollback after the wait switched to release 6" "$(current)" = 6
leaves_nothing "the rollback after the wait"

# An aftercare step that fails: the others still run, and the rollback reports it.
check "release 8 deploys" pass "successfully deployed" "$dep" deploy production
rm -f "$dir/php.log"
touch "$dir/fail-sudo"
check "a rollback with a failing restart reports it" stop "lameco:restart_php" "$dep" lameco:rollback production
rm -f "$dir/fail-sudo"
assert "the rollback with a failing restart skipped the BAD_RELEASE release 7 and switched to 6" "$(current)" = 6
assert "the caches were cleared after the failing restart" -n "$(grep -F 'clear-caches/data' "$dir/php.log" 2>/dev/null)"
leaves_nothing "the rollback with a failing step"

# --- Craft: security deploys.
security="$(next_release)"
check "release $security is a security deploy" pass "successfully deployed" "$dep" deploy production -o lane=security
assert "release $security is journaled as security" "$(last_field security)" = true
check "the release after the security deploy deploys" pass "successfully deployed" "$dep" deploy production
check "rollback onto the security release itself succeeds" pass "Rolled back to release $security" "$dep" lameco:rollback production
check "rollback past the security release is refused" stop "release $security is a security deploy" "$dep" lameco:rollback production -o rollback_to=6
check "a release marks a security fix" pass "successfully deployed" "$dep" deploy production -o security_boundary=1
assert "security_boundary=1 is journaled as security" "$(last_field security)" = true

# --- Craft: the production hold.
check "the hold is set" pass "Production hold set" "$dep" lameco:hold:set production -o hold_reason="the release broke {{deploy_path}}"
check "a normal deploy is refused under hold" stop "Production hold is set: the release broke" "$dep" deploy production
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
assert "the stopped deploy is journaled as not published" "$(last_field published)" = false
assert "the stopped deploy compared its migration files before the hold check" "$(last_field migrations)" = no
check "that hold is cleared" pass "Production hold cleared" "$dep" lameco:hold:clear production
check "the release after the stopped one deploys" pass "successfully deployed" "$dep" deploy production
check "rollback skips the release that never went live" pass "Rolled back to release $live" "$dep" lameco:rollback production
assert "current points at the last release that was live" "$(current)" = "$live"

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
