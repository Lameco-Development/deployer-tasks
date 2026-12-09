#!/usr/bin/env bash
# Checks where the deployer-tasks hooks land in `dep tree deploy`, with a real `dep`.
# Usage: bash tests/e2e/task-order.sh (after composer install). DEP=/path/to/dep runs it with another Deployer.
set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
dep="${DEP:-$root/vendor/bin/dep}"
tmp="$(mktemp -d)"
failed=0

cd "$tmp" || exit 1
cat > deploy.php << PHP
<?php
namespace Deployer;
require 'recipe/common.php';
require '$root/src/tasks.php';
localhost('staging');
PHP
touch craft # deployer-tasks detects the project type from this file

tree="$("$dep" tree deploy 2>&1)"

line_of() { # task name -> line number of its first entry in the tree
  printf '%s\n' "$tree" | grep -n -E -- "── $1( |$)" | head -n 1 | cut -d: -f1
}

before() { # description earlier-task later-task
  local first second
  first="$(line_of "$2")"
  second="$(line_of "$3")"
  if [ -n "$first" ] && [ -n "$second" ] && [ "$first" -lt "$second" ]; then
    echo "ok: $1"
  else
    echo "FAIL: $1 ($2 at line ${first:-none}, $3 at line ${second:-none})"
    failed=1
  fi
}

before "php-fpm restarts after the switch" deploy:symlink lameco:restart_php
before "php-fpm restarts before the previous release is removed" lameco:restart_php deploy:cleanup
before "supervisor restarts after the switch" deploy:symlink lameco:restart_supervisor
before "supervisor restarts before the previous release is removed" lameco:restart_supervisor deploy:cleanup
before "current_path is prepared before deploy:setup" lameco:prepare_current deploy:setup
before "the hold is checked under the lock" deploy:lock lameco:hold:check
before "the hold is checked before a release is created" lameco:hold:check deploy:release
before "the snapshot sees the new code" deploy:update_code lameco:journal:snapshot
before "assets are built before the DB state is measured" lameco:upload_assets lameco:journal:measure
before "the DB state is measured before the switch" lameco:journal:measure deploy:symlink
before "publication is recorded before the restarts" lameco:journal:published lameco:restart_php
before "the rollback target is protected before cleanup" lameco:journal:protect deploy:cleanup
before "the deploy is recorded as finished after crontab:sync" crontab:sync lameco:journal:finished
before "the DB state is measured before the hold is checked again" lameco:journal:measure lameco:hold:recheck
before "the hold is checked again right before the switch" lameco:hold:recheck deploy:symlink
before "the publication mutex is released before anything else after the switch" lameco:hold:release lameco:journal:published

# The same hooks in the Craft recipe: the snapshot must see the DB before any migration, the measurement after the
# project config.
cat > deploy.php << PHP
<?php
namespace Deployer;
require 'recipe/craftcms.php';
require '$root/src/tasks.php';
localhost('staging');
PHP
tree="$("$dep" tree deploy 2>&1)"

before "Craft: the snapshot is taken before the migrations" lameco:journal:snapshot craft:migrate/all
before "Craft: the snapshot is taken before composer can run scripts" lameco:journal:snapshot deploy:vendors
before "Craft: the DB state is measured after the project config" craft:project-config/apply lameco:journal:measure
before "Craft: the DB state is measured after garbage collection" craft:gc lameco:journal:measure
before "Craft: the DB state is measured before the switch" lameco:journal:measure deploy:symlink

if [ "$failed" -ne 0 ]; then
  printf '%s\n' "$tree"
fi

rm -rf "$tmp"
exit "$failed"
