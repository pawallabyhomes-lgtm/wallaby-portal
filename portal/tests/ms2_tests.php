<?php
// tests/ms2_tests.php - change MS2 (9 Dec 2026): in "Send a document with it", the newest documents come first, then
// the rest folder by folder in the folder's own order; every folder but Internal-only is offered. Run from the portal folder:  php tests/ms2_tests.php  (PASSED)
if (PHP_SAPI !== 'cli'){ http_response_code(404); exit; }   // command line only, never from the web
error_reporting(E_ALL);
ini_set('display_errors', '1');
require_once dirname(__DIR__) . '/lib.php';
if (session_status() === PHP_SESSION_NONE) @session_start();

$pass = 0; $fail = 0;
function ok($cond, $what){ global $pass, $fail; if ($cond){ $pass++; echo "  ok  $what\n"; } else { $fail++; echo "FAIL  $what\n"; } }
$t0 = strtotime('2026-12-01 09:00');
$it = fn($f, $label, $h) => ['type' => 'pdf', 'file' => $f, 'label' => $label, 'ts' => $t0 + $h * 3600, 'date' => date('M j, Y', $t0 + $h * 3600)];
$job = ['slug' => 'ms2-test', 'sections' => [
  ['id' => 'a', 'name' => 'Schematic drawings', 'vis' => 'all', 'items' => [$it('s1.pdf', 'Shed roof option 1', 1), $it('s2.pdf', 'Shed roof option 2', 30), $it('s3.pdf', 'Gable options', 5)]],
  ['id' => 'b', 'name' => 'Photos', 'vis' => 'client', 'items' => [$it('p1.jpg', 'IMG 2864', 2), $it('p2.jpg', 'IMG 2865', 3)]],
  ['id' => 'c', 'name' => 'Internal', 'vis' => 'owner', 'items' => [$it('x.pdf', 'Bank statement', 99)]],
  ['id' => 'd', 'name' => 'Permitted plans', 'vis' => 'all', 'items' => [$it('rev9.pdf', 'Rev9 Permit Set', 40)]],
  ['id' => 'e', 'name' => 'Switched off', 'vis' => 'all', 'shown' => 'hide', 'items' => [$it('off.pdf', 'Old draft', 98)]],
  ['id' => 'f', 'name' => 'A to Z', 'vis' => 'all', 'sort' => 'az', 'items' => [$it('z.pdf', 'Zoning letter', 4), $it('a.pdf', 'Arborist report', 6)]],
]];
$d = wmsg_client_docs($job);
$top = array_values(array_filter($d, fn($x) => $x['section'] === 'Newest'));
ok(count($top) === 5 && $d[0]['section'] === 'Newest', 'more than 5 documents: the 5 newest head the list as "Newest"');
ok(array_column($top, 'ref') === ['e|off.pdf', 'd|rev9.pdf', 'a|s2.pdf', 'f|a.pdf', 'a|s3.pdf'], 'Newest is newest first, from any folder but Internal-only');
ok($top[1]['label'] === 'Rev9 Permit Set (Permitted plans)', 'each newest document says which folder it is in');
ok($top[0]['label'] === 'Old draft (Switched off, not on their page)', 'a newest document from a folder the client cannot see says so');
$rest = array_values(array_filter($d, fn($x) => $x['section'] !== 'Newest'));
$secs = array_values(array_unique(array_column($rest, 'section')));
ok($secs === ['Schematic drawings', 'Photos', 'Permitted plans', 'Switched off (not on their page)', 'A to Z'], 'then every folder but Internal-only, in the folders\' order; one the client cannot see is marked');
ok(array_column(array_values(array_filter($rest, fn($x) => $x['section'] === 'Schematic drawings')), 'file') === ['s2.pdf', 's3.pdf', 's1.pdf'], 'inside a folder: the folder\'s own order (newest first by default)');
ok(array_column(array_values(array_filter($rest, fn($x) => $x['section'] === 'A to Z')), 'file') === ['a.pdf', 'z.pdf'], 'a folder sorted A to Z stays A to Z');
ok(count($rest) === 9, 'every document is still in its folder below (9)');
ok(!in_array('c|x.pdf', array_column($d, 'ref'), true), 'Internal-only is never listed, not even under Newest');
$m = wmsg_attach($job, ['text' => 'hi'], $top[1]['ref']);
ok(($m['doc']['file'] ?? '') === 'rev9.pdf' && ($m['doc']['label'] ?? '') === 'Rev9 Permit Set' && empty($m['doc']['shared']), 'picking a document under Newest attaches it as before (its own name, no folder added)');
ok(empty(wmsg_attach($job, ['text' => 'hi'], 'c|x.pdf')['doc']), 'an Internal-only document still cannot be attached');
$m = wmsg_attach($job, ['text' => 'hi'], 'e|off.pdf');
ok(($m['doc']['file'] ?? '') === 'off.pdf' && !empty($m['doc']['shared']), 'a document from a switched-off folder attaches, marked as shared by the message');
ok(str_starts_with(wmsg_doc_url($job, $m['doc']), 'cfile.php?j=ms2-test&f=off.pdf'), 'and its link works through the one file door');
$moved = $job; $moved['sections'][3]['items'][] = $moved['sections'][0]['items'][0]; array_shift($moved['sections'][0]['items']);
$m = wmsg_attach($moved, ['text' => 'hi'], 'a|s1.pdf');
ok(($m['doc']['file'] ?? '') === 's1.pdf' && ($m['doc']['sec'] ?? '') === 'd', 'a document moved to another folder after the page was drawn is still attached (found by its file name)');
$intOnly = $job; $intOnly['sections'][] = ['id' => 'g', 'name' => 'Costs', 'vis' => 'owner', 'items' => [$it('cost.pdf', 'Margins', 1)]];
ok(empty(wmsg_attach($intOnly, ['text' => 'hi'], 'a|cost.pdf')['doc']), 'a made-up reference never reaches an Internal-only document by its file name');
ok(wmsg_doc_url($intOnly, ['file' => 'cost.pdf']) === '', 'an Internal-only document has no message link');
$con = $job; $con['sections'][0]['items'][] = ['file' => 'agree.pdf', 'label' => 'Agreement', 'contract' => 1, 'sig_req' => 1, 'ts' => $t0 + 200 * 3600];
ok(!in_array('a|agree.pdf', array_column(wmsg_client_docs($con), 'ref'), true) && empty(wmsg_attach($con, ['text' => 'hi'], 'a|agree.pdf')['doc']), 'an agreement waiting for a signature is not offered and cannot be attached (it is signed on their page)');
$con['sections'][0]['items'][3]['approval'] = ['name' => 'Pat'];
ok(in_array('a|agree.pdf', array_column(wmsg_client_docs($con), 'ref'), true), 'once signed, it is offered');
ok(wmsg_sent_to_client(['messages' => [['from' => 'owner', 'doc' => ['file' => 'off.pdf', 'shared' => 1]]]], 'off.pdf') && !wmsg_sent_to_client(['messages' => [['from' => 'client', 'doc' => ['file' => 'off.pdf', 'shared' => 1]]]], 'off.pdf') && !wmsg_sent_to_client(['messages' => []], 'off.pdf'), 'only a document Winston sent and shared counts as sent to the client');
ok(wmsg_sent_to_client(['messages' => [['from' => 'owner', 'doc' => ['file' => 'rev9.pdf']]]], 'rev9.pdf'), 'CORE2: an ordinary send (from a folder on their page) counts too (Winston, 10 Dec 2026: always opens)');
$away = $job; $away['sections'][4]['items'][] = $away['sections'][3]['items'][0]; $away['sections'][3]['items'] = [];
ok(wmsg_doc_url($away, ['file' => 'rev9.pdf', 'sec' => 'd']) !== '', 'CORE2: a document sent the ordinary way and then moved out of the client\'s sight keeps its link (only Internal takes it back)');
ok(wmsg_doc_url($away, ['file' => 'rev9.pdf', 'sec' => 'd', 'shared' => 1]) !== '', 'a document the message shared keeps its link');
$nw = $job; $nw['sections'][0]['name'] = 'Newest';
$dn = wmsg_client_docs($nw);
ok($dn[0]['section'] === 'Newest uploads' && count(array_filter($dn, fn($x) => $x['section'] === 'Newest')) === 3, 'a real folder named "Newest" keeps its own group; the top group takes another name');
$lb = ['slug' => 'x', 'sections' => [['id' => 'a', 'name' => 'Survey', 'vis' => 'all', 'items' => [$it('1.pdf', 'Survey', 9), $it('2.pdf', 'B', 1), $it('3.pdf', 'C', 2), $it('4.pdf', 'D', 3), $it('5.pdf', 'E', 4), $it('6.pdf', 'F', 5)]]]];
ok(wmsg_client_docs($lb)[0]['label'] === 'Survey', 'no "Survey (Survey)" when the name is the folder\'s name');
$small = ['slug' => 'ms2-small', 'sections' => [['id' => 'a', 'name' => 'Plans', 'vis' => 'all', 'items' => [$it('1.pdf', 'One', 1), $it('2.pdf', 'Two', 2)]]]];
$ds = wmsg_client_docs($small);
ok(count($ds) === 2 && !in_array('Newest', array_column($ds, 'section'), true) && $ds[0]['file'] === '2.pdf', '5 documents or fewer: no "Newest" group, the folder in its own order');
// the message box on the Overview draws "Newest" first
if (function_exists('ms1_chat_html')){
  $GLOBALS['WT_ACTOR'] = ['id' => 'owner', 'name' => 'Test Owner', 'first' => 'Test', 'role' => 'owner'];
  $h = @ms1_chat_html($job + ['name' => 'MS2 test', 'client_email' => 'pat@example.test', 'messages' => []]);
  if (is_string($h) && str_contains($h, 'name="doc"')){
    ok(strpos($h, 'optgroup label="Newest"') !== false && strpos($h, 'optgroup label="Newest"') < strpos($h, 'optgroup label="Schematic drawings"'), 'the message box shows "Newest" first');
  } else echo "  --  the message box could not be drawn outside a page\n";
}
echo "\n$pass passed, $fail failed\n", $fail ? "FAILED\n" : "PASSED\n";
exit($fail ? 1 : 0);
