#!/bin/bash
# Run the portal's own older tests (portal/tests/*_tests.php) inside a throwaway test portal.
#   bash tests/own-tests.sh [port]
# A test listed in tests/known-failing.txt may fail without failing this run; any new failure does.
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(dirname "$HERE"); export RIGS=${RIGS:-/tmp/wallaby-rigs}
PORT=${1:-8861}; bash "$REPO/tools/mkrig.sh" own "$PORT" > /dev/null 2>&1 || { echo "FAIL could not build the test portal"; exit 1; }
R="$RIGS/own"; P="$R/var/www/portal"; AS=""; if [ "$(id -u)" = 0 ] && id www-data >/dev/null 2>&1; then AS="runuser -u www-data --"; fi
pass=0; fail=0; known=0
for f in "$P"/tests/*_tests.php; do
  t=$(basename "$f" .php)
  out=$(cd "$P" && timeout 300 $AS php -d opcache.enable=0 -d sendmail_path="$R/fakesend.sh $R/mail.log" "tests/$t.php" 2>&1)
  fails=$(printf '%s\n' "$out" | grep -E '^FAIL ' | sed -E 's/^FAIL +//')
  if printf '%s\n' "$out" | tail -3 | grep -q '^PASSED'; then pass=$((pass+1)); echo "PASS $t ($(printf '%s\n' "$out" | grep -oE '[0-9]+ passed' | tail -1))"; continue; fi
  new=0
  while IFS= read -r line; do [ -n "$line" ] || continue
    if grep -qF "$t	$line" "$HERE/known-failing.txt"; then known=$((known+1)); echo "KNOWN $t: $line"; else new=1; echo "FAIL $t: $line"; fi
  done <<< "$fails"
  if [ -z "$fails" ]; then new=1; echo "FAIL $t: stopped without a result"; printf '%s\n' "$out" | tail -3 | sed 's/^/     | /'; fi
  if [ "$new" = 1 ]; then fail=$((fail+1)); else pass=$((pass+1)); fi
done
pkill -f -- "[-]S 127.0.0.1:$PORT " 2>/dev/null
echo "own tests: $pass files passed, $fail failed, $known known old failure(s)"
[ "$fail" = 0 ]
