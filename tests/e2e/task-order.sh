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
before "the manifest cache is cleared after the php-fpm restart" lameco:restart_php lameco:clear_manifest_cache
before "the manifest cache is cleared after the supervisor restart" lameco:restart_supervisor lameco:clear_manifest_cache
before "the manifest cache is cleared before the deploy lock is released" lameco:clear_manifest_cache deploy:unlock
before "current_path is prepared before deploy:setup" lameco:prepare_current deploy:setup
before "the hold is checked under the lock" deploy:lock lameco:hold:check
before "the hold is checked before a release is created" lameco:hold:check deploy:release
before "the journal learns the release under the lock" deploy:release lameco:journal:begin
before "assets are uploaded before the hold is checked again" lameco:upload_assets lameco:hold:recheck
before "the hold is checked again right before the switch" lameco:hold:recheck deploy:symlink
before "the deploy is journaled after crontab:sync" crontab:sync lameco:journal:deploy

before "the release counts as published right after the switch" deploy:symlink lameco:journal:published
before "the release counts as published before the restarts" lameco:journal:published lameco:restart_php

# Each recipe: the hold is checked again after the recipe's own steps (migrations included), right before the switch.
recipe_checks() { # recipe name
  tree="$("$dep" tree deploy 2>&1)"
  before "$1: the hold is checked again after composer install" deploy:vendors lameco:hold:recheck
  before "$1: the hold is checked again right before the switch" lameco:hold:recheck deploy:symlink
  before "$1: assets are built before composer install" lameco:build_assets deploy:vendors
  before "$1: the shared dirs are linked before the assets are built" deploy:shared lameco:build_assets
  before "$1: the assets are built before they are uploaded" lameco:build_assets lameco:upload_assets
  before "$1: the assets are uploaded after composer install" deploy:vendors lameco:upload_assets
}
cat > deploy.php << PHP
<?php
namespace Deployer;
require 'recipe/craftcms.php';
require '$root/src/tasks.php';
localhost('staging');
PHP
recipe_checks Craft
before "Craft: assets are built before the migrations" lameco:build_assets craft:migrate/all
before "Craft: assets are uploaded after the migrations" craft:migrate/all lameco:upload_assets

rm craft
mkdir -p bin src
touch bin/console src/Kernel.php
sed -i.bak 's#recipe/craftcms.php#recipe/symfony.php#' deploy.php
recipe_checks Symfony
before "Symfony: assets are uploaded after the migrations" database:migrate lameco:upload_assets

rm -r bin src
touch artisan
sed -i.bak 's#recipe/symfony.php#recipe/laravel.php#' deploy.php
recipe_checks Laravel

if [ "$failed" -ne 0 ]; then
  printf '%s\n' "$tree"
fi

rm -rf "$tmp"
exit "$failed"
