<?php
// tests/bid2_tests.php - offline checks for bid requests pack 3.0 (plain words, Spanish, one price, visit times,
// the email, the check before Send, privacy, the supplier move, delete). Run from the portal folder:
//   php tests/bid2_tests.php      Must print PASSED. Uses a throwaway data dir; never touches live data.
if (PHP_SAPI !== 'cli'){ http_response_code(404); exit; }   // command line only, never from the web
error_reporting(E_ALL);
ini_set('display_errors', '1');

$tmp = sys_get_temp_dir() . '/wallaby-bid2test-' . bin2hex(random_bytes(3));
@mkdir($tmp . '/portal/data', 0755, true);
@mkdir($tmp . '/wallaby-portal-private', 0755, true);
$portal = dirname(__DIR__);
foreach (['config.php', 'lib.php', 'users_lib.php', 'partner_lib.php', 'directory_lib.php', 'category_lib.php', 'bid_lib.php', 'bid_edit_lib.php', 'bid2_lib.php'] as $f){
  if (!is_file($portal . '/' . $f)) { echo "Missing $portal/$f\n"; exit(1); }
  copy($portal . '/' . $f, $tmp . '/portal/' . $f);
}
define('BID_MAIL_CAPTURE', true);
$GLOBALS['BID_MAIL_LOG'] = [];
require_once $tmp . '/portal/lib.php';
require_once $tmp . '/portal/bid_lib.php';
require_once $tmp . '/portal/bid_edit_lib.php';
portal_session(); $_SESSION['wp_admin'] = true;

$pass = 0; $fail = 0;
function ok($cond, $what){ global $pass, $fail; if ($cond){ $pass++; echo "  ok  $what\n"; } else { $fail++; echo "FAIL  $what\n"; } }

ok(function_exists('bid2_submit'), 'bid_lib loads bid2_lib');

$job = ['name' => 'Mason: 4821 Hollander Place', 'slug' => 'mason-test', 'brand' => 'pools', 'client' => 'Alex & Jamie Mason', 'client_address' => '4821 Hollander Pl. Arrington Tennessee 37014',
        'client_email' => 'alexmason@example.com', 'client_phone' => '+1 (310) 555-1035', 'created' => date('M j, Y'), 'schedule' => [], 'sections' => [
  ['id' => 's1', 'name' => 'Plans', 'items' => [['file' => 'bid1.pdf', 'label' => 'BID-1 driveway plan', 'type' => 'doc', 'size' => 1200], ['file' => 'b.jpg', 'label' => 'Mason front yard', 'type' => 'img', 'size' => 300]]],
]];
@mkdir(DATA_DIR . '/mason-test/files', 0755, true);
save_job($job); save_jobs_index(['mason-test']);
$mk = function($company, $name, $email, $trades, $stage = 'approved', $kind = 'trade', $lang = ''){
  $p = partner_blank(); $p['company'] = $company; $p['contact'] = ['name' => $name, 'email' => $email, 'phone' => '6155550100']; $p['trades'] = $trades; $p['stage'] = $stage; $p['kind'] = $kind;
  $p['docs']['coi'] = ['ok' => true, 'expires' => time() + 86400 * 200, 'note' => '']; if ($lang) $p['lang'] = $lang;
  save_partner($p); return $p;
};
$a = $mk('Ridgeway Concrete', 'Dale Ridgeway', 'dale@example.com', ['Concrete']);
$b = $mk('Morales Flatwork', 'Luis Morales', 'luis@example.com', ['Concrete'], 'approved', 'trade', 'es');
$c = $mk('TennRock Pavers', 'Tom', 'tom@example.com', ['Concrete']);
$sup = $mk('Ewing Outdoor Supply', 'Anthony', 'ant@example.com', ['Pavers & Stone']);

