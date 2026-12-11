# What is live on the portal

The live portal code (everything outside data/ and the settings files) equals this commit:

- Commit: 289ece2 (branch core2; arc1 and core2 merged to main, whose portal/ folder is the same)
- Last change installed: CORE2, core part 3, the job pages use the rulebook (13 files), on top of ARC1, Archive locks
  a job (2f2c2e8, 29 files), both 11 Dec 2026 by Web Developer after Winston's yes (10:16 am CT)
- CORE2 backup on the server: /home/wallabyh/wallaby-secure/backup-CORE2-20261211-162103
- ARC1 backup and both logs: see Web Developer's 11 Dec entries in _TRADES/HANDOFF.md and _TRADES/audit/
- Before: CORE1 (796be22, 10 Dec 5:26 pm CT, backup-CORE1-20261210-232617), FD1 (f98dd12, backup-FD1-20261210-225212),
  RL1 (6eaa449, backup-RL1-20261210-223722), PS1 (backup-PS1-20261210-180924)
- Next: CORE3, core part 4, sign-in uses the rulebook (branch core3, 8439439, built on 289ece2), installing now.

Before PS1: 94d4f68 (DEC9, 9 Dec 6:07 pm CT, backup-DEC9-20261210-000733).
Before DEC9: 92ca847 (P0, 9 Dec 11:44 am CT, backup-P0-20261209-174402).

Also live, recorded late (11 Dec 2026): IV1, the video interview link and each job's own questions (branch iv1,
ba4d036, 7 files: applicant_lib.php, applicant_nudge.php, applicants.php, apply_upload.php, apply_video.php,
index.php, new v.php). Installed 10 Dec 2026 12:14 pm CT by Web Developer, backup-IV1-20261210-181455; merged to
main 11 Dec. It touches none of the files of PS1, RL1, FD1, CORE1, ARC1, CORE2 or CORE3, so the live code is the
commit above plus IV1's 7 files, which is what main now holds.

Update this file each time a change is installed (step 9 in HOW-WE-CHANGE-THE-PORTAL.md).
