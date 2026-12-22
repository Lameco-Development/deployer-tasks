#!/usr/bin/env bash
# End-to-end check of lameco:clear_manifest_cache with a real `dep` against localhost: the "server" is a directory
# under a temp dir, and php, sudo and supervisorctl are fakes that log what they are asked to run. The fake php
# answers `craft clear-caches` as $tmp/craft-mode says: a list of words, see craft_mode below.
# Usage: bash tests/e2e/clear-manifest-cache.sh (after composer install). DEP=/path/to/dep runs it with another
# Deployer.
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

mkdir -p "$tmp/app" "$tmp/bin" "$tmp/host"
# The words in craft-mode: vite, twigpack and blitz put that cache in the list; boot-fails makes the list command exit
# non-zero; other-format makes it print something else; manifest-fails and template-fails make that clear exit 1;
# manifest-reports-error makes the manifest clear print Craft's error line and exit 0, as Craft's ClearCacheAction does;
# list-leaks makes the list print a line that is not a cache (a PHP warning on stdout) and boot-fails-stdout makes it
# print a fatal on stdout and exit 255, as PHP CLI does with display_errors on.
cat > "$tmp/php" << SH
#!/usr/bin/env bash
echo "php \$*" >> "$tmp/order.log"
mode=" \$(cat "$tmp/craft-mode" 2>/dev/null) "
has() { case "\$mode" in *" \$1 "*) return 0 ;; esac; return 1; }
case "\$*" in
  *craft\ clear-caches\ --interactive=0\ --color=0)
    if has boot-fails; then echo "craft-output-marker" >&2; exit 1; fi
    if has boot-fails-stdout; then echo "PHP Fatal error: craft-output-marker"; exit 255; fi
    if has list-leaks; then echo "PHP Warning: craft-output-marker"; fi
    if has other-format; then echo "Usage: craft <route> [...options...]"; exit 0; fi
    printf 'The following caches can be cleared:\n\n'
    if has blitz; then echo "- blitz                    Blitz cache"; fi
    echo "- compiled-templates       Compiled templates"
    echo "- data                     Data caches"
    if has twigpack; then echo "- twigpack-manifest-cache  Twigpack Manifest Cache"; fi
    if has vite; then echo "- vite-file-cache          Vite Cache"; fi
    exit 0 ;;
  *clear-caches/vite-file-cache*)
    if has manifest-fails; then exit 1; fi
    if has manifest-reports-error; then echo "Error clearing cache Vite Cache: craft-output-marker" >&2; exit 0; fi ;;
  *invalidate-tags/template*) if has template-fails; then exit 1; fi ;;
esac
echo "craft-output-marker"
echo "craft-output-marker" >&2
SH
printf '#!/usr/bin/env bash\necho "sudo $*" >> "%s/order.log"\n' "$tmp" > "$tmp/bin/sudo"
printf '#!/usr/bin/env bash\necho "supervisorctl $*" >> "%s/order.log"\n' "$tmp" > "$tmp/bin/supervisorctl"
chmod +x "$tmp/php" "$tmp/bin/"*
export PATH="$tmp/bin:$PATH"

cd "$tmp/app" || exit 1
cat > deploy.php << PHP
<?php
namespace Deployer;
require 'recipe/common.php';
require '$root/src/tasks.php';
set('bin/php', '$tmp/php');
// A non-login shell, so the fakes on PATH win over /usr/bin (sudo).
localhost('production')->set('deploy_path', '$tmp/host')->set('http_user', 'e2e')->set('shell', 'bash -s')
    ->setLabels(['stage' => 'production']);
// Nothing to build here; the hooks around deploy:symlink stay in place.
task('lameco:build_assets', function () {});
task('lameco:upload_assets', function () {});
// The deploy steps around the switch, without uploading code.
task('e2e:publish', ['deploy:setup', 'deploy:release', 'deploy:symlink']);
PHP
touch craft # deployer-tasks detects the project type from this file

variant() { # file name, extra line of PHP -> a deploy file that adds that line to deploy.php
  printf "<?php\nnamespace Deployer;\nrequire __DIR__ . '/deploy.php';\n%s\n" "$2" > "$1"
}
variant no-restart.php "set('lameco_restart_php', false);"
variant restart-disabled.php "task('lameco:restart_php')->disable();"
variant restart-elsewhere.php "task('lameco:restart_php')->select('stage=staging');"
variant task-disabled.php "task('lameco:clear_manifest_cache')->disable();"
variant restart-disabled-no-config.php "task('lameco:restart_php')->disable(); set('lameco_php_config', function () { throw new \\LogicException('no http_user'); });"
# Only this task runs php in e2e:publish, so the setting throws there and nowhere before it.
variant setting-throws.php "set('bin/php', function () { throw new \\LogicException('no command'); });"

