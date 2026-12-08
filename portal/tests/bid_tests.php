<?php
// tests/bid_tests.php - offline checks for the bid-out engine (pack v1.3).
// Run from the portal folder: php tests/bid_tests.php   (needs a config.php; uses a throwaway data dir)
// Must print PASSED.
error_reporting(E_ALL);
ini_set('display_errors', '1');

$tmp = sys_get_temp_dir() . '/wallaby-bidtest-' . bin2hex(random_bytes(3));
@mkdir($tmp . '/portal/data', 0755, true);
@mkdir($tmp . '/wallaby-portal-private', 0755, true);
// The libs derive DATA_DIR and PORTAL_PRIVATE_DIR from __DIR__, so run them from a scratch copy.
$portal = dirname(__DIR__);
foreach (['config.php', 'lib.php', 'users_lib.php', 'partner_lib.php', 'bid_lib.php'] as $f){
  if (!is_file($portal . '/' . $f)) { echo "Missing $portal/$f\n"; exit(1); }
  copy($portal . '/' . $f, $tmp . '/portal/' . $f);
}
define('BID_MAIL_CAPTURE', true);
$GLOBALS['BID_MAIL_LOG'] = [];
require_once $tmp . '/portal/lib.php';
require_once $tmp . '/portal/bid_lib.php';
portal_session(); $_SESSION['wp_admin'] = true;   // owner passcode session for portal_actor_name()

$pass = 0; $fail = 0;
function ok($cond, $what){ global $pass, $fail; if ($cond){ $pass++; echo "  ok  $what\n"; } else { $fail++; echo "FAIL  $what\n"; } }

// ---- a job with two sections, one internal
$job = ['name' => '100 Sample Rd', 'slug' => '100-sample-rd', 'brand' => 'homes', 'created' => date('M j, Y'), 'clientkey' => 'ck', 'teamkey' => 'tk', 'schedule' => [], 'sections' => [
  ['id' => 'sec1', 'name' => 'Civil', 'items' => [['file' => 'civil.pdf', 'label' => 'Civil plans', 'type' => 'doc', 'size' => 1200], ['file' => 'site.jpg', 'label' => 'Site photo', 'type' => 'img', 'size' => 300]]],
  ['id' => 'sec2', 'name' => 'Internal', 'vis' => 'owner', 'items' => [['file' => 'secret.pdf', 'label' => 'Internal costing', 'type' => 'doc']]],
]];
@mkdir(DATA_DIR . '/' . $job['slug'] . '/files', 0755, true);
file_put_contents(DATA_DIR . '/' . $job['slug'] . '/files/civil.pdf', '%PDF-1.4 test');
file_put_contents(DATA_DIR . '/' . $job['slug'] . '/files/site.jpg', 'jpg');
save_job($job); save_jobs_index([$job['slug']]);

// ---- partners: two concrete, one vetted, one no email, one painter
$mk = function($company, $name, $email, $trades, $stage, $areas, $coiOk = true){
  $p = partner_blank(); $p['company'] = $company; $p['contact'] = ['name' => $name, 'email' => $email, 'phone' => '']; $p['trades'] = $trades; $p['stage'] = $stage; $p['service_areas'] = $areas;
  $p['docs']['coi'] = ['ok' => $coiOk, 'expires' => $coiOk ? time() + 86400 * 200 : null, 'note' => ''];
  save_partner($p); return $p;
};
$ridge = $mk('Ridgeway Concrete', 'Dale Ridgeway', 'dale@example.com', ['Concrete / flatwork'], 'active', 'Franklin / Brentwood');
$morales = $mk('Morales Bros Flatwork', 'Luis Morales', 'luis@example.com', ['Concrete / flatwork', 'Demolition'], 'approved', 'South Nashville', false);
$vet = $mk('Vetted Only Co', 'Vic Vetted', 'vic@example.com', ['Concrete / flatwork'], 'vetted', 'Anywhere in Middle TN');
$noemail = $mk('No Email Concrete', 'Ned', '', ['Concrete / flatwork'], 'active', 'East Nashville');
$painter = $mk('Brightline Painting', 'Sam Okafor', 'sam@example.com', ['Drywall / paint'], 'active', 'Central / Mid Nashville');