echo "-- plain words\n";
$pp = bid2_plain_parse("## The job\n- Add about 586 sq ft.\n- Cut a joint.\n\nOn site:\n- No trucks on the septic field.\nloose line");
ok(count($pp) === 2 && $pp[0]['h'] === 'The job' && count($pp[0]['items']) === 2, 'parse headings and bullets');
ok($pp[1]['h'] === 'On site' && $pp[1]['items'][1] === 'loose line', 'a line ending in a colon is a heading; plain lines are bullets');
ok(bid2_plain_parse(bid2_plain_text($pp)) === $pp, 'text round trip');
$hard = 'Saw-cut a clean joint at the end of the existing drive and tie the two together with steel dowels, 24 in on center maximum, drilled and epoxied into the existing slab edge.';
ok(bid2_grade($hard) > 6, 'trade jargon reads as hard (' . bid2_grade($hard) . ')');
ok(bid2_grade('Cut a straight joint. Join the new slab to the old one. No trucks on the grass.') <= 6, 'short plain sentences read easy');

echo "-- create, Spanish lines, pricing\n";
$lines = [['text' => 'Strip topsoil', 'qty' => '586', 'unit' => 'SF', 'price_as' => 'unit', 'required' => 1, 'text_es' => 'Quitar la tierra'],
          ['text' => 'Stone fill, you measure', 'qty' => '', 'unit' => 'CY', 'price_as' => 'unit', 'required' => 1],
          ['text' => 'Pump truck included', 'qty' => '', 'unit' => '', 'price_as' => 'yesno', 'required' => 1],
          ['text' => 'Join with steel', 'qty' => '1', 'unit' => 'ea', 'price_as' => 'lump', 'required' => 1],
          ['text' => 'OPTION: sleeve', 'qty' => '3', 'unit' => 'ea', 'price_as' => 'unit', 'required' => 0, 'optional' => 1]];
[$r, $raw] = bid_create($job, ['trade' => 'Concrete', 'area' => 'Arrington', 'scope' => 'Driveway extension. See plan sheet BID-1.', 'due' => date('Y-m-d', strtotime('+6 days')), 'title' => 'Mason drive'], $lines, [], [$a['id'], $b['id'], $c['id']]);
ok(($r['lines'][0]['text_es'] ?? '') === 'Quitar la tierra' && !isset($r['lines'][1]['text_es']), 'Spanish text kept only where given');
ok(bid2_pricing($r) === 'either', 'pricing defaults to their choice');
ok(bid2_line_measure($r['lines'][1]) && !bid2_line_measure($r['lines'][0]), 'per-unit line with no amount is measured by the sub');
ok(bid2_line_qty_label($r['lines'][0]) === '586 sq ft' && bid2_line_qty_label($r['lines'][3]) === '', 'quantity labels in plain words');
ok(bid2_rc_state($r, $r['recipients'][0]) === 'draft' && BID2_STATE['draft'] === 'Not sent yet', 'a draft recipient is "Not sent yet", not "Sent, not opened"');
save_bid($r);

echo "-- the check before Send\n";
$rows = bid2_check($r);
$t = array_column($rows, 'lvl', 't');
ok(isset($t['No drawings or photos']) && $t['No drawings or photos'] === 'warn', 'no drawings is flagged and the scope mentions BID-1');
ok(!bid2_check_blocks($rows), 'nothing red on a clean draft');
ok(isset($t['No Spanish words yet']), 'a Spanish reader with no Spanish words is flagged');
$r2 = $r; $r2['plain']['en'] = [['h' => 'The job', 'items' => ['Driveway for the Mason family at 4821 Hollander.', 'Budget is $15,000.']]];
$hits = bid2_privacy($r2, $job);
$w = array_map(fn($h) => strtolower($h[1]), $hits);
ok(in_array('mason', $w, true) && in_array('4821', $w, true) && in_array('hollander', $w, true), 'privacy finds the client name and the address');
ok(in_array('a dollar amount', $w, true), 'privacy finds a dollar amount');
ok(!in_array('arrington', $w, true), 'the town is allowed');
$r3 = $r; $r3['plain']['en'] = [['h' => '', 'items' => ['Same stone as Ewing Outdoor Supply sold us.']]];
ok(in_array('Ewing Outdoor Supply', array_column(bid2_privacy($r3, $job), 1), true), 'privacy finds another company');
ok(bid2_check_blocks(bid2_check($r2)), 'private details block Send');
$r4 = $r; $r4['walk'] = 'Reply to book a walk';
ok(in_array('Says "reply" to book', array_column(bid2_check($r4), 't'), true), '"reply to book" is flagged');
$r5 = $r; $r5['recipients'][] = ['partner' => $sup['id'], 'name' => 'x', 'email' => 'x@example.com']; $sp = load_partner($sup['id']); $sp['kind'] = 'supplier'; save_partner($sp);
ok(bid2_check_blocks(bid2_check($r5)), 'a supplier on a sub request blocks Send');
$sp['kind'] = 'trade'; save_partner($sp);

