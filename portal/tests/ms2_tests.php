<?php
// tests/ms2_tests.php - change MS2 (9 Dec 2026): in "Send a document with it", the newest documents come first, then
// the rest folder by folder in the folder's own order. Run from the portal folder:  php tests/ms2_tests.php  (PASSED)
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
ok(array_column($top, 'ref') === ['d|rev9.pdf', 'a|s2.pdf', 'f|a.pdf', 'a|s3.pdf', 'f|z.pdf'], 'Newest is newest first, from any folder');
ok($top[0]['label'] === 'Rev9 Permit Set (Permitted plans)', 'each newest document says which folder it is in');
$rest = array_values(array_filter($d, fn($x) => $x['section'] !== 'Newest'));
$secs = array_values(array_unique(array_column($rest, 'section')));
ok($secs === ['Schematic drawings', 'Photos', 'Permitted plans', 'A to Z'], 'then every folder the client can see, in the folders\' order');
ok(array_column(array_values(array_filter($rest, fn($x) => $x['section'] === 'Schematic drawings')), 'file') === ['s2.pdf', 's3.pdf', 's1.pdf'], 'inside a folder: the folder\'s own order (newest first by default)');
ok(array_column(array_values(array_filter($rest, fn($x) => $x['section'] === 'A to Z')), 'file') === ['a.pdf', 'z.pdf'], 'a folder sorted A to Z stays A to Z');
ok(count($rest) === 8, 'every document is still in its folder below (8)');
ok(!in_array('c|x.pdf', array_column($d, 'ref'), true) && !in_array('e|off.pdf', array_column($d, 'ref'), true), 'Internal-only and switched-off folders are never listed, not even under Newest');
$m = wmsg_attach($job, ['text' => 'hi'], $top[0]['ref']);
ok(($m['doc']['file'] ?? '') === 'rev9.pdf' && ($m['doc']['label'] ?? '') === 'Rev9 Permit Set', 'picking a document under Newest attaches it as before (its own name, no folder added)');
ok(empty(wmsg_attach($job, ['text' => 'hi'], 'c|x.pdf')['doc']), 'an Internal-only document still cannot be attached');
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