echo "-- scope sheets\n";
$lines = bid_template_get('Concrete / flatwork');
ok(count($lines) === 6, 'seeded concrete sheet has 6 lines');
ok($lines[1]['price_as'] === 'unit', 'base line is per unit');
ok($lines[5]['optional'] === true, 'cure and seal is optional');
ok(bid_template_save('Concrete / flatwork', [['text' => 'Only line', 'qty' => '10', 'unit' => 'sq ft', 'price_as' => 'unit', 'required' => 1]]), 'template save');
ok(count(bid_template_get('Concrete / flatwork')) === 1, 'saved template replaces the seed');
bid_template_save('Concrete / flatwork', $lines);
ok(in_array('Drywall / paint', bid_trades(), true) && in_array('Demolition', bid_trades(), true), 'bid_trades merges partner trades with seeds');

echo "-- matching\n";
$m = bid_match_partners('Concrete / flatwork');
$names = array_map(fn($x) => $x['partner']['company'], $m);
ok(in_array('Ridgeway Concrete', $names, true) && in_array('Morales Bros Flatwork', $names, true), 'both approved/active concrete partners matched');
ok(in_array('Vetted Only Co', $names, true), 'vetted partner is listed');
ok(!in_array('Brightline Painting', $names, true), 'painter not matched for concrete');
$byName = []; foreach ($m as $x) $byName[$x['partner']['company']] = $x;
ok($byName['Vetted Only Co']['on'] === false && str_contains($byName['Vetted Only Co']['why'], 'not yet approved'), 'vetted is unticked with reason');
ok($byName['Morales Bros Flatwork']['on'] === true && str_contains($byName['Morales Bros Flatwork']['why'], 'insurance'), 'missing COI flagged but still ticked by default');
$m2 = bid_match_partners('Concrete / flatwork', '', true);
$b2 = []; foreach ($m2 as $x) $b2[$x['partner']['company']] = $x;
ok($b2['Morales Bros Flatwork']['on'] === false, 'require-COI unticks the partner without insurance');
$m3 = bid_match_partners('Concrete / flatwork', 'Franklin');
$b3 = []; foreach ($m3 as $x) $b3[$x['partner']['company']] = $x;
ok($b3['Ridgeway Concrete']['on'] === true && $b3['Morales Bros Flatwork']['on'] === false, 'area filter: Franklin keeps Ridgeway, unticks South Nashville');
ok($b3['Vetted Only Co']['on'] === false, 'anywhere-in-TN partner passes the area test (still off for stage)');
ok(bid_partner_trade_match($ridge, 'concrete'), 'short trade word matches "Concrete / flatwork"');

echo "-- job files\n";
$files = bid_job_files($job);
ok(count($files) === 2, 'internal section files are never offered');
ok($files[0]['label'] === 'Civil plans', 'first offered file is the civil plan');

echo "-- create + send\n";
[$r, $raw] = bid_create($job, ['trade' => 'Concrete / flatwork', 'area' => 'Brentwood', 'scope' => 'Driveway', 'walk' => 'Tue 8am', 'due' => date('Y-m-d', strtotime('+7 days'))], $lines, [0, 1, 7], [$ridge['id'], $morales['id'], $noemail['id'], 'nonsense']);
ok(bid_valid_id($r['id']), 'request id shape');
ok(count($r['recipients']) === 2, 'partner with no email and unknown id are skipped');
ok(count($r['files']) === 2 && count($raw) === 2, 'two files attached, two raw tokens');
ok($r['title'] === 'Concrete / flatwork, 100 Sample Rd', 'default title');
ok(bid_send($r, $raw) === 2, 'send returns 2');
ok($r['status'] === 'open', 'status open after send');
ok(count($GLOBALS['BID_MAIL_LOG']) === 2, 'two emails captured');
$mail0 = $GLOBALS['BID_MAIL_LOG'][0];
ok(str_contains($mail0['plain'], 'Brentwood') && !str_contains($mail0['plain'], 'Sample Rd'), 'email shows suburb, never the address');
ok(str_contains($mail0['plain'], 'bid.php?t='), 'email carries the link');
ok(str_contains($mail0['subject'], 'due '), 'subject carries the due date');
ok(!str_contains($mail0['plain'], "\u{2014}"), 'no em dash in the email');
ok(save_bid($r), 'save');
ok(in_array($r['id'], bids_index(), true), 'indexed');

