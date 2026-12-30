#!/usr/bin/env bash
# End-to-end check of the journal, lameco:rollback and the production hold with real `dep deploy` runs of the Craft,
# Symfony, Kunstmaan and Laravel recipes against localhost. The "server" is a directory per project; php, composer,
# crontab, sudo and supervisorctl are fakes. The fake php only fails the migration command when $dir/migrate-mode
# says "fail". Symfony, Kunstmaan and Laravel deploy over a fake ssh (it runs the command in bash on this machine,
# with HOME set to the project directory) to '~/host', a path the remote shell must expand, as on Laméco hosts.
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

setup() { # craftcms|symfony|kunstmaan|laravel absolute|home -> a project in $tmp/<type>; sets dir, host and the working directory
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
echo "php \$*" >> "$dir/order.log"
mode="\$(cat "$dir/migrate-mode" 2>/dev/null || echo none)"
case "\$*" in
  *migrate/all*|*doctrine:migrations:migrate*|*artisan\ migrate*)
    if [ -f "$dir/hold-during-deploy" ]; then
      mkdir -p "$host/shared/.dep" && printf '{"reason":"set during deploy"}' > "$host/shared/.dep/production-hold"
    fi
    if [ "\$mode" = fail ]; then echo "Migration failed. The rest of the migrations are canceled."; exit 1; fi
    echo "No new migrations found." ;;
  *clear*) echo "aftercare-output-marker" >&2
    case "\$*" in *clear-caches/data*) if [ -f "$dir/fail-clear" ]; then exit 1; fi ;; esac ;;
  *artisan\ --version*) echo "Laravel Framework 11.0.0" ;;
  *console\ --version*) echo "Symfony 7.2.0 (env: prod, debug: false)" ;;
esac
SH
  # ssh [options] host command: the command (": id; bash -s") runs here, reading the script from stdin.
  printf '#!/usr/bin/env bash\nexport HOME="%s"\nexec bash -c "${@: -1}"\n' "$dir" > "$dir/bin/ssh"
  printf '#!/usr/bin/env bash\nif [ "${1:-}" = "-l" ]; then cat "%s/crontab" 2>/dev/null; else cp "$1" "%s/crontab"; fi\n' "$dir" "$dir" > "$dir/bin/crontab"
  printf '#!/usr/bin/env bash\n[ -f "%s/fail-sudo" ] && exit 1\necho "sudo $*" | tee -a "%s/order.log" >> "%s/services.log"\n' "$dir" "$dir" "$dir" > "$dir/bin/sudo"
  printf '#!/usr/bin/env bash\necho "supervisorctl $*" | tee -a "%s/order.log" >> "%s/services.log"\n' "$dir" "$dir" > "$dir/bin/supervisorctl"
  chmod +x "$dir/php" "$dir/bin/"*
  export PATH="$dir/bin:$base_path"

  # The repository that deploy:update_code archives, with the file each recipe and the type detection look for.
  git init -q "$dir/repo"
  case "$type" in
    craftcms) recipe=craftcms; touch "$dir/repo/craft" "$dir/app/craft"
      mkdir -p "$dir/repo/vendor/putyourlightson/craft-blitz"; touch "$dir/repo/vendor/putyourlightson/craft-blitz/composer.json" ;;
    symfony|kunstmaan) recipe=symfony; mkdir -p "$dir/repo/bin" "$dir/app/bin" "$dir/app/src"
      touch "$dir/repo/bin/console" "$dir/app/bin/console" "$dir/app/src/Kernel.php"
      if [ "$type" = kunstmaan ]; then printf '{"require":{"kunstmaan/admin-bundle":"^7.0"}}' > "$dir/app/composer.json"; fi ;;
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
// Some projects release the deploy lock in their own deploy:failed hook; the recipes do not.
if (file_exists('$dir/project-unlock')) {
    after('deploy:failed', 'deploy:unlock');
}
PHP
  cd "$dir/app" || exit 1
}

migrate_mode() { printf '%s' "$1" > "$dir/migrate-mode"; }

# Line number of the first line in order.log that contains the text; empty when there is none.
first_line() { grep -nF -- "$1" "$dir/order.log" 2>/dev/null | head -n 1 | cut -d: -f1; }

latest_release() { ls "$host/releases" | sort -n | tail -n 1; }

