#!/usr/bin/env bash
# End-to-end check of the TMPDIR that `bin/composer` carries, with real `dep` runs of the Craft recipe. Deploys to several
# hosts at once run every task in a worker process of its own. The hosts are directories: a fake ssh runs the command in
# bash on this machine, with HOME set to the directory of that host and without TMPDIR, as on a server. Deployer looks
# Composer up itself; the fake php logs the TMPDIR that Composer gets, and fails when that directory does not exist.
# Usage: bash tests/e2e/project-tmpdir.sh (after composer install). DEP=/path/to/dep runs it with another Deployer.
set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
dep="${DEP:-$root/vendor/bin/dep}"
tmp="$(mktemp -d)" || exit 1
[ -d "$tmp" ] || exit 1
failed=0

run_dep() { # description pass|stop arguments... -> starts with empty logs
  local description="$1" expected="$2" outcome=pass
  shift 2
  rm -f "$tmp"/hosts/*/*.log "$tmp/local.log"
  "$dep" "$@" > "$tmp/last-output.log" 2>&1 || outcome=stop
  if [ "$outcome" = "$expected" ]; then
    echo "ok: $description"
  else
    echo "FAIL: $description (expected $expected, got $outcome)"
    tail -n 15 "$tmp/last-output.log"
    failed=1
  fi
}

logged() { # description log-file expected -> every line in the log is the expected one, and there is at least one
  local actual
  actual="$(sort -u "$2" 2>/dev/null)"
  if [ "$actual" = "$3" ]; then
    echo "ok: $1"
  else
    echo "FAIL: $1 (expected [$3], got [$actual])"
    failed=1
  fi
}

hosts="$tmp/hosts"
mkdir -p "$tmp/bin" "$tmp/local-tmp" "$tmp/app"
for path in plain env/site resumed redefined off same other/site; do
  mkdir -p "$hosts/$path/shared"
  echo 'APP_ENV=prod' > "$hosts/$path/shared/.env"
done
# This host has its own composer.phar, which Deployer prefers over the composer on PATH.
mkdir -p "$hosts/env/site/.dep" "$hosts/other/tmp"
touch "$hosts/env/site/.dep/composer.phar"

cat > "$tmp/bin/ssh" << SH
#!/usr/bin/env bash
unset TMPDIR
destination="\${@: -2:1}"
export HOME="$hosts/\${destination#*@}"
exec bash -c "\${@: -1}"
SH
cat > "$tmp/bin/php-remote" << 'SH'
#!/usr/bin/env bash
case "${1:-}" in */composer|*/composer.phar) ;; *) exit 0 ;; esac
if [ "${2:-}" = --version ]; then echo "Composer version 2.9.1"; exit 0; fi
echo "${1##*/} ${TMPDIR-unset} ${PROJECT_VALUE-unset}" >> "$HOME/composer-$2.log"
[ -z "${TMPDIR-}" ] || [ -d "$TMPDIR" ] || exit 1
[ ! -f "$HOME/composer-fails" ]
SH
printf '#!/usr/bin/env bash\nexit 1\n' > "$tmp/bin/composer" # only looked up; php runs it
printf '#!/usr/bin/env bash\n[ "${1:-}" = "-l" ] || cat "$1" > /dev/null\n' > "$tmp/bin/crontab"
chmod +x "$tmp/bin/"*
export PATH="$tmp/bin:$PATH" TMPDIR="$tmp/local-tmp"

git init -q "$tmp/repo"
touch "$tmp/repo/craft"
git -C "$tmp/repo" add -A
git -C "$tmp/repo" -c user.name=e2e -c user.email=e2e@example.com commit -q -m init

