<?php
// tests/directory_tests.php - offline checks for the one-directory change (pack v1.5).
// Run from the portal folder: php tests/directory_tests.php   (needs a config.php; uses a throwaway data dir)
// Must print PASSED.
error_reporting(E_ALL);
ini_set('display_errors', '1');

$tmp = sys_get_temp_dir() . '/wallaby-dirtest-' . bin2hex(random_bytes(3));
@mkdir($tmp . '/portal/data', 0755, true);
@mkdir($tmp . '/wallaby-portal-private', 0755, true);
$portal = dirname(__DIR__);
foreach (['config.php', 'lib.php', 'users_lib.php', 'partner_lib.php', 'directory_lib.php', 'bid_lib.php'] as $f){
  if (!is_file($portal . '/' . $f)) { echo "Missing $portal/$f\n"; exit(1); }
  copy($portal . '/' . $f, $tmp . '/portal/' . $f);
}
define('BID_MAIL_CAPTURE', true);
$GLOBALS['BID_MAIL_LOG'] = [];

// the old roster, as the live portal has it, written BEFORE the libs load so the migration sees it
$roster = [
  ['id' => 'a1b2c3d4', 'name' => 'David Perry, PE', 'role' => 'Civil engineer', 'company' => 'Perry Civil', 'phone' => '615-555-0101', 'email' => 'david@perrycivil.example', 'trade' => 'Civil', 'notes' => 'Quick on stormwater.'],
  ['id' => 'b2c3d4e5', 'name' => 'Sam Ortiz', 'role' => 'Surveyor', 'company' => 'Ortiz Land Survey', 'phone' => '', 'email' => 'sam@ortizsurvey.example', 'trade' => 'Survey', 'notes' => ''],
  ['id' => 'c3d4e5f6', 'name' => 'Mike Tran', 'role' => 'Excavation', 'company' => 'Tran Dirtworks', 'phone' => '615-555-0103', 'email' => 'mike@trandirt.example', 'trade' => 'Excavation', 'notes' => '$185/hr with the 8 ton.'],
  ['id' => 'd4e5f6a7', 'name' => 'Luis Morales', 'role' => 'Concrete', 'company' => '', 'phone' => '', 'email' => 'luis@example.com', 'trade' => 'Concrete', 'notes' => 'Same fella as the partner record'],
  ['id' => 'e5f6a7b8', 'name' => 'Jacob Wells', 'role' => 'Architect', 'company' => 'CW Architecture', 'phone' => '', 'email' => '', 'trade' => '', 'notes' => ''],
];
file_put_contents($tmp . '/portal/data/roster.json', json_encode($roster, JSON_PRETTY_PRINT));

require_once $tmp . '/portal/lib.php';
require_once $tmp . '/portal/bid_lib.php';
portal_session(); $_SESSION['wp_admin'] = true;

$pass = 0; $fail = 0;
function ok($cond, $what){ global $pass, $fail; if ($cond){ $pass++; echo "  ok  $what\n"; } else { $fail++; echo "FAIL  $what\n"; } }

// ---- a partner who applied through the website before the roster was folded in (same email as Luis)
$mk = function($company, $name, $email, $trades, $stage, $kind = 'trade', $coiOk = false){
  $p = partner_blank(); $p['company'] = $company; $p['contact'] = ['name' => $name, 'email' => $email, 'phone' => '', 'role' => '']; $p['trades'] = $trades; $p['stage'] = $stage; $p['kind'] = $kind;
  if ($coiOk){ foreach (['coi', 'wc', 'w9'] as $k) $p['docs'][$k] = ['ok' => true, 'expires' => $k === 'w9' ? null : time() + 86400 * 200, 'note' => '']; }
  save_partner($p); return $p;
};
$morales = $mk('Morales Bros Flatwork', 'Luis Morales', 'luis@example.com', ['Concrete / flatwork', 'Demolition'], 'approved');
$ridge = $mk('Ridgeway Concrete', 'Dale Ridgeway', 'dale@example.com', ['Concrete / flatwork'], 'active', 'trade', true);
$applied = $mk('Newbie Pavers', 'New Guy', 'new@example.com', ['Pavers / hardscape'], 'applied');