common_cases() { # craftcms|symfony|kunstmaan|laravel, deploy_path style, aftercare command the rollback must run, cache-first|restart-first
  local type="$1" style="$2" aftercare="$3" order="$4"
  setup "$type" "$style"
  echo "--- $type ($style deploy_path)"
  check "$type: release 1 deploys" pass "successfully deployed" "$dep" deploy production
  check "$type: release 2 deploys" pass "successfully deployed" "$dep" deploy production
  assert "$type: release 2 is journaled" "$(last_field release)" = 2
  assert "$type: release 2 is journaled as a success" "$(last_field status)" = success
  assert "$type: release 2 is journaled as published" "$(last_field published)" = true
  if [ "$type" != craftcms ]; then
    assert "$type: a deploy runs no Craft command" -z "$(grep -F 'current/craft ' "$dir/php.log")"
  fi

  rm -f "$dir/php.log" "$dir/services.log" "$dir/order.log"
  check "$type: rollback warns that it only restores code" pass "only restores code" "$dep" lameco:rollback production -vvv
  assert "$type: the rollback reports the release it went to" -n "$(grep -F 'Rolled back to release 1' "$tmp/last-output.log")"
  assert "$type: current points at release 1" "$(current)" = 1
  assert "$type: release 2 is marked bad" -f "$host/releases/2/BAD_RELEASE"
  assert "$type: aftercare ran $aftercare" -n "$(grep -F -- "$aftercare" "$dir/php.log" 2>/dev/null)"
  assert "$type: php-fpm was restarted without a sudo password prompt" -n "$(grep -F 'sudo -n systemctl restart' "$dir/services.log" 2>/dev/null)"
  assert "$type: supervisor was restarted" -n "$(grep -F 'supervisorctl' "$dir/services.log" 2>/dev/null)"
  local cache_line restart_line
  cache_line="$(first_line "$aftercare")"
  restart_line="$(first_line 'sudo -n systemctl restart')"
  if [ "$order" = cache-first ]; then
    assert "$type: the cache was cleared before the restarts" -n "$cache_line" -a -n "$restart_line" -a "${cache_line:-0}" -lt "${restart_line:-0}"
  else
    assert "$type: the restarts ran before the caches were cleared" -n "$cache_line" -a -n "$restart_line" -a "${restart_line:-0}" -lt "${cache_line:-0}"
  fi
  assert "$type: the aftercare output is not echoed with -vvv" -z "$(grep -F 'aftercare-output-marker' "$tmp/last-output.log")"
  assert "$type: the rollback leaves no deploy lock" ! -f "$host/.dep/deploy.lock"
}

base_path="$PATH"

common_cases symfony home "bin/console cache:clear" cache-first
common_cases kunstmaan home "bin/console cache:clear" cache-first
common_cases laravel home "artisan view:clear" restart-first
assert "laravel: aftercare cleared the application cache" -n "$(grep -F 'artisan cache:clear' "$dir/php.log")"
assert "laravel: aftercare left the release's own config cache alone" -z "$(grep -F 'optimize:clear' "$dir/php.log")"
common_cases craftcms absolute "craft clear-caches/compiled-templates" restart-first
assert "craftcms: aftercare cleared the data caches" -n "$(grep -F 'clear-caches/data' "$dir/php.log")"

# --- Craft (current is release 1, release 2 is BAD_RELEASE).
rm -f "$dir/order.log"
check "release 3 deploys" pass "successfully deployed" "$dep" deploy production
# Before the restarts, PHP-FPM and queue workers of the previous release would fill the caches again.
assert "a deploy restarts PHP-FPM and supervisor, then clears the data caches, then Blitz" \
  "$(grep -oE 'systemctl restart|supervisorctl|clear-caches/data|blitz/cache/clear' "$dir/order.log" | tr '\n' ' ')" = "systemctl restart supervisorctl clear-caches/data blitz/cache/clear "
migrate_mode fail
check "release 4 fails in its migration step" stop "deploy:failed" "$dep" deploy production
assert "release 4 is journaled as failed" "$(last_field status)" = failed
assert "release 4 is journaled as not published" "$(last_field published)" = false
assert "the live release is still 3" "$(current)" = 3
assert "release 4, which never went live, is marked BAD_RELEASE" -f "$host/releases/4/BAD_RELEASE"
assert "the live release 3 is not marked" ! -f "$host/releases/3/BAD_RELEASE"
migrate_mode none
# The Craft recipe keeps the deploy lock of a failed deploy; this project has no deploy:unlock hook of its own.
rm -f "$host/.dep/deploy.lock"