craft_mode() { printf '%s' "$1" > "$tmp/craft-mode"; rm -f "$tmp/order.log"; }

# Line number of the first line in order.log that contains the text; empty when there is none.
first_line() { grep -nF -- "$1" "$tmp/order.log" 2>/dev/null | head -n 1 | cut -d: -f1; }

# The clear commands the fake php was asked to run, the list command not among them.
cleared() { grep -E 'clear-caches/|invalidate-tags|blitz/cache/clear' "$tmp/order.log" 2>/dev/null; }

# The warnings of the task in the last output; the task line itself has no colon after the name.
warnings() { grep -F 'lameco:clear_manifest_cache: ' "$tmp/last-output.log"; }

in_order() { # description, texts in order.log that must all be there, each after the one before
  local description="$1" previous=0 line
  shift
  for text in "$@"; do
    line="$(first_line "$text")"
    if [ -z "$line" ] || [ "$line" -le "$previous" ]; then
      echo "FAIL: $description ([$text] at line ${line:-none}, after line $previous expected)"
      failed=1
      return
    fi
    previous="$line"
  done
  echo "ok: $description"
}

# craft-vite and Blitz: the manifest cache, then the template caches, then Blitz, all after the restarts.
craft_mode "vite blitz"
check "a release with craft-vite and Blitz publishes" pass "lameco:clear_manifest_cache" "$dep" e2e:publish production -vvv
in_order "the caches are cleared after the restarts: manifest, template caches, Blitz" \
  "sudo systemctl restart" "supervisorctl" "craft clear-caches/vite-file-cache --interactive=0" \
  "craft invalidate-tags/template --interactive=0" "craft blitz/cache/clear --interactive=0"
assert "the list is asked before anything is cleared, without colour" "$(first_line 'craft clear-caches --interactive=0 --color=0')" -lt "$(first_line 'clear-caches/vite-file-cache')"
assert "the clear commands run without colour" -z "$(cleared | grep -vF -- '--color=0')"
assert "a clean run warns about nothing" -z "$(warnings)"
assert "the output of the clear commands is not echoed with -vvv" -z "$(grep -F 'craft-output-marker' "$tmp/last-output.log")"

# craft-vite and craft-twigpack without Blitz: both manifest caches, no Blitz clear.
craft_mode "vite twigpack"
check "a release with both manifest caches publishes" pass "lameco:clear_manifest_cache" "$dep" e2e:publish production
in_order "both manifest caches are cleared before the template caches" \
  "craft clear-caches/vite-file-cache" "craft clear-caches/twigpack-manifest-cache" "craft invalidate-tags/template"
assert "Blitz is not cleared when it is not in the list" -z "$(grep -F 'blitz/cache/clear' "$tmp/order.log")"

# No manifest cache: nothing to clear, and nothing to warn about, also on a host without a PHP restart.
craft_mode "blitz"
check "a release without a manifest cache publishes" pass "lameco:clear_manifest_cache" "$dep" -f no-restart.php e2e:publish production
assert "nothing is cleared without a manifest cache" -z "$(cleared)"
assert "no warning without a manifest cache, also without a PHP restart" -z "$(warnings)"

# A manifest cache, but PHP-FPM is not restarted: by the option, by ->disable(), by ->select(), and by ->disable() on
# a host where lameco_php_config does not resolve (it is not read there).
for deploy_file in no-restart.php restart-disabled.php restart-elsewhere.php restart-disabled-no-config.php; do
  craft_mode "vite blitz"
  check "$deploy_file: the clear is skipped with a warning" pass "lameco:clear_manifest_cache: skipped, PHP-FPM is not restarted" "$dep" -f "$deploy_file" e2e:publish production
  assert "$deploy_file: php-fpm was not restarted" -z "$(grep -F 'systemctl restart' "$tmp/order.log")"
  assert "$deploy_file: nothing is cleared" -z "$(cleared)"
done

# Craft cannot boot: the list command exits non-zero. A warning that names the step; the publish still succeeds.
craft_mode "vite blitz boot-fails"
check "a failed list is reported, not turned into a failed deploy" pass "lameco:clear_manifest_cache: craft clear-caches (listing the caches) failed (RunException, exit code 1), so nothing was cleared" "$dep" e2e:publish production -vvv
assert "nothing is cleared after a failed list" -z "$(cleared)"
assert "the error output of the list command is not echoed with -vvv" -z "$(grep -F 'craft-output-marker' "$tmp/last-output.log")"

