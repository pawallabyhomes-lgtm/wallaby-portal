# Wallaby Job Portal: master copy

This is the one master copy of the portal code for portal.wallabyhomes.com.

## Rules
- **This is the only way to change the portal** (Winston, 9 Dec 2026). Read `CLAUDE.md` and
  `docs/HOW-WE-CHANGE-THE-PORTAL.md`. What is live: `docs/baseline/LIVE.md`.
- Code only. Never client data, job files, config.php, keys, passwords, backups or uploaded documents.
- The live server must match this copy. Only Web Developer changes the live server, after a check-only run
  and Winston's yes.
- Every change is saved here with its date and its reason before it is installed.

## Layout
- `portal/` the code, exactly as live
- `tests/` automatic tests
- `tools/` the test portal and the standard install script
- `docs/` rules and notes

## Status
Since 9 Dec 2026, 11:44 am CT (change P0 installed), the live code equals this copy. See `docs/baseline/LIVE.md`.

## Status on 8 Dec 2026 (history)
- `portal/` holds the live code as of 8 Dec 2026, 21:10 UTC (after pack MC1.2): 218 files.
- 16 files differ from live on purpose (change P0: example names and addresses replaced with made-up ones).
  See `docs/baseline/DIFFERS-FROM-LIVE.md`. Every other file matches `docs/baseline/sha256.txt`.
- Not in this copy, and they stay out: `data/`, `config.php` and the other settings files, `pdf.min.js`,
  `pdf.worker.min.js`.
- `tools/` holds the test portal (`mkrig.sh`) and the standard install script (`portal-go.head.sh`,
  `build-pack.sh`). `tests/` holds the automatic tests (`run-all.sh`). Read `docs/HOW-WE-CHANGE-THE-PORTAL.md`.
- The portal's own older tests are in `portal/tests/`.