cd "$tmp/app" || exit 1
touch craft # deployer-tasks detects the project type from this file
cat > deploy.php << PHP
<?php
namespace Deployer;
require 'recipe/craftcms.php';
if (getenv('E2E_CASE') === 'no-composer') {
    unset(Deployer::get()->config['bin/composer']);
}
require '$root/src/tasks.php';
if (getenv('E2E_CASE') === 'global-env') {
    set('env', fn () => ['TMPDIR' => '$hosts/' . get('remote_user') . '/tmp']);
}
if (getenv('E2E_CASE') === 'off') {
    set('lameco_project_tmpdir', false);
}
if (getenv('E2E_CASE') === 'redefined') {
    task('deploy:vendors', function () {
        run('cd {{release_path}} && {{bin/composer}} install');
    });
}
set('repository', '$tmp/repo');
set('writable_dirs', []);
set('composer_version', '2.9.1');
set('bin/php', '$tmp/bin/php-remote');
set('bin/crontab', '$tmp/bin/crontab');
set('http_user', 'e2e');
set('lameco_restart_php', false);
set('lameco_restart_supervisor', false);
foreach (['plain', 'env', 'resumed', 'redefined', 'off', 'same', 'other'] as \$name) {
    host(\$name)->set('remote_user', \$name)->set('ssh_multiplexing', false)->set('shell', 'bash -s');
}
host('env')->set('deploy_path', '~/site')->set('env', ['PROJECT_VALUE' => 'kept']);
host('other')->set('deploy_path', '~/site');
task('lameco:verify_deploy_branch', function () {});
task('lameco:build_assets', function () {});
task('lameco:upload_assets', function () {});
task('project:composer', function () {
    run('cd {{release_path}} && {{bin/composer}} validate');
});
before('deploy:vendors', 'project:composer');
task('project:local', function () {
    runLocally('echo "\${TMPDIR-unset}" >> $tmp/local.log');
});
after('deploy:vendors', 'project:local');
task('project:lookup', function () {
    run('{{bin/composer}} --version');
});
task('project:invoke', function () {
    invoke('deploy:vendors');
});
PHP

run_dep "two hosts deploy at once" pass deploy plain env
logged "composer gets the tmp directory of its own host" "$hosts/plain/composer-install.log" "composer $hosts/plain/tmp unset"
logged "a composer.phar on the host gets it too, next to the project's env" "$hosts/env/composer-install.log" "composer.phar $hosts/env/site/tmp kept"
logged "a project's own hook before deploy:vendors gets it too" "$hosts/plain/composer-validate.log" "composer $hosts/plain/tmp unset"
logged "a local command after deploy:vendors keeps the local temp directory" "$tmp/local.log" "$tmp/local-tmp"

run_dep "a task that invokes deploy:vendors runs" pass project:invoke plain
logged "its composer gets the directory too" "$hosts/plain/composer-install.log" "composer $hosts/plain/tmp unset"

touch "$hosts/resumed/composer-fails"
run_dep "a deploy stops on a failed composer" stop deploy resumed
rm "$hosts/resumed/composer-fails"
run_dep "it resumes from deploy:vendors" pass deploy --start-from deploy:vendors resumed
logged "the resumed composer gets the directory too" "$hosts/resumed/composer-install.log" "composer $hosts/resumed/tmp unset"

E2E_CASE=global-env run_dep "a project that sets TMPDIR in env deploys" pass deploy same other
logged "its directory in deploy_path is created on a first deploy" "$hosts/same/composer-install.log" "composer $hosts/same/tmp unset"
logged "its TMPDIR wins over the one in deploy_path" "$hosts/other/composer-install.log" "composer $hosts/other/tmp unset"

E2E_CASE=redefined run_dep "a project with its own deploy:vendors deploys" pass deploy redefined
logged "its composer gets the directory too" "$hosts/redefined/composer-install.log" "composer $hosts/redefined/tmp unset"

E2E_CASE=off run_dep "a project that turns it off deploys" pass deploy off
logged "its composer gets no TMPDIR" "$hosts/off/composer-install.log" "composer unset unset"

E2E_CASE=no-composer run_dep "a recipe without bin/composer stops on a task that needs it" stop project:lookup plain
if grep -qF 'Config option "bin/composer" does not exist' "$tmp/last-output.log"; then
  echo "ok: with Deployer's own message"
else
  echo "FAIL: with Deployer's own message"
  tail -n 5 "$tmp/last-output.log" | cut -c1-300
  failed=1
fi

rm -rf "$tmp"
exit "$failed"