# Journal I/O never fails or stalls a deploy: a FIFO would block the append until the command timed out.
mv "$host/.dep/journal" "$host/.dep/journal.bak" && mkfifo "$host/.dep/journal"
started=$SECONDS
check "a deploy whose journal is a FIFO still succeeds" pass "successfully deployed" "$dep" deploy production
assert "it does not wait on the FIFO" $((SECONDS - started)) -lt 60
assert "it warns that the journal is no regular file" -n "$(grep -F 'Journal: .dep/journal is no regular file' "$tmp/last-output.log")"
rm -f "$host/.dep/journal" && mv "$host/.dep/journal.bak" "$host/.dep/journal"

echo other-run > "$host/.dep/deploy.lock"
check "rollback while another run holds the lock is refused" stop "locked" "$dep" lameco:rollback production
assert "the other run's lock stays" "$(cat "$host/.dep/deploy.lock" 2>/dev/null)" = other-run
rm -f "$host/.dep/deploy.lock"

# An aftercare step that fails: the others still run, and the rollback reports it.
check "release 6 deploys" pass "successfully deployed" "$dep" deploy production
rm -f "$dir/php.log"
touch "$dir/fail-sudo"
check "a rollback with a failing restart reports it" stop "lameco:restart_php" "$dep" lameco:rollback production
rm -f "$dir/fail-sudo"
assert "the rollback with a failing restart switched to release 5" "$(current)" = 5
assert "the caches were cleared after the failing restart" -n "$(grep -F 'clear-caches/data' "$dir/php.log" 2>/dev/null)"
assert "the rollback with a failing step leaves no deploy lock" ! -f "$host/.dep/deploy.lock"

# A restart the project disabled stays disabled in a rollback.
check "release 7 deploys" pass "successfully deployed" "$dep" deploy production
printf "<?php\nnamespace Deployer;\nrequire __DIR__ . '/deploy.php';\ntask('lameco:restart_supervisor')->disable();\n" > disabled.php
rm -f "$dir/services.log"
check "a rollback with supervisor disabled succeeds" pass "Rolled back to release 5" "$dep" -f disabled.php lameco:rollback production
assert "the disabled supervisor restart did not run" -z "$(grep -F 'supervisorctl' "$dir/services.log" 2>/dev/null)"
assert "php-fpm was still restarted" -n "$(grep -F 'sudo -n systemctl restart' "$dir/services.log" 2>/dev/null)"

# --- Craft: the production hold.
check "the hold is set" pass "Production hold set: the release broke {{unknown}} a=b" "$dep" lameco:hold:set production -o hold_reason="the release broke {{unknown}} a=b"
check "a normal deploy is refused under hold" stop "Production hold is set: the release broke {{unknown}} a=b" "$dep" deploy production
assert "the refused deploy leaves no lock" ! -f "$host/.dep/deploy.lock"
check "a security deploy passes the hold" pass "successfully deployed" "$dep" deploy production -o lane=security
assert "the security deploy is journaled with its lane" "$(last_field lane)" = security
check "a revert deploy passes the hold" pass "successfully deployed" "$dep" deploy production -o lane=revert
check "an approved override passes the hold" pass "successfully deployed" "$dep" deploy production -o override_hold=1
assert "the hold stays" -f "$host/shared/.dep/production-hold"
check "the hold is cleared" pass "Production hold cleared" "$dep" lameco:hold:clear production
assert "the hold file is gone" ! -e "$host/shared/.dep/production-hold"

live="$(current)"
touch "$dir/hold-during-deploy"
check "a hold set during the deploy stops publication" stop "The release was not published" "$dep" deploy production
rm -f "$dir/hold-during-deploy"
assert "the live release is unchanged" "$(current)" = "$live"
assert "the stopped deploy leaves no lock, without a deploy:unlock hook of the project" ! -f "$host/.dep/deploy.lock"
assert "the stopped deploy is journaled as failed" "$(last_field status)" = failed
assert "the stopped deploy is journaled as not published" "$(last_field published)" = false
assert "the release the hold stopped is marked BAD_RELEASE" -f "$host/releases/$(latest_release)/BAD_RELEASE"
check "that hold is cleared" pass "Production hold cleared" "$dep" lameco:hold:clear production

# The same with a project that releases the lock in its own deploy:failed hook: removed once, by that hook.
touch "$dir/project-unlock" "$dir/hold-during-deploy"
check "a hold set during the deploy stops publication with the project's unlock hook" stop "The release was not published" "$dep" deploy production
rm -f "$dir/project-unlock" "$dir/hold-during-deploy"
assert "that stopped deploy leaves no lock" ! -f "$host/.dep/deploy.lock"
check "that hold is cleared too" pass "Production hold cleared" "$dep" lameco:hold:clear production