echo "-- the email\n";
$e = bid2_email($r);
ok(str_contains($e['body'], '[button]') && str_contains($e['body'], '{first_name}'), 'standard wording has fill-ins and the button');
[$subj, $plain, $html, $cta, $lang] = bid2_request_email($r, $r['recipients'][0], 'RAWTOKEN');
ok($lang === 'en' && str_contains($subj, 'concrete job, Arrington'), 'English subject with trade and town');
ok(str_contains($plain, 'Hi Dale,') && str_contains($plain, '- Where: a home in Arrington') && str_contains($plain, 'bid.php?t=RAWTOKEN'), 'plain text fills in and carries the link');
ok(substr_count($html, 'bid.php?t=RAWTOKEN') === 1, 'one button, where [button] is');
ok(str_contains($html, BID2_ES_LINE) || str_contains($html, bid2_e(BID2_ES_LINE)), 'English email carries the one Spanish line');
[$subjEs, $plainEs, , , $langEs] = bid2_request_email($r, $r['recipients'][1], 'RAW2');
ok($langEs === 'es' && str_contains($subjEs, 'concreto') && str_contains($plainEs, 'Hola Luis,'), 'Spanish partner gets the Spanish email');
ok(!preg_match('/Alex|Jamie|Mason|4821|Hollander/i', $plain . $plainEs . $subj . $subjEs), 'the email never names the client or the address');
bid2_email_from_post($r, ['subject' => 'Need a price: {trade}', 'body' => "Hi {first_name},\n\nShort one.\n\n[button]", 'es_line' => '']);
[$s2, $p2] = bid2_request_email($r, $r['recipients'][0], 'T');
ok($s2 === 'Need a price: concrete' && str_contains($p2, 'Short one.') && !str_contains($p2, BID2_ES_LINE), 'edited email and Spanish line switched off');
unset($r['email']);
$full = bid2_mail_html('Wallaby Pools', 'Price needed', $html);
ok(substr_count($full, 'bgcolor=') >= 5 && str_contains($full, 'color-scheme'), 'email sets a color on every cell for dark mode');

echo "-- send\n";
$raw = []; foreach ($r['recipients'] as $i => &$rc){ $tk = bid_token_new(); $rc['token_hash'] = bid_token_hash($tk); $raw[$i] = $tk; } unset($rc);
$GLOBALS['BID_MAIL_LOG'] = [];
$n = bid_send($r, $raw);
ok($n === 3 && count($GLOBALS['BID_MAIL_LOG']) === 3 && $r['status'] === 'open', 'bid_send hands over to the new email, one each');
ok(($r['recipients'][1]['lang'] ?? '') === 'es' && $r['recipients'][0]['status'] === 'sent', 'language recorded, status sent');
ok(bid2_rc_state($r, $r['recipients'][0]) === 'sent', 'sent recipient is "Not opened"');
save_bid($r);

echo "-- visit times\n";
$r['walk_slots'] = bid2_slots_from_post($r, ['slot_date' => [date('Y-m-d', strtotime('+2 days')), date('Y-m-d', strtotime('+2 days')), ''], 'slot_time' => ['09:00', '14:00', '']]);
ok(count($r['walk_slots']) === 2, 'two times added, empty row ignored');
$s0 = bid2_slots($r)[0]['id']; $s1 = bid2_slots($r)[1]['id'];
[$g1] = bid2_book($r, 0, $s0); [$g2, $why2] = bid2_book($r, 1, $s0);
ok($g1 && !$g2 && $why2 === 'taken', 'a booked time is taken for the others');
[$g3] = bid2_book($r, 0, $s1);
ok($g3 && bid2_slot_find($r, $s0)['by'] === '' && bid2_slot_find($r, $s1)['by'] === $a['id'], 'booking another time lets the first one go');
ok(bid2_visit_other($r, 0, 'no_need') && bid2_slot_find($r, $s1)['by'] === '' && $r['recipients'][0]['visit']['kind'] === 'no_need', '"I don\'t need a visit" frees their time');
$kept = bid2_slots_from_post($r, ['slot_keep' => [$s1]]);
ok(count($kept) === 1 && $kept[0]['id'] === $s1, 'untick a free time to remove it');
[$g4] = bid2_book($r, 2, $s0);
$kept2 = bid2_slots_from_post($r, ['slot_keep' => []]);
ok(count($kept2) === 1 && $kept2[0]['id'] === $s0, 'a booked time cannot be dropped by accident');

