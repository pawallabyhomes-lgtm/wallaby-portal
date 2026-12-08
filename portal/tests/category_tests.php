<?php
// tests/category_tests.php - offline checks for categories, suppliers and price requests (pack v1.6).
// Run from the portal folder: php tests/category_tests.php   (needs a config.php; uses a throwaway data dir)
// Must print PASSED.
error_reporting(E_ALL);
ini_set('display_errors', '1');

$tmp = sys_get_temp_dir() . '/wallaby-cattest-' . bin2hex(random_bytes(3));
@mkdir($tmp . '/portal/data', 0755, true);
@mkdir($tmp . '/wallaby-portal-private', 0755, true);
$portal = dirname(__DIR__);
foreach (['config.php', 'lib.php', 'users_lib.php', 'partner_lib.php', 'directory_lib.php', 'category_lib.php', 'bid_lib.php'] as $f){
  if (!is_file($portal . '/' . $f)) { echo "Missing $portal/$f\n"; exit(1); }
  copy($portal . '/' . $f, $tmp . '/portal/' . $f);
}
define('BID_MAIL_CAPTURE', true);
$GLOBALS['BID_MAIL_LOG'] = [];
require_once $tmp . '/portal/lib.php';
require_once $tmp . '/portal/bid_lib.php';
portal_session(); $_SESSION['wp_admin'] = true;

$pass = 0; $fail = 0;
function ok($cond, $what){ global $pass, $fail; if ($cond){ $pass++; echo "  ok  $what\n"; } else { $fail++; echo "FAIL  $what\n"; } }

echo "-- categories\n";
$cats = cat_all();
ok(is_file(DATA_DIR . '/categories.json') && count($cats) >= 14, 'seeded on first use');
ok(count(cat_all('supplier')) === 3 && count(cat_all('professional')) === 4, 'kinds split');
[$r, $m] = cat_upsert(['name' => 'Windows and doors', 'kind' => 'trade', 'keys' => 'windows, doors, glazing', 'bid' => 1]);
ok($r && cat_get('windows-and-doors') && cat_get('windows-and-doors')['keys'] === ['windows', 'doors', 'glazing'], 'add a category');
[$r, $m] = cat_upsert(['name' => 'Windows and doors', 'kind' => 'trade', 'keys' => '', 'bid' => 0]);
ok($r && cat_get('windows-and-doors-2'), 'same name twice gets a distinct id');
[$r, $m] = cat_upsert(['id' => 'survey', 'name' => 'Land survey', 'kind' => 'professional', 'keys' => 'survey, surveyor', 'bid' => 0]);
ok($r && cat_name('survey') === 'Land survey', 'rename keeps the id');
$before = array_column(cat_all(), 'id'); cat_move('concrete', 'up'); $after = array_column(cat_all(), 'id');
ok(array_search('concrete', $after) === array_search('concrete', $before) - 1, 'move up');
[$r, $m] = cat_upsert(['name' => '', 'kind' => 'trade']);
ok(!$r, 'blank name refused');