# A project whose deploy:unlock runs on staging only: on production nothing else releases the lock.
printf "<?php\nnamespace Deployer;\nrequire __DIR__ . '/deploy.php';\nafter('deploy:failed', 'deploy:unlock');\ntask('deploy:unlock')->select('stage=staging');\n" > staging-unlock.php
touch "$dir/hold-during-deploy"
check "a hold set during the deploy stops publication with an unlock hook for staging only" stop "The release was not published" "$dep" -f staging-unlock.php deploy production
rm -f "$dir/hold-during-deploy"
assert "that stopped deploy leaves no lock either" ! -f "$host/.dep/deploy.lock"
check "that hold is cleared as well" pass "Production hold cleared" "$dep" lameco:hold:clear production
check "the next deploy publishes" pass "successfully deployed" "$dep" deploy production

# A hold file whose reason cannot be read still holds, and still lets the passing deploys through.
mkdir -p "$host/shared/.dep" && printf 'no json {{unknown}}' > "$host/shared/.dep/production-hold"
check "a hold file without JSON refuses a normal deploy" stop "Production hold is set:" "$dep" deploy production
check "a hold file without JSON lets a security deploy pass" pass "successfully deployed" "$dep" deploy production -o lane=security
if [ "$(id -u)" != 0 ]; then
  chmod 000 "$host/shared/.dep/production-hold"
  check "an unreadable hold file refuses a normal deploy" stop "Production hold is set:" "$dep" deploy production
  check "an unreadable hold file lets a revert deploy pass" pass "successfully deployed" "$dep" deploy production -o lane=revert
  chmod 644 "$host/shared/.dep/production-hold"
fi
check "the unreadable hold is cleared" pass "Production hold cleared" "$dep" lameco:hold:clear production

# The release is live when the caches are cleared: a Craft command that fails is a warning, and Blitz is still cleared.
rm -f "$dir/php.log"
touch "$dir/fail-clear"
check "a deploy whose cache clear fails still succeeds" pass "successfully deployed" "$dep" deploy production
rm -f "$dir/fail-clear"
assert "it warns which command failed" -n "$(grep -F 'craft clear-caches/data failed (RunException, exit code 1)' "$tmp/last-output.log")"
assert "it still clears Blitz" -n "$(grep -F 'blitz/cache/clear' "$dir/php.log")"

# The rollback skips releases that never went live: A live, B fails before its switch, H is stopped by the hold,
# C goes live and turns out bad; the rollback lands on A.
a="$(current)"
migrate_mode fail
check "release B fails in its migration step" stop "deploy:failed" "$dep" deploy production
migrate_mode none
b="$(latest_release)"
rm -f "$host/.dep/deploy.lock"
assert "release B is marked BAD_RELEASE" -f "$host/releases/$b/BAD_RELEASE"
touch "$dir/hold-during-deploy"
check "release H is stopped by the hold" stop "The release was not published" "$dep" deploy production
rm -f "$dir/hold-during-deploy"
h="$(latest_release)"
check "the hold of H is cleared" pass "Production hold cleared" "$dep" lameco:hold:clear production
check "release C deploys" pass "successfully deployed" "$dep" deploy production
c="$(current)"
check "the rollback from C succeeds" pass "Rolled back to release $a" "$dep" lameco:rollback production
assert "the rollback skipped B ($b) and H ($h) and landed on A ($a)" "$(current)" = "$a"
assert "C is marked BAD_RELEASE" -f "$host/releases/$c/BAD_RELEASE"

# Deployer switches current first and marks the release it leaves afterwards; when that marking fails, the old
# release is live and still gets its aftercare, and the rollback exits non-zero.
check "release D deploys" pass "successfully deployed" "$dep" deploy production
d="$(current)"
mkdir "$host/releases/$d/BAD_RELEASE"
rm -f "$dir/php.log" "$dir/services.log"
check "a rollback whose BAD_RELEASE marking fails reports it" stop "Deployer rollback" "$dep" lameco:rollback production
rmdir "$host/releases/$d/BAD_RELEASE"
assert "that rollback switched current to A ($a)" "$(current)" = "$a"
assert "php-fpm was restarted after the failed marking" -n "$(grep -F 'sudo -n systemctl restart' "$dir/services.log" 2>/dev/null)"
assert "the caches were cleared after the failed marking" -n "$(grep -F 'clear-caches/data' "$dir/php.log" 2>/dev/null)"
assert "that rollback leaves no deploy lock" ! -f "$host/.dep/deploy.lock"

if [ "$failed" -eq 0 ]; then
  rm -rf "$tmp"
else
  echo "Output kept in $tmp"
fi
exit "$failed"
