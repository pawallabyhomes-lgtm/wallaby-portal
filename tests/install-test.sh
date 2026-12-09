#!/bin/bash
# Tests for the standard install script (tools/portal-go.head.sh + tools/build-pack.sh).
#   bash tests/install-test.sh        Must end with "0 failed".
# It builds made-up changes, then installs them on a test portal in every way that can go wrong.
# Each test is here because a reviewer showed the script could be broken that way without the tests noticing.
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(dirname "$HERE")
export RIGS=${RIGS:-/tmp/wallaby-rigs}
PORT=${PORT:-8841}; W=$(mktemp -d /tmp/install-test.XXXXXX)
pass=0; fail=0
ok(){ if [ "$1" = 1 ]; then pass=$((pass+1)); echo "PASS $2"; else fail=$((fail+1)); echo "FAIL $2"; [ -f "$W/out.txt" ] && tail -4 "$W/out.txt" | sed 's/^/        | /'; fi; }
t(){ if "$@" >/dev/null 2>&1; then echo 1; else echo 0; fi; }
gc(){ git -c user.name=t -c user.email=t@t commit -q -m "$1"; }
mkdir -p "$W/bin"; printf '#!/bin/bash\nif [ "$1" = list-units ]; then printf "php8.3-fpm.service loaded active running x\\nphp8.4-fpm.service loaded active running x\\nssh.service loaded active running x\\n"; exit 0; fi\nif [ "$1" = reload ]; then echo "reload $2" >> "%s/systemctl.log"; [ -n "${STANDIN_OK:-}" ] && exit 0; [ "$2" != php8.3-fpm.service ]; exit $?; fi\n' "$W" > "$W/bin/systemctl"; chmod +x "$W/bin/systemctl"

# ---- a throwaway repository: a base, a made-up change (IT1), and some bad changes
G="$W/repo"; mkdir -p "$G"; cp -a "$REPO/portal" "$REPO/tools" "$G/"; printf 'out/\n' > "$G/.gitignore"
( cd "$G" && git init -q && git add -A && gc base && git branch -q base
  echo "/* install test */" >> portal/rail.css
  echo "// install test" >> portal/today.php
  printf '<?php\nif (PHP_SAPI !== "cli"){ http_response_code(404); exit; }\n' > portal/zz_install_test_lib.php
  mkdir -p portal/zz_newdir/sub/deep && echo "// new" > portal/zz_newdir/sub/deep/x.js
  git rm -q portal/tools/migrate_unapproved.php
  mkdir -p changes/IT1 && printf 'rail.css\t200\tinstall test' > changes/IT1/checks.tsv      # no final newline, on purpose
  git add -A && gc head && bash tools/build-pack.sh IT1 base HEAD
  # a PHP syntax error
  git checkout -q -b badphp base && printf '<?php\nfunction (\n' > portal/zz_bad.php && git add -A && gc bad && bash tools/build-pack.sh ITBAD base HEAD
  # passes php -l, breaks every page at run time
  git checkout -q -b fatal base && sed -i '1a zz_no_such_function_install_test();' portal/lib.php && git add -A && gc fatal && bash tools/build-pack.sh ITFATAL base HEAD
  # a web check that asks for text the page does not show
  git checkout -q -b needle base && echo "/* x */" >> portal/rail.css && mkdir -p changes/ITNEEDLE && printf '# a note\r\nrail.css\t200\tTEXT-THAT-IS-NOT-THERE\r\n' > changes/ITNEEDLE/checks.tsv && git add -A && gc needle && bash tools/build-pack.sh ITNEEDLE base HEAD
  # an extra web check that wants a different answer code
  git checkout -q -b code base && echo "/* z */" >> portal/rail.css && mkdir -p changes/ITCODE && printf 'rail.css\t404\t\n' > changes/ITCODE/checks.tsv && git add -A && gc code && bash tools/build-pack.sh ITCODE base HEAD
  # only a file mode changes
  git checkout -q -b modeonly base && chmod +x portal/rail.css && echo "/* y */" >> portal/today.php && git add -A && gc mode && bash tools/build-pack.sh ITMODE base HEAD
  # a file name with a space must stop the build
  git checkout -q -b space base && echo x > "portal/zz bad name.js" && git add -A && gc space && { bash tools/build-pack.sh ITSPACE base HEAD; echo "rc=$?"; }
  git checkout -q base ) > "$W/build.txt" 2>&1