// ---- a job with a team that still carries the old roster id, plus a one-off name
$job = ['name' => '100 Sample Rd', 'slug' => '100-sample-rd', 'brand' => 'homes', 'created' => time() - 86400 * 30, 'clientkey' => 'ck', 'teamkey' => 'tk', 'schedule' => [], 'sections' => [],
  'team' => [
    ['id' => '11aa22bb', 'roster_id' => 'a1b2c3d4', 'name' => 'David Perry, PE', 'role' => 'Civil engineer', 'company' => 'Perry Civil', 'phone' => '615-555-0101', 'email' => 'david@perrycivil.example'],
    ['id' => '33cc44dd', 'roster_id' => '', 'name' => 'Ken Harper', 'role' => 'Geotechnical', 'company' => 'Harper Geo', 'phone' => '', 'email' => ''],
  ],
  'costs' => [['ts' => time() - 86400 * 5, 'date' => 'x', 'trade' => 'Concrete / flatwork', 'partner' => $ridge['id'], 'partner_name' => 'Ridgeway Concrete', 'amount' => 18400, 'request' => 'r1', 'start' => '']],
];
save_job($job); save_jobs_index([$job['slug']]);

echo "-- migration\n";
$all = roster_all();   // first call runs the fold
ok(is_file(DATA_DIR . '/.roster-imported'), 'stamp written');
ok(!is_file(DATA_DIR . '/roster.json') && is_file(DATA_DIR . '/roster-imported.json'), 'roster.json renamed, kept as backup');
$stamp = json_decode(file_get_contents(DATA_DIR . '/.roster-imported'), true);
ok(($stamp['created'] ?? 0) === 4 && ($stamp['merged'] ?? 0) === 1, 'four created, one merged (Luis by email)');
ok(($stamp['map']['d4e5f6a7'] ?? '') === $morales['id'], 'Luis maps to the existing partner');
$perry = dir_find_partner('a1b2c3d4');
ok($perry && dir_is_professional($perry) && $perry['trades'] === ['Civil engineering'] && $perry['stage'] === 'approved', 'civil engineer imported as a professional at Approved with the discipline');
ok(($perry['contact']['role'] ?? '') === 'Civil engineer' && ($perry['roster_id'] ?? '') === 'a1b2c3d4' && $perry['notes'] === 'Quick on stormwater.', 'title, old id and notes carried');
$tran = dir_find_partner('c3d4e5f6');
ok($tran && !dir_is_professional($tran) && $tran['trades'] === ['Excavation'], 'excavator imported as a trade');
$wells = dir_find_partner('e5f6a7b8');
ok($wells && dir_is_professional($wells) && $wells['trades'] === ['Architecture'], 'architect with no trade tag gets the discipline from the role');
$lm = load_partner($morales['id']);
ok(($lm['roster_id'] ?? '') === 'd4e5f6a7' && $lm['trades'] === ['Concrete / flatwork', 'Demolition'] && str_contains($lm['notes'], 'Same fella'), 'merge keeps the partner trades and appends the roster note');
ok(dir_migrate_roster() === 0, 'second run does nothing');

echo "-- roster bridge\n";
ok(count($all) === 7, 'roster_all lists every directory record (7)');
$byName = []; foreach ($all as $m) $byName[$m['name']] = $m;
ok(($byName['David Perry, PE']['kind'] ?? '') === 'professional' && ($byName['Mike Tran']['kind'] ?? '') === 'trade', 'roster shape carries kind');
ok(($byName['David Perry, PE']['role'] ?? '') === 'Civil engineer' && ($byName['Dale Ridgeway']['role'] ?? '') === 'Concrete / flatwork', 'role is the title, or the first trade when there is none');
$g = roster_get('a1b2c3d4');
ok($g && $g['id'] === $perry['id'] && $g['legacy_id'] === 'a1b2c3d4', 'roster_get by the old id finds the partner');
$new = roster_upsert(['name' => 'Pat Plumb', 'role' => 'Plumber', 'company' => 'Plumb Co', 'phone' => '', 'email' => 'pat@plumb.example']);
$np = load_partner($new['id']);
ok($np && !dir_is_professional($np) && $np['stage'] === 'approved' && $np['trades'] === ['Plumber'] && $np['source'] === 'Office', 'Someone new with a trade role becomes an Approved trade');
$eng = roster_upsert(['name' => 'Ana Ruiz, PE', 'role' => 'Structural engineer', 'company' => 'Ruiz Structural', 'phone' => '', 'email' => '']);
$ep = load_partner($eng['id']);
ok($ep && dir_is_professional($ep) && $ep['trades'] === ['Structural engineering'], 'Someone new with an engineer role becomes a professional');
$again = roster_upsert(['name' => 'Pat Plumb', 'role' => 'Plumber', 'company' => 'Plumb Co', 'phone' => '615-555-0199', 'email' => 'pat@plumb.example']);
ok($again['id'] === $new['id'] && count(roster_all()) === 9, 'same email updates rather than duplicates');
ok(roster_delete($new['id']) && load_partner($new['id'])['stage'] === 'inactive' && count(roster_all()) === 8, 'remove sets Inactive and hides them from the picker');

