# Review of the standard install script (portal-go), round 1

Reviewer: independent agent, did not build it. Date: 8 Dec 2026.
Reviewed: `tools/portal-go.head.sh`, `tools/build-pack.sh`, `tests/install-test.sh`, `out/P0-go.sh`
(sha256 b66d4dde...7ee36d, its head is byte-identical to the head script with the three names filled in).
All work was done in copies (`/tmp/review/repo`, rigs in `/tmp/review-rigs`, ports 8900 to 8950). Nothing in
`/home/claude/wallaby-portal` was changed. Every finding below was reproduced; the commands are given.

## 1. Verdict

**NOT YET.** The core (sha check, backup, put-back on failure and on INT/TERM/HUP) is sound and P0 itself
installs cleanly on a live-like rig, but three faults can leave the live portal changed with no check and no
put-back, or install without approval: a closed output pipe (`| head -20` on P0 hits it exactly), a new folder
two levels deep (files unreadable by the web server, reported INSTALLED OK), and any `PORTAL_DRY` value other
than the exact text `1` doing a real install. All three are one-line or few-line fixes.

Counts: 3 blockers, 12 should-fix, 16 notes.

Setup used in the reproductions:

```
cp -a /home/claude/wallaby-portal /tmp/review/repo ; cd /tmp/review ; export RIGS=/tmp/review-rigs
# rig NAME PORT [code]  = bash repo/tools/mkrig.sh NAME PORT [code] > log ; P=$RIGS/NAME/var/www/portal ; SEC=$RIGS/NAME/var/wallaby-secure ; URL=http://127.0.0.1:PORT
# go CMD...             = PORTAL_DIR=$P PORTAL_SECURE=$SEC PORTAL_URL=$URL PORTAL_RELOAD=0 CMD...
# tree                  = sha256 over name, type, mode, owner, size, mtime and content of everything outside data/
# IT1-go.sh             = a 5-file test change like the builder's (2 changed, 1 new php, 1 new file in a new folder, 1 removed)
```

## 2. BLOCKERS

### B1. If the reader of the output goes away, the script dies after the files are in: no web checks, no put-back, no final line

What happens: SIGPIPE is not handled in the main flow (only inside `restore`). After the check listing the
script prints nothing until `Web checks on ...`. If stdout is a pipe whose reader has exited by then, that
`say` kills the script. The files are already copied. The web checks never run, nothing is put back, there is
no `INSTALLED.txt`, the exit code is 141. For P0 the listing is 16 files + 4 lines = 20 lines, so the very
common `| head -20` triggers it exactly. In general it triggers for `head -N` with N from files+4 up to
files+4+(number of failure lines), and for `| less` when the operator quits early.

Reproduction (P0, web server stopped so the web checks would have failed and put everything back):

```
rig p0c 8903 /home/claude/snap/code ; T0=$(tree) ; pkill -f -- "[-]S 127.0.0.1:8903 "
go bash repo/out/P0-go.sh 2>&1 | head -20 | tail -2 ; echo "rc=${PIPESTATUS[0]}"
[ "$(tree)" = "$T0" ] && echo same || echo CHANGED ; ls $SEC/*/
```

Observed:

```
  OK   will change   tools/migrate_unapproved.php

rc=141
CHANGED
BEFORE
MANIFEST.tsv
```

Control, same rig state without the pipe: six `answered 000` lines, then
`>>> P0: NOT INSTALLED. A web check failed. Every file was put back and checked (sha256).`, rc=1, tree same.
With the web server up and `| head -20`: rc=141, all 16 files installed, no final line; a second run says
ALREADY INSTALLED. Same result with IT1 and `| head -9`.

Suggested fix: `trap '' PIPE` on the line with `set -u` (then a failed `say` is just a failed printf and the
flow, including put-back, carries on). Verified: with that one change the `| head -9` case ends rc=1, tree
same. Also tell Web Developer in HANDOFF never to pipe the install run into `head`; use `2>&1 | tee file`.

### B2. A new folder two levels deep is left root-owned, mode 700: the new files cannot be read by the web server, and the run says INSTALLED OK. After a put-back the folder is left behind