echo "-- filing cards\n";
$mk = function($company, $kind, $trades, $role = '', $cats = null){
  $p = partner_blank(); $p['company'] = $company; $p['kind'] = $kind; $p['trades'] = $trades; $p['stage'] = 'approved';
  $p['contact'] = ['name' => 'Someone', 'email' => strtolower(preg_replace('/[^a-z]/i', '', $company)) . '@example.com', 'phone' => '', 'role' => $role];
  if ($cats !== null) $p['cats'] = $cats; else cat_autofill($p);
  save_partner($p); return $p;
};
$roof = $mk('Ridge Roofing', 'trade', ['Roofing', 'Gutters']);
ok(cat_of($roof) === ['roofing'], 'roofer filed under Roofing');
$timco = $mk('Timco', 'trade', ['Excavation', 'Dump trucking']);
ok(cat_of($timco) === ['excavation-and-site-work', 'hauling-and-cranes'], 'two trades, two categories');
$eng = $mk('Perry Civil', 'professional', ['Civil engineering']);
ok(cat_of($eng) === ['engineering'], 'engineer under Engineering, never a trade category');
$ewing = $mk('Ewing Outdoor Supply', 'supplier', ['Pumps, filters', 'irrigation']);
ok(cat_of($ewing) === ['pool-equipment'], 'supplier filed by what it carries, supplier categories only');
$vulcan = $mk('Vulcan Materials', 'supplier', ['Aggregate', 'crushed stone']);
ok(cat_of($vulcan) === ['building-materials'], 'yard under Building materials');
$none = $mk('Mystery Co', 'trade', ['Something odd']);
ok(cat_of($none) === [], 'no match, no category');
$tuche = $mk('Tuche', 'trade', ['Finish carpentry', 'Windows & Door installation'], 'Subcontractor');
ok(in_array('carpentry-and-framing', cat_of($tuche), true) && in_array('windows-and-doors', cat_of($tuche), true), 'a new category with matching words picks up new cards');
$pin = $mk('Pinned Co', 'trade', ['Roofing'], '', ['concrete']);
ok(cat_of($pin) === ['concrete'] && !cat_autofill($pin), 'a card with a category set by hand is left alone');
$sug = cat_suggest($pin);
ok($sug === ['roofing'], 'suggest still points at Roofing');
$c = cat_counts(partners_visible());
ok(($c['roofing'] ?? 0) === 1 && ($c['building-materials'] ?? 0) === 1 && ($c['concrete'] ?? 0) === 1, 'counts');
ok(cat_trades_in(partners_visible(), 'excavation-and-site-work') === ['Dump trucking', 'Excavation'], 'trades inside a category');
ok(partner_has_trade($timco, 'excavation') && !partner_has_trade($timco, 'roofing'), 'trade match on a card');
$created = partner_create(['company' => 'Web Roofer', 'name' => 'W R', 'email' => 'wr@example.com', 'trades' => 'Metal roof', 'kind' => 'trade'], ['source_side' => 'office', 'notify' => false]);
ok($created && cat_of($created) === ['roofing'], 'partner_create files a new card');
$created2 = partner_create(['company' => 'Rental Yard', 'name' => 'R Y', 'email' => 'ry@example.com', 'trades' => 'lifts', 'kind' => 'supplier', 'cats' => ['equipment-rental', 'bogus']], ['source_side' => 'office', 'notify' => false]);
ok($created2 && dir_kind($created2) === 'supplier' && cat_of($created2) === ['equipment-rental'], 'partner_create keeps chosen categories, drops unknown ones, accepts Supplier');
$n = cat_delete('windows-and-doors-2');
ok(!cat_get('windows-and-doors-2') && $n === 0, 'delete an unused category');
$n = cat_delete('hauling-and-cranes');
ok($n === 1 && cat_of(load_partner($timco['id'])) === ['excavation-and-site-work'], 'delete takes the label off the cards');
ok(cat_migrate() === 0 && is_file(cat_stamp()), 'migration stamp written, nothing left to file');

echo "-- suppliers carry no paperwork\n";
ok(dir_is_supplier($ewing) && !dir_needs_docs($ewing) && dir_needs_docs($roof) && !dir_needs_docs($eng), 'kinds and paperwork rule');
ok(dir_docs_missing($ewing) === [] && count(dir_docs_missing($roof)) === 3, 'suppliers are not chased');
[$d, $t, $w] = partner_docs_status($ewing);
ok($t === 0 && $w === [], 'partner_docs_status quiet for a supplier');
$gapNames = array_map(fn($g) => $g['partner']['company'], dir_missing_paperwork());
ok(!in_array('Ewing Outdoor Supply', $gapNames, true) && in_array('Ridge Roofing', $gapNames, true), 'gap list leaves suppliers out');
$rows = dir_audit_rows(time() - 86400, time());
ok(!in_array('Vulcan Materials', array_column($rows, 'Company'), true) && in_array('Ridge Roofing', array_column($rows, 'Company'), true), 'audit rows leave suppliers out');
ok(dir_guess_kind('Building supply') === 'supplier' && dir_guess_kind('Equipment rentals') === 'supplier' && dir_guess_kind('Roofer') === 'trade', 'kind guessed from words');
$shape = dir_roster_shape($ewing);
ok($shape['kind'] === 'supplier' && $shape['cats'] === ['pool-equipment'], 'roster shape carries categories');

