<?php
// tests/unapproved_tests.php - offline checks for the v1.7 approval tiers (Not approved / Unapproved).
// Run from the portal folder: php tests/unapproved_tests.php   (needs a config.php; uses a throwaway data dir)
// Must print PASSED. Never touches live data, never sends email (BID_MAIL_CAPTURE).
error_reporting(E_ALL);
ini_set('display_errors', '1');

$tmp = sys_get_temp_dir() . '/wallaby-untest-' . bin2hex(random_bytes(3));
@mkdir($tmp . '/portal/data', 0755, true);
@mkdir($tmp . '/wallaby-portal-private', 0755, true);
$portal = dirname(__DIR__);
foreach (glob($portal . '/*.php') as $f) copy($f, $tmp . '/portal/' . basename($f));
define('BID_MAIL_CAPTURE', true);
$GLOBALS['BID_MAIL_LOG'] = []; $GLOBALS['BID_MAIL_BLOCKED'] = [];
require_once $tmp . '/portal/lib.php';
require_once $tmp . '/portal/bid_lib.php';
require_once $tmp . '/portal/bid_edit_lib.php';
require_once $tmp . '/portal/bid2_lib.php';
portal_session(); $_SESSION['wp_admin'] = true;

$pass = 0; $fail = 0;
function ok($cond, $what){ global $pass, $fail; if ($cond){ $pass++; echo "  ok  $what\n"; } else { $fail++; echo "FAIL  $what\n"; } }

$job = ['name' => 'Mason', 'slug' => 'mason', 'brand' => 'homes', 'created' => date('M j, Y'), 'clientkey' => 'ck', 'teamkey' => 'tk', 'schedule' => [], 'sections' => []];
@mkdir(DATA_DIR . '/mason/files', 0755, true); save_job($job); save_jobs_index(['mason']);

$mk = function($id, $company, $email, $stage){
  $p = partner_blank($id); $p['company'] = $company; $p['contact'] = ['name' => 'Sample ' . $company, 'email' => $email, 'phone' => '']; $p['trades'] = ['Concrete / flatwork']; $p['stage'] = $stage; $p['service_areas'] = 'Anywhere in Middle TN';
  $p['docs']['coi'] = ['ok' => true, 'expires' => time() + 86400 * 200, 'note' => ''];
  save_partner($p); return $p;
};
$a = $mk('sub-20261001-aaaa', 'Approved Co', 'a@example.test', 'approved');
$n = $mk('sub-20261001-bbbb', 'Applied Co', 'b@example.test', 'applied');
$bw = $mk('sub-20261006-233c', 'Brentwood Concrete LLC', 'bw@example.test', 'declined'); $bw['decline_reason'] = 'other'; save_partner($bw);
$x = $mk('sub-20261001-dddd', 'Later Blocked Co', 'd@example.test', 'active');

echo "-- tiers\n";
ok(partner_tier(load_partner($a['id'])) === 'approved', 'approved stage is Approved');
ok(partner_tier(load_partner($n['id'])) === 'not_approved', 'applied stage is Not approved');
$p = load_partner($n['id']);
[$g] = partner_unapprove($p, '', 'x'); ok(!$g, 'reason required');
[$g] = partner_unapprove($p, 'bad_attitude', '  '); ok(!$g, 'note required');
ok(!partner_is_unapproved($p), 'nothing set after a refused unapprove');

echo "-- migration\n";
$r1 = partner_migrate_unapproved_v17('Winston Farzan');
$B = load_partner('sub-20261006-233c');
ok(partner_is_unapproved($B) && $B['unapproved']['reason'] === 'no_response' && $B['unapproved']['note'] === 'Never replied to the Mason driveway bid', 'Brentwood migrated with the right reason and note');
ok(($B['unapproved']['by'] ?? '') === 'Winston Farzan' && (int)$B['unapproved']['ts'] > 0, 'who and when logged');
ok(str_contains(json_encode($B['activity']), 'Unapproved (No response)'), 'activity line written');
$r2 = partner_migrate_unapproved_v17('Winston Farzan');
ok(str_contains($r2[0], 'already unapproved'), 'second run is a no-op');
ok(count(array_filter(load_partner('sub-20261006-233c')['activity'], fn($e) => $e['type'] === 'unapproved')) === 1, 'only one activity line after two runs');

echo "-- bid builder rows\n";
$m = bid_match_partners('Concrete / flatwork');
$by = []; foreach ($m as $row) $by[$row['partner']['id']] = $row;
ok(isset($by[$a['id']]) && $by[$a['id']]['on'] && $by[$a['id']]['tier'] === 'approved', 'approved pre-ticked');
ok(isset($by[$n['id']]) && !$by[$n['id']]['on'] && $by[$n['id']]['tier'] === 'not_approved', 'applied offered, not ticked, Not approved');
ok(isset($by[$bw['id']]) && !empty($by[$bw['id']]['blocked']) && !$by[$bw['id']]['on'], 'Brentwood shown blocked, not ticked');
ok(str_contains($by[$bw['id']]['why'], 'No response'), 'blocked row carries the reason for the tooltip');
ok(end($m)['tier'] === 'unapproved', 'unapproved sorted last');

