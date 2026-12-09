#!/usr/bin/env bash
# Temporary CI diagnosis for MutexTest::testConcurrentTakeovers...; removed after diagnosis.
set -u
uname -a; bash --version | head -1; find --version | head -1; df -T /tmp; nproc; echo "TMPDIR=${TMPDIR:-unset}"; php -r 'echo sys_get_temp_dir(), PHP_EOL;'
fails=0
for n in $(seq 1 12); do
  D=$(mktemp -d); export D
  mkdir "$D/journal.lock"; touch -d '10 minutes ago' "$D/journal.lock"
  php -r 'require "tests/bootstrap.php"; echo \Deployer\mutexCommand("\"\$D/journal.lock\"", "echo start \$\$ >> \"\$D/log\"; sleep 0.3; echo end \$\$ >> \"\$D/log\"");' > "$D/cmd"
  for i in 1 2 3 4 5 6 7 8; do PS4='+${EPOCHREALTIME} $$ ' bash -x "$D/cmd" 2> "$D/trace.$i" & done; wait
  if [ "$(awk '{print $1}' "$D/log" | tr '\n' ' ')" != "$(printf 'start end %.0s' 1 2 3 4 5 6 7 8)" ]; then
    fails=$((fails+1)); echo "=== FAIL iteration $n"; cat "$D/log"
    for i in 1 2 3 4 5 6 7 8; do echo "--- trace $i"; grep -v '^+[0-9.]* [0-9]* lameco_stale\b' "$D/trace.$i" | grep -E 'mkdir|rm |rmdir|find|start|end|owner|sleep|cat' ; done
  fi
done
echo "shell fails=$fails"
pf=0; for n in $(seq 1 8); do vendor/bin/phpunit --filter testConcurrentTakeovers > /tmp/pu 2>&1 || pf=$((pf+1)); done; echo "phpunit fails=$pf/8"
