#!/usr/bin/env bash
# Checks when lameco:warn_webroot_formie_uploads warns, with a real `dep` against fixture projects.
# Usage: bash tests/e2e/warn-webroot-formie-uploads.sh (after composer install)
set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
dep="${DEP:-$root/vendor/bin/dep}"
warning='Formie-uploads staan nog in de webroot'
failed=0

# fixture <type craft|symfony> <formie yes|no> <path webroot|storage> -> prints the fixture directory
fixture() {
  local dir
  dir="$(mktemp -d)"
  mkdir -p "$dir/config/project"
  if [ "$1" = craft ]; then
    touch "$dir/craft"
  else
    mkdir -p "$dir/bin" "$dir/src"
    touch "$dir/bin/console" "$dir/src/Kernel.php"
  fi
  if [ "$2" = yes ]; then
    echo '{"require":{"verbb/formie":"^3.0"}}' > "$dir/composer.json"
  else
    echo '{"require":{}}' > "$dir/composer.json"
  fi
  printf "fs:\n  formieUploads:\n    settings:\n      path: '@%s/formie-uploads'\n" "$3" > "$dir/config/project/project.yaml"
  cat > "$dir/deploy.php" << PHP
<?php
namespace Deployer;
require 'recipe/common.php';
require '$root/src/tasks.php';
localhost('staging');
PHP
  printf '%s\n' "$dir"
}

check() { # description expect(warn|silent) type formie path
  local dir output status
  dir="$(fixture "$3" "$4" "$5")"
  output="$(cd "$dir" && "$dep" lameco:warn_webroot_formie_uploads 2>&1)"
  status=$?
  rm -rf "$dir"
  if [ "$status" -ne 0 ]; then
    echo "FAIL: $1 (dep exited $status)"
    printf '%s\n' "$output"
    failed=1
  elif [ "$2" = warn ] && ! grep -qF -- "$warning" <<< "$output"; then
    echo "FAIL: $1 (no warning)"
    failed=1
  elif [ "$2" = silent ] && grep -qF -- "$warning" <<< "$output"; then
    echo "FAIL: $1 (unexpected warning)"
    failed=1
  else
    echo "ok: $1"
  fi
}

check "Craft with Formie on the webroot path warns" warn craft yes webroot
check "Craft with Formie on the storage path stays silent" silent craft yes storage
check "Craft without Formie stays silent" silent craft no webroot
check "Symfony with leftover Craft config and Formie stays silent" silent symfony yes webroot

exit "$failed"
