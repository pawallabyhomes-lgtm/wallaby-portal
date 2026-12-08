<?php
/* mc1_cli.php (pack MC1) - run by mc1-go.sh as the web user, never a page (404 over the web).
     php mc1_cli.php check            read every job, change nothing: counts only
     php mc1_cli.php mode test|on|off  write data/mc1.json
     php mc1_cli.php migrate          write each job's client list (step 2, after the go script backed up every job.json)
   Prints counts only: never a job's name, a client's name or an email. */
if (PHP_SAPI !== 'cli'){ http_response_code(404); exit('Not found.'); }
chdir(__DIR__); $_SERVER['REQUEST_METHOD'] = 'CLI'; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
ob_start(); require __DIR__ . '/lib.php'; ob_end_clean();
if (!function_exists('mc1_clients')){ echo "MC1: mc1_lib.php is not loaded\n"; exit(2); }
$cmd = $argv[1] ?? 'check';
$say = function($k, $v){ echo 'MC1 ', $k, ': ', $v, "\n"; };

if ($cmd === 'mode'){
  $m = $argv[2] ?? '';
  if (!in_array($m, ['test', 'on', 'off'], true)){ echo "MC1: mode must be test, on or off\n"; exit(2); }
  if (!portal_write_json(DATA_DIR . '/mc1.json', ['mode' => $m, 'set' => date('c')])){ echo "MC1: could not write data/mc1.json\n"; exit(1); }
  $back = json_decode((string)@file_get_contents(DATA_DIR . '/mc1.json'), true);
  if (($back['mode'] ?? '') !== $m){ echo "MC1: data/mc1.json did not read back\n"; exit(1); }
  $say('mode', $m); exit(0);
}
if ($cmd === 'check' || $cmd === 'migrate'){
  $r = mc1_migrate_all($cmd === 'migrate');
  $tests = 0; foreach ((array)jobs_index() as $s){ $j = is_string($s) ? load_job($s) : null; if ($j && mc1_is_test_job($j)) $tests++; }
  $say('mode now', mc1_mode());
  $say('jobs read', $r['jobs']);
  $say('jobs with no client yet', $r['none']);
  $say('jobs with one client', $r['one']);
  $say('jobs with two or more clients', $r['two']);
  $say('jobs that already have a client list', $r['had_list']);
  $say('jobs whose name starts with TEST (the only ones MC1 uses in test mode)', $tests);
  $say('client details that would not come back the same', $r['lost']);
  if ($r['gone']) $say('stored clients the list no longer shows (replaced or taken off on another screen; information only)', $r['gone']);
  if ($cmd === 'migrate'){ $say('client lists written', $r['written']); $say('could not write', $r['failed']); }
  exit(($r['lost'] || $r['failed']) ? 1 : 0);
}
echo "MC1: unknown command\n"; exit(2);
