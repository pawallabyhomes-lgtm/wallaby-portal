<?php
// nx_remind.php - pack NX1 (4 Nov 2026): the client reminder emails, from the command line.
//
// The portal already sends them once a day by itself: the first time anyone in the office opens Today or Jobs after
// 9 am Central (nx_remind_maybe). This file is only for a timer, if Web Developer ever wants one, and for checking:
//   php nx_remind.php --dry     what would go out today, changing and sending nothing
//   php nx_remind.php           the daily run (once a day: a second run the same day does nothing)
//   php nx_remind.php --force   run now, even if today's run already happened (still one email per client a day)
// Nothing goes out unless the owner switched reminders on in Setup > Client portal, or on that one job.
// Lines never name a client. A browser gets 404.
if (PHP_SAPI !== 'cli'){ http_response_code(404); exit('Not found.'); }
chdir(__DIR__);
$_SERVER['REQUEST_METHOD'] = 'CLI';
ob_start(); require __DIR__ . '/lib.php'; ob_end_clean();
if (is_file(__DIR__ . '/contract_sign.php')) require_once __DIR__ . '/contract_sign.php';
require_once __DIR__ . '/nx_lib.php';
$args = array_slice($argv, 1);
$dry = in_array('--dry', $args, true); $force = in_array('--force', $args, true);
if (!$dry && function_exists('posix_geteuid') && posix_geteuid() === 0){
  $who = 'www-data'; if (function_exists('posix_getpwuid') && ($pw = @posix_getpwuid((int)@fileowner(__DIR__ . '/lib.php'))) && !empty($pw['name']) && $pw['name'] !== 'root') $who = $pw['name'];
  echo "Run it as the portal's own user, so the files it writes stay the portal's: runuser -u " . $who . " -- php " . __FILE__ . ($force ? ' --force' : '') . "\n"; exit(1);
}
$s = nx_settings();
echo 'Reminder emails in Setup: ' . ($s['remind'] ? 'ON' : 'OFF') . "\n";
if ($dry){
  $r = nx_remind_run(true);
  echo $r['would'] ? implode("\n", $r['lines']) . "\n" : "Nobody would get a reminder today.\n";
  echo 'Would send: ' . count($r['would']) . " (dry run: nothing sent, nothing changed)\n";
  exit(0);
}
$r = nx_remind_maybe($force);
if ($r === null){ echo "Nothing to do now (already ran today, before 9 am, or reminders are off everywhere).\n"; exit(0); }
echo ($r['lines'] ? implode("\n", $r['lines']) . "\n" : '') . 'Sent: ' . $r['sent'] . "\n";
