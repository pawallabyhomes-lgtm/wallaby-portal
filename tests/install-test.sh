#!/bin/bash
# Tests for the standard install script (tools/portal-go.head.sh + tools/build-pack.sh).
#   bash tests/install-test.sh        Must end with "0 failed".
# It builds a made-up change, then installs it on test portals in every way that can go wrong:
# check only, a file changed on the server, a failure half way, a cut-off run, a failed web check, a PHP
# syntax error, a real install, a second run, a half-way portal, a bad backup folder, and undo by hand.
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(dirname "$HERE")
export RIGS=${RIGS:-/tmp/wallaby-rigs}
PORT=${PORT:-8841}; W=$(mktemp -d /tmp/install-test.XXXXXX)
pass=0; fail=0
ok(){ if [ "$1" = 1 ]; then pass=$((pass+1)); echo "PASS $2"; else fail=$((fail+1)); echo "FAIL $2"; [ -f "$W/out.txt" ] && tail -4 "$W/out.txt" | sed 's/^/        | /'; fi; }
yes(){ if "$@" >/dev/null 2>&1; then echo 1; else echo 0; fi; }

# ---- a throwaway repository with a base and a made-up change
G="$W/repo"; mkdir -p "$G"; cp -a "$REPO/portal" "$REPO/tools" "$G/"
printf 'out/\n' > "$G/.gitignore"
( cd "$G" && git init -q && git add -A && git -c user.name=t -c user.email=t@t commit -q -m base
  echo "/* install test */" >> portal/rail.css
  echo "// install test" >> portal/today.php
  printf '<?php\nif (PHP_SAPI !== "cli"){ http_response_code(404); exit; }\n' > portal/zz_install_test_lib.php
  mkdir -p portal/zz_newdir && echo "// new" > portal/zz_newdir/x.js
  git rm -q portal/tools/migrate_unapproved.php
  git add -A && git -c user.name=t -c user.email=t@t commit -q -m head
  bash tools/build-pack.sh IT1 HEAD~1 HEAD > "$W/build.txt"
  git checkout -q -b badphp HEAD~1 && printf '<?php\nfunction (\n' > portal/zz_bad.php && git add -A && git -c user.name=t -c user.email=t@t commit -q -m bad
  bash tools/build-pack.sh ITBAD HEAD~1 HEAD >> "$W/build.txt" ) || { echo "FAIL could not build the test change"; exit 1; }
cp "$G/out/IT1-go.sh" "$G/out/ITBAD-go.sh" "$W/"; GO="$W/IT1-go.sh"; GOBAD="$W/ITBAD-go.sh"
ok "$(yes test -s "$GO")" "the install script was built"

rig(){ bash "$REPO/tools/mkrig.sh" "$1" "$PORT" > "$W/rig.log" 2>&1; R="$RIGS/$1"; P="$R/var/www/portal"; SEC="$R/var/wallaby-secure"; URL="http://127.0.0.1:$PORT"; }
tree(){ ( cd "$P" && find . -path ./data -prune -o -type f -printf '%p %m %u %g %s %T@\n' | sort; find . -path ./data -prune -o -type d -printf '%p %m %u %g\n' | sort; find . -path ./data -prune -o -type f -print0 | sort -z | xargs -0 sha256sum ) | sha256sum | cut -d' ' -f1; }
nbackups(){ ls -d "$R"/home/wallabyh/wallaby-secure/backup-* 2>/dev/null | wc -l; }
run(){ ( export PORTAL_DIR="$P" PORTAL_SECURE="$SEC" PORTAL_URL="$URL" PORTAL_RELOAD=0; "$@" ) > "$W/out.txt" 2>&1; echo $?; }
last(){ tail -1 "$W/out.txt"; }

rig it; T0=$(tree)
ok "$(yes test -L "$SEC")" "the rig's wallaby-secure is a link, as on the server"

# 1. check only
c=$(run env PORTAL_DRY=1 bash "$GO")
ok "$([ "$c" = 0 ] && last | grep -q 'CHECK ONLY. 5 files would change. 0 problems' && echo 1 || echo 0)" "check only: says 5 files, 0 problems"
ok "$([ "$(tree)" = "$T0" ] && [ "$(nbackups)" = 0 ] && echo 1 || echo 0)" "check only: wrote nothing, made no backup"

# 2. a file changed on the server since the master copy
cp -p "$P/rail.css" "$W/rail.keep"; echo "/* hand edit */" >> "$P/rail.css"; T1=$(tree)
c=$(run env PORTAL_DRY=1 bash "$GO"); ok "$([ "$c" = 2 ] && grep -q 'BAD  rail.css' "$W/out.txt" && echo 1 || echo 0)" "hand edit: check only says BAD and stops"
c=$(run bash "$GO"); ok "$([ "$c" = 2 ] && [ "$(tree)" = "$T1" ] && [ "$(nbackups)" = 0 ] && echo 1 || echo 0)" "hand edit: install refuses and writes nothing"
cp -p "$W/rail.keep" "$P/rail.css"; ok "$([ "$(tree)" = "$T0" ] && echo 1 || echo 0)" "(rig back to the start)"

# 3. a failure half way
c=$(run env PORTAL_GO_TEST_FAIL_AFTER=3 bash "$GO")
ok "$([ "$c" = 1 ] && last | grep -q 'NOT INSTALLED.*put back and checked' && echo 1 || echo 0)" "failure half way: says NOT INSTALLED, put back"
ok "$([ "$(tree)" = "$T0" ] && echo 1 || echo 0)" "failure half way: every file, date, owner and folder as before"

