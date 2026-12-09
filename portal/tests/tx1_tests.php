<?php
// tests/tx1_tests.php - change TX1 (9 Dec 2026): the one trade list (trades.json), the API check, applications
// storing ids, and other words going to a review note. Run from the portal folder:  php tests/tx1_tests.php  (PASSED)
if (PHP_SAPI !== 'cli'){ http_response_code(404); exit; }   // command line only, never from the web
error_reporting(E_ALL);
ini_set('display_errors', '1');
require_once dirname(__DIR__) . '/lib.php';
if (session_status() === PHP_SESSION_NONE) @session_start();
if (!function_exists('partner_create')) require_once dirname(__DIR__) . '/partner_lib.php';
if (!function_exists('api_partners_add')) require_once dirname(__DIR__) . '/api_partners.php';

$pass = 0; $fail = 0;
function ok($cond, $what){ global $pass, $fail; if ($cond){ $pass++; echo "  ok  $what\n"; } else { $fail++; echo "FAIL  $what\n"; } }

// 1. the list is exactly the agreed one (Winston, 9 Dec 2026)
$T = tl_trades(); $G = tl_groups(); $S = tl_stages();
ok(count($T) === 52 && count(array_unique(array_column($T, 'id'))) === 52, '52 trades, each id once');
ok(count($G) === 14 && count($S) === 10, '14 applicant groups (View A) and 10 job stages (View B)');
$want = [
  'Carpentry' => ['Framing', 'Finish carpentry & trim', 'Decks & porches', 'Windows & doors'],
  'Cabinets and millwork' => ['Cabinets & millwork'],
  'Countertops and stone' => ['Countertops / stone fabrication'],
  'Roofing, siding and gutters' => ['Roofing', 'Siding', 'Gutters'],
  'Metal, fencing and railings' => ['Welding / metal fabrication', 'Fencing & gates'],
  'Concrete and masonry' => ['Concrete / flatwork', 'Foundations / footings', 'Pool decks / coping', 'Masonry / block / brick', 'Asphalt / paving'],
  'Earthwork and site' => ['Excavation / site work', 'Grading / drainage', 'Land clearing / tree work', 'Dirt hauling / trucking', 'Erosion control / EPSC / SWPPP', 'Demolition', 'Utilities / trenching', 'Septic'],
  'Landscape and outdoor' => ['Pavers / hardscape', 'Retaining walls', 'Sod / lawn', 'Irrigation', 'Landscaping / planting', 'Landscape lighting', 'Sport courts'],
  'Plumbing, electrical and HVAC' => ['Plumbing', 'Electrical / bonding', 'HVAC'],
  'Interior finishes' => ['Drywall & paint', 'Tile', 'Flooring', 'Insulation'],
  'Handyman and site services' => ['Handyman & repairs', 'Cleaning / final clean', 'General labor', 'Dumpsters / roll-off'],
  'Pools' => ['Pool equipment', 'Pool safety / covers'],
  'Design and professional' => ['Architecture / design', 'Engineering', 'Survey', 'General contractor', 'Admin / other professional'],
  'Suppliers and rental' => ['Building materials supplier', 'Cabinet / countertop supplier', 'Equipment rental'],
];
$got = [];
foreach ($G as $g) $got[$g['label']] = array_values(array_map(fn($t) => $t['label'], array_filter($T, fn($t) => $t['applicant_group'] === $g['id'])));
ok($got === $want, 'View A: every group and its trades, in order, exactly as agreed (each trade in one group)');
$stageWant = [
  'Get the site ready' => ['clearing', 'demolition', 'excavation', 'grading', 'erosion', 'hauling', 'utilities', 'septic', 'dumpsters', 'asphalt'],
  'Put the pool in' => ['excavation', 'hauling', 'concrete', 'pool-decks', 'pool-equipment', 'electrical', 'plumbing', 'pool-safety', 'fencing'],
  'Close out the backyard' => ['hardscape', 'retaining-walls', 'sod', 'irrigation', 'landscaping', 'landscape-lighting', 'decks', 'fencing', 'sport-courts', 'concrete', 'asphalt'],
  'Build the shell' => ['foundations', 'concrete', 'framing', 'roofing', 'siding', 'gutters', 'windows-doors', 'masonry'],
  'Rough in' => ['plumbing', 'electrical', 'hvac', 'insulation'],
  'Finish out' => ['drywall-paint', 'tile', 'flooring', 'finish-carpentry', 'cabinets', 'countertops'],
  'Metal and custom work' => ['welding', 'fencing'],
  'Hand it over' => ['cleaning', 'handyman', 'labor'],
  'Paper and plans' => ['architecture', 'engineering', 'survey', 'general-contractor', 'admin'],
  'Buy from' => ['materials-supplier', 'cabinet-countertop-supplier', 'equipment-rental'],
];
$okStages = true;
foreach ($S as $s){
  $in = array_column(array_filter($T, fn($t) => in_array($s['id'], $t['pm_stages'], true)), 'id');
  $w = $stageWant[$s['label']] ?? null;
  if ($w === null || count($in) !== count($w) || array_diff($w, $in)) { $okStages = false; echo "      stage " . $s['label'] . " differs\n"; }
}
ok($okStages && count($S) === count($stageWant), 'View B: every job stage holds exactly the agreed trades');
ok(!array_filter($T, fn($t) => !$t['pm_stages']), 'every trade sits in at least one job stage');
ok(tl_get('cabinets') && tl_get('cabinets')['applicant_group'] === 'cabinets' && in_array('finish', tl_get('cabinets')['pm_stages'], true), 'cabinets has its own trade at last (Finish out)');