for p in IT1 ITBAD ITFATAL ITNEEDLE ITMODE ITCODE; do cp "$G/out/$p-go.sh" "$W/" 2>/dev/null; done
GO="$W/IT1-go.sh"
ok "$(t test -s "$GO")" "build: the install script was built"
ok "$(grep -q 'STOPPED: the file name .zz bad name.js' "$W/build.txt" && grep -q 'rc=1' "$W/build.txt" && [ ! -e "$G/out/ITSPACE-go.sh" ] && echo 1 || echo 0)" "build: a file name with a space stops the build"
ok "$(grep -q 'rail.css changed only its mode' "$W/build.txt" && echo 1 || echo 0)" "build: a mode-only change is left out and said so"
ok "$([ -z "$(ls -d /tmp/build-pack.* 2>/dev/null)" ] && echo 1 || echo 0)" "build: no work folder left behind"

# a hand-made script: the real head with a crafted file list (what build-pack can never make)
craft(){ # craft <out> <action> <path> : a script whose one file-list line would really install if no guard stopped it
  local d before="-" after; d=$(mktemp -d /tmp/install-test-craft.XXXXXX); mkdir -p "$d/files/$(dirname "$3")" 2>/dev/null
  echo "crafted" > "$d/files/$3" 2>/dev/null; after=$(echo "crafted" | sha256sum | cut -d' ' -f1)
  if [ "$2" = M ]; then before=$(sha256sum "$P/$3" | cut -d' ' -f1); fi
  printf '%s\t%s\t%s\t%s\n' "$2" "$3" "$before" "$after" > "$d/MANIFEST.tsv"; printf 'admin.php\t200,302,303\t\n' > "$d/CHECKS.tsv"
  sed '/^__PAYLOAD__$/q' "$GO" > "$1"; tar -cz -C "$d" MANIFEST.tsv CHECKS.tsv files 2>/dev/null | base64 >> "$1"
  case "$d" in /tmp/install-test-craft.*) rm -rf "${d:?}";; esac
}

rig(){ bash "$REPO/tools/mkrig.sh" "$1" "$PORT" > "$W/rig.log" 2>&1; R="$RIGS/$1"; P="$R/var/www/portal"; SEC="$R/var/wallaby-secure"; URL="http://127.0.0.1:$PORT"; }
tree(){ ( cd "$P" && find . -path ./data -prune -o -type f -printf '%p %m %u %g %s %T@\n' | sort; find . -path ./data -prune -o \( -type d -o -type l \) -printf '%p %y %m %u %g %l\n' | sort; find . -path ./data -prune -o -type f -print0 | sort -z | xargs -0 sha256sum ) | sha256sum | cut -d' ' -f1; }
datatree(){ ( cd "$P" && find data config.php -type f -print0 | sort -z | xargs -0 sha256sum; find data -printf '%p %y\n' | sort ) | sha256sum | cut -d' ' -f1; }
nbackups(){ ls -d "$R"/home/wallabyh/wallaby-secure/backup-* 2>/dev/null | wc -l; }
run(){ ( export PORTAL_DIR="$P" PORTAL_SECURE="$SEC" PORTAL_URL="$URL" PORTAL_RELOAD=0; "$@" ) > "$W/out.txt" 2>&1; echo $?; }
last(){ tail -1 "$W/out.txt"; }

rig it; T0=$(tree); D0=$(datatree); cp -p "$P/today.php" "$W/today.keep"
ok "$(t test -L "$SEC")" "the rig's wallaby-secure is a link, as on the server"

