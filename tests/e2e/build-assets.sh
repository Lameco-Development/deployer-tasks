#!/usr/bin/env bash
# Runs lameco:build_assets with a real `dep` against stub nvm, node, npm, Corepack and package managers that log
# their calls, to check the Corepack branches and the package-manager check.
# Usage: bash tests/e2e/build-assets.sh (after composer install). DEP=/path/to/dep runs it with another Deployer.
set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
dep="${DEP:-$root/vendor/bin/dep}"
tmp="$(mktemp -d)"
failed=0
trap 'rm -rf "$tmp"' EXIT

export HOME="$tmp/home" NVM_DIR="$tmp/nvm" LOG="$tmp/calls.log"
mkdir -p "$HOME" "$NVM_DIR" "$tmp/node/bin" "$tmp/app" "$tmp/sys"
# A PATH with only php, the system tools and a corepack that belongs to another Node (as Homebrew's). A pnpm or yarn of
# this machine must not answer: a login shell adds directories to PATH (/etc/paths.d), its profile takes them off again.
ln -s "$(command -v php)" "$tmp/sys/php"
printf '#!/usr/bin/env bash\necho "foreign-corepack $*" >> "$LOG"\n' > "$tmp/sys/corepack"
chmod +x "$tmp/sys/corepack"
export PATH="$tmp/sys:/usr/bin:/bin"
printf 'export PATH="%s"\n' "$PATH" > "$HOME/.bash_profile"

# nvm puts the stub Node's bin in front of PATH, as `nvm use` does. The words in $tmp/mode: bundled gives that Node a
# corepack; global-pnpm gives it a pnpm that npm installed globally.
cat > "$NVM_DIR/nvm.sh" << 'NVM'
nvm() {
  echo "nvm $*" >> "$LOG"
  case "$1" in
    use) export PATH="$STUB_NODE/bin:$PATH" ;;
    version) echo "v26.13.1" ;;
  esac
}
NVM
export TMP_MODE="$tmp/mode" STUB_NODE="$tmp/node" TMP_BROKEN_NPM="$tmp/broken-npm"

cat > "$tmp/node/bin/node" << 'S'
#!/usr/bin/env bash
echo "node $*" >> "$LOG"; [ "$1" = "--version" ] && echo "v26.13.1"
S
# npm: a --prefix install of corepack writes a corepack whose `enable --install-directory` writes pnpm and yarn shims.
cat > "$tmp/node/bin/npm" << 'S'
#!/usr/bin/env bash
echo "npm $*" >> "$LOG"
[ -e "$TMP_BROKEN_NPM" ] && exit 0
prefix=""; while [ $# -gt 0 ]; do [ "$1" = "--prefix" ] && prefix="$2"; shift; done
[ -n "$prefix" ] || exit 0
mkdir -p "$prefix/node_modules/.bin"
cat > "$prefix/node_modules/.bin/corepack" << 'C'
#!/usr/bin/env bash
echo "own-corepack $*" >> "$LOG"
if [ "$1" = enable ] && [ "$2" = --install-directory ]; then
  for pm in pnpm yarn; do printf '#!/usr/bin/env bash\necho "shim-%s $*" >> "$LOG"\n' "$pm" > "$3/$pm"; chmod +x "$3/$pm"; done
fi
C
chmod +x "$prefix/node_modules/.bin/corepack"
S
chmod +x "$tmp/node/bin/"*

prepare() { # mode words -> fresh node bin and log
  printf '%s' "$1" > "$TMP_MODE"
  rm -f "$LOG" "$tmp/node/bin/corepack" "$tmp/node/bin/pnpm"
  rm -rf "$HOME/.cache"
  case " $1 " in *" bundled "*)
    printf '#!/usr/bin/env bash\necho "bundled-corepack $*" >> "$LOG"\nif [ "$1" = enable ]; then printf "#!/usr/bin/env bash\\necho \\"bundled-pnpm \\$*\\" >> \\"\\$LOG\\"\\n" > "%s/pnpm"; chmod +x "%s/pnpm"; fi\n' "$tmp/node/bin" "$tmp/node/bin" > "$tmp/node/bin/corepack"
    chmod +x "$tmp/node/bin/corepack" ;;
  esac
  case " $1 " in *" global-pnpm "*)
    printf '#!/usr/bin/env bash\necho "global-pnpm $*" >> "$LOG"\n' > "$tmp/node/bin/pnpm"; chmod +x "$tmp/node/bin/pnpm" ;;
  esac
}