echo "-- price requests\n";
$job = ['name' => '100 Sample Rd', 'slug' => '100-sample-rd', 'brand' => 'homes', 'created' => time(), 'clientkey' => 'ck', 'teamkey' => 'tk', 'schedule' => [], 'sections' => []];
save_job($job); save_jobs_index([$job['slug']]);
$m = bid_match_partners('Roofing');
ok(count($m) === 2 && !in_array('Ewing Outdoor Supply', array_map(fn($x) => $x['partner']['company'], $m), true), 'a bid-out matches trades only');
$m = bid_match_partners('', '', false, 'price', 'building-materials');
ok(count($m) === 1 && $m[0]['partner']['company'] === 'Vulcan Materials' && $m[0]['on'], 'a price request matches suppliers in the category');
ok(strpos($m[0]['why'], 'insurance') === false, 'no insurance nag on a supplier');
$m = bid_match_partners('', '', false, 'price', 'pool-equipment');
ok(count($m) === 1 && $m[0]['partner']['company'] === 'Ewing Outdoor Supply', 'category picks the right yard');
[$r, $raw] = bid_create($job, ['mode' => 'price', 'cat' => 'building-materials', 'area' => 'Brentwood', 'due' => date('Y-m-d', time() + 7 * 86400)],
  [['text' => 'Crushed stone 57', 'qty' => '20', 'unit' => 'ton', 'price_as' => 'unit', 'required' => 1]], [], [$vulcan['id']]);
ok($r['mode'] === 'price' && $r['cat'] === 'building-materials' && $r['trade'] === 'Building materials' && bid_is_price($r), 'request carries mode, category, trade name');
[$subject, $plain, $html, $cta] = bid_request_email($r, $r['recipients'][0], $raw[0]);
ok(str_starts_with($subject, 'Price request: Building materials, Brentwood') && str_contains($plain, 'delivered or collected') && $cta[1] === 'See the items and send your price', 'price request email wording');
$b = bid_blank();
ok(!bid_is_price($b) && bid_noun($b) === 'bid' && bid_noun($r, true) === 'Price', 'old requests read as bids');
bid_send($r, $raw); save_bid($r);
ok(count($GLOBALS['BID_MAIL_LOG']) === 1 && str_starts_with($GLOBALS['BID_MAIL_LOG'][0]['subject'], 'Price request:'), 'sent as a price request');
$r = load_bid($r['id']);
[$okb, $msg] = bid_submit($r, 0, ['lines' => [$r['lines'][0]['id'] => ['status' => 'in', 'price' => '42']], 'total' => '840', 'start' => 'In stock, same week', 'valid_until' => '30 Sep', 'exclusions' => '']);
ok($okb, 'supplier submits a price: ' . $msg);
save_bid($r);
[$oka, $msga] = bid_award($r, 0, false);
ok($oka && $r['status'] === 'awarded', 'award a price');
$j = load_job($job['slug']);
ok(($j['costs'][0]['partner'] ?? '') === $vulcan['id'] && (float)$j['costs'][0]['amount'] === 840.0 && $j['costs'][0]['trade'] === 'Building materials', 'the price lands on the job costs');
$last = end($GLOBALS['BID_MAIL_LOG']);
ok(str_starts_with($last['subject'], 'We are going with your price:'), 'order confirmed email');

echo "-- no em dashes in the new files\n";
foreach (['category_lib.php', 'categories.php'] as $f) ok(!str_contains(file_get_contents($portal . '/' . $f), "\xE2\x80\x94"), $f);

echo "\n$pass passed, $fail failed\n";
echo $fail ? "FAILED\n" : "PASSED\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fail ? 1 : 0);