echo "-- prices\n";
[$okOne] = bid2_submit($r, 0, ['mode' => 'one', 'total' => '$14,800', 'start' => '2weeks', 'exclusions' => 'The sealer']);
$b0 = $r['recipients'][0]['bid'];
ok($okOne && $b0['mode'] === 'one' && $b0['total'] == 14800 && $b0['start'] === 'In 2 weeks' && $b0['exclusions'] === 'The sealer', 'one price for the whole job');
[$bad, $why] = bid2_submit($r, 1, ['mode' => 'one', 'total' => '']);
ok(!$bad && $why === 'need_price', 'one price needs a number');
$L = array_column($r['lines'], 'id');
[$okL] = bid2_submit($r, 1, ['mode' => 'lines', 'lines' => [
  $L[0] => ['status' => 'in', 'price' => '2'], $L[1] => ['status' => 'in', 'price' => '75', 'qty' => '18'], $L[2] => ['yes' => 'no'], $L[3] => ['status' => 'out'], $L[4] => ['status' => 'in', 'price' => '100']]]);
$b1 = $r['recipients'][1]['bid'];
ok($okL && $b1['total'] == 586 * 2 + 18 * 75 && $b1['optional_sum'] == 300, 'item by item adds up, measured line uses their amount, extras kept apart');
ok($b1['lines'][$L[1]]['qty'] == 18 && $b1['lines'][$L[1]]['amount'] == 1350, 'measured amount stored');
[$okR] = bid2_submit($r, 2, ['mode' => 'lines', 'lines' => [$L[0] => ['status' => 'in', 'price' => '3'], $L[1] => ['status' => 'in', 'price' => '80'], $L[3] => ['status' => 'in', 'price' => '500']]]);
$b2 = $r['recipients'][2]['bid'];
ok($okR && $b2['lines'][$L[1]]['amount'] === null && $b2['lines'][$L[1]]['price'] == 80, 'a rate with no amount is not counted as an amount (old bug)');
$r['pricing'] = 'one';
[$okF] = bid2_submit($r, 2, ['mode' => 'lines', 'total' => '9000', 'lines' => []]);
ok($okF && $r['recipients'][2]['bid']['mode'] === 'one', 'one price only wins over the form');
$r['pricing'] = 'either';
bid2_submit($r, 2, ['mode' => 'lines', 'lines' => [$L[0] => ['status' => 'in', 'price' => '3'], $L[1] => ['status' => 'in', 'price' => '80'], $L[3] => ['status' => 'in', 'price' => '500']]]);
ok(count($r['recipients'][2]['history']) === 2, 'earlier prices kept in history');

echo "-- leveling\n";
$lv = bid_level($r);
ok($lv['totals'][0]['plugged'] === 0 && $lv['totals'][0]['leveled'] == 14800, 'one price is not plugged line by line');
ok(in_array('Pump truck included', $lv['totals'][1]['gaps'], true) && in_array('Join with steel', $lv['totals'][1]['gaps'], true), 'a No and an Out are gaps');
ok(in_array('Stone fill, you measure', $lv['totals'][2]['gaps'], true), 'a rate with no amount is a gap');
$as = bid_assist($r);
ok(!str_contains($as['text'], 'every line priced'), 'summary never says "every line priced"');

