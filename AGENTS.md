# Rules for any AI that works on this repository (Winston's standing rule, 9 Dec 2026)

This repository is the ONE master copy of the Wallaby Job Portal (portal.wallabyhomes.com).
**Every change to the portal code goes through this repository and its standard install script. No other way.**

- Never make a hand-made pack, a patch file, a zip of changed files, or a go script of your own.
- Never build from an audit snapshot or a copy on the Mac. Start from the commit named in `docs/baseline/LIVE.md`.
- Follow `docs/HOW-WE-CHANGE-THE-PORTAL.md` step by step: a branch, the change in `portal/`, tests,
  `bash tests/run-all.sh` (must end `>>> ALL PASSED`), `tests/same-pages.sh`, then
  `bash tools/build-pack.sh <NAME> <live commit> <new commit>` for the one `<NAME>-go.sh`.
- Full lane (money, contracts, signing, sign-in, messages, texts, client data, anything that writes job files):
  new tests for the change and a review by a second agent that did not build it. If in doubt, full lane.
- Hand-off: the go script and its sha256 go to Winston's Mac folder `Website/_PORTAL/_TRADES/` with a dated
  entry at the top of `HANDOFF.md`. Only Web Developer touches the server: check-only first, then Winston's yes.
- After an install: merge to `main` and update `docs/baseline/LIVE.md`.
- Never in this repository: `data/`, `config.php` or other settings files, keys, passwords, backups, uploaded
  documents, or real client names, addresses, emails or phone numbers. Use made-up ones in examples and tests.
- Words on screen: plain Nashville English, never the long dash (em dash).