echo "-- people directory and teams\n";
$dir = people_directory();
$perryEntry = null; $kenEntry = null;
foreach ($dir as $e){ if ($e['name'] === 'David Perry, PE') $perryEntry = $e; if ($e['name'] === 'Ken Harper') $kenEntry = $e; }
ok($perryEntry && $perryEntry['saved'] && $perryEntry['roster_id'] === $perry['id'] && $perryEntry['kind'] === 'professional' && $perryEntry['jobs'] === ['100 Sample Rd'], 'team entry with the old roster id folds onto the directory record');
ok($kenEntry && !$kenEntry['saved'] && $kenEntry['kind'] === '', 'one-off name from a job stays unsaved with no kind');
ok(count(array_filter($dir, fn($e) => $e['name'] === 'David Perry, PE')) === 1, 'no duplicate Perry');
$shape = dir_roster_shape(load_partner($perry['id']));
$shape['phone'] = '615-555-0999';
$P2 = load_partner($perry['id']); $P2['contact']['phone'] = '615-555-0999'; save_partner($P2);
$n = sync_roster_member_to_jobs(dir_roster_shape($P2));
$j = load_job($job['slug']);
ok($n === 1 && $j['team'][0]['phone'] === '615-555-0999', 'editing the directory record updates the job team through the old id');
$entry = team_entry_from_roster(roster_get($perry['id']));
ok($entry['roster_id'] === $perry['id'] && $entry['name'] === 'David Perry, PE', 'new team entries carry the partner id');
$jobs = dir_partner_jobs($P2);
ok(count($jobs) === 1 && $jobs[0]['slug'] === $job['slug'], 'jobs they are on');

echo "-- bid-outs leave professionals alone\n";
$m = bid_match_partners('Civil engineering');
ok(count($m) === 0, 'no bid-out list for a discipline');
$m = bid_match_partners('Concrete / flatwork');
ok(count($m) === 2, 'concrete still matches the two concrete trades');
$trades = bid_trades();
ok(!in_array('Civil engineering', $trades, true) && !in_array('Survey', $trades, true) && in_array('Excavation', $trades, true), 'trade list has trades, not disciplines');

echo "-- paperwork\n";
ok(dir_docs_missing($perry) === [], 'professional: nothing chased');
$miss = dir_docs_missing(load_partner($morales['id']));
ok(array_keys($miss) === ['coi', 'wc', 'w9'], 'Morales is missing all three');
ok(dir_docs_missing(load_partner($ridge['id'])) === [], 'Ridgeway complete');
$exp = load_partner($ridge['id']); $exp['docs']['coi']['expires'] = time() - 86400; save_partner($exp);
$miss = dir_docs_missing(load_partner($ridge['id']));
ok(isset($miss['coi']) && str_contains($miss['coi'], 'expired'), 'expired GL flagged');
$gaps = dir_missing_paperwork();
$gapNames = array_map(fn($g) => $g['partner']['company'], $gaps);
ok(in_array('Morales Bros Flatwork', $gapNames, true) && in_array('Ridgeway Concrete', $gapNames, true) && in_array('Tran Dirtworks', $gapNames, true) && !in_array('Perry Civil', $gapNames, true) && !in_array('Newbie Pavers', $gapNames, true), 'gap list: approved/active trades only');
[$partnerDocsDone, $partnerDocsTotal, $warn] = partner_docs_status($perry);
ok($partnerDocsTotal === 0 && $warn === [], 'partner_docs_status quiet for a professional');
$pm = load_partner($morales['id']);
[$rq, $rm] = dir_request_docs($pm);
ok($rq && count($GLOBALS['BID_MAIL_LOG']) === 1 && $GLOBALS['BID_MAIL_LOG'][0]['to'] === 'luis@example.com', 'request goes to the partner email');
$mail = $GLOBALS['BID_MAIL_LOG'][0];
ok(str_contains($mail['subject'], 'insurance certificate') && str_contains($mail['plain'], 'W-9') && str_contains($mail['plain'], 'Workers comp'), 'email names each missing item');
ok(!empty($pm['docs_requested']) && end($pm['activity'])['type'] === 'email', 'request logged on the card');
$noMail = load_partner($wells['id']);
[$rq2, ] = dir_request_docs($noMail);
ok(!$rq2, 'no email on file: nothing sent');

