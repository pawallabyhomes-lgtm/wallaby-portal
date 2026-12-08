#!/bin/bash
# Are the pages the same before and after a change?
#   bash tests/same-pages.sh <base commit> <head commit> [allow file]
# Builds one test portal from each commit and compares every page for every kind of login.
# A page the change is meant to alter goes in the allow file (one "who path" a line, as the test prints it).
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(dirname "$HERE"); export RIGS=${RIGS:-/tmp/wallaby-rigs}; cd "$REPO"
A=$(mktemp -d /tmp/same-pages.XXXXXX)
git archive "${1:?base}" portal | tar -x -C "$A" && mkdir "$A/h" && git archive "${2:?head}" portal | tar -x -C "$A/h" || { echo "FAIL could not read the commits"; exit 1; }
bash tools/mkrig.sh spa 8881 "$A/portal" >/dev/null 2>&1; bash tools/mkrig.sh spb 8882 "$A/h/portal" >/dev/null 2>&1
python3 tests/pages.py compare 8881 8882 ${3:+"$3"}; rc=$?
pkill -f -- "[-]S 127.0.0.1:8881 " 2>/dev/null; pkill -f -- "[-]S 127.0.0.1:8882 " 2>/dev/null
case "$A" in /tmp/same-pages.*) rm -rf "${A:?}";; esac
exit $rc