# 1. check only, in every spelling
c=$(run env PORTAL_DRY=1 bash "$GO")
ok "$([ "$c" = 0 ] && last | grep -q 'CHECK ONLY. 5 files would change. 0 problems' && echo 1 || echo 0)" "check only: says 5 files, 0 problems"
ok "$([ "$(tree)" = "$T0" ] && [ "$(nbackups)" = 0 ] && echo 1 || echo 0)" "check only: wrote nothing, made no backup"
allok=1; for v in yes true on 2 ' 1' no; do c=$(run env PORTAL_DRY="$v" bash "$GO"); { [ "$c" = 0 ] && last | grep -q 'CHECK ONLY' && [ "$(tree)" = "$T0" ] && [ "$(nbackups)" = 0 ]; } || allok=0; done
ok "$allok" "check only: PORTAL_DRY=yes, true, on, 2, ' 1', no all mean check only"
c=$( ( export PORTAL_DIR="$P" PORTAL_SECURE="$R/nowhere" PORTAL_URL="$URL" PORTAL_RELOAD=0 PORTAL_DRY=1; bash "$GO" ) > "$W/out.txt" 2>&1; echo $? )
ok "$([ "$c" = 2 ] && grep -q 'BAD  backup folder' "$W/out.txt" && echo 1 || echo 0)" "check only: a missing wallaby-secure is a BAD line"

# 2. a file changed on the server since the master copy
cp -p "$P/rail.css" "$W/rail.keep"; echo "/* hand edit */" >> "$P/rail.css"; T1=$(tree)
c=$(run env PORTAL_DRY=1 bash "$GO"); ok "$([ "$c" = 2 ] && grep -q 'BAD  rail.css' "$W/out.txt" && echo 1 || echo 0)" "hand edit: check only says BAD and stops"
c=$(run bash "$GO"); ok "$([ "$c" = 2 ] && [ "$(tree)" = "$T1" ] && [ "$(nbackups)" = 0 ] && echo 1 || echo 0)" "hand edit: install refuses and writes nothing"
cp -p "$W/rail.keep" "$P/rail.css"; ok "$([ "$(tree)" = "$T0" ] && echo 1 || echo 0)" "(rig back to the start)"

# 3. a new file whose name is already taken by something else; a target that is a link
echo "other" > "$P/zz_install_test_lib.php"; c=$(run bash "$GO")
ok "$([ "$c" = 2 ] && grep -q 'BAD  zz_install_test_lib.php: something else' "$W/out.txt" && [ "$(cat "$P/zz_install_test_lib.php")" = other ] && echo 1 || echo 0)" "new file name already taken: refused, the other file is untouched"
rm -f "${P:?}/zz_install_test_lib.php"
echo "outside" > "$R/outside.txt"; mv "$P/rail.css" "$W/rail.real"; ln -s "$R/outside.txt" "$P/rail.css"; c=$(run bash "$GO")
ok "$([ "$c" = 2 ] && grep -q 'is a link' "$W/out.txt" && [ "$(cat "$R/outside.txt")" = outside ] && echo 1 || echo 0)" "target is a link: refused, the file outside the portal is untouched"
rm -f "${P:?}/rail.css"; mv "$W/rail.real" "$P/rail.css"; ok "$([ "$(tree)" = "$T0" ] && echo 1 || echo 0)" "(rig back to the start)"