echo "-- office price, edit fields\n";
[$okO] = bid_enter_office($r, 2, ['total' => '12000', 'how' => 'phone']);
ok($okO && $r['recipients'][2]['bid']['mode'] === 'one' && bid_level($r)['totals'][2]['plugged'] === 0, 'a price taken by phone is one price, not plugged');
$chg = bid_edit_apply($r, ['title' => $r['title'], 'scope' => $r['scope'], 'walk' => '', 'area' => 'Arrington', 'due' => $r['due'], 'plain_en' => "## The job\n- Add a slab.", 'plain_es' => "## El trabajo\n- Agregar una losa.", 'job_line_en' => 'Add a slab to a driveway', 'trade_es' => 'concreto', 'pricing' => 'lines'], $r['lines'], [], $job);
ok(in_array('plain words', $chg, true) && in_array('Spanish words', $chg, true) && in_array('pricing', $chg, true), 'edit saves plain words, Spanish and pricing');
ok(bid2_job_line($r) === 'Add a slab to a driveway' && bid2_plain($r, 'es')[0]['items'][0] === 'Agregar una losa.', 'job line and Spanish read back');
ok(bid_edit_apply($r, ['title' => $r['title'], 'scope' => $r['scope'], 'walk' => '', 'area' => 'Arrington', 'due' => $r['due']], $r['lines'], [], $job) === [], 'saving again with nothing new changes nothing');

echo "-- reminder and own company\n";
$GLOBALS['BID_MAIL_LOG'] = [];
$r['recipients'][1]['status'] = 'opened';
bid_send_nudge($r, 1, 'test');
$m = end($GLOBALS['BID_MAIL_LOG']);
ok(str_contains($m['plain'], 'Un recordatorio') && !preg_match('/Mason|4821/', $m['plain']), 'reminder in Spanish for a Spanish partner, no client details');
$own = $mk('FWF Construction LLC', 'Joanna', 'office@example.com', ['Concrete']); $own['no_bids'] = true; save_partner($own);
ok(!in_array($own['id'], array_map(fn($x) => $x['partner']['id'], bid_match_partners('Concrete')), true), 'own company never offered');
ok(bid_add_partners($r, [$own['id']]) === 0, 'own company cannot be added');
ok(!in_array('and paint', bid_trades(), true), 'trade list has no fragments');

echo "-- delete\n";
ok(!bid2_can_delete($r), 'an open request cannot be deleted');
$r['title'] = 'OLD, ignore: Mason drive';
ok(bid2_group($r) === 'old' && bid2_can_delete($r), 'an OLD one can');
save_bid($r);
ok(bid2_delete($r) && load_bid($r['id']) === null && !in_array($r['id'], bids_index(), true), 'deleted and out of the list');
ok(count(glob(DATA_DIR . '/_trash/*' . $r['id'])) === 1, 'it is in the trash');

echo "-- supplier move\n";
$cnt = 0; foreach (bid2_migrate_plan() as $row) if ($row['skip'] === 'not in the directory') $cnt++;
ok($cnt === count(BID2_SUPPLIER_MOVE) + count(BID2_NO_BIDS), 'plan lists every card and skips the ones not found');

echo "-- source files\n";
foreach (['bid2_lib.php', 'bid2_admin.php', 'bid.php', 'bids.php', 'bid_edit_ui.php', 'bid2.css'] as $fn){
  if (!is_file($portal . '/' . $fn)) continue;
  $src = file_get_contents($portal . '/' . $fn);
  ok(strpos($src, "\xE2\x80\x94") === false && strpos($src, "\xE2\x80\x93") === false, "$fn has no em or en dash");
  ok(strpos($src, "\r") === false, "$fn has no CR");
  ok(!preg_match('/\b(labour|licence|centres|colour|mobilisation|fibre|kerb|finalise)\b/i', preg_replace('#//.*|/\*.*?\*/#s', '', $src)), "$fn uses US spelling in what people read");
}

function _rm($d){ if (!is_dir($d)) return; foreach (scandir($d) as $x){ if ($x === '.' || $x === '..') continue; $p = "$d/$x"; is_dir($p) ? _rm($p) : @unlink($p); } @rmdir($d); }
_rm($tmp);
echo "\n$pass passed, $fail failed\n", $fail ? "FAILED\n" : "PASSED\n";
exit($fail ? 1 : 0);