echo "-- tokens\n";
[$found, $fi] = bid_find_by_token($raw[0]);
ok($found && $found['id'] === $r['id'] && $fi === 0, 'token 0 resolves to recipient 0');
[$found1, $fi1] = bid_find_by_token($raw[1]);
ok($fi1 === 1, 'token 1 resolves to recipient 1');
[$none, $ni] = bid_find_by_token('not-a-token');
ok($none === null && $ni === -1, 'bad token resolves to nothing');
ok(!str_contains(json_encode($r), $raw[0]), 'raw token is not stored, only its hash');
ok(bid_link_alive($r), 'link alive before due');
$dead = $r; $dead['due'] = date('Y-m-d', strtotime('-10 days'));
ok(!bid_link_alive($dead), 'link dead 10 days after due');
$grace = $r; $grace['due'] = date('Y-m-d', strtotime('-2 days'));
ok(bid_link_alive($grace), 'link alive inside the grace window');
ok(bid_file_path($r, 0) !== null, 'shared file resolves to a real path');
$r2 = $r; $r2['files'][0]['sec'] = 'sec2'; $r2['files'][0]['file'] = 'secret.pdf';
ok(bid_file_path($r2, 0) === null, 'an internal section file is refused even if listed');

echo "-- the partner side\n";
bid_mark_opened($r, 0, '1.2.3.4');
ok($r['recipients'][0]['status'] === 'opened' && $r['recipients'][0]['opened'] > 0, 'open recorded');
$ids = array_column($lines, 'id');
// Ridgeway: everything in except levelling (out); unit prices x qty; optional sealer in
$post = ['lines' => [
  $ids[0] => ['status' => 'in', 'price' => '1,200'],
  $ids[1] => ['status' => 'in', 'price' => '2.10'],
  $ids[2] => ['status' => 'in', 'price' => '6.75'],
  $ids[3] => ['status' => 'in', 'price' => ''],
  $ids[4] => ['status' => 'out', 'price' => ''],
  $ids[5] => ['status' => 'in', 'price' => '900'],
], 'materials' => '6100', 'labour' => '7200', 'equipment' => '1500', 'total' => '$14,800', 'start' => 'In 2 weeks', 'valid_until' => '18 Oct', 'exclusions' => 'Rebar if called for'];
// lines 1 and 2 have no qty on the seed, so the amount = unit price; set qty to make the sums real
$r['lines'][1]['qty'] = '1440'; $r['lines'][2]['qty'] = '1440';
[$good, $msg] = bid_submit($r, 0, $post, [], '1.2.3.4');
ok($good, 'Ridgeway bid accepted: ' . $msg);
$b = $r['recipients'][0]['bid'];
ok(abs($b['lines'][$ids[1]]['amount'] - 3024) < 0.01, 'unit price x qty = 3,024');
ok($b['lines'][$ids[4]]['status'] === 'out', 'levelling recorded as Out');
ok(abs($b['total'] - 14800) < 0.01, 'total kept as typed');
ok($r['recipients'][0]['status'] === 'bid', 'status bid');
// a bid with no total is refused
$bad = $post; $bad['total'] = ''; foreach ($bad['lines'] as &$bl) $bl['price'] = ''; unset($bl);
[$g2, $m2] = bid_submit($r, 0, $bad, []);
ok(!$g2 && str_contains($m2, 'total'), 'bid with no total and no line prices is refused: ' . $m2);
ok($r['recipients'][0]['bid']['total'] == 14800, 'refused revision does not touch the stored bid');
// Morales: everything in, levelling priced, sealer 850
$post2 = $post; $post2['lines'][$ids[4]] = ['status' => 'in', 'price' => '1450']; $post2['lines'][$ids[1]]['price'] = '2.20'; $post2['lines'][$ids[2]]['price'] = '6.50'; $post2['lines'][$ids[0]]['price'] = '1400'; $post2['lines'][$ids[5]]['price'] = '850'; $post2['total'] = '16250'; $post2['exclusions'] = 'Rebar; permit fees';
[$g3, $m3] = bid_submit($r, 1, $post2, []);
ok($g3, 'Morales bid accepted');
ok(count($GLOBALS['BID_MAIL_LOG']) === 2, 'submitting a bid sends no partner email');
ok(bid_question($r, 1, 'Is the flare 4 ft each side?'), 'question recorded');
ok(count($r['recipients'][1]['questions']) === 1, 'question stored on recipient');

