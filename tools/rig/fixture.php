<?php
// Test portal fixture. Made-up names only. Never real clients.
//   php fixture.php <portal folder>
// Makes: owner, staff and sales logins; two jobs (Homes with two clients and a team member, Pools with one
// client); the client logins; one crew login.
$P = rtrim($argv[1] ?? '', '/'); if (!is_file($P . '/lib.php')) exit("no portal\n");
chdir($P); $_SERVER['REQUEST_METHOD'] = 'CLI'; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
ob_start(); require 'lib.php'; ob_end_clean();
@mkdir(DATA_DIR, 0755, true);
const RIG_PASSWORD = 'rig-password-2026';
foreach ([['Winston Rig', 'winston@rig.test', 'owner'], ['Celine Rig', 'celine@rig.test', 'staff'], ['Sam Sales', 'sales@rig.test', 'sales']] as [$n, $e, $r]){
  if (user_by_email($e)) continue;
  [$u, , $err] = user_create($n, $e, $r); if (!$u) exit("login $e: $err\n");
  if (($x = user_set_own_password($u['id'], RIG_PASSWORD)) !== '') exit("password $e: $x\n");
}
function rig_job($job){
  $job += ['created' => 'Oct 1, 2026', 'status' => 'active', 'schedule' => [], 'team' => [], 'activity' => [], 'quote' => [], 'messages' => []];
  @mkdir(DATA_DIR . '/' . $job['slug'] . '/files', 0755, true);
  portal_write_json(DATA_DIR . '/' . $job['slug'] . '/job.json', $job);
  $idx = jobs_index(); if (!in_array($job['slug'], $idx, true)){ $idx[] = $job['slug']; save_jobs_index($idx); }
}
$secs = fn($p) => [
  ['id' => $p . 'sv01', 'name' => 'Survey', 'vis' => 'client', 'shown' => 'show', 'items' => []],
  ['id' => $p . 'sd01', 'name' => 'Schematic drawings', 'vis' => 'client', 'shown' => 'show', 'items' => []],
  ['id' => $p . 'cd01', 'name' => 'Contract document', 'vis' => 'client', 'shown' => 'show', 'items' => []],
  ['id' => $p . 'ph01', 'name' => 'Photos', 'vis' => 'all', 'shown' => 'show', 'items' => []],
];
rig_job(['slug' => 'rig-homes', 'name' => '100 Rig Test Ln - Rigtest', 'brand' => 'homes', 'stage' => 'quote',
  'client' => 'Alex Rigtest', 'client_email' => 'alex@rig.test', 'client_phone' => '615-555-0111', 'client_address' => '100 Rig Test Ln, Nashville, TN 37000',
  'client2' => 'Jordan Rigtest', 'client2_email' => 'jordan@rig.test', 'client2_phone' => '615-555-0122',
  'clientkey' => 'ckrighomes01', 'teamkey' => 'tkrighomes01', 'permitkey' => 'pkrighomes01', 'sections' => $secs('rh'),
  'schedule' => [['id' => 'rs1', 'title' => 'Site visit', 'date' => '2026-10-05', 'done' => true], ['id' => 'rs2', 'title' => 'Plans to the client', 'date' => '2027-01-15']],
  'team' => [['id' => 'tm_rig1', 'name' => 'Rig Designer', 'role' => 'Designer', 'email' => 'designer@rig.test']]]);
rig_job(['slug' => 'rig-pools', 'name' => '200 Rig Test Ct - Solo', 'brand' => 'pools',
  'client' => 'Casey Solo', 'client_email' => 'casey@rig.test', 'client_phone' => '615-555-0133', 'client_address' => '200 Rig Test Ct, Nashville, TN 37000',
  'clientkey' => 'ckrigpools01', 'teamkey' => 'tkrigpools01', 'permitkey' => 'pkrigpools01', 'sections' => $secs('rp')]);
foreach ([['Alex Rigtest', 'alex@rig.test'], ['Jordan Rigtest', 'jordan@rig.test'], ['Casey Solo', 'casey@rig.test']] as [$n, $e]){
  $u = user_ensure_job_person($e, $n, 'client');
  user_update($u['id'], function($f){ $f['must_change'] = false; $f['link_user'] = true; return $f; });
}
$u = user_ensure_job_person('designer@rig.test', 'Rig Designer', 'team');
if (function_exists('wk_crew_create') && !user_by_email('crew@rig.test')){ try { wk_crew_create('Chris Crew', '6155550144', 'crew@rig.test'); } catch (Throwable $e){ echo "crew login skipped: " . $e->getMessage() . "\n"; } }
echo "fixture ok\n";