// 2. reading values
ok(tl_find('finish-carpentry') === 'finish-carpentry' && tl_find('countertops / STONE fabrication') === 'countertops', 'a value names a trade by id or by its label (any case)');
ok(tl_find('Finish carpentry') === 'finish-carpentry' && tl_find('Drywall / paint') === 'drywall-paint' && tl_find('Electrical') === 'electrical', "the old website form's chip names read as their trade");
ok(tl_find('berms)') === '' && tl_find('ships nationwide)') === '' && tl_find('cement work') === '' && tl_find('') === '', 'fragments, near misses and blanks name no trade (no guessing)');
[$ids, $bad] = tl_check(['tile', 'framing', 'Tile', 'berms)', 'tile']);
ok($ids === ['framing', 'tile'] && $bad === ['Tile', 'berms)'], 'the API check takes ids only, once each, in list order, and names every bad value');
ok(tl_kind_for(['engineering', 'survey']) === 'professional' && tl_kind_for(['equipment-rental']) === 'supplier' && tl_kind_for(['survey', 'tile']) === 'trade', 'the kind follows the trades (professional, supplier, else trade)');
ok(tl_show('hvac') === 'HVAC' && tl_show('Stucco') === 'Stucco', 'on screen an id shows as its trade; an old word shows as it is');
ok(tl_resolve_keep(['Roofing', 'Stucco', 'roofing']) === ['roofing', 'Stucco'], 'office typing: a trade name becomes its id, other words stay (until the edit screen has the list)');
$pub = tl_public();
ok(count($pub['trades']) === 52 && !isset($pub['trades'][0]['old_names']) && isset($pub['trades'][0]['pm_stages'], $pub['groups'][0]['label'], $pub['stages'][0]['label']), 'the public list: trades, groups and stages, without the old names');

// 3. an application from the website (the old form, still live until the new one goes up)
$made = [];
$P = partner_create(['company' => 'TX1 Test Concrete', 'name' => 'Pat Example', 'phone' => '615-555-0901', 'email' => 'tx1a@example.test',
                     'Trades' => 'Concrete / flatwork, Finish carpentry, berms)', 'TradesOther' => 'cabinet installs'], ['source_side' => 'client', 'notify' => false]);
