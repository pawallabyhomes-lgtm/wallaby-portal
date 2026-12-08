<?php
// tools/migrate_unapproved.php - one-time data step for the v1.7 approval tiers (2026-10-16).
// Moves Brentwood Concrete LLC (sub-20261006-233c), Declined (Other), to Unapproved:
// reason "No response", note "Never replied to the Mason driveway bid".
// Idempotent: a second run reports "already unapproved" and changes nothing.
//
// Run once after the files are deployed and after tools/backup.php has taken a records backup:
//   /usr/local/bin/php /home/wallabyh/public_html/portal/tools/migrate_unapproved.php --dry-run
//   /usr/local/bin/php /home/wallabyh/public_html/portal/tools/migrate_unapproved.php
// (cPanel Terminal, or a one-off Cron Job line). Web requests get nothing.
if (PHP_SAPI !== 'cli'){ http_response_code(404); exit('Not found.'); }

require_once dirname(__DIR__) . '/lib.php';
require_once dirname(__DIR__) . '/partner_lib.php';

$dry = in_array('--dry-run', $argv ?? [], true);
if ($dry){
  $p = load_partner('sub-20261006-233c');
  if (!$p) echo "sub-20261006-233c: not found, would skip\n";
  elseif (partner_is_unapproved($p)) echo "sub-20261006-233c: already unapproved, nothing to do\n";
  else echo 'sub-20261006-233c (' . ($p['company'] ?? '') . '): stage ' . ($p['stage'] ?? '') . ', decline reason ' . ($p['decline_reason'] ?? '') . ", would become Unapproved (No response)\n";
  exit(0);
}
foreach (partner_migrate_unapproved_v17('Winston Farzan') as $line) echo $line, "\n";
