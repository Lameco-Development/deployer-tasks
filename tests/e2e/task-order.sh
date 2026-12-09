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
before "the journal learns the release under the lock" deploy:release lameco:journal:begin
before "assets are built before the hold is checked again" lameco:upload_assets lameco:hold:recheck
before "the hold is checked again right before the switch" lameco:hold:recheck deploy:symlink
before "the publication mutex is released right after the switch" lameco:hold:release lameco:restart_php
before "the deploy is journaled after crontab:sync" crontab:sync lameco:journal:deploy

# The migration step of each recipe is captured; the Symfony one runs before the last hold check.
cat > deploy.php << PHP
<?php
namespace Deployer;
require 'recipe/craftcms.php';
require '$root/src/tasks.php';
localhost('staging');
PHP
tree="$("$dep" tree deploy 2>&1)"
before "Craft: the capture starts before the migrations" lameco:migrations:capture craft:migrate/all
before "Craft: the result is recorded after the migrations" craft:migrate/all lameco:migrations:record
before "Craft: the result is recorded before the project config" lameco:migrations:record craft:project-config/apply

rm craft
mkdir -p bin src
touch bin/console src/Kernel.php
sed -i.bak 's#recipe/craftcms.php#recipe/symfony.php#' deploy.php
tree="$("$dep" tree deploy 2>&1)"
before "Symfony: the capture starts before the migrations" lameco:migrations:capture database:migrate
before "Symfony: the result is recorded after the migrations" database:migrate lameco:migrations:record
before "Symfony: the migrations run before the last hold check" lameco:migrations:record lameco:hold:recheck

rm -r bin src
touch artisan
sed -i.bak 's#recipe/symfony.php#recipe/laravel.php#' deploy.php
tree="$("$dep" tree deploy 2>&1)"
before "Laravel: the capture starts before the migrations" lameco:migrations:capture artisan:migrate
before "Laravel: the result is recorded after the migrations" artisan:migrate lameco:migrations:record

if [ "$failed" -ne 0 ]; then
  printf '%s\n' "$tree"
fi

rm -rf "$tmp"
exit "$failed"