# A fatal at boot on stdout: reported by exit code, the fatal itself is not echoed.
craft_mode "vite blitz boot-fails-stdout"
check "a boot fatal on stdout is reported, not turned into a failed deploy" pass "lameco:clear_manifest_cache: craft clear-caches (listing the caches) failed (RunException, exit code 255), so nothing was cleared" "$dep" e2e:publish production -vvv
assert "the stdout of a failed list is not echoed with -vvv" -z "$(grep -F 'craft-output-marker' "$tmp/last-output.log")"

# Lines in the list that are not caches stay on the server; the caches are still found and cleared.
craft_mode "vite blitz list-leaks"
check "a list with other lines on stdout publishes" pass "lameco:clear_manifest_cache" "$dep" e2e:publish production -vvv
assert "only the cache lines of the list come back with -vvv" -z "$(grep -F 'craft-output-marker' "$tmp/last-output.log")"
assert "the caches are still cleared when the list has other lines" -n "$(cleared | grep -F 'blitz/cache/clear')"

# Exit 0, but not the list: Craft always lists its data caches.
craft_mode "vite blitz other-format"
check "a list without the data caches is reported" pass "lameco:clear_manifest_cache: the output of craft clear-caches was not recognised" "$dep" e2e:publish production
assert "nothing is cleared after an unrecognised list" -z "$(cleared)"

# A manifest clear that fails: the warning names it, and the template caches and Blitz are left alone.
craft_mode "vite blitz manifest-fails"
check "a failed manifest clear is reported by name" pass "lameco:clear_manifest_cache: failed: craft clear-caches/vite-file-cache (RunException, exit code 1). Done: nothing. The template caches and Blitz were left alone" "$dep" e2e:publish production
assert "the template caches and Blitz are left alone after a failed manifest clear" -z "$(grep -E 'invalidate-tags|blitz/cache/clear' "$tmp/order.log")"

# Craft catches the error of a clear itself, prints it and exits 0: that counts as failed too, without echoing it.
craft_mode "vite blitz manifest-reports-error"
check "a manifest clear that Craft reports as failed is not counted as done" pass "lameco:clear_manifest_cache: failed: craft clear-caches/vite-file-cache (Craft reported an error). Done: nothing. The template caches and Blitz were left alone" "$dep" e2e:publish production -vvv
assert "the template caches and Blitz are left alone after a reported error" -z "$(grep -E 'invalidate-tags|blitz/cache/clear' "$tmp/order.log")"
assert "the error Craft printed is not echoed with -vvv" -z "$(grep -F 'craft-output-marker' "$tmp/last-output.log")"

# One manifest cache fails, the other is still cleared; the rest is left alone.
craft_mode "vite twigpack blitz manifest-fails"
check "the other manifest cache is still cleared after a failed one" pass "lameco:clear_manifest_cache: failed: craft clear-caches/vite-file-cache (RunException, exit code 1). Done: craft clear-caches/twigpack-manifest-cache. The template caches and Blitz were left alone" "$dep" e2e:publish production
assert "the template caches and Blitz are left alone while one manifest cache may be stale" -z "$(grep -E 'invalidate-tags|blitz/cache/clear' "$tmp/order.log")"

# With a clean manifest the template caches and Blitz do not depend on each other: Blitz is cleared after a failed
# invalidation.
craft_mode "vite blitz template-fails"
check "a failed template-cache invalidation is reported by name, and Blitz is still cleared" pass "lameco:clear_manifest_cache: failed: craft invalidate-tags/template (RunException, exit code 1). Done: craft clear-caches/vite-file-cache, craft blitz/cache/clear. Check" "$dep" e2e:publish production
assert "Blitz is cleared after a failed template-cache invalidation" -n "$(grep -F 'blitz/cache/clear' "$tmp/order.log")"

# Something else than a failed command (here a setting that throws): named as such, and still only a warning.
craft_mode "vite blitz"
check "an unexpected error is reported as one, not turned into a failed deploy" pass "lameco:clear_manifest_cache: unexpected LogicException (setting-throws.php:4) at craft clear-caches (listing the caches), not a failed command" "$dep" -f setting-throws.php e2e:publish production
assert "nothing is cleared after an unexpected error" -z "$(cleared)"

# A project turns the task off in its own deploy.php.
craft_mode "vite blitz"
check "a release with the task disabled publishes" pass "deploy:symlink" "$dep" -f task-disabled.php e2e:publish production
assert "the disabled task does not ask for the list" -z "$(grep -F 'craft clear-caches' "$tmp/order.log")"
assert "the disabled task clears nothing" -z "$(cleared)"
assert "php-fpm is still restarted with the task disabled" -n "$(grep -F 'systemctl restart' "$tmp/order.log")"

if [ "$failed" -eq 0 ]; then
  rm -rf "$tmp"
else
  echo "Output kept in $tmp"
fi
exit "$failed"