# 4. the run is cut off (TERM) half way
c=$(run env PORTAL_GO_TEST_KILL_AFTER=3 bash "$GO")
ok "$([ "$c" = 143 ] && grep -q 'NOT INSTALLED. The run was cut off' "$W/out.txt" && [ "$(tree)" = "$T0" ] && echo 1 || echo 0)" "cut off half way: put back, all as before"

# 5. a web check fails after the files are in
c=$(run env PORTAL_GO_TEST_FAIL=webcheck bash "$GO")
ok "$([ "$c" = 1 ] && last | grep -q 'NOT INSTALLED. A web check failed' && [ "$(tree)" = "$T0" ] && echo 1 || echo 0)" "failed web check: put back, all as before"

# 6. a change with a PHP syntax error never gets in
c=$(run env PORTAL_DRY=1 bash "$GOBAD"); ok "$([ "$c" = 2 ] && grep -q 'PHP syntax error' "$W/out.txt" && echo 1 || echo 0)" "syntax error: check only says BAD"
nb=$(nbackups); c=$(run bash "$GOBAD"); ok "$([ "$c" = 2 ] && [ "$(tree)" = "$T0" ] && [ "$(nbackups)" = "$nb" ] && echo 1 || echo 0)" "syntax error: install refuses and writes nothing"

# 7. a bad backup folder
c=$( ( export PORTAL_DIR="$P" PORTAL_SECURE="$R/nowhere" PORTAL_URL="$URL" PORTAL_RELOAD=0; bash "$GO" ) > "$W/out.txt" 2>&1; echo $? )
ok "$([ "$c" = 2 ] && [ "$(tree)" = "$T0" ] && echo 1 || echo 0)" "no wallaby-secure: stops, writes nothing"
mkdir -p "$P/zz_sec"; T2=$(tree)
c=$( ( export PORTAL_DIR="$P" PORTAL_SECURE="$P/zz_sec" PORTAL_URL="$URL" PORTAL_RELOAD=0; bash "$GO" ) > "$W/out.txt" 2>&1; echo $? )
ok "$([ "$c" = 2 ] && grep -q 'inside the portal folder' "$W/out.txt" && [ "$(tree)" = "$T2" ] && echo 1 || echo 0)" "wallaby-secure inside the portal: refused"
rmdir "${P:?}/zz_sec"

# 8. the real install
nb=$(nbackups); c=$(run bash "$GO"); BK=$(last | sed -n 's/.*Backup: //p')
ok "$([ "$c" = 0 ] && last | grep -q 'INSTALLED OK. 5 files' && echo 1 || echo 0)" "install: says INSTALLED OK"
same=1; ( cd "$G" && git checkout -q master 2>/dev/null || git checkout -q main 2>/dev/null )
for f in rail.css today.php zz_install_test_lib.php zz_newdir/x.js; do [ "$(sha256sum < "$P/$f")" = "$(cd "$G" && git show "HEAD:portal/$f" | sha256sum)" ] || same=0; done
ok "$same" "install: the four new or changed files match the change exactly"
ok "$([ ! -e "$P/tools/migrate_unapproved.php" ] && echo 1 || echo 0)" "install: the removed file is gone"
ok "$([ "$(stat -c '%U %a' "$P/zz_install_test_lib.php")" = "$(stat -c '%U' "$P/lib.php") 644" ] && [ "$(stat -c '%U %a' "$P/rail.css")" = "$(stat -c '%U %a' "$P/lib.php")" ] && echo 1 || echo 0)" "install: owner and mode right on new and changed files"
ok "$([ -n "$BK" ] && [ -f "$BK/BEFORE/rail.css" ] && [ -f "$BK/INSTALLED.txt" ] && case "$BK" in "$R/home/wallabyh/wallaby-secure/"*) true;; *) false;; esac && [ "$(nbackups)" = $((nb+1)) ] && echo 1 || echo 0)" "install: backup is in the real wallaby-secure (through the link)"
ok "$([ -z "$(find "$P" -name 'backup-*' -o -name '*.bak*' -o -name '*.pgo*' | head -1)" ] && echo 1 || echo 0)" "install: no backup or leftover file inside the portal"
ok "$([ "$(curl -s -o /dev/null -w '%{http_code}' "$URL/admin.php")" = 200 ] && [ "$(curl -s -o /dev/null -w '%{http_code}' "$URL/zz_install_test_lib.php")" = 404 ] && [ ! -s "$R/php-errors.log" ] && echo 1 || echo 0)" "install: pages answer, no PHP errors logged"

# 9. run it again
nb=$(nbackups); TI=$(tree); c=$(run bash "$GO")
ok "$([ "$c" = 0 ] && last | grep -q 'ALREADY INSTALLED' && [ "$(tree)" = "$TI" ] && [ "$(nbackups)" = "$nb" ] && echo 1 || echo 0)" "second run: ALREADY INSTALLED, wrote nothing"

# 10. a half-way portal (one file old, the rest new)
cp -p "$BK/BEFORE/rail.css" "$P/rail.css"; c=$(run bash "$GO")
ok "$([ "$c" = 2 ] && grep -q 'half way' "$W/out.txt" && echo 1 || echo 0)" "half-way portal: stops and says so"

# 11. undo by hand from the backup gives back the start, byte for byte
( cd "$BK/BEFORE" && find . -type f | while read -r f; do cp -p "$f" "$P/$f"; done )
rm -f "${P:?}/zz_install_test_lib.php" "${P:?}/zz_newdir/x.js"; rmdir "${P:?}/zz_newdir"
ok "$([ "$(tree)" = "$T0" ] && echo 1 || echo 0)" "undo by hand from the backup: every file as at the start"

pkill -f -- "[-]S 127.0.0.1:$PORT " 2>/dev/null
case "$W" in /tmp/install-test.*) rm -rf "${W:?}";; esac
echo; echo "install tests: $pass passed, $fail failed"
[ "$fail" = 0 ]