What happens: `mkdir -p "$P/$d"` runs under `umask 077`; only the last folder gets `chown`/`chmod 755`. The
folder above it stays `root:root 700`, so www-data (php-fpm, Caddy) cannot enter it. No web check looks at
the new files, so the run ends INSTALLED OK. `MADE_DIRS` also records only the last folder, so a put-back
removes `a/b` and leaves `a` (root, 700) inside the portal while saying everything was put back. A second,
separate symptom of the same list: `for d in $MADE_DIRS` splits on spaces, so a new folder with a space in
its name is never removed on put-back.

Reproduction:

```
# pack NEST: adds portal/zz_a/zz_b/x.js and appends one line to rail.css
rig a 8905 ; go bash NEST-go.sh | tail -1
ls -ld $P/zz_a $P/zz_a/zz_b ; runuser -u www-data -- cat $P/zz_a/zz_b/x.js ; curl -s -o /dev/null -w '%{http_code}\n' $URL/zz_a/zz_b/x.js
rig a 8905 ; T0=$(tree) ; go env PORTAL_GO_TEST_FAIL=webcheck bash NEST-go.sh | tail -1 ; ls -ld $P/zz_a
```

Observed:

```
>>> NEST: INSTALLED OK. 2 files. Backup: ...
drwx------ 3 root     root     ... zz_a
drwxr-xr-x 2 www-data www-data ... zz_a/zz_b
cat: .../zz_a/zz_b/x.js: Permission denied
404
>>> NEST: NOT INSTALLED. A web check failed. Every file was put back and checked (sha256). ...
drwx------ 2 root root ... zz_a          (tree differs from before)
```

Pack SPACE (new folder `zz d ir`): after the forced failure `zz d ir` is still in the portal, tree differs.

Suggested fix: create folders one level at a time (walk the path from the top), `chown --reference` and
`chmod 755` each one made, record each in an array (`MADE_DIRS+=("$d")`, deepest first) and remove them with
`rmdir` in a quoted loop. Have the put-back check that every made folder is gone and count that in `okr`.
Add a test with a two-level new folder and one with a space.

### B3. `PORTAL_DRY` set to anything but the exact text `1` does a real install

What happens: line 62 tests `[ "$DRY" = 1 ]`. `PORTAL_DRY=yes`, `true`, `on`, `2` or ` 1` all fall through to
a real install on live, before the owner has said yes.

Reproduction: `rig u 8909 ; go env PORTAL_DRY=yes bash IT1-go.sh | tail -1` (repeated for true, 2, ' 1', on).
Observed each time: `>>> IT1: INSTALLED OK. 5 files. Backup: ...`, rc=0, tree changed.

Suggested fix: treat any value other than empty or `0` as check-only (`case "$DRY" in ""|0) ;; *) check
only;; esac`). Safer still: make check-only the default and require `PORTAL_GO=install` for the real run,
so a mistyped or missing variable can never install.

## 3. SHOULD-FIX

### S1. The put-back can say "Every file was put back and checked" when nothing was put back

`restore` reads `$B/MANIFEST.tsv`. If that file cannot be read, the loop does not run, `okr` stays 1 and the
all-clear message is printed. Reproduction: insert `mv "$B" "$B.gone"` before line 127 and run with
`PORTAL_GO_TEST_FAIL_AFTER=5`. Observed: a bash "No such file or directory" line, then
`>>> IT1: NOT INSTALLED. ... Every file was put back and checked (sha256). Backup kept: ...`, rc=1, and the
portal is still fully changed. The trigger (backup folder vanishing mid-run) is unlikely; the result is the
worst kind of false message. Fix: loop over `$T/MANIFEST.tsv`, count the lines handled, and set `okr=0` if the
count is not `$n` or the backup folder is missing.

### S2. No lock: two runs at once can end with "INSTALLED OK" while the portal holds the old code

Reproduction: `PORTAL_GO_TEST_FAIL=webcheck bash IT1-go.sh & bash IT1-go.sh ; wait` on one rig. Observed:
run A `NOT INSTALLED. A web check failed. Every file was put back`, run B `INSTALLED OK. 5 files`, rc 0, and a
check-only run afterwards lists all 5 files as `will change` (old code is live). Two normal runs at once both
say INSTALLED OK and make two backups. Fix: `exec 9>/run/lock/portal-go.lock; flock -n 9 || stop "Another
install is running."` before the check phase (lock file outside the portal).

