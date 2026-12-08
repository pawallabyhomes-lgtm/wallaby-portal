#!/bin/bash
# Every automatic test, one command:   bash tests/run-all.sh
# 1 syntax of every PHP file  2 every page for every kind of login  3 the portal's own older tests
# 4 the install script (failures half way, cut-off runs, guards, two runs at once).   Ends with ALL PASSED or SOMETHING FAILED.
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(dirname "$HERE"); export RIGS=${RIGS:-/tmp/wallaby-rigs}; cd "$REPO"
bad=0
echo "== 1. PHP syntax"; n=0; e=0
for f in $(find portal -name '*.php'); do n=$((n+1)); php -l "$f" >/dev/null 2>&1 || { e=$((e+1)); echo "FAIL syntax: $f"; }; done
echo "syntax: $n files, $e with errors"; [ "$e" = 0 ] || bad=1
echo "== 2. pages"; bash tools/mkrig.sh pages 8871 >/dev/null 2>&1 && python3 tests/pages.py check 8871 "$RIGS/pages" || bad=1
pkill -f -- "[-]S 127.0.0.1:8871 " 2>/dev/null
echo "== 3. the portal's own tests"; bash tests/own-tests.sh 8872 || bad=1
echo "== 4. the install script"; PORT=8873 bash tests/install-test.sh | tail -1; [ "${PIPESTATUS[0]}" = 0 ] || bad=1
echo; if [ "$bad" = 0 ]; then echo ">>> ALL PASSED (php $(php -r 'echo PHP_VERSION;'))"; else echo ">>> SOMETHING FAILED"; fi
exit $bad