echo "-- leveling\n";
$lv = bid_level($r);
ok(count($lv['totals']) === 2, 'two bidders leveled');
ok(abs($lv['totals'][0]['as_bid'] - 14800) < 0.01 && abs($lv['totals'][1]['as_bid'] - 16250) < 0.01, 'as-bid totals');
$cell = $lv['lines'][$ids[4]]['cells'][0];
ok($cell['status'] === 'out' && abs($cell['plug'] - 1450) < 0.01 && str_contains($cell['source'], 'other bid'), 'Ridgeway gap plugged from Morales at 1,450');
ok(abs($lv['totals'][0]['leveled'] - 16250) < 0.01, 'Ridgeway leveled = 14,800 + 1,450');
ok($lv['totals'][0]['plugged'] === 1, 'one line plugged');
ok(abs($lv['totals'][0]['optional'] - 900) < 0.01 && abs($lv['totals'][1]['optional'] - 850) < 0.01, 'optional sealer kept separate');
bid_set_plug($r, $ids[4], '2,000', 'my estimate');
$lv2 = bid_level($r);
ok(abs($lv2['lines'][$ids[4]]['cells'][0]['plug'] - 2000) < 0.01 && $lv2['lines'][$ids[4]]['cells'][0]['source'] === 'your plug', 'office plug overrides the median');
ok($lv2['lowest'] === 1, 'with the office plug Morales is lowest on the same scope');
bid_set_plug($r, $ids[4], '');
ok(!isset($r['plugs'][$ids[4]]), 'blank plug removes it');
$as = bid_assist($r);
ok(str_contains($as['text'], 'looks cheapest') || str_contains($as['text'], 'lowest'), 'assistant summary mentions cheapest/lowest: ' . $as['text']);
ok(str_contains($as['text'], 'asked'), 'assistant summary surfaces the open question');
ok($as['provider'] === '', 'no AI provider configured, rule-based summary');