### S3. The data/config guard is a text match and can be walked around

Hand-built file lists (build-pack cannot emit the first two from git): `./data/evil1.json` and
`.//data/evil6.json` are accepted and written into `data/`; `zz_dl/evil4.json` is written into `data/` when
`zz_dl` is a link to `data` inside the portal; `config.php.bak` and `DATA/x` are accepted.
Reproduction: one-line MANIFEST `A<TAB>./data/evil1.json<TAB>-<TAB><sha>` packed with the head script, then
install. Observed: `>>> G1: INSTALLED OK`, `data/evil1.json` exists owned by www-data. Refused correctly:
`data/x`, `sub/../data/x`, `config.php`, `./config.php`, `sub/config.php`, `sub//config.php`, absolute paths.
The live code snapshot has no links, so today this needs a hand-made payload; it is the last line of defence
for "never touches data/" and should not depend on spelling. Fix: refuse any `rel` with a leading `./`, an
empty or `.` part, `//`, or a part starting with `-`; then resolve `readlink -m "$P/$rel"` and refuse unless
it is under `$P/`, not under `$(readlink -f "$P/data")/`, and its base name does not start with `config.php`.

### S4. Links are followed

Reproduction and observed, on IT1:
- `rail.css` replaced by a link to a file outside the portal with the same content: check says
  `OK will change`, install INSTALLED OK, and the file OUTSIDE the portal is overwritten.
- The file to remove is a link, install then fails: put-back says all put back, but the link has become a
  regular file (`-rw-r--r--`), tree differs.
- A dangling link where a new file should go: check says `OK new file`, the copy fails (good), put-back
  deletes the link that was there before the run.
Fix: in the check phase, refuse (`BAD`) when `$P/$rel` or any folder on the way is a link (`[ -L ]`).

### S5. A change that only flips a file's mode breaks "second run says ALREADY INSTALLED"

`git diff --name-status` reports `M` with before sha = after sha. The script counts that file as "will
change" for ever and never applies the mode. Reproduction: pack MODE (`chmod +x rail.css` plus one line in
today.php): first run INSTALLED OK, mode still 644; second run
`BAD  1 of 2 files are already new and 1 are not: the portal is half way`, rc=2. Pack MODEONLY: installs
"OK" on every run, a new backup each time. Fix: build-pack drops entries where before = after (or fails the
build and says mode changes are not supported).

### S6. build-pack mishandles file names git puts in quotes (non-ASCII, tab, quote, backslash) and hides failures

Reproduction: base has `portal/zz_café.js`, head deletes it. `bash tools/build-pack.sh UNIDEL ...` prints
`fatal: path '"portal/zz_caf\303\251.js"' does not exist` and still exits 0 with a pack whose list is
`D  "portal/zz_caf\303\251.js"  e3b0c442...` (the sha of nothing). On the server:
`in   already gone  "portal/zz_caf\303\251.js"` and `>>> UNIDEL: ALREADY INSTALLED`, the file stays. Adding
such a file fails the build (rc 128), which is safe. Fix: `set -o pipefail`; use
`git -c core.quotePath=false diff -z` or simply refuse any path outside `[A-Za-z0-9._/-]` at build time;
also check in build-pack that every path starts with `portal/`.

### S7. An extra web check on the last line of `checks.tsv` is silently dropped if the file has no final newline

Reproduction: `changes/K1/checks.tsv` = `admin.php<TAB>200<TAB>THIS-TEXT-IS-NOT-ON-THE-PAGE` with no newline
at the end. Observed: INSTALLED OK. With a newline: `admin.php does not show: ...`, put back, rc=1. Related,
safe but confusing: a CRLF file makes every needle fail, and `# comment` lines are run as pages
(`# note answered 000 (wanted )`). Fix: in build-pack, strip CR, drop blank and `#` lines, validate three
fields, always end with a newline; in the script use `while read ... || [ -n "$path" ]`.

### S8. The web checks only see signed-out pages; a fatal error on a signed-in page or on any other page is not noticed

