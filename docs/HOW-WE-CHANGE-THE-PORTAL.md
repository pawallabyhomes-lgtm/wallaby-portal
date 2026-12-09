# How we change the portal

This replaces the old way (a new 40 to 75 KB install script and a rebuilt test copy for every pack).

## The rules
1. The master copy (`portal/` in this repository) is the truth. The live server must match it.
2. Only Web Developer changes the live server. First a check-only run, then Winston's yes.
3. Every change is one commit (or a few) in this repository, with the date and the reason.
4. Never in this repository: `data/`, `config.php`, keys, passwords, backups, client names or addresses.
5. The test portal uses made-up people only. It cannot send email or texts.

## The steps for one change
1. Start a branch from the commit that is live (named in `docs/baseline/LIVE.md`).
2. Make the change in `portal/`. Add or update tests.
3. Run every test:  `bash tests/run-all.sh`  (must end with `>>> ALL PASSED`).
4. Compare the pages before and after:  `bash tests/same-pages.sh <live commit> <new commit> changes/<NAME>/allow.txt`
   Pages that are meant to change go in `changes/<NAME>/allow.txt`. Every other page must be the same.
5. Build the install script:  `bash tools/build-pack.sh <NAME> <live commit> <new commit>`
   It prints the sha256. Put the script and the sha256 in `_TRADES` (HANDOFF.md) for Web Developer.
6. Web Developer:  `sha256sum <NAME>-go.sh`, then `PORTAL_DRY=1 PORTAL_DIR=/var/www/portal bash <NAME>-go.sh`.
   Winston sees the output. Any BAD line: stop.
7. After Winston's yes (let it print in full, or use `| tee <file>`; read every line, since a php-fpm WARNING
   shows above the last line):  `PORTAL_DIR=/var/www/portal bash <NAME>-go.sh`.
   Last line: `>>> <NAME>: INSTALLED OK. N files. Backup: <path>`.
8. Straight after: signed in as the owner, open Today, one job, and every page in `changes/<NAME>/allow.txt`.
   Open one job as a client. Look at the php-fpm error log for new `Fatal` or `Parse` lines.
9. Merge the change to `main` and update `docs/baseline/LIVE.md` (commit, change name, time, backup).
   (A `live` tag is not used: this session cannot send tags to GitHub.)

## Two lanes
| Lane | What | Checks |
|---|---|---|
| Small | Wording, color, spacing, layout. No PHP logic, no saved data. | Steps 3 to 5, and one look at desk and phone size. |
| Full | Money, contracts, signing, sign-in, messages, texts, client data, anything that writes job files. | Steps 3 to 5, new tests for the change, and a review by a second agent that did not build it. |

If in doubt, it is the full lane.

## What the install script does
- Checks every file it will touch against the sha256 the master copy expects. A file that was changed on the
  server by hand stops the run. Nothing is written.
- Backs the files up in wallaby-secure (the real folder behind the link), outside the portal folder. The
  backed-up files keep their own owner, mode and date.
- Puts the new files in, checks sha256 and `php -l`, reloads php-fpm, then runs the web checks.
- If any step fails, or the run is cut off, it puts every file back and checks them.
- A second run says `ALREADY INSTALLED` and writes nothing.
- It refuses any path in `data/`, any settings (config) file, any link, and any odd file name.
- Only one run at a time. A second run that starts during an install is refused. The lock is `/run/portal-go.lock`
  (root only).
- Before it writes anything, it runs the five standard web checks on the live portal as it is. If they fail
  before the change, it stops: they could not tell a good install from a bad one.
- A put-back only touches the files this run wrote. A file someone edited by hand during the run is kept.
- `PORTAL_DRY`: empty or `0` installs. Any other value (1, yes, true) is check only. The second line of the
  output says `Mode: CHECK ONLY` or `Mode: INSTALL`.
- Exit codes: 0 done, already installed, or a clean check. 1 not installed, everything put back.
  2 refused or stopped before any change. 3 not installed and the put-back is not complete (follow the hand
  steps it prints).
- It reloads every running php-fpm service, and prints a WARNING if a reload fails.

Undo by hand: copy the files in `<backup>/BEFORE/` back over the portal with `cp -p`, remove the files the
change added (lines starting with `A` in `<backup>/MANIFEST.tsv`), reload php-fpm.

## The test portal
`bash tools/mkrig.sh <name> <port>` builds one in `/tmp/wallaby-rigs/<name>` and starts it.
Logins (password `rig-password-2026`): winston@rig.test (owner), celine@rig.test (staff), sales@rig.test (sales).
Clients: alex@rig.test, jordan@rig.test, casey@rig.test. Team: designer@rig.test. Crew: crew@rig.test.
Jobs: `rig-homes` (two clients, one team member), `rig-pools` (one client).

## Limits we know about
- The tests run on PHP 8.3. The server runs PHP 8.4. Web Developer's check-only run uses the server's own PHP.
- The test portal has no contract templates, no QuickBooks, no Odoo and no text service.
- Two older portal tests already fail on the live code. They are listed in `tests/known-failing.txt`.
- A run killed with `kill -9` cannot put files back. The next run then stops and says the portal is half way.
- The web checks on the live server are signed out: the sign-in page, Today, Messages, a job page with no job,
  and the sign-in link page, plus any in `changes/<NAME>/checks.tsv`. They catch a broken `lib.php`. They do NOT
  catch an error that only shows on a signed-in page. The test portal covers those pages before the install
  (step 3). After every install, Winston or Web Developer opens Today and one job while signed in as the owner.
- A file's mode (for example the executable bit) is not part of a change. The portal keeps its own file modes.
