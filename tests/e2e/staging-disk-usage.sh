#!/usr/bin/env bash
# End-to-end check of lameco:cleanup_capistrano_releases and the Composer cache option, with a real `dep`
# against localhost: each "server" is a directory under a temp dir, so no SSH is needed.
# Usage: bash tests/e2e/staging-disk-usage.sh (after composer install). DEP=/path/to/dep runs it with another Deployer.
set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
dep="${DEP:-$root/vendor/bin/dep}"
tmp="$(mktemp -d)"
failed=0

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

mkdir -p "$tmp/app"
cd "$tmp/app" || exit 1
cat > deploy.php << PHP
<?php
namespace Deployer;
require 'recipe/common.php';
require '$root/src/tasks.php';
foreach (['staging', 'staging-pinned', 'production'] as \$name) {
    localhost(\$name)->set('deploy_path', '$tmp/' . \$name);
}
task('e2e:composer_options', function () { writeln('options=[{{composer_options}}]'); });
PHP
touch craft # deployer-tasks detects the project type from this file

for name in staging staging-pinned production; do
  mkdir -p "$tmp/$name/.dep" "$tmp/$name"/releases/{1,2,20251211142055,20251211142145}
  printf '%s\n' '{"release_name":"2"}' > "$tmp/$name/.dep/releases_log"
  ln -s releases/2 "$tmp/$name/current"
done
ln -sfn releases/20251211142145 "$tmp/staging-pinned/current"

for name in staging staging-pinned production; do
  "$dep" lameco:cleanup_capistrano_releases "$name" > "$tmp/$name.log" 2>&1
  assert "$name: the task succeeds" "$?" -eq 0
done
assert "staging: Capistrano releases are removed" ! -e "$tmp/staging/releases/20251211142055" -a ! -e "$tmp/staging/releases/20251211142145"
assert "staging: Deployer releases stay, logged or not" -d "$tmp/staging/releases/1" -a -d "$tmp/staging/releases/2"
assert "a Capistrano release that is live stays" -d "$tmp/staging-pinned/releases/20251211142145"
assert "the other one next to it is removed" ! -e "$tmp/staging-pinned/releases/20251211142055"
assert "production: nothing is removed" -d "$tmp/production/releases/20251211142055" -a -d "$tmp/production/releases/20251211142145"

staging_options="$("$dep" e2e:composer_options staging 2>&1 | grep -c -- '--optimize-autoloader --no-cache\]')"
production_options="$("$dep" e2e:composer_options production 2>&1 | grep -c -- '--optimize-autoloader\]')"
kept_options="$("$dep" e2e:composer_options staging -o lameco_composer_cache=1 2>&1 | grep -c -- '--optimize-autoloader\]')"
assert "staging: Composer runs without its cache" "$staging_options" -eq 1
assert "production: Composer keeps its cache" "$production_options" -eq 1
assert "staging: lameco_composer_cache keeps the cache" "$kept_options" -eq 1

[ "$failed" -eq 0 ] || cat "$tmp"/*.log
rm -rf "$tmp"
exit "$failed"