Reproduction (php -l passes in all cases):
- F1: `today.php` (one of the three checked pages) gets a function declared twice inside `if (true){}` after
  `require_admin()`. Result: INSTALLED OK; signed in, today.php shows `Fatal error`.
- F2: `job.php` calls an undefined function on its first line. Result: INSTALLED OK; every job page is
  fatal (also for clients).
- F3: the same double declaration at the end of `lib.php`. Result: caught, put back (good).
- F4: `costs.js` replaced by broken JavaScript. Result: INSTALLED OK (nothing checks non-PHP files).
This is the known limit from the house rules, confirmed. The rig page test (`tests/pages.py`, 191 signed-in
pages) is what really protects here, so it must stay mandatory before every build. Suggested additions:
note the size of the php-fpm/PHP error log before the copy and fail (put back) if a new `PHP Fatal`/`Parse
error` line appears by the end of the web checks; add at least one job page and `job.php` itself to the
default checks; let build-pack add a check line for every changed top-level `.php` page.

### S9. php-fpm reload: wrong service with two versions, failures are silent, "no service found" is silent

With a stand-in `systemctl`: units `php8.3-fpm` and `php8.4-fpm` both running -> only
`systemctl reload php8.3-fpm.service` is called. A unit named `phpsessionclean-fpm-helper...` listed first is
picked instead of fpm. Reload exiting 1 -> still INSTALLED OK, nothing said. Unit in failed state (systemd
prints a bullet first) -> no reload at all, nothing said. If opcache on live does not re-read changed files,
any of these means old code keeps running while the web checks pass and the run says INSTALLED OK. Fix: match
`^php[0-9.]+-fpm\.service$`, reload every match, say which service was reloaded, and treat a failed or
missing reload (when `PORTAL_RELOAD` is not 0) as a failure that puts back, or at least print a loud line.

### S10. Exit codes and the "put-back not complete" message

- When the put-back is NOT complete the exit code is 1, the same as "failed and put back" (reproduced by
  deleting one backup file before the put-back: message is truthful, rc=1). Give it its own code (3).
- The message says to copy `BEFORE` back by hand but not to remove the files the change added.
- Cut-off runs exit 130/143/129 and the pipe case 141; the stated contract is 0/1/2 only. Either document
  them or exit 1 after a completed put-back.

### S11. Check-only does not look at wallaby-secure

`PORTAL_DRY=1 PORTAL_SECURE=/nonexistent` -> `CHECK ONLY ... 0 problems`; the real run then stops with
`The wallaby-secure folder was not found`. Winston would have said yes to a run that cannot start. Fix: move
the resolve/exists/not-inside-portal/writable tests (`[ -w ]`, no write) before the check-only exit.

### S12. The builder's tests miss 11 of 30 deliberate breakages

See the mutation table in section 5. Not noticed: no data/config guard; web checks that test nothing real;
no sha check after the copy; backup not verified; no reload in put-back; INT and HUP not trapped; an existing
different file overwritten by an "added" file; signals not ignored during put-back; new folder left 700;
put-back message always "ok"; no php -l after the copy. Add one test for each (and for B1 to B3, S1 to S7).

## 4. NOTES

1. A signal during the backup phase (before line 99) kills the script with no message at all and leaves a
   part-filled `backup-...` folder in wallaby-secure (reproduced for INT, TERM, HUP; portal untouched). Any
   `stop` after line 71 does the same. Install a trap before the backup that prints "cut off, nothing was
   written to the portal" and removes the empty backup folder.
2. A signal just after `DONE=1` (before the last two lines): installed, rc=143, no final line, no
   `INSTALLED.txt`. Tiny window. Write `INSTALLED.txt` and the final line before releasing the traps, or
   ignore signals from `DONE=1` on.
3. The script is run line by line by bash. A damaged byte in the head after the copy loop is found only when
   bash gets there: I hit this by accident with a bad test edit at line 121 and the portal was left changed,
   rc=2, no put-back. Wrap the whole body in `main(){ ... }; main "$@"; exit` so it is parsed fully first
   (this also protects against the file being replaced while it runs). The sha256 check by Web Developer
   covers the normal case.
4. A hand edit made between the backup and the copy is lost without a trace (not in live, not in the
   backup). Reproduced by injecting an edit at line 101. Re-check `sha(live) = before` right before each copy.
