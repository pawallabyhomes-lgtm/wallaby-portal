# How we change the portal

This replaces the old way (a new 40 to 75 KB install script and a rebuilt test copy for every pack).

## The rules
1. The master copy (`portal/` in this repository) is the truth. The live server must match it.
2. Only Web Developer changes the live server. First a check-only run, then Winston's yes.
3. Every change is one commit (or a few) in this repository, with the date and the reason.
4. Never in this repository: `data/`, `config.php`, keys, passwords, backups, client names or addresses.
5. The test portal uses made-up people only. It cannot send email or texts.

## The steps for one change
1. Start a branch from the commit that is live (the `live` tag, once P0 is installed).
2. Make the change in `portal/`. Add or update tests.
3. Run every test:  `bash tests/run-all.sh`  (must end with `>>> ALL PASSED`).
4. Compare the pages before and after:  `bash tests/same-pages.sh <live commit> <new commit> changes/<NAME>/allow.txt`
   Pages that are meant to change go in `changes/<NAME>/allow.txt`. Every other page must be the same.
5. Build the install script:  `bash tools/build-pack.sh <NAME> <live commit> <new commit>`
   It prints the sha256. Put the script and the sha256 in `_TRADES` (HANDOFF.md) for Web Developer.
6. Web Developer:  `sha256sum <NAME>-go.sh`, then `PORTAL_DRY=1 PORTAL_DIR=/var/www/portal bash <NAME>-go.sh`.
   Winston sees the output. Any BAD line: stop.
7. After Winston's yes:  `PORTAL_DIR=/var/www/portal bash <NAME>-go.sh`.
   Last line: `>>> <NAME>: INSTALLED OK. N files. Backup: <path>`.
8. Merge the change to `main` and move the `live` tag to it.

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
- It refuses any path in `data/` and any `config.php`.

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