echo "-- server side: create, add, send, nudge, mail\n";
[$req, $raw] = bid_create($job, ['trade' => 'Concrete / flatwork', 'area' => 'Brentwood'], [['text' => 'Pour', 'qty' => '1', 'unit' => 'ls', 'price_as' => 'lump']], [], [$a['id'], $n['id'], $bw['id']]);
$ids = array_column($req['recipients'], 'partner');
ok(in_array($a['id'], $ids, true) && in_array($n['id'], $ids, true), 'approved and not approved kept');
ok(!in_array($bw['id'], $ids, true), 'Unapproved dropped even when POSTed');
$added = bid_add_partners($req, [$bw['id']]);
ok($added === 0, 'bid_add_partners refuses Unapproved');
// someone is unapproved AFTER the draft was saved: the send must still skip them
$X = load_partner($x['id']); bid_add_partners($req, [$x['id']]);
$X = load_partner($x['id']); partner_unapprove($X, 'quality', 'Sample: poor finish on a test job'); save_partner($X);
$raw = []; foreach ($req['recipients'] as $i => &$rc){ $t = bid_token_new(); $rc['token_hash'] = bid_token_hash($t); $raw[$i] = $t; } unset($rc);
$GLOBALS['BID_MAIL_LOG'] = [];
$sent = bid2_send($req, $raw);
$to = array_column($GLOBALS['BID_MAIL_LOG'], 'to');
ok($sent === 2 && !in_array('d@example.test', $to, true), 'bid2_send skips a partner unapproved after the draft');
$xi = array_search($x['id'], array_column($req['recipients'], 'partner'), true);
ok(empty($req['recipients'][$xi]['sent']), 'blocked recipient never marked sent');
$req['recipients'][$xi]['status'] = 'sent'; $req['recipients'][$xi]['sent'] = time() - 5 * 86400;
$GLOBALS['BID_MAIL_LOG'] = [];
ok(bid_send_nudge($req, $xi, 'test') === false && !$GLOBALS['BID_MAIL_LOG'], 'no reminder to an Unapproved partner');
$GLOBALS['BID_MAIL_LOG'] = []; $GLOBALS['BID_MAIL_BLOCKED'] = [];
ok(bid_mail('bw@example.test', 'test', 'x', 'x') === false && !$GLOBALS['BID_MAIL_LOG'] && count($GLOBALS['BID_MAIL_BLOCKED']) === 1, 'mailer refuses an Unapproved address (catch-all)');
ok(bid_mail('BW@Example.test ', 'test', 'x', 'x') === false, 'mailer check ignores case and spaces');
ok(bid_mail('a@example.test', 'test', 'x', 'x') === true, 'mailer still sends to everyone else');
$req['status'] = 'open';
$GLOBALS['BID_MAIL_LOG'] = [];
bid_notify_change($req, 'scope');
ok(!in_array('d@example.test', array_column($GLOBALS['BID_MAIL_LOG'], 'to'), true), 'change notice skips Unapproved');

echo "-- lifting the block\n";
$X = load_partner($x['id']);
[$g] = partner_reapprove($X, 'Winston Farzan');
ok($g && !partner_is_unapproved($X) && partner_tier($X) === 'approved' && count($X['unapproved_history']) === 1, 'reapprove lifts it, keeps history, back to stage tier');


echo "-- bid links of Unapproved partners\n";
$req['due'] = date('Y-m-d', strtotime('+5 days'));
$ai = array_search($a['id'], array_column($req['recipients'], 'partner'), true);
ok(!bid_link_blocked($req, $ai), 'approved partner link works');
$X = load_partner($x['id']); partner_unapprove($X, 'quality', 'Sample again'); save_partner($X);
ok(bid_link_blocked($req, $xi), 'Unapproved partner link is off');
ok(BID_LINK_BLOCKED_MSG === 'This bid link is no longer active', 'neutral message');
$X = load_partner($x['id']); partner_reapprove($X, 'Winston Farzan'); save_partner($X);
ok(!bid_link_blocked($req, $xi) && bid_link_alive($req), 'block lifted: link works again');
$old = $req; $old['due'] = date('Y-m-d', strtotime('-60 days'));
ok(!bid_link_alive($old), 'expired link stays expired after the lift');

echo "-- job teams\n";
ok(partner_team_block('sub-20261006-233c') !== null, 'team block found by partner id');
ok(partner_team_block('', ' BW@example.test') !== null, 'team block found by email');
ok(partner_team_block($a['id'], 'a@example.test') === null, 'approved partner not blocked');
ok(str_contains(partner_team_block_text(load_partner('sub-20261006-233c')), 'No response'), 'picker text carries the reason');

echo "\n$pass passed, $fail failed\n";
echo $fail ? "FAILED\n" : "PASSED\n";
exit($fail ? 1 : 0);
