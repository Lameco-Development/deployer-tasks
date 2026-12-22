#!/usr/bin/env bash
# End-to-end check of where lameco:build_assets and lameco:upload_assets run in a real `dep deploy` of the Craft
# recipe against localhost, for the project shapes the order can break: a project hook that needs the shared dirs
# (images:seed_shared), a shared public dir (web/assets), a deploy that fails in deploy:vendors and a build that fails.
# The "server" is a directory; php, crontab, sudo and supervisorctl are fakes. The build is a stub that writes
# web/assets/app.css on this machine, so the real lameco:upload_assets uploads it.
# Usage: bash tests/e2e/deploy-order.sh (after composer install). DEP=/path/to/dep runs it with another Deployer.
set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
dep="${DEP:-$root/vendor/bin/dep}"
tmp="$(mktemp -d)"
failed=0
base_path="$PATH"
trap 'rm -rf "$tmp"' EXIT

check() { # description pass|stop expected-substring command...
  local description="$1" outcome="$2" expected="$3" status
  shift 3
  "$@" > "$tmp/last-output.log" 2>&1
  status=$?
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

setup() { # name project-php -> a Craft project in $tmp/<name>; sets dir, host and the working directory
  dir="$tmp/$1"
  host="$dir/host"
  mkdir -p "$dir/bin" "$dir/app/web" "$host/shared"
  cat > "$dir/php" << SH
#!/usr/bin/env bash
echo "php \$*" >> "$dir/order.log"
case "\$*" in
  *migrate/all*)
    if [ "\$(cat "$dir/migrate-mode" 2>/dev/null)" = fail ]; then echo "Migration failed."; exit 1; fi
    echo "No new migrations found." ;;
esac
SH
  printf '#!/usr/bin/env bash\nif [ "${1:-}" = "-l" ]; then cat "%s/crontab" 2>/dev/null; else cp "$1" "%s/crontab"; fi\n' "$dir" "$dir" > "$dir/bin/crontab"
  printf '#!/usr/bin/env bash\necho "sudo $*" >> "%s/order.log"\n' "$dir" > "$dir/bin/sudo"
  printf '#!/usr/bin/env bash\necho "supervisorctl $*" >> "%s/order.log"\n' "$dir" > "$dir/bin/supervisorctl"
  # composer fails when $dir/vendors-mode says "fail", as a deploy that stops in deploy:vendors.
  printf '#!/usr/bin/env bash\necho "composer $*" >> "%s/order.log"\n[ "$(cat "%s/vendors-mode" 2>/dev/null)" = fail ] && exit 1\nexit 0\n' "$dir" "$dir" > "$dir/bin/composer"
  chmod +x "$dir/php" "$dir/bin/"*
  export PATH="$dir/bin:$base_path"

  git init -q "$dir/repo"
  touch "$dir/repo/craft" "$dir/app/craft"
  git -C "$dir/repo" add -A
  git -C "$dir/repo" -c user.name=e2e -c user.email=e2e@example.com commit -q -m init
  printf 'CRAFT_ENVIRONMENT=production\n' > "$host/shared/.env"

  cat > "$dir/app/deploy.php" << PHP
<?php
namespace Deployer;
require 'recipe/craftcms.php';
require '$root/src/tasks.php';
set('repository', '$dir/repo');
set('writable_dirs', []);
set('bin/php', '$dir/php');
set('bin/composer', '$dir/bin/composer');
set('bin/crontab', '$dir/bin/crontab');
localhost('production')->set('deploy_path', '$host')->set('keep_releases', 10)->set('shell', 'bash -s')
    ->setLabels(['stage' => 'production']);
task('lameco:verify_deploy_branch', function () {});
// The build stub: writes the build id from build-id to web/assets/app.css on this machine, or fails on "fail".
task('lameco:build_assets', function () {
    \$id = trim((string) @file_get_contents('$dir/build-id'));
    file_put_contents('$dir/order.log', "build \$id\\n", FILE_APPEND);
    if (\$id === 'fail') {
        throw new \\RuntimeException('Build failed.');
    }
    @mkdir('$dir/app/web/assets', 0777, true);
    file_put_contents('$dir/app/web/assets/app.css', \$id);
});
set('lameco_assets_dirs', ['web/assets']);
after('deploy:failed', 'deploy:unlock');
$2
PHP
  cd "$dir/app" || exit 1
}

build_id() { printf '%s' "$1" > "$dir/build-id"; }

# Line number of the first line in order.log that contains the text; empty when there is none.
first_line() { grep -nF -- "$1" "$dir/order.log" 2>/dev/null | head -n 1 | cut -d: -f1; }

echo "--- a project hook that needs the shared dirs (images:seed_shared)"
setup seed "add('shared_dirs', ['web/transforms']);
task('images:seed_shared', function () {
    run('test -L {{release_path}}/web/transforms && test -d {{deploy_path}}/shared/web/transforms');
});
after('lameco:upload_assets', 'images:seed_shared');"
build_id build-1
check "seed: the deploy passes with the shared dir linked before the hook" pass "successfully deployed" "$dep" deploy production
assert "seed: the uploaded assets are live" "$(cat "$host/current/web/assets/app.css" 2>/dev/null)" = build-1

echo "--- a shared public dir (web/assets)"
setup shared "add('shared_dirs', ['web/assets']);"
build_id build-1
check "shared: release 1 deploys" pass "successfully deployed" "$dep" deploy production
build_id build-2
check "shared: release 2 deploys" pass "successfully deployed" "$dep" deploy production
assert "shared: the new assets are live, not replaced by the shared dir" "$(cat "$host/current/web/assets/app.css" 2>/dev/null)" = build-2
assert "shared: web/assets is the shared dir" -L "$host/releases/2/web/assets"

build_id build-3
printf fail > "$dir/vendors-mode"
check "shared: a deploy that fails in deploy:vendors stops" stop "deploy:vendors" "$dep" deploy production
assert "shared: the live assets are untouched after that failure" "$(cat "$host/shared/web/assets/app.css" 2>/dev/null)" = build-2
assert "shared: the build ran before deploy:vendors" "$(first_line 'build build-3')" -lt "$(grep -n 'composer' "$dir/order.log" | tail -n 1 | cut -d: -f1)"

build_id build-4
rm -f "$dir/vendors-mode"
printf fail > "$dir/migrate-mode"
check "shared: a deploy that fails in the migrations stops" stop "Migration failed." "$dep" deploy production
assert "shared: the live assets are untouched after a failed migration" "$(cat "$host/shared/web/assets/app.css" 2>/dev/null)" = build-2

echo "--- a build that fails"
setup build-fails ""
build_id fail
check "build fails: the deploy stops" stop "Build failed." "$dep" deploy production
assert "build fails: composer install never ran" -z "$(first_line 'composer')"
assert "build fails: the migrations never ran" -z "$(first_line 'migrate/all')"
assert "build fails: no release went live" ! -e "$host/current"

echo "--- the order in a passing deploy"
setup order ""
build_id build-1
check "order: the deploy passes" pass "successfully deployed" "$dep" deploy production
assert "order: the build runs before composer install" "$(first_line 'build build-1')" -lt "$(first_line 'composer')"
assert "order: the build runs before the migrations" "$(first_line 'build build-1')" -lt "$(first_line 'migrate/all')"

exit "$failed"