5. Changed files are overwritten in place (`cp` truncates, then writes), so for a moment a visitor can load
   half a file. An atomic swap needs a temp file in the same folder, which the house rule forbids; accept it
   or allow a dot-temp name that is renamed at once.
6. File names containing `..` anywhere (for example `zz..min.js`) are refused as unsafe; a folder starting
   with `-` breaks build-pack (`dirname: invalid option`). Both fail safe.
7. Removing the last file in a folder leaves the empty folder on the server (git has none), so live and the
   master copy differ by an empty folder.
8. `answered 000` means "could not reach the site at all" (DNS, refused, TLS, timeout all give it). Say so.
   It does put back and exits 1 in all three cases tested.
9. A path refused by the guard that ends in `.php` gets a second, false line: `the new file has a PHP syntax
   error (php -l)`.
10. Run with `sh` (dash): 5 nonsense `BAD` lines and STOPPED, rc=2, nothing written. Safe; a first line
    `[ -n "${BASH_VERSION:-}" ] || { echo "Run this with bash"; exit 2; }` would be clearer.
11. The test hooks (`PORTAL_GO_TEST_FAIL`, `_FAIL_AFTER`, `_KILL_AFTER`) are active in the script that goes
    to live. A stray environment variable could force a failure. Consider gating them on a second variable.
12. The backup folder is owned by www-data (copied from wallaby-secure), so the web user could alter backups.
    `BEFORE/` and the files' own owners are kept. Existing convention; noted only.
13. build-pack leaves `/tmp/build-pack.XXXXXX` (a copy of the changed files) behind on every build.
14. With a `.gitattributes` `eol=crlf` rule the checked-out file and `git show` differ (reproduced:
    74a60df9... vs 5dd05d9c...). The pack is consistent with itself (it ships blobs), but the rig tests run
    on the checked-out files. There is no `.gitattributes` and no autocrlf today; keep it that way or add
    `* -text`.
15. New files are root-owned mode 600 for an instant before chown/chmod (umask 077). Harmless.
16. Wording for a non-technical reader: "the portal is half way. Ask Claude before doing anything" is good;
    "Nothing was written to the portal" after a stop in the backup phase is true but a backup folder was
    left; the final line prints the full backup path (no client names can appear in it). No output of any
    run contained a job folder name or a line of config.php (all captured outputs were searched).

## 5. What was tested and held up

P0 on a rig built from `/home/claude/snap/code`:
- Check-only: 16 `OK will change`, `0 problems`, rc=0; tree, data and config hashes unchanged; no backup made;
  no `/tmp/portal-go.*` left.
- Install: INSTALLED OK, rc=0; `diff -rq` against `/home/claude/wallaby-portal/portal` shows no difference
  outside data/ and config.php; all files www-data 644, folders 755; data/ and config.php hashes unchanged;
  `python3 tests/pages.py check` = 191 passed, 0 failed; php error log empty; second run ALREADY INSTALLED.
- Backup is in the real `home/wallabyh/wallaby-secure` (through the link), folder www-data 700, nothing named
  backup/bak/tmp inside the portal.
- Payload unpacked and searched (case-insensitive) for the six real client details that P0 removes:
  no match. Web checks are the three default pages only.