$made[] = $P['id'];
ok($P['trades'] === ['finish-carpentry', 'concrete'] || $P['trades'] === ['concrete', 'finish-carpentry'], 'website: the chips become trade ids');
ok($P['trades'] === tl_sort($P['trades']), 'stored in the list order');
ok(($P['trade_other'] ?? '') === 'berms), cabinet installs' && ($P['trade_review'] ?? '') === 'other', 'website: unknown words and the "Other trade" box go to a review note, never to trades');
ok(str_contains(json_encode($P), 'Trade words to sort'), 'and the card says so');
$P2 = partner_create(['company' => 'TX1 Test Blank', 'name' => 'Sam Example', 'phone' => '615-555-0902', 'email' => 'tx1b@example.test'], ['source_side' => 'client', 'notify' => false]);
$made[] = $P2['id'];
ok($P2['trades'] === [] && ($P2['trade_review'] ?? '') === 'none', 'website: no trade at all is flagged for review (it no longer slips onto the board unseen)');
$P3 = partner_create(['company' => 'TX1 Test Office', 'trades' => 'roofing, Stucco'], ['source_side' => 'office', 'notify' => false]);
$made[] = $P3['id'];
ok($P3['trades'] === ['roofing', 'Stucco'] && empty($P3['trade_review']), 'office entry: a trade name becomes its id, other words stay as typed (no review note)');
$P4 = partner_create(['company' => 'TX1 Test Supplier', 'Trades' => 'Equipment rental'], ['source_side' => 'client', 'notify' => false]);
$made[] = $P4['id'];
ok(($P4['kind'] ?? '') === 'supplier', 'a supplier-only application is filed as a supplier');

// 4. the API
$r = api_partners_add(['company' => 'TX1 Test API Bad', 'trades' => ['framing', 'Framing', 'fire caulk']]);
ok(!$r['ok'] && str_contains($r['error'], '"Framing", "fire caulk"') && str_contains($r['error'], 'Nothing was added') && $r['bad_trades'] === ['Framing', 'fire caulk'], 'API: a value that is not an id is refused, by name, and nothing is added');
$r = api_partners_add(['company' => 'TX1 Test API None', 'trades' => []]);
ok(!$r['ok'] && str_contains($r['error'], 'trades is required'), 'API: no trade and no words is refused');
$r = api_partners_add(['company' => 'TX1 Test API Good', 'phone' => '615-555-0903', 'trades' => ['cabinets', 'countertops'], 'trade_other' => 'laser templates']);
ok($r['ok'], 'API: trade ids are taken');
if ($r['ok']){ $made[] = $r['id']; $A = load_partner($r['id']);
  ok($A['trades'] === ['cabinets', 'countertops'] && ($A['trade_other'] ?? '') === 'laser templates' && ($A['trade_review'] ?? '') === 'other' && ($A['stage'] ?? '') === 'applied', 'API: stored as ids; the extra words wait for a person; still in Applied'); }
$r = api_partners_add(['company' => 'TX1 Test API Words', 'phone' => '615-555-0904', 'trades' => 'cabinets, tile']);
ok($r['ok'] && load_partner($r['id'])['trades'] === ['cabinets', 'tile'], 'API: ids as a comma list work too');
if ($r['ok']) $made[] = $r['id'];
$r = api_partners_add(['company' => 'TX1 Test API Dupe', 'phone' => '(615) 555-0903', 'trades' => ['tile']]);
ok(!$r['ok'] && isset($r['duplicate']) && in_array('phone', $r['duplicate']['why'], true), 'API: a duplicate by phone is still refused (409)');

// clean up
$idx = partners_index();
foreach ($made as $id){ $d = partner_data_dir() . '/' . $id; foreach (glob($d . '/*') ?: [] as $f) @unlink($f); @rmdir($d); }
save_partners_index(array_values(array_diff($idx, $made)));
echo "\n$pass passed, $fail failed\n", $fail ? "FAILED\n" : "PASSED\n";
exit($fail ? 1 : 0);
