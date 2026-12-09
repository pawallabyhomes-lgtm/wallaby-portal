# Review of the standard install script (portal-go), round 2

Reviewer: the same independent agent as round 1. Date: 8 Dec 2026.
Reviewed: commit 70c58d1 (fresh copy in `/tmp/review/repo2`), `tools/portal-go.head.sh` (250 lines),
`tools/build-pack.sh`, `tests/install-test.sh` (47 checks), `out/P0-go.sh`
(sha256 23887527f61b269888baa2ef50c95a12eadce1cfd2cbe8a5979cf3b30a758f35; its head is byte-identical to the
head script with the three names filled in; its file list and 16 files are byte-identical to round 1's).
All work in copies, rigs in `/tmp/review-rigs`, ports 8900 to 8950. Nothing in `/home/claude/wallaby-portal`
was changed. Every finding was reproduced. No client detail appears in this report.

## 1. Verdict

**SAFE for a first live use of `P0-go.sh`**, with the three hand steps in section 6.
All three round-1 blockers and the eleven should-fix items that were changed are fixed (re-run below). I found
no new blocker. The fixes brought in four new, smaller faults (section 3); none of them can be reached by P0
on a normal run (P0 changes 16 existing files, adds no file or folder, removes nothing), and each fails toward
"refused" or "exit 3 with a truthful message", not toward a silent wrong state.

Counts: 0 blockers, 6 should-fix (4 new, 2 carried), 12 notes.

Helper names used below are the same as in round 1 (`rig`, `go`, `tree`, `IT1-go.sh` = a 5-file test change).

## 2. Round-1 findings, re-run against the new script

| Item | Result | What I ran and saw |
|---|---|---|
| B1 closed pipe | **Fixed** | P0, web server stopped, `go bash P0-go.sh 2>&1 \| head -N` for N = 20 to 25: every run rc=1, tree same, last line `NOT INSTALLED. A web check failed. Every file was put back`. IT1 with pages fine and `\| head -9`: rc=0, `INSTALLED.txt` written. |
| B2 nested new folder | **Fixed** | NEST (new `zz_a/zz_b/x.js`): both folders www-data 755, file 644, served with 200. With a forced web-check failure: rc=1, tree same, no folder left. A folder name with a space now stops the build. |
| B3 `PORTAL_DRY` | **Fixed** | `yes true 2 ' 1' on no false 00 '1 '` all print `Mode: CHECK ONLY`, rc=0, tree same. Only empty, `0` (and `0` with spaces around it) install. |
| S1 false "put back" | **Fixed** | Backup folder moved away just before the put-back: `NOT INSTALLED, AND THE PUT-BACK IS NOT COMPLETE`, rc=3. One backup file deleted: same, rc=3. |
| S2 no lock | **Fixed** | Two runs at once: one `STOPPED. Another install is running right now`, rc=2, the other INSTALLED OK. A lock held by another process: check-only still works, install refused. After `kill -9` the lock frees itself (flock). |
| S3 guard | **Fixed** | 30 crafted paths, each as a real install: every path into `data/` (any spelling, any letter case, through a link), every name containing "config", `.`/`..`/empty parts, absolute paths, spaces, `;`, `$()`, `*`, tab: refused rc=2, data and config hashes unchanged. A change (`M`) to config.php with the right sha and a removal (`D`) of a data file: refused. |
| S4 links | **Fixed** | Target is a link, file to remove is a link, dangling link where a new file goes, a folder on the path is a link, new folder name is a link to outside: all `BAD ... is a link on the portal`, rc=2, outside file untouched, dangling link still there. A link put in place between check and write: caught by the second look, rc=1, outside file untouched. |
| S5 mode-only | **Fixed** | MODE: build prints the note and leaves the file out; install OK; second run ALREADY INSTALLED. MODEONLY: build stops, `no portal files differ`. |
| S6 quoted names | **Fixed** | A non-ASCII name, a space, a link, a sub-repository: build stops with a clear line, exit 1, no script written. `/tmp/build-pack.*` is removed. |
| S7 checks file | **Fixed** | K1 (no final newline, text not on the page): the check runs, `admin.php does not show: ...`, rc=1, put back. A line with no codes stops the build. |
| S8 signed-in pages | **Not fixed, by decision** | F1 (fatal on signed-in Today): still INSTALLED OK. F2 (fatal on every job page): now caught by the new `job.php` check, rc=1, put back. See section 6 for my answer. |
| S9 reload | **Fixed** | Stand-in systemctl: two versions -> both reloaded; reload exit 1 -> `WARNING: could not reload ...`; none running -> `Note: no running php-fpm service was found`; a look-alike unit name is not picked; check-only prints `php-fpm: would reload ...`; put-back reloads. |
| S10 exit codes | **Fixed** | Cut-off after writing starts (INT, TERM, HUP, after file 1, 3, 5, in the verify loop, between failure and put-back): rc=1, tree same. Cut-off in the check or backup phase: rc=2 with a clear line. Put-back not complete: rc=3. |
| S11 check-only and wallaby-secure | **Fixed** | `PORTAL_DRY=1` with a missing folder or one inside the portal: `BAD  backup folder: ...`, rc=2. |
| S12 tests | **Mostly fixed** | 47 checks pass. Mutation run in section 5: 44 of 59 breakages caught (round 1: 19 of 30). |

## 3. SHOULD-FIX (new faults introduced by the fixes)

### N1. The put-back now fails where round 1's put-back worked, and it rewrites files the run never touched

`cp -p --remove-destination` unlinks the live file first. Three effects:

- If the folder does not allow a file to be removed (immutable folder; any case where files are writable but
  the folder is not), the unlink fails, the NEW content stays, and the run ends
  `NOT INSTALLED, AND THE PUT-BACK IS NOT COMPLETE`, rc=3, portal half changed. Round 1 put this case back
  correctly. Reproduction: `rig z 8905; chattr +i $P; go bash IT1-go.sh; chattr -i $P`. Observed: rc=3, tree
  differs. (An immutable single file, or an immutable folder holding the file to remove, still end rc=1, tree
  same.)
- The second look catches a hand edit made after the backup (`today.php changed on the server during the
  run`), and then the put-back overwrites that same file with the backup. The hand edit is gone and the
  message says "Every file was put back and checked". Reproduction: insert
  `echo "/* hand */" >> "$P/today.php"` before line 189, run. Observed: rc=1, the edit is no longer in the
  live file. Same for a file swapped for a link in that window: it comes back as a regular file.
- Every changed/removed file is unlinked and recreated on put-back, including ones not yet written. A hard
  link on a file in the change is broken (link count 2 -> 1); for an instant the file does not exist.

Fix: keep a list of the files this run actually wrote or removed and put back only those; never touch the
file that failed the second look. For each, if the live path is a plain file use `cp -p` in place and fall
back to `--remove-destination` only when the in-place copy fails or the path is a link.

### N2. The lock file is in `/tmp`, where any local user (for example the web user) can interfere

- With `fs.protected_regular=2` (the Debian default; this test machine had 0, I switched it on for one run
  and back): `runuser -u www-data -- sh -c ': > /tmp/portal-go.lock'`, then a root install ->
  `line 45: /tmp/portal-go.lock: Permission denied`, `STOPPED. Could not open the lock file`, rc=2. Any local
  user can block every install until someone removes the file. Safe, but confusing on the day.
- With `fs.protected_symlinks=0` (not the Debian default): www-data makes `/tmp/portal-go.lock` a link to a
  root-owned file; the root run opens it for writing and empties that file (observed: the target file was
  0 bytes afterwards). With the default setting the open is refused instead.
- A non-root run after a root run is refused the same way (the file is root's). Fine, the script says root.

Fix: `/run/portal-go.lock` (root-only folder), opened without truncating (`exec 9>>`), and refuse if the path
is a link. Print the path in the "Could not open the lock file" message.

### N3. A signal that lands inside `mkparents` (only for changes that touch a file in a sub-folder)

`mkparents` sets `local IFS=/`. A trap that fires there runs the put-back with that IFS still in force.
Reproduction: IT1, stand-in systemctl with two fpm services, `kill -TERM $$` inserted at line 183, 184 or 185.
Observed:

- `systemctl reload php8.3-fpm.service php8.4-fpm.service ` is called once with ONE joined name; with a
  systemctl that rejects that, the output is `WARNING: could not reload php8.3-fpm.service
  php8.4-fpm.service .` So after this put-back php-fpm is not reloaded (the warning is printed).
- At line 183 (after `mkdir`, before the folder is written to the list): the put-back says "Every file was
  put back and checked", rc=1, but an empty `zz_newdir` owned by root, mode 700, stays in the portal.

The window is well under a millisecond per file. P0 has seven files in `tests/` and `tools/`, so the reload
half applies to P0 in theory; the folder half does not (P0 makes no folder). Fix: write the folder to the
list before `mkdir`; set `IFS=$' \t\n'` as the first line of `restore` and `reload`.

### N4. The web-check expectations are first tried on live AFTER the files are in

`job.php = 404` and `signin.php = 404` are right on the rig (I measured the unchanged live-like rig signed
out: admin.php 200, today.php 302, messages.php 302, job.php 404, signin.php 404). On live the answer comes
from Caddy and the real PHP, which I cannot see. If live answers differently, the first real run of P0 will
install, fail the check twice, and put everything back (safe, rc=1), which costs a run and worries the owner.
Fix: run the web checks once BEFORE the backup, in both modes (they are plain GETs), and stop with rc=2 and
"the portal does not answer as expected even before the change" if they fail. Until then: hand step 1 in
section 6.

## 3b. SHOULD-FIX (carried over)

### C1. S8: signed-in pages are not checked on live

Unchanged in code, documented as a limit. Still true: F1 installs "OK" with Today fatal when signed in.
Accepted for P0 (section 6). For any Full-lane change I would add, at the least, an error-log watch: note the
size of the php-fpm error log before the copy and print a WARNING (or put back) if a new `PHP Fatal` or
`PHP Parse` line is there after the web checks.

### C2. Tests: 15 of 59 deliberate breakages are still not noticed

See section 5. The ones worth a test: web check ignoring the HTTP code; backup not verified; signals not
ignored during the put-back; no `php -l` after the copy; no second look before the write; put-back without
`--remove-destination` (and the N1 cases); a cut-off in the check phase saying nothing; a payload file
missing; an unwritable wallaby-secure; the `/tmp` work folder left behind; the "run with bash" line; a signal
after the install is done. Also: the suite cannot run twice at the same time on one machine any more (it
shares `/tmp/portal-go.lock` and looks at `/tmp/build-pack.*`), which is fine but worth a line in the header.

## 4. NOTES

1. The guard allows names that start with a dot or a dash: crafted `.user.ini` and `.htaccess` installed
   (rc=0). `.user.ini` changes PHP settings for the folder. git could carry such a file. Refuse any path part
   that starts with `.` or `-` in `whybad` and in build-pack.
2. build-pack accepts a name containing "config" (the install then refuses it) and dies with a raw
   `dirname: invalid option` on a folder starting with `-`. Both safe; make build-pack use the same rules as
   `whybad` so a change fails at build time, not on the server.
3. A failed reload prints a WARNING before the web checks, but the last line is still `INSTALLED OK`, rc=0.
   Repeat the warning in (or just before) the last line.
4. A signal between line 172 (new trap) and line 190 (`STARTED=1`) exits 2 with no message (reproduced at
   line 189, three signals). A cut-off in the backup phase still leaves a part-filled backup folder.
5. The test hooks are still live in the script that goes to the server, and there are more of them:
   `PORTAL_GO_TEST_BREAK_BACKUP=1` in the environment makes a put-back fail on purpose. Gate all of them
   behind one extra variable that is never set on the server, or strip them in build-pack.
6. The body is still not wrapped in a function (round-1 note 3): a damaged byte late in the head is found
   only after the copy loop has run. The sha256 check by Web Developer covers it.
7. A hand-made script with an empty CHECKS.tsv installs with zero web checks and says INSTALLED OK.
   build-pack cannot make one.
8. `kill -9` on the script while curl runs: curl keeps the lock (it inherits fd 9) for up to 20 s; the next
   run says "Another install is running". Add `9>&-` to the curl, php and systemctl calls. Without flock,
   `/tmp/portal-go.lockdir` stays after `kill -9` and blocks until removed by hand (the message says so).
9. Malformed file lists (one field, two, three, five fields, CRLF, blank lines, lowercase action, same file
   twice, add and remove of one file) all end rc=2 or rc=1 with everything as before; `set -u` never tripped.
   A list with no final newline installs correctly.
10. `.gitattributes` is now `* -text` (round-1 note 14 closed). Changed files are still overwritten in place
    during the install (round-1 note 5), and removing the last file leaves an empty folder (note 7).
11. `whybad` and `local IFS=/`: IFS does not leak to the caller (checked after direct calls and after the
    `$(...)` calls). All 218 real paths in `portal/` and all 218 in the live snapshot pass `whybad`; none
    contains "config" or an odd character, so nothing real is rejected today. A future code file with
    "config" in its name (for example a settings screen) would be refused; that is the stated rule.
12. Check-only output for P0 on a live-like rig is 24 lines: the name line, `Portal:` path, `Mode:`, 16 file
    lines, the php-fpm line, the web-check URL and the result. No job folder name (searched for each one in
    data/), no config line, no secret word. The only paths printed are the portal folder and, in a BAD line,
    the wallaby-secure path given by the operator.

## 5. What was tested and held up

P0 (`out/P0-go.sh`) on a rig built from `/home/claude/snap/code`, in this order:
- Forced web-check failure: rc=1, tree same (bytes, owner, mode, mtime), data and config same.
- TERM after file 9: rc=1, `The run was cut off. Every file was put back`, tree same.
- Check-only: rc=0, 16 `OK will change`, `0 problems`, tree same, no backup made, nothing left in `/tmp`.
- Install: rc=0, `Mode: INSTALL`, INSTALLED OK; every file outside data/ and config.php has the same sha256
  as `/home/claude/wallaby-portal/portal` (full list compared, identical); all files www-data 644, folders
  755; data and config hashes unchanged; nothing named backup/bak/tmp in the portal.
- `python3 tests/pages.py check`: 191 passed, 0 failed; PHP error log empty.
- Second run: ALREADY INSTALLED. Backup in the real wallaby-secure with BEFORE, MANIFEST.tsv, INSTALLED.txt.
- Payload searched for the six client details: none found.

Also held (IT1 and others): all signal cases of round 1 again (INT/TERM/HUP in the check phase, the backup
phase, after files 1, 3, 5, in the verify loop, between failure and put-back, three signals inside the
put-back loop, right after DONE: the last now finishes rc=0 with INSTALLED.txt); `kill -9` half way -> next
run says "half way", rc=2; portal on a full tmpfs and on a read-only tmpfs (rc=1, tree same, with the new
put-back); immutable target file; immutable folder of the removed file; `sh` -> one clear "Run it with bash"
line, rc=2; lock path as a folder -> refused; the mkdir fallback (flock hidden from PATH): failure, TERM,
check-only, early refusal all remove the lock folder, a second run is refused and does not remove the first
run's lock folder; exit codes inside traps are 1, 2 or 3 in every case tried.

Mutation results for `tests/install-test.sh` (47 checks; each mutant run in a private `/tmp`, baseline 47
passed): 59 breakages, 44 caught, 15 not noticed.

Not noticed:

| Breakage | Comment |
|---|---|
| absolute-path line removed from the guard | covered by the other guard lines (an absolute path has an empty first part) |
| web check ignores the HTTP code | real gap: no test where only the code is wrong |
| backup not verified | real gap |
| signals not ignored during the put-back | real gap |
| no `php -l` after the copy | real gap (the pre-check covers the same files) |
| no second look before the write | real gap: the damaged-file test passes on the after-copy sha check alone |
| `sha()` follows links | covered by the link check in the guard |
| put-back in place (no `--remove-destination`) | no test needs it; see N1 |
| cut-off before any change says nothing | real gap |
| last line without newline dropped in the script's read loops | build-pack always ends lines; defence only |
| payload file missing not checked | real gap |
| unwritable wallaby-secure ignored | real gap |
| `/tmp` work folder left behind | real gap |
| "run with bash" line removed | real gap |
| signals after the install is done kill the run | real gap |

Caught (44): no sha check on changed files; failure message without put-back; put-back without `-p`; added
folders not removed; cut-off does not put back; no data guard; no config guard; data guard case-sensitive; no
dot-part check; no link-on-path check; no character check; web check ignores PHP error text; ignores the
needle; unreachable treated as ok; no put-back after the second web check; secure link not resolved; new
files left root 600; put-back leaves added files; put-back skips removed files; no sha check after copy; no
`php -l` before install; no half-way check; secure inside portal allowed; backup without `-p`; no reload in
put-back; INT not trapped; HUP not trapped; existing different file overwritten; new folder left 700; only
the last new folder recorded; put-back message always ok; unreadable backup list treated as ok; exit 1 when
the put-back is incomplete; backup outside secure; removed file not removed; INSTALLED.txt not written;
"already gone" not counted; SIGPIPE not ignored; `PORTAL_DRY` only exact 1; no lock; only the first fpm
reloaded; reload failure silent; check-only ignores a wallaby-secure problem; cut-off exit code 143.

## 6. S8 for the first live use of P0: accepted, with three hand steps

I accept signed-out web checks for P0. Reasons: P0 changes example text, notes and test fixtures in 16
existing files; the rig built from the live snapshot plus P0 passes all 191 signed-in pages on PHP 8.3;
check-only on the server runs `php -l` on all 16 new files with the server's PHP 8.4; a broken `lib.php` or
`job.php` would be caught by the five checks; and the put-back was exact in every P0 test.

Minimum I would add, none of it code:

1. Before the real run (with the check-only run): from the server,
   `for p in admin.php today.php messages.php job.php signin.php; do curl -s -o /dev/null -w "$p %{http_code}\n" https://portal.wallabyhomes.com/$p; done`
   and compare with the expected `200/302/303, 200/302/303, 200/302/303, 404, 404`. If one differs, do not
   run; fix the check list first (see N4). Also confirm the check-only output names the right php-fpm service.
2. Run the install plainly, or with `2>&1 | tee file`. Read the whole output, not only the last line (a
   reload WARNING is printed above it).
3. Straight after: signed in as the owner, open Today, one job, and the pages in `changes/P0/allow.txt`
   (11 lines); open one job as a client; and look at the php-fpm error log for any `PHP Fatal` or `PHP Parse`
   line newer than the install time. If anything is wrong, undo by hand from the backup as the document says.

## 7. What could not be tested here

- Real PHP 8.4, php-fpm and opcache; real `systemctl` (stand-in only); Caddy's answers for the five check
  paths (N4); the real public URL from the server itself.
- Debian's own `fs.protected_*` values on the server (I toggled `protected_regular` here for one run and put
  it back; `protected_symlinks` was 0 here).
- A real SSH drop, `kill -9` during a put-back, power loss, a disk filling between two writes.
- I removed my own `/tmp/portal-go.*`, `/tmp/build-pack.*` and `/tmp/install-test*` leftovers at the end;
  `/tmp/portal-go.lock` (empty, root) remains, as it would on the server.