# 4. the guard: a hand-made script may never reach data/ or a settings file
allok=1; ng=0
for spec in "A data/zz.json" "A ./data/zz.json" "A .//data/zz.json" "A sub/../data/zz.json" "A DATA/zz.json" "M config.php" "A config.php.bak" "A sub/notion_config.php" "A /tmp/zz_abs" "A zz name.js" "A zzlink/zz.json"; do
  act=${spec%% *}; rel=${spec#* }; ng=$((ng+1)); ln -sfn data "$P/zzlink"
  craft "$W/craft-go.sh" "$act" "$rel"; c=$(run bash "$W/craft-go.sh"); rm -f "${P:?}/zzlink"
  { [ "$c" = 2 ] && grep -q "BAD  " "$W/out.txt" && ! grep -q "missing from this script" "$W/out.txt" && [ "$(tree)" = "$T0" ] && [ "$(datatree)" = "$D0" ] && [ ! -e /tmp/zz_abs ]; } || { allok=0; echo "        guard let through, or refused for the wrong reason: $rel (exit $c)"; grep "BAD" "$W/out.txt" | head -2 | sed 's/^/          /'; }
done
ok "$allok" "guard: $ng crafted paths into data/, config files, links and outside are each refused by the guard, nothing written"

# 5. failures after writing starts: each must put everything back exactly
c=$(run env PORTAL_GO_TEST_FAIL_AFTER=3 bash "$GO")
ok "$([ "$c" = 1 ] && last | grep -q 'NOT INSTALLED.*put back and checked' && [ "$(tree)" = "$T0" ] && echo 1 || echo 0)" "failure half way: exit 1, every file, date, owner and folder as before"
for sig in TERM INT HUP; do c=$(run env PORTAL_GO_TEST_KILL_AFTER=3 PORTAL_GO_TEST_KILL_SIG=$sig bash "$GO")
  ok "$([ "$c" = 1 ] && grep -q 'NOT INSTALLED. The run was cut off' "$W/out.txt" && [ "$(tree)" = "$T0" ] && echo 1 || echo 0)" "cut off half way ($sig): exit 1, put back, all as before"; done
c=$(run env PORTAL_GO_TEST_CORRUPT_AFTER=1 bash "$GO")
ok "$([ "$c" = 1 ] && grep -qE 'changed on the server during the run|not right after the copy' "$W/out.txt" && [ "$(tree)" = "$T0" ] && echo 1 || echo 0)" "a file damaged during the copy is noticed (sha256 after the copy): put back"
c=$(run env PORTAL_GO_TEST_FAIL=webcheck bash "$GO")
ok "$([ "$c" = 1 ] && last | grep -q 'NOT INSTALLED. A web check failed' && [ "$(tree)" = "$T0" ] && echo 1 || echo 0)" "forced web-check failure: put back, all as before"
nb=$(nbackups); c=$( ( export PORTAL_DIR="$P" PORTAL_SECURE="$SEC" PORTAL_URL="http://127.0.0.1:9" PORTAL_RELOAD=0; bash "$GO" ) > "$W/out.txt" 2>&1; echo $? )
ok "$([ "$c" = 2 ] && grep -q 'could not be reached' "$W/out.txt" && grep -q 'even before the change' "$W/out.txt" && [ "$(tree)" = "$T0" ] && [ "$(nbackups)" = "$nb" ] && echo 1 || echo 0)" "portal cannot be reached: stopped by the web checks BEFORE the change, nothing written, no backup"
c=$(run env PORTAL_DRY=1 bash "$GO"); ok "$(grep -q 'all answered as expected' "$W/out.txt" && echo 1 || echo 0)" "check only: runs the standard web checks on the portal as it is now"
run env PORTAL_DRY=1 bash "$GO" >/dev/null; NL=$(( $(wc -l < "$W/out.txt") - 3 ))   # the lines printed before the first file is written
nb=$(nbackups); ( export PORTAL_DIR="$P" PORTAL_SECURE="$SEC" PORTAL_URL="$URL" PORTAL_RELOAD=0 PORTAL_GO_TEST_FAIL=webcheck; bash "$GO" 2>&1 | head -"$NL" > "$W/out.txt" ); sleep 6
ok "$([ "$(nbackups)" = $((nb+1)) ] && [ "$(tree)" = "$T0" ] && echo 1 || echo 0)" "the reader of the output goes away just before the files go in (| head -$NL): the run still finishes and puts back"
c=$(run bash "$W/ITFATAL-go.sh")
ok "$([ "$c" = 1 ] && grep -q 'shows a PHP error\|answered 500' "$W/out.txt" && [ "$(tree)" = "$T0" ] && echo 1 || echo 0)" "a change that passes php -l but breaks the pages: caught by the web checks, put back"
c=$(run bash "$W/ITNEEDLE-go.sh")
ok "$([ "$c" = 1 ] && grep -q 'does not show: TEXT-THAT-IS-NOT-THERE' "$W/out.txt" && [ "$(tree)" = "$T0" ] && echo 1 || echo 0)" "an extra web check from checks.tsv (CRLF, a note line) is really run: put back"
c=$(run bash "$W/ITCODE-go.sh")
ok "$([ "$c" = 1 ] && grep -q 'rail.css answered 200 (wanted 404)' "$W/out.txt" && [ "$(tree)" = "$T0" ] && echo 1 || echo 0)" "a web check that gets the wrong answer code fails the install: put back"
c=$(run env PORTAL_GO_TEST_TOUCH=2 bash "$GO")
ok "$([ "$c" = 1 ] && grep -q 'today.php changed on the server during the run' "$W/out.txt" && [ "$(tail -1 "$P/today.php")" = "// hand" ] && [ "$(sha256sum < "$P/rail.css")" = "$(sha256sum < "$W/rail.keep")" ] && echo 1 || echo 0)" "a hand edit made during the run is caught, KEPT (not overwritten), and the files the run wrote are put back"
cp -p "$W/today.keep" "$P/today.php"; ok "$([ "$(tree)" = "$T0" ] && echo 1 || echo 0)" "(rig back to the start)"
nb=$(nbackups); c=$(run env PORTAL_GO_TEST_KILL_EARLY=1 bash "$GO")
ok "$([ "$c" = 2 ] && grep -q 'cut off before any portal file was changed' "$W/out.txt" && [ "$(tree)" = "$T0" ] && [ "$(nbackups)" = "$nb" ] && echo 1 || echo 0)" "cut off before any change: exit 2, says so, nothing written"
: > "$W/systemctl.log"
c=$( ( export PATH="$W/bin:$PATH" STANDIN_OK=1 PORTAL_DIR="$P" PORTAL_SECURE="$SEC" PORTAL_URL="$URL" PORTAL_GO_TEST_KILL_IN_MKDIR=1; bash "$GO" ) > "$W/out.txt" 2>&1; echo $? )
ok "$([ "$c" = 1 ] && grep -q 'The run was cut off' "$W/out.txt" && [ "$(tree)" = "$T0" ] && grep -qx 'reload php8.3-fpm.service' "$W/systemctl.log" && grep -qx 'reload php8.4-fpm.service' "$W/systemctl.log" && ! grep -q WARNING "$W/out.txt" && echo 1 || echo 0)" "cut off while making a new folder: folder removed, all put back, both php-fpm services reloaded by name"
c=$(run env PORTAL_GO_TEST_FAIL_AFTER=3 PORTAL_GO_TEST_BREAK_BACKUP=1 bash "$GO")
ok "$([ "$c" = 3 ] && last | grep -q 'THE PUT-BACK IS NOT COMPLETE' && ! grep -q 'Every file was put back' "$W/out.txt" && echo 1 || echo 0)" "backup list unreadable at put-back: exit 3, says NOT COMPLETE, never says put back"
BKB=$(ls -d "$R"/home/wallabyh/wallaby-secure/backup-IT1-* | tail -1); mv "$BKB/MANIFEST.gone" "$BKB/MANIFEST.tsv"
( cd "$BKB/BEFORE" && find . -type f | while read -r f; do cp -p "$f" "$P/$f"; done ); rm -f "${P:?}/zz_install_test_lib.php" "${P:?}/zz_newdir/sub/deep/x.js"; rmdir "${P:?}/zz_newdir/sub/deep" "${P:?}/zz_newdir/sub" "${P:?}/zz_newdir" 2>/dev/null
ok "$([ "$(tree)" = "$T0" ] && echo 1 || echo 0)" "(the hand steps printed in that message bring the rig back to the start)"

# 6. a change with a PHP syntax error never gets in
c=$(run env PORTAL_DRY=1 bash "$W/ITBAD-go.sh"); ok "$([ "$c" = 2 ] && grep -q 'PHP syntax error' "$W/out.txt" && echo 1 || echo 0)" "syntax error: check only says BAD"
nb=$(nbackups); c=$(run bash "$W/ITBAD-go.sh"); ok "$([ "$c" = 2 ] && [ "$(tree)" = "$T0" ] && [ "$(nbackups)" = "$nb" ] && echo 1 || echo 0)" "syntax error: install refuses and writes nothing"

# 7. a bad backup folder
c=$( ( export PORTAL_DIR="$P" PORTAL_SECURE="$R/nowhere" PORTAL_URL="$URL" PORTAL_RELOAD=0; bash "$GO" ) > "$W/out.txt" 2>&1; echo $? )
ok "$([ "$c" = 2 ] && [ "$(tree)" = "$T0" ] && echo 1 || echo 0)" "no wallaby-secure: stops, writes nothing"
mkdir -p "$P/zz_sec"; ln -s "$P/zz_sec" "$R/seclink"; T2=$(tree)
c=$( ( export PORTAL_DIR="$P" PORTAL_SECURE="$R/seclink" PORTAL_URL="$URL" PORTAL_RELOAD=0; bash "$GO" ) > "$W/out.txt" 2>&1; echo $? )
ok "$([ "$c" = 2 ] && grep -q 'inside the portal folder' "$W/out.txt" && [ "$(tree)" = "$T2" ] && echo 1 || echo 0)" "wallaby-secure inside the portal, through a link: refused"
rmdir "${P:?}/zz_sec"; rm -f "${R:?}/seclink"

# 8. two runs at once: one installs, the other is refused; then undo by hand to go on
nb=$(nbackups)
: > "$R/php-errors.log"   # the broken change in test 5 wrote errors there on purpose
( export PORTAL_DIR="$P" PORTAL_SECURE="$SEC" PORTAL_URL="$URL" PORTAL_RELOAD=0 PORTAL_GO_TEST_HOLD=3; bash "$GO" > "$W/outA.txt" 2>&1; echo $? > "$W/rcA" ) &
sleep 1; c=$(run bash "$GO"); wait
ok "$([ -e /run/portal-go.lock ] && [ "$c" = 2 ] && grep -q 'Another install is running' "$W/out.txt" && [ "$(cat "$W/rcA")" = 0 ] && tail -1 "$W/outA.txt" | grep -q 'INSTALLED OK' && [ "$(nbackups)" = $((nb+1)) ] && echo 1 || echo 0)" "two runs at once: the second is refused, the first installs"
BK=$(tail -1 "$W/outA.txt" | sed -n 's/.*Backup: //p'); cp "$W/outA.txt" "$W/out.txt"

# 9. the real install (the first of the two runs above)
same=1; for f in rail.css today.php zz_install_test_lib.php zz_newdir/sub/deep/x.js; do [ "$(sha256sum < "$P/$f")" = "$(cd "$G" && git show "master:portal/$f" 2>/dev/null | sha256sum)" ] || [ "$(sha256sum < "$P/$f")" = "$(cd "$G" && git show "main:portal/$f" 2>/dev/null | sha256sum)" ] || same=0; done
ok "$same" "install: the four new or changed files match the change exactly"
ok "$([ ! -e "$P/tools/migrate_unapproved.php" ] && echo 1 || echo 0)" "install: the removed file is gone"
own=$(stat -c '%U:%G' "$P/lib.php")
ok "$([ "$(stat -c '%U:%G %a' "$P/zz_install_test_lib.php")" = "$own 644" ] && [ "$(stat -c '%U:%G %a' "$P/rail.css")" = "$(stat -c '%U:%G %a' "$P/lib.php")" ] && echo 1 || echo 0)" "install: owner and mode right on new and changed files"
dok=1; for d in zz_newdir zz_newdir/sub zz_newdir/sub/deep; do [ "$(stat -c '%U:%G %a' "$P/$d")" = "$own 755" ] || dok=0; done
ok "$([ "$dok" = 1 ] && [ "$(stat -c '%U:%G %a' "$P/zz_newdir/sub/deep/x.js")" = "$own 644" ] && [ "$(curl -s -o /dev/null -w '%{http_code}' "$URL/zz_newdir/sub/deep/x.js")" = 200 ] && echo 1 || echo 0)" "install: new folders three levels deep are owned like the portal, mode 755, and the web server can read the file"
ok "$([ -n "$BK" ] && [ -f "$BK/BEFORE/rail.css" ] && [ -f "$BK/INSTALLED.txt" ] && case "$BK" in "$R/home/wallabyh/wallaby-secure/"*) true;; *) false;; esac && echo 1 || echo 0)" "install: backup is in the real wallaby-secure (through the link)"
ok "$([ "$(stat -c '%a' "$BK")" = 700 ] && [ "$(stat -c '%a %U' "$BK/BEFORE/rail.css")" = "$(stat -c '%a %U' "$W/rail.keep")" ] && echo 1 || echo 0)" "install: backup folder is locked (700); the files in it keep their own mode and owner"
ok "$([ -z "$(find "$P" -path "$P/data" -prune -o \( -name 'backup-*' -o -name '*.bak*' -o -name '*.pgo*' -o -name '*.tmp' \) -print | head -1)" ] && echo 1 || echo 0)" "install: no backup or leftover file inside the portal"
ok "$([ "$(curl -s -o /dev/null -w '%{http_code}' "$URL/admin.php")" = 200 ] && [ "$(curl -s -o /dev/null -w '%{http_code}' "$URL/zz_install_test_lib.php")" = 404 ] && [ ! -s "$R/php-errors.log" ] && echo 1 || echo 0)" "install: pages answer, the new library answers 404, no PHP error logged"
ok "$(sed '1,/^__PAYLOAD__$/d' "$GO" | base64 -d | tar -xzO CHECKS.tsv | grep -q "^rail.css	200	install test$" && echo 1 || echo 0)" "build: the extra web check from a checks.tsv with no final newline is in the script"

# 10. run it again
nb=$(nbackups); TI=$(tree); c=$(run bash "$GO")
ok "$([ "$c" = 0 ] && last | grep -q 'ALREADY INSTALLED' && [ "$(tree)" = "$TI" ] && [ "$(nbackups)" = "$nb" ] && echo 1 || echo 0)" "second run: ALREADY INSTALLED, wrote nothing"

# 11. a half-way portal (one file old, the rest new)
cp -p "$BK/BEFORE/rail.css" "$P/rail.css"; c=$(run bash "$GO")
ok "$([ "$c" = 2 ] && grep -q 'half way' "$W/out.txt" && echo 1 || echo 0)" "half-way portal: stops and says so"

# 12. undo by hand from the backup gives back the start, byte for byte
( cd "$BK/BEFORE" && find . -type f | while read -r f; do cp -p "$f" "$P/$f"; done )
rm -f "${P:?}/zz_install_test_lib.php" "${P:?}/zz_newdir/sub/deep/x.js"; rmdir "${P:?}/zz_newdir/sub/deep" "${P:?}/zz_newdir/sub" "${P:?}/zz_newdir"
ok "$([ "$(tree)" = "$T0" ] && echo 1 || echo 0)" "undo by hand from the backup: every file as at the start"

# 13. a mode-only change is left out, so the second run is ALREADY INSTALLED
c=$(run bash "$W/ITMODE-go.sh"); c2=$(run bash "$W/ITMODE-go.sh")
ok "$([ "$c" = 0 ] && [ "$c2" = 0 ] && last | grep -q 'ALREADY INSTALLED' && [ "$(stat -c %a "$P/rail.css")" = 644 ] && echo 1 || echo 0)" "mode-only change: installs the real change, second run ALREADY INSTALLED, mode untouched"

# 14. php-fpm reload, with a stand-in systemctl that has two PHP versions running
: > "$W/systemctl.log"
c=$( ( export PATH="$W/bin:$PATH" PORTAL_DIR="$P" PORTAL_SECURE="$SEC" PORTAL_URL="$URL" PORTAL_GO_TEST_FAIL_AFTER=1; bash "$W/ITNEEDLE-go.sh" ) > "$W/out.txt" 2>&1; echo $? )
ok "$([ "$c" = 1 ] && grep -q 'reload php8.4-fpm.service' "$W/systemctl.log" && grep -q 'reload php8.3-fpm.service' "$W/systemctl.log" && grep -q 'WARNING: could not reload php8.3-fpm.service' "$W/out.txt" && echo 1 || echo 0)" "put-back reloads every running php-fpm, and says so when a reload fails"

pkill -f -- "[-]S 127.0.0.1:$PORT " 2>/dev/null
case "$W" in /tmp/install-test.*) rm -rf "${W:?}";; esac
echo; echo "install tests: $pass passed, $fail failed"
[ "$fail" = 0 ]