echo "-- decline + nudges\n";
[$r4, $raw4] = bid_create($job, ['trade' => 'Concrete / flatwork', 'area' => 'Brentwood', 'due' => date('Y-m-d', strtotime('+1 day'))], $lines, [0], [$ridge['id'], $morales['id']]);
bid_send($r4, $raw4); save_bid($r4);
ok(bid_decline($r4, 0, 'booked', 'Until November'), 'decline recorded');
ok($r4['recipients'][0]['status'] === 'declined' && $r4['recipients'][0]['declined_reason'] === 'booked', 'decline reason stored');
[$gd, $md] = bid_submit($r4, 0, $post, []);
ok(!$gd, 'a declined partner cannot then submit');
$r4['recipients'][1]['sent'] = time() - 3 * 86400;   // sent 3 days ago, never opened
$due = bid_nudges_due($r4);
ok(isset($due[1]) && $due[1] === 'not opened', 'unopened after 2 days is due a nudge');
$n0 = count($GLOBALS['BID_MAIL_LOG']);
$oldHash = $r4['recipients'][1]['token_hash'];
ok(bid_send_nudge($r4, 1, 'not opened'), 'nudge sent');
ok(count($GLOBALS['BID_MAIL_LOG']) === $n0 + 1 && str_contains(end($GLOBALS['BID_MAIL_LOG'])['subject'], 'Reminder'), 'nudge email captured');
ok($r4['recipients'][1]['token_hash'] !== $oldHash, 'nudge issues a fresh token');
[$fx, $fxi] = bid_find_by_token($raw4[1]);
save_bid($r4);
[$fx, $fxi] = bid_find_by_token($raw4[1]);
ok($fx === null, 'old token no longer resolves after a nudge');
$r4['recipients'][1]['nudges'][] = ['ts' => time() - 2 * 86400, 'why' => 'x', 'ok' => true];
ok(bid_nudges_due($r4) === [], 'max two nudges');
$late = $r4; $late['due'] = date('Y-m-d', strtotime('-1 day'));
ok(bid_nudges_due($late) === [], 'no nudges after due');

echo "-- award\n";
save_bid($r);
[$ga, $ma] = bid_award($r, 0, true);
ok($ga, 'award ok: ' . $ma);
ok($r['status'] === 'awarded' && $r['awarded_to'] === 0 && abs($r['awarded_amount'] - 14800) < 0.01, 'award recorded');
$j2 = load_job($job['slug']);
ok(count($j2['costs'] ?? []) === 1 && abs($j2['costs'][0]['amount'] - 14800) < 0.01 && $j2['costs'][0]['partner'] === $ridge['id'], 'price landed on the job costs');
ok(str_contains(json_encode($j2['activity']), 'awarded'), 'job activity line written');
$last2 = array_slice($GLOBALS['BID_MAIL_LOG'], -2);
ok(str_contains($last2[0]['subject'], 'You have the job') && $last2[0]['to'] === 'dale@example.com', 'winner emailed');
ok(str_contains($last2[1]['subject'], 'Thanks for your bid') && $last2[1]['to'] === 'luis@example.com', 'other bidder thanked');
[$gb, $mb] = bid_award($r, 1, false);
ok(!$gb && $r['awarded_to'] === 0 && str_contains($mb, 'already awarded'), 'a second award is refused');
save_bid($r);

echo "-- stats + history\n";
$st = bid_partner_stats($ridge['id']);
ok($st['sent'] === 2 && $st['replied'] === 2 && $st['won'] >= 1 && $st['declined'] === 1, 'Ridgeway stats: sent 2, replied 2, won, declined once');
$h = bid_partner_history($ridge['id']);
ok(count($h) === 2, 'two history rows');
$att = bid_attention();
ok(isset($att['open']), 'attention summary shape');
$c = bid_counts($r);
ok($c['total'] === 2 && $c['bid'] === 2, 'counts');

echo "-- money parsing\n";
ok(bid_money('$1,234.50') === 1234.5 && bid_money('') === null && bid_money('abc') === null && bid_money('12') === 12.0, 'money parser');
ok(bid_fmt0(14800) === '$14,800' && bid_fmt0(null) === '-', 'money formatter');

// cleanup
function rrm($d){ foreach (glob($d . '/{,.}*', GLOB_BRACE) as $f){ $b = basename($f); if ($b === '.' || $b === '..') continue; is_dir($f) ? rrm($f) : @unlink($f); } @rmdir($d); }
rrm($tmp);

echo "\n$pass passed, $fail failed\n";
echo $fail ? "FAILED\n" : "PASSED\n";
exit($fail ? 1 : 0);
