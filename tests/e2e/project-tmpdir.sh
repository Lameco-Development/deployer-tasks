#!/usr/bin/env bash
# End-to-end check of lameco:project_tmpdir with a real `dep`. The hosts are directories: a fake ssh runs the command in
# bash on this machine, with HOME set to the directory of that host. The fake composer and yarn log their TMPDIR.
# Usage: bash tests/e2e/project-tmpdir.sh (after composer install). DEP=/path/to/dep runs it with another Deployer.
set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
dep="${DEP:-$root/vendor/bin/dep}"
tmp="$(mktemp -d)" || exit 1
failed=0

logged() { # description log-file expected
  local actual
  actual="$(cat "$2" 2>/dev/null)"
  if [ "$actual" = "$3" ]; then
    echo "ok: $1"
  else
    echo "FAIL: $1 (expected [$3], got [$actual])"
    failed=1
  fi
}

mkdir -p "$tmp/bin" "$tmp/local-tmp" "$tmp/app" "$tmp"/hosts/{home,path,own}
printf '#!/usr/bin/env bash\nunset TMPDIR\nexport HOME="%s/hosts/${@: -2:1}"\nexec bash -c "${@: -1}"\n' "$tmp" > "$tmp/bin/ssh"
printf '#!/usr/bin/env bash\necho "${TMPDIR-unset}" >> "$HOME/composer.log"\n[ -d "${TMPDIR-}" ]\n' > "$tmp/bin/composer"
printf '#!/usr/bin/env bash\necho "$TMPDIR" > "%s/yarn.log"\n' "$tmp" > "$tmp/bin/yarn"
# The build asks Node for its version and may enable its Corepack: never those of this machine.
printf '#!/usr/bin/env bash\necho v14.0.0\n' > "$tmp/bin/node"
printf '#!/usr/bin/env bash\n' > "$tmp/bin/corepack"
chmod +x "$tmp/bin/"*
# The build runs in a login shell, which can reorder PATH; this puts the fakes in front again.
printf 'nvm() { :; }\nexport PATH="%s/bin:$PATH"\n' "$tmp" > "$tmp/nvm.sh"
export PATH="$tmp/bin:$PATH" NVM_DIR="$tmp" TMPDIR="$tmp/local-tmp"

cd "$tmp/app" || exit 1
touch craft # deployer-tasks detects the project type from this file
echo 14.0.0 > .nvmrc
cat > deploy.php << PHP
<?php
namespace Deployer;
require 'recipe/common.php';
require '$root/src/tasks.php';
set('bin/composer', '$tmp/bin/composer');
foreach (['home', 'path', 'own'] as \$name) {
    host(\$name)->set('ssh_multiplexing', false)->set('shell', 'bash -s');
}
host('path')->set('deploy_path', '~/site');
host('own')->set('env', fn () => ['TMPDIR' => '$tmp/hosts/' . get('alias')]);
task('lameco:upload_assets', function () {});
task('e2e:deploy', ['deploy:setup', 'deploy:release', 'deploy:vendors', 'lameco:build_assets']);
PHP

"$dep" e2e:deploy home path own > "$tmp/output.log" 2>&1 || { echo "FAIL: the deploy"; tail -n 15 "$tmp/output.log"; failed=1; }
logged "composer gets the tmp directory of its own host on a first deploy" "$tmp/hosts/home/composer.log" "$tmp/hosts/home/tmp"
logged "also with another deploy_path" "$tmp/hosts/path/composer.log" "$tmp/hosts/path/site/tmp"
logged "a TMPDIR the project sets in env wins" "$tmp/hosts/own/composer.log" "$tmp/hosts/own"
logged "the local build keeps the local temp directory" "$tmp/yarn.log" "$tmp/local-tmp"

rm -rf "$tmp"
exit "$failed"
