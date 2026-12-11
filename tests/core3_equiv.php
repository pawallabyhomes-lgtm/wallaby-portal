<?php
// CORE3 (core part 4): who is on a job, and which page they open, asked of one portal copy.
// Run it on the old copy and on the new one with the same seed, then compare the two outputs line by line:
//   php tests/core3_equiv.php <portal dir> <seed> <count> <mc1 mode: off|on>   (prints one JSON line per question)
// Made-up jobs only: random clients (TC1 Client 2, MC1 clients), Team tab cards with every kind of role (none, team,
// inspector, a deleted role), the old permitting address, a crew list, odd and duplicate emails.
[$dir, $seed, $count, $mc1] = [$argv[1], (int)$argv[2], (int)$argv[3], $argv[4] ?? 'off'];
chdir($dir); ob_start(); require 'lib.php'; if (is_file('crew_lib.php')) require_once 'crew_lib.php'; ob_end_clean();
$GLOBALS['MC1_MODE_FORCE'] = $mc1;
mt_srand($seed);
$pool = ['a@x.test', 'b@x.test', 'C@X.test ', 'd@x.test', 'e@x.test', 'not-an-email', '', 'f@x.test'];
$pick = fn() => $pool[mt_rand(0, count($pool) - 1)];
$roles = [null, 'team', 'surveyor', 'inspector', 'city', 'gone-role-xyz', ''];
for ($n = 0; $n < $count; $n++){
  $j = ['slug' => 'eq-' . $n, 'name' => (mt_rand(0, 1) ? 'TEST job ' : 'Job ') . $n, 'sections' => []];
  if (mt_rand(0, 3)) { $j['client'] = 'Client One'; $j['client_email'] = $pick(); }
  if (!mt_rand(0, 2)) { $j['client2'] = 'Client Two'; $j['client2_email'] = $pick(); }
  if (!mt_rand(0, 2)) { $j['clients'] = []; for ($i = 1, $m = mt_rand(1, 4); $i <= $m; $i++) $j['clients'][] = ['id' => 'c' . $i, 'name' => 'Client ' . $i, 'email' => $pick(), 'role' => mt_rand(0, 1) ? 'owner' : 'other']; }
  $j['team'] = [];
  for ($i = 0, $m = mt_rand(0, 4); $i < $m; $i++){
    $tm = ['id' => 'tm_' . $n . '_' . $i, 'name' => mt_rand(0, 3) ? 'Person ' . $i : '', 'email' => $pick()];
    $r = $roles[mt_rand(0, count($roles) - 1)]; if ($r !== null) $tm['role_id'] = $r;
    $j['team'][] = $tm;
  }
  if (!mt_rand(0, 2)) $j['permit_email'] = $pick();
  if (!mt_rand(0, 2)) $j['crew'] = mt_rand(0, 1) ? [$pick(), $pick()] : [['email' => $pick(), 'name' => 'Crew A'], 'junk'];
  if (!mt_rand(0, 9)) $j['team'][] = 'not-a-card';
  echo json_encode(['job' => $n, 'si_people' => si_people($j)]), "\n";
  foreach (array_unique(array_map('trim', $pool)) as $e) foreach (['client', 'team', 'inspector', 'crew'] as $kind) foreach (['client', 'team', 'inspector', 'crew'] as $role){
    $u = ['id' => 'u1', 'role' => $role, 'email' => $e];
    echo json_encode(['job' => $n, 'e' => $e, 'kind' => $kind, 'role' => $role, 'allowed' => job_user_allowed($j, $kind, $u)]), "\n";
  }
  if (function_exists('wk_on_job')) foreach (array_unique(array_map('trim', $pool)) as $e)
    echo json_encode(['job' => $n, 'e' => $e, 'crew_app' => wk_on_job(['id' => 'u9', 'role' => 'crew', 'email' => $e], $j)]
      + (function_exists('acc_person_on_job') ? ['rule' => acc_person_on_job($j, $e, 'crew'), 'any_card' => (bool)array_filter((array)$j['team'], fn($t) => is_array($t) && strtolower(trim((string)($t['email'] ?? ''))) === strtolower($e))] : [])), "\n";
}