check() { # description pass|fail expected-substring
  local status=0
  output="$(cd "$tmp/app" && "$dep" lameco:build_assets 2>&1)" || status=$?
  if { [ "$2" = pass ] && [ "$status" -eq 0 ]; } || { [ "$2" = fail ] && [ "$status" -ne 0 ]; }; then
    if printf '%s' "$output" | grep -qF -- "$3"; then echo "ok: $1"; return; fi
  fi
  echo "FAIL: $1 (exit $status)"; printf '%s\n' "$output" | tail -n 15; failed=1
}
logged() { # description pattern
  if grep -qE -- "$2" "$LOG" 2>/dev/null; then echo "ok: $1"; else echo "FAIL: $1"; failed=1; fi
}
not_logged() { # description pattern
  if grep -qE -- "$2" "$LOG" 2>/dev/null; then echo "FAIL: $1"; failed=1; else echo "ok: $1"; fi
}

cd "$tmp/app" || exit 1
cat > deploy.php << PHP
<?php
namespace Deployer;
require 'recipe/common.php';
require '$root/src/tasks.php';
localhost('staging');
task('lameco:upload_assets')->disable();
PHP
touch craft # deployer-tasks detects the project type from this file
printf '# pinned for the build\n26.13.1\n' > .nvmrc
printf '{"packageManager": "pnpm@10.0.0"}\n' > package.json

# Node 26 without Corepack: installed into its own directory, its pnpm shim builds.
prepare ""
check "a Node without Corepack builds with the Corepack this task installs" pass "Installing Corepack 0.36.0"
logged "Corepack is installed into its own prefix, not globally" "^npm install .*--prefix .*/\.cache/lameco-corepack/0\.36\.0 "
not_logged "nothing is installed globally" "^npm .*--global"
not_logged "the Corepack of another Node is left alone" "^foreign-corepack"
logged "the shims go into that directory" "^own-corepack enable --install-directory .*/lameco-corepack/0\.36\.0/shims"
logged "the build runs through the shim" "^shim-pnpm run build"
logged "the .nvmrc comment line is skipped" "^nvm use 26\.13\.1"

# A pnpm that npm installed globally under that Node: no EEXIST, and the shim comes first on PATH.
prepare "global-pnpm"
check "a globally installed pnpm does not stop the Corepack install" pass "Building assets"
logged "the shim wins over the global pnpm" "^shim-pnpm install"
not_logged "the global pnpm is not used" "^global-pnpm"

# The installed Corepack is reused on the next build.
printf '' > "$TMP_MODE"; rm -f "$LOG"
check "a second build reuses the installed Corepack" pass "Building assets"
not_logged "no second install" "^npm install"

# A damaged one is installed again; when that does not help, the error names the directory to look at.
own_corepack="$HOME/.cache/lameco-corepack/0.36.0/node_modules/.bin/corepack"
printf '#!/usr/bin/env bash\nexit 1\n' > "$own_corepack"; rm -f "$LOG"
check "a damaged Corepack is installed again" pass "Building assets"
logged "the reinstall ran" "^npm install "
printf '#!/usr/bin/env bash\nexit 1\n' > "$own_corepack"; touch "$TMP_BROKEN_NPM"
check "a Corepack that stays damaged stops the build and names its directory" fail "~/.cache/lameco-corepack/0.36.0"
rm -f "$TMP_BROKEN_NPM"

# A login profile that prints: the checks still see the installed Node, its Corepack and the package manager.
echo 'echo welcome' >> "$HOME/.bash_profile"
prepare "bundled"
check "a login profile that prints does not break the checks" pass "Building assets"
logged "the bundled Corepack is still found" "^bundled-corepack enable$"
not_logged "the installed Node is not installed again" "^nvm install"
sed -i.bak '/echo welcome/d' "$HOME/.bash_profile"

# A Node that bundles Corepack: enabled as before, nothing installed.
prepare "bundled"
check "a Node with Corepack enables it" pass "Enabling Corepack"
logged "the bundled Corepack is enabled" "^bundled-corepack enable$"
not_logged "nothing is installed" "^npm install"

# No package manager after all (this bundled Corepack only makes pnpm): the clear message, not "command not found".
prepare "bundled"
printf '{"packageManager": "yarn@4.0.0"}\n' > package.json
check "a missing package manager fails with a clear message" fail "yarn is not available under Node.js v26.13.1"

exit $failed