echo "-- audit pack\n";
$rp = load_partner($ridge['id']);
partner_store_file($rp, ['name' => 'insurance-ridgeway.pdf', 'mime' => 'application/pdf', 'data' => '%PDF-1.4 coi', 'tag' => 'insurance']);
partner_store_file($rp, ['name' => 'w9.pdf', 'mime' => 'application/pdf', 'data' => '%PDF-1.4 w9', 'tag' => 'w9']);
partner_store_file($rp, ['name' => 'work-photo.jpg', 'mime' => 'image/jpeg', 'data' => 'jpg', 'tag' => 'work']);
save_partner($rp);
$from = time() - 86400 * 60; $to = time();
$rows = dir_audit_rows($from, $to);
$byCo = []; foreach ($rows as $r) $byCo[$r['Company']] = $r;
ok(!isset($byCo['Perry Civil']) && isset($byCo['Ridgeway Concrete']) && isset($byCo['Newbie Pavers']), 'rows: every trade, no professionals');
ok($byCo['Ridgeway Concrete']['Awarded in period'] === '18400.00' && $byCo['Ridgeway Concrete']['Jobs in period'] === '100 Sample Rd', 'award from the job costs and the job named');
ok(str_starts_with($byCo['Ridgeway Concrete']['GL certificate'], 'expired') && $byCo['Ridgeway Concrete']['W-9'] === 'on file' && $byCo['Morales Bros Flatwork']['W-9'] === 'missing', 'certificate columns');
ok($byCo['Ridgeway Concrete']['Files in pack'] === '2', 'work samples are not in the pack');
$rows2 = dir_audit_rows(time() - 86400 * 2, time());
$byCo2 = []; foreach ($rows2 as $r) $byCo2[$r['Company']] = $r;
ok($byCo2['Ridgeway Concrete']['Awarded in period'] === '', 'award outside the period is left out');
$csv = dir_audit_csv($rows);
ok(str_starts_with($csv, "\xEF\xBB\xBF" . 'Company,Contact') && substr_count($csv, "\n") === count($rows) + 1, 'csv header and one line per trade');
[$zok, $zpath, $zn] = dir_audit_zip($from, $to);
ok($zok && $zn === 2, 'zip built with the two audit files');
$z = new ZipArchive(); $z->open($zpath); $names = []; for ($i = 0; $i < $z->numFiles; $i++) $names[] = $z->getNameIndex($i); $z->close(); @unlink($zpath);
ok(in_array('paperwork-summary.csv', $names, true) && in_array('README.txt', $names, true), 'summary and readme inside');
ok(count(array_filter($names, fn($n) => str_starts_with($n, 'Ridgeway Concrete/insurance-'))) === 1 && count(array_filter($names, fn($n) => str_starts_with($n, 'Ridgeway Concrete/w9-'))) === 1, 'files in a folder named for the partner, tagged');
ok(!array_filter($names, fn($n) => str_contains($n, 'work-photo')), 'no work photos in the pack');

echo "-- no em dashes in the new library\n";
ok(!str_contains(file_get_contents($portal . '/directory_lib.php'), "\xE2\x80\x94"), 'directory_lib.php');

echo "\n$pass passed, $fail failed\n";
echo $fail ? "FAILED\n" : "PASSED\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fail ? 1 : 0);