Signals (IT1, tree compared byte, owner, mode, mtime): INT, TERM, HUP after file 1, 3 and 5; TERM right after
STARTED=1; TERM in the verify loop; TERM between a detected failure and the put-back call; TERM+INT+HUP sent
inside the put-back loop (after a failure and after a cut-off); TERM to the script alone during a hanging
curl (waits for curl's 20 s limit, then puts back); INT/HUP/TERM to the whole group during curl (as Ctrl-C);
TERM and group INT during the 3 s retry wait; a storm of INT+TERM every 20 ms from the web checks to the
end. Every case: put back exactly, truthful message, no temp folder left. `set -u` never tripped in a trap.

Failures and put-back: immutable target file, immutable portal folder, immutable folder of the file to
remove, portal on a full tmpfs (0 free and about 200 KB free with a 4 MB new file), portal on a read-only
filesystem, wallaby-secure on a full filesystem, target that is a folder, one backup file missing (message
correctly says PUT-BACK IS NOT COMPLETE). All put back exactly or refused with nothing written.

Refusals: hand-edited file (check-only and install), file edited between check and backup (`The backup of
rail.css does not match`), PHP syntax error in the pack, half-way portal, wallaby-secure given as a link into
the portal, as the portal itself, as `portal/../portal/x`, as data/, as a file, as a dangling link, not
writable; PORTAL_DIR unset, wrong, `/`; run as `nobody` (stops at the backup). Run as www-data works.
PORTAL_DIR with trailing slash, double slash, relative, as a link, with spaces and a quote; script path with
spaces and quotes: all fine. Payload cut at 8 different places, one payload byte flipped, CRLF copy,
`bash < script`, `cat | bash`, sourcing: all STOPPED with nothing written (losing only the final newline
still installs correctly). Web checks: wrong code, missing text, text with `$()`, backticks, `*`, `[`, `\`
and a leading `-` (no injection, treated as plain text), query-string paths, unreachable host, refused
port, TLS failure: correct results. Delete-only change, binary file, file without final newline, CRLF file
content: byte-exact. File-to-link type change and submodule: refused at check or at build. House rules:
`readlink -f` on wallaby-secure is used; the clock is used only to name the backup folder, never compared;
`cp -p` for backup and put-back; nothing is written inside the portal folder; Caddy is not touched; put-back
reloads php-fpm (three reload calls seen on the web-check failure path).

Mutation results for `tests/install-test.sh` (25 checks; baseline 25 passed):

| Breakage put into the script | Tests |
|---|---|
| no sha check on changed files | caught (3) |
| failure half way: message but no put-back | caught (12) |
| put-back without `-p` | caught (6) |
| added folders not removed | caught (3) |
| cut-off does not put back | caught (11) |
| **no guard for data/ and config.php** | **not noticed** |
| **web checks test nothing real (only the forced flag)** | **not noticed** |
| secure link not resolved | caught (1) |
| new files left root 600 | caught (2) |
| put-back leaves added files | caught (9) |
| put-back skips removed files | caught (12) |
| **no sha check after the copy** | **not noticed** |
| no php -l before install | caught (2) |
| no half-way check | caught (1) |
| secure inside the portal allowed | caught (6) |
| **backup not verified** | **not noticed** |
| backup without `-p` | caught (14) |
| **no reload in put-back** | **not noticed** |
| no put-back after failed web check | caught (8) |
| **only TERM trapped (INT, HUP not)** | **not noticed** |
| **an existing different file is overwritten by an added file** | **not noticed** |
| **signals not ignored during put-back** | **not noticed** |
| **new folder left mode 700** | **not noticed** |
| **put-back message always "ok"** | **not noticed** |
| backup written outside wallaby-secure | caught (3) |
| removed file not removed | caught (2) |
| **no php -l after the copy** | **not noticed** |
| **web check without the PHP-error text test** | **not noticed** |
| INSTALLED.txt not written | caught (1) |
| "already gone" not counted as installed | caught (1) |

19 caught, 11 not noticed. None of the 25 checks is empty, but the real web-check logic, the guard, the
INT/HUP traps and the put-back's own error reporting have no test.

## 6. What could not be tested here

- PHP 8.4 and real php-fpm with opcache: whether a reload is needed for new code to show, and whether a
  failed reload leaves old code running behind passing web checks (S9). Only a stand-in `systemctl` was used.
- Caddy and the real public URL: whether the server can reach `https://portal.wallabyhomes.com` from itself,
  what Caddy answers for a PHP fatal (500 expected) and for a fatal after output has started with
  `display_errors` off (a 200 with a cut-off page would pass the web checks).
- A real SSH drop. HUP to the script and to its group was tested and puts back; a dead terminal with no HUP
  could not be simulated beyond closed stdout (`>&-`, which held: rc=1, put back).
- `kill -9` and power loss (documented limit), a disk that fills between the truncate and the write of one
  file, and a case-insensitive filesystem (`DATA/x` is simply a different folder on Linux).
- The real `/var/wallaby-secure` link and its ownership (the rig copies the layout: link, www-data, 700).
- I removed `/tmp/build-pack.*` leftovers at the end; some may have been the builder's own (temp copies only).
