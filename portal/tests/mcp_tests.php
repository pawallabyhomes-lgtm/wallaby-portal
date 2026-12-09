<?php
// tests/mcp_tests.php - change API1 (9 Dec 2026): the portal's Claude connector (mcp_lib.php, mcp.php).
// Run from the portal folder:   php tests/mcp_tests.php      Must print PASSED.
// It writes a key and a throwaway job, so it only runs fully inside a test portal (DATA_DIR under /wallaby-rigs/).
if (PHP_SAPI !== 'cli'){ http_response_code(404); exit; }   // command line only, never from the web
error_reporting(E_ALL);
ini_set('display_errors', '1');
require_once dirname(__DIR__) . '/lib.php';
if (session_status() === PHP_SESSION_NONE) @session_start();
$GLOBALS['WT_ACTOR'] = ['id' => 'api', 'name' => 'Claude', 'first' => 'Claude', 'role' => 'owner'];   // as mcp.php sets it

$pass = 0; $fail = 0;
function ok($cond, $what){ global $pass, $fail; if ($cond){ $pass++; echo "  ok  $what\n"; } else { $fail++; echo "FAIL  $what\n"; } }
$call = function($name, $args = []){ $r = mcp_call($name, $args); return [$r && empty($r['isError']), $r['structuredContent'] ?? null, $r['content'][0]['text'] ?? '']; };

// ---------------------------------------------------------------- 1. the protocol
$r = mcp_handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => (object)[], 'clientInfo' => ['name' => 'test', 'version' => '1']]]);
ok(($r['result']['protocolVersion'] ?? '') === '2025-06-18' && isset($r['result']['capabilities']['tools']) && ($r['result']['serverInfo']['name'] ?? '') === 'wallaby-portal', 'initialize: agrees the version asked for and says it has tools');
$r = mcp_handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'initialize', 'params' => ['protocolVersion' => '1999-01-01']]);
ok(($r['result']['protocolVersion'] ?? '') === '2025-11-25', 'initialize: an unknown version gets the newest one this server speaks');
ok(mcp_handle(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']) === null, 'a notification gets no answer');
ok(mcp_handle(['jsonrpc' => '2.0', 'id' => 'p', 'method' => 'ping'])['result'] == (object)[], 'ping answers');
$r = mcp_handle(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list']);
$names = array_column($r['result']['tools'] ?? [], 'name');
ok($names === ['list_jobs', 'get_job', 'list_todos', 'add_todo', 'add_note', 'add_schedule_item', 'update_job_details'], 'tools/list: the seven tools Winston allowed, and nothing else');
$ro = array_column(array_column($r['result']['tools'], 'annotations'), 'readOnlyHint', null);
ok($ro === [true, true, true, false, false, false, false] && !in_array(true, array_column(array_column($r['result']['tools'], 'annotations'), 'destructiveHint'), true), 'each tool says whether it only reads; none is marked destructive');
ok(!preg_grep('/delete|remove|email|text_client|send|pay|contract|quote/i', $names), 'no tool name deletes, sends, or touches money, contracts or quotes');
ok((mcp_handle(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'nope'])['error']['code'] ?? 0) === -32601, 'an unknown method: -32601');
ok((mcp_handle(['jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/call', 'params' => ['name' => 'delete_job']])['error']['code'] ?? 0) === -32602, 'an unknown tool: -32602');
ok((mcp_handle(['id' => 6, 'method' => 'ping'])['error']['code'] ?? 0) === -32600 && (mcp_handle(['jsonrpc' => '2.0', 'id' => [1], 'method' => 'ping'])['error']['code'] ?? 0) === -32600, 'not JSON-RPC 2.0, or a bad id: -32600');

// ---------------------------------------------------------------- 2. rules in the code
$src = (string)file_get_contents(dirname(__DIR__) . '/mcp_lib.php');
ok(!preg_match('/portal_notify_client|portal_smtp|\bmail\s*\(|ct1_|portal_trash|sm1_move|mc_apply|qb_get/', $src), 'the connector never emails, texts, trashes, moves stages, or calls QuickBooks');
ok(!preg_match("/\\['(money|contracts|quote|stage|brand|sections|archived|clientkey)'\\]\\s*(\\[[^\\]]*\\])*\\s*=[^=>]/", $src), 'the connector never writes money, contracts, quotes, stage, brand, files, archive or the client key');
$ep = (string)file_get_contents(dirname(__DIR__) . '/mcp.php');
ok(!str_contains($ep, 'portal_session') && !str_contains($ep, 'require_admin') && str_contains($ep, "'name' => 'Claude'"), 'mcp.php starts no browser session and acts as Claude');
ok(str_contains($ep, 'hash') === false && str_contains($src, "hash_equals((string)\$s['hash'], hash('sha256', \$sent))"), 'the key is checked with hash_equals against its sha256');

if (!(defined('PORTAL_PASSCODE') && PORTAL_PASSCODE === 'rig-passcode-2026')){
  echo "  --  the key and job parts run only inside a test portal\n";
  echo "\n$pass passed, $fail failed\n", $fail ? "FAILED\n" : "PASSED\n"; exit($fail ? 1 : 0);
}

// ---------------------------------------------------------------- 3. the key
@unlink(mcp_key_file()); @unlink(mcp_count_file());
ok(!mcp_key_ok('wpc_' . str_repeat('0', 48)), 'no key made yet: nothing gets in');
$k = mcp_new_key('Test Owner');
ok(preg_match('/^wpc_[0-9a-f]{48}$/', $k) === 1, 'a new key: wpc_ and 48 random hex characters');
$raw = (string)file_get_contents(mcp_key_file());
ok(!str_contains($raw, $k) && str_contains($raw, hash('sha256', $k)) && (fileperms(mcp_key_file()) & 0777) === 0600, 'only the key\'s sha256 is kept, in a file only the server user can read');
ok(mcp_key_ok($k) && !mcp_key_ok($k . 'x') && !mcp_key_ok(strtoupper($k)) && !mcp_key_ok('') && !mcp_key_ok(substr($k, 0, -1) . (substr($k, -1) === 'a' ? 'b' : 'a')), 'the key gets in; anything else does not');
ok(!str_starts_with(realpath(mcp_dir()) ?: '', realpath(dirname(__DIR__)) . '/'), 'the key file is outside the portal folder (wallaby-secure)');
mcp_set_on(false); ok(!mcp_key_ok($k), 'turned off: the key stops working');
mcp_set_on(true); ok(mcp_key_ok($k), 'turned back on: the same key works again');
$k2 = mcp_new_key('Test Owner'); ok(mcp_key_ok($k2) && !mcp_key_ok($k), 'a new key: the old one stops at once');
@unlink(mcp_rate_file());
$okr = true; for ($i = 0; $i < MCP_RATE; $i++) $okr = $okr && mcp_rate_ok();
ok($okr && !mcp_rate_ok(), 'calls a minute: ' . MCP_RATE . ' get through, the next is held back');
@unlink(mcp_rate_file());

// ---------------------------------------------------------------- 4. the tools on a throwaway job
$slug = 'mcp-test-' . bin2hex(random_bytes(2));
$money = ['contract' => 30000, 'payments' => [['label' => 'Deposit', 'amount' => 5000, 'due' => 'On signing', 'status' => 'due']]];
save_job(['slug' => $slug, 'name' => 'Connector test job', 'client' => 'Pat Example', 'client_email' => 'pat@example.test', 'client_phone' => '615-555-0100', 'client_address' => '1 Test Lane', 'sections' => [['id' => 's1', 'name' => 'Photos', 'items' => [['type' => 'img', 'file' => 'a.jpg', 'label' => 'Front yard']]]], 'money' => $money, 'schedule' => [['title' => 'Dig day', 'status' => 'next', 'start' => '2026-12-20', 'end' => '', 'milestone' => true]]]);
$idx = jobs_index(); if (!in_array($slug, $idx, true)){ $idx[] = $slug; save_jobs_index($idx); }

[$o, $d] = $call('list_jobs', ['search' => 'connector test']);
ok($o && ($d['jobs'][0]['id'] ?? '') === $slug && ($d['jobs'][0]['client'] ?? '') === 'Pat Example', 'list_jobs: finds the job by words in its name');
[$o, $d] = $call('get_job', ['job' => $slug]);
$gj = $d['job'] ?? [];
ok($o && $gj['name'] === 'Connector test job' && $gj['clients'][0]['email'] === 'pat@example.test' && $gj['schedule'][0]['row'] === 0 && $gj['money']['payments'][0]['label'] === 'Deposit' && $gj['folders'][0]['files'][0]['name'] === 'Front yard', 'get_job: details, clients, schedule rows, payments (to read), folders and file names');
ok(!str_contains(json_encode($gj), 'clientkey') && !isset($gj['clientkey']), 'get_job: never hands out the client\'s private page key');
[$o, $d, $t] = $call('get_job', ['job' => '../etc']); ok(!$o && str_contains($t, 'not valid'), 'get_job: a bad id is refused');
[$o, $d, $t] = $call('get_job', ['job' => 'no-such-job-here']); ok(!$o && str_contains($t, 'No job'), 'get_job: an unknown job says so');

// add_todo
[$o, $d] = $call('add_todo', ['title' => 'Call the pool crane company', 'job' => $slug, 'due' => '2026-12-15', 'note' => 'Ask about Friday']);
ok($o && ($d['added']['title'] ?? '') === 'Call the pool crane company' && ($d['added']['job'] ?? '') === $slug && ($d['added']['due'] ?? '') === '2026-12-15', 'add_todo: on the list, for the job, with its date');
$tg = todo_get($d['added']['id']);
ok(!function_exists('ho1_on_add') || (!empty($tg['handout']) && ($tg['who'] ?? '') === ''), 'add_todo: it waits in To hand out on Winston\'s Today (as HO1 set it up)');
$celine = ''; foreach (wt_people() as $p) if ($p['first'] === 'Celine') $celine = $p['id'];
[$o2, $d2] = $call('add_todo', ['title' => 'Order the coping stones', 'job' => $slug, 'who' => 'celine']);
ok($o2 && ($celine === '' || !function_exists('ho1_on_add') || (todo_get($d2['added']['id'])['sug_who'] ?? '') === $celine), 'add_todo: a named person is suggested for it (Celine)');
[$o, $l] = $call('list_todos', ['job' => $slug]);
ok($o && in_array('Call the pool crane company', array_column($l['todos'], 'title'), true), 'list_todos: shows it');
[$o, $d, $t] = $call('add_todo', ['title' => 'x', 'due' => '15/12/2026']); ok(!$o && str_contains($t, '2026-12-15'), 'add_todo: a date in another form is refused, with the form to use');
[$o, $d, $t] = $call('add_todo', ['title' => 'x', 'who' => 'Nobody Byname']); ok(!$o && str_contains($t, 'No one called'), 'add_todo: an unknown person is refused');
[$o, $d, $t] = $call('add_todo', ['title' => '   ']); ok(!$o, 'add_todo: an empty title is refused');

// add_note
[$o] = $call('add_note', ['job' => $slug, 'text' => 'Client prefers texts after 5 pm.']);
$j = load_job($slug); $last = end($j['activity']);
ok($o && $last['type'] === 'note' && $last['who'] === 'Claude' && $last['text'] === 'Note: Client prefers texts after 5 pm.', 'add_note: in the job activity as a note, by Claude');

// add_schedule_item
[$o, $d] = $call('add_schedule_item', ['job' => $slug, 'title' => 'Crane day', 'start' => '2026-12-22', 'end' => '2026-12-23']);
$j = load_job($slug);
ok($o && count($j['schedule']) === 2 && $j['schedule'][1]['title'] === 'Crane day' && $j['schedule'][1]['end'] === '2026-12-23' && $j['schedule'][1]['status'] === 'next', 'add_schedule_item: a two-day step at the end of the schedule');
ok(!empty($j['schedule'][1]['quiet']) && ($j['schedule'][1]['by'] ?? '') === 'Claude', 'add_schedule_item: the row is marked quiet (no text to the client) and by Claude');
if (function_exists('ct1_seen_sched')){ $seen = ct1_seen_sched($j); ok(count($seen) === 1 && !in_array('Crane day', array_column($seen, 't'), true), 'the client text service does not see Claude\'s row (so it texts nothing)'); }
ok(str_contains(end($j['activity'])['text'], 'Claude added to the schedule: Crane day (2026-12-22 to 2026-12-23)'), 'add_schedule_item: logged on the job');
[$o] = $call('add_schedule_item', ['job' => $slug, 'title' => 'Swim day', 'start' => '2026-12-30', 'end' => '2027-01-02', 'milestone' => true]);
ok($o && load_job($slug)['schedule'][2]['end'] === '' && load_job($slug)['schedule'][2]['milestone'] === true, 'add_schedule_item: a milestone is one day (no end date)');
[$o, $d, $t] = $call('add_schedule_item', ['job' => $slug, 'title' => 'x', 'start' => '2026-12-22', 'end' => '2026-12-20']); ok(!$o && str_contains($t, 'before the start'), 'add_schedule_item: an end before the start is refused');
[$o, $d, $t] = $call('add_schedule_item', ['job' => $slug, 'title' => 'x', 'start' => '2026-02-30']); ok(!$o, 'add_schedule_item: a date that does not exist is refused');

// update_job_details (MC1 off: the old keys)
$before = load_job($slug);
[$o, $d] = $call('update_job_details', ['job' => $slug, 'name' => "Connector test job\n(pool)\r\nReply-To: x@evil.test", 'brief_onsite' => 'Gate code 1234. Dog in the back yard.']);
$j = load_job($slug);
ok($o && $j['name'] === 'Connector test job' && $j['brief']['onsite'] === 'Gate code 1234. Dog in the back yard.', 'update_job_details: the brief is written straight away; the job name is not (it is in client emails)');
ok(count($d['sent_to_winston']) === 1 && str_contains($d['sent_to_winston'][0], 'job name: "Connector test job" to "Connector test job (pool) Reply-To: x@evil.test"'), 'update_job_details: a new job name goes to Winston, on one line (line breaks become spaces)');
ok($j['money'] === $before['money'] && $j['schedule'] === $before['schedule'] && $j['sections'] === $before['sections'] && $j['client_email'] === 'pat@example.test' && $j['client_phone'] === '615-555-0100', 'update_job_details: money, schedule, files and client details are untouched');
$bl = array_values(array_filter($j['activity'], fn($x) => str_contains((string)($x['text'] ?? ''), 'brief (onsite): "" to "Gate code 1234. Dog in the back yard."')));
ok(count($bl) === 1 && $bl[0]['who'] === 'Claude', 'update_job_details: the job activity says what changed, from what, by Claude');
$log = mcp_read(mcp_log_file()); $lastLog = end($log);
ok(in_array('brief (onsite): "" to "Gate code 1234. Dog in the back yard."', (array)($lastLog['detail'] ?? []), true) && str_contains(implode('|', (array)($lastLog['detail'] ?? [])), 'to Winston: job name'), 'update_job_details: the connector log keeps the old and new value too (outside the activity, which keeps only 250 lines)');
$nm = 0; foreach (todos_all(true) as $t) if (($t['job'] ?? '') === $slug && str_contains((string)$t['title'], 'job name')) $nm++;
[$o, $d] = $call('update_job_details', ['job' => $slug, 'name' => "Connector test job\n(pool)\r\nReply-To: x@evil.test"]);
$nm2 = 0; foreach (todos_all(true) as $t) if (($t['job'] ?? '') === $slug && str_contains((string)$t['title'], 'job name')) $nm2++;
ok($o && $nm === 1 && $nm2 === 1, 'asking for the same change twice makes one to-do, not two');
foreach (todos_all(true) as $t) if (($t['job'] ?? '') === $slug && str_contains((string)$t['title'], 'job name')) { ok(str_contains((string)($t['note'] ?? json_encode($t)), 'Check it with the client'), 'the to-do tells whoever acts on it to check with the client first'); break; }
// a change to a client detail that is filled in: not written, a to-do for Winston
$tBefore = count(todos_visible(['job' => $slug, 'done' => true]) ?: []);
[$o, $d] = $call('update_job_details', ['job' => $slug, 'client_phone' => '615-555-0199']);
$j = load_job($slug);
ok($o && $j['client_phone'] === '615-555-0100' && count($d['sent_to_winston']) === 1 && str_contains($d['sent_to_winston'][0], '"615-555-0100" to "615-555-0199"'), 'update_job_details: changing a filled-in phone is not done; it goes to Winston as a to-do');
[$o, $d, $t] = $call('update_job_details', ['job' => $slug, 'client_phone' => 'call me maybe']);
ok(!$o && str_contains($t, 'phone number does not look right'), 'update_job_details: a phone that is not a phone number is refused');
$found = false; foreach (json_decode((string)file_get_contents(wt_file()), true) ?: [] as $t) if (($t['job'] ?? '') === $slug && str_contains((string)$t['title'], '615-555-0199')) $found = !empty($t['handout']) || !function_exists('ho1_on_add');
ok($found, 'the to-do waits in To hand out on Winston\'s Today');
// a client email: never written, always to Winston (it is how the client signs in)
[$o, $d] = $call('update_job_details', ['job' => $slug, 'client_email' => 'someone.else@example.test']);
ok($o && load_job($slug)['client_email'] === 'pat@example.test' && str_contains($d['sent_to_winston'][0] ?? '', 'signs in'), 'update_job_details: a client email is never written by Claude; it goes to Winston');
[$o, $d, $t] = $call('update_job_details', ['job' => $slug, 'client_email' => 'winston@rig.test']);
ok(!$o && str_contains($t, 'office login'), 'update_job_details: an office login\'s email is refused as a client email');
[$o, $d, $t] = $call('update_job_details', ['job' => $slug, 'client_email' => 'not-an-email', 'name' => 'Should not save']);
ok(!$o && str_contains($t, 'email') && load_job($slug)['name'] === 'Connector test job', 'update_job_details: a bad email is refused and nothing at all is changed');
// filling an empty field is written
$j = load_job($slug); $j['client_address'] = ''; save_job($j);
[$o, $d] = $call('update_job_details', ['job' => $slug, 'address' => '2 Test Lane']);
ok($o && load_job($slug)['client_address'] === '2 Test Lane' && in_array('property address: filled in "2 Test Lane"', $d['changed'], true), 'update_job_details: an empty address is filled in');
[$o, $d] = $call('update_job_details', ['job' => $slug, 'address' => '3 Other Road']);
ok($o && load_job($slug)['client_address'] === '2 Test Lane' && $d['sent_to_winston'], 'update_job_details: changing a filled-in address goes to Winston');
// never empty, never add
[$o, $d, $t] = $call('update_job_details', ['job' => $slug, 'address' => '']);
ok(!$o && str_contains($t, 'never empties') && load_job($slug)['client_address'] === '2 Test Lane', 'update_job_details: never empties a field');
[$o, $d, $t] = $call('update_job_details', ['job' => $slug, 'brief_onsite' => '']);
ok(!$o && str_contains($t, 'never empties'), 'update_job_details: never empties the brief');
[$o, $d, $t] = $call('update_job_details', ['job' => $slug, 'client' => 'c2', 'client_name' => 'New Person']);
ok(!$o && str_contains($t, 'no client c2') && empty(load_job($slug)['client2']), 'update_job_details: never adds a client');
[$o, $d, $t] = $call('update_job_details', ['job' => $slug, 'name' => '']);
ok(!$o && str_contains($t, 'cannot be empty'), 'update_job_details: the job name cannot be emptied');
// round 3 S1: a client name must look like a person's name (it greets the client in texts and emails)
$j = load_job($slug); $keep = $j['client']; $j['client'] = ''; save_job($j);
[$o, $d, $t] = $call('update_job_details', ['job' => $slug, 'client_name' => 'Casey,call-615-555-9999-to-confirm-your-payment Solo']);
ok(!$o && str_contains($t, 'person\'s name') && load_job($slug)['client'] === '', 'update_job_details: a client name that is not a name is refused');
[$o, $d] = $call('update_job_details', ['job' => $slug, 'client_name' => "Mary-Kate O'Neil"]);
ok($o && load_job($slug)['client'] === "Mary-Kate O'Neil", 'update_job_details: a real name with a hyphen and an apostrophe fills an empty name');
foreach (['Pay.wallabyhomes-help.com Now' => false, 'Zoe D. Smith' => true, 'Sam Example Jr.' => true, 'Sam help.com' => false, 'Sam Example.' => false, 'José Núñez-García' => true] as $nm => $want) ok(mcp_looks_like_name($nm) === $want, 'a name check: "' . $nm . '" ' . ($want ? 'passes' : 'is refused'));
$j = load_job($slug); $j['client'] = $keep; save_job($j);
[$o, $d, $t] = $call('update_job_details', ['job' => $slug, 'client_name' => 'Pat Example']);
ok(!$o && str_contains($t, 'Nothing to change'), 'update_job_details: no new value, nothing saved');

// update_job_details with MC1 on for this job (the client list, as on the live portal since 9 Dec)
if (function_exists('mc1_on_job')){
  $GLOBALS['MC1_MODE_FORCE'] = 'on';
  $j = load_job($slug); mc1_store($j, [mc1_one(['name' => 'Pat Example', 'email' => 'pat@example.test', 'phone' => '615-555-0100'], 'c1'), mc1_one(['name' => 'Sam Example', 'email' => 'sam@example.test', 'phone' => ''], 'c2')]); save_job($j);
  if (mc1_on_job(load_job($slug))){
    [$o, $d] = $call('update_job_details', ['job' => $slug, 'client' => 'c2', 'client_phone' => '615-555-0222']);
    $j = load_job($slug); $cl = mc1_clients($j);
    ok($o && $cl[1]['phone'] === '' && count($d['sent_to_winston']) === 1 && str_contains($d['sent_to_winston'][0], 'texts the client'), 'client list on: even an empty phone is not filled in by Claude (the portal would text it); it goes to Winston');
    [$o, $d] = $call('update_job_details', ['job' => $slug, 'client' => 'c2', 'client_name' => "Sam\nExample Jr"]);
    ok(!$o || mc1_clients(load_job($slug))[1]['name'] === 'Sam Example', 'client list on: a filled-in name is not changed');
    [$o, $d] = $call('update_job_details', ['job' => $slug, 'client' => 'c2', 'client_email' => 'pat@example.test']);
    ok(!$o, 'client list on: the same email as another client on the job is refused');
    [$o, $d, $t] = $call('update_job_details', ['job' => $slug, 'client' => 'c5', 'client_phone' => '1']);
    ok(!$o && str_contains($t, 'no client c5'), 'client list on: never adds a client');
    $j = load_job($slug); $j['clients'] = []; unset($j['client'], $j['client_email'], $j['client_phone'], $j['client2'], $j['client2_email'], $j['client2_phone']); save_job($j);
    [$o, $d, $t] = $call('update_job_details', ['job' => $slug, 'client_name' => 'Someone']);
    ok(!$o && empty(mc1_clients(load_job($slug))), 'client list on: a job with no client gets none from Claude');
  } else echo "  --  the client list could not be switched on in this test portal\n";
  unset($GLOBALS['MC1_MODE_FORCE']);
}

// the day's limits on one job (round 2 B1): notes 20, schedule items 15, to-dos 25, and 40 lines in all
@unlink(mcp_count_file());
$cnt0 = 0; foreach (load_job($slug)['activity'] as $x) if (($x['who'] ?? '') === 'Claude' && ($x['type'] ?? '') === 'note') $cnt0++;
$j = load_job($slug); for ($n = 0; $n < 10; $n++) log_activity($j, 'note', 'Office line ' . $n, 'Winston'); save_job($j);
for ($n = 0; $n < 25; $n++) [$o] = $call('add_note', ['job' => $slug, 'text' => 'Note ' . $n]);
$cnt = 0; foreach (load_job($slug)['activity'] as $x) if (($x['who'] ?? '') === 'Claude' && ($x['type'] ?? '') === 'note') $cnt++;
ok($cnt - $cnt0 === 20, 'add_note: at most 20 notes a job a day');
for ($n = 0; $n < 18; $n++) [$o, $d, $t] = $call('add_schedule_item', ['job' => $slug, 'title' => "Step\n" . $n]);
$sc = 0; foreach (load_job($slug)['schedule'] as $r) if (($r['by'] ?? '') === 'Claude' && str_starts_with((string)$r['title'], 'Step ')) $sc++;
ok($sc === 15 && !$o && str_contains($t, 'schedule items'), 'add_schedule_item: at most 15 a job a day; titles are on one line');
for ($n = 0; $n < 8; $n++) [$o, $d, $t] = $call('add_todo', ['job' => $slug, 'title' => 'Limit to-do ' . $n]);
$tc = 0; foreach (todos_all(true) as $x) if (($x['job'] ?? '') === $slug && str_starts_with((string)$x['title'], 'Limit to-do')) $tc++;
ok($tc === 5 && !$o && str_contains($t, 'lines'), 'and 40 lines a job a day in all: after 20 notes and 15 schedule items, only 5 to-dos get through');
[$o, $d, $t] = $call('update_job_details', ['job' => $slug, 'brief_scope' => 'More words']);
ok(!$o && str_contains($t, 'lines') && (load_job($slug)['brief']['scope'] ?? '') !== 'More words', 'a details change past the limit is refused and saves nothing');
$own = 0; foreach (load_job($slug)['activity'] as $x) if (str_starts_with((string)($x['text'] ?? ''), 'Office line')) $own++;
ok($own === 10, 'the office\'s own Activity lines are all still there (Claude cannot push them out)');
// round 3 S2: if the day's count cannot be kept, write tools refuse (fail closed)
$cf = mcp_count_file(); @unlink($cf); @mkdir($cf, 0700);
[$o, $d, $t] = $call('add_note', ['job' => $slug, 'text' => 'Should not land']);
ok(!$o && str_contains($t, 'could not keep count'), 'if the day\'s count cannot be saved, a write is refused (fail closed)');
@rmdir($cf);
// round 3 S3: a cap across every job together
$c = [date('Y-m-d') => ['*' => ['todo' => 60, 'line' => 10]]]; mcp_write(mcp_count_file(), $c);
[$o, $d, $t] = $call('add_todo', ['title' => 'One too many across jobs']);
ok(!$o && str_contains($t, 'across all jobs'), 'at most 60 to-dos a day across all jobs together');
@unlink(mcp_count_file());
[$o] = $call('add_todo', ['title' => 'A business to-do with no job']);
ok($o, 'a to-do on no job has its own limit, so a busy job does not block it');
[$o, $d] = $call('add_todo', ['title' => 'A business to-do with no job']);
ok($o && empty($d['added']) && !empty($d['already_there']), 'add_todo: an open to-do with the same words is not added twice');

// a tool that throws is answered with an error, not a crash
ok(mcp_call('get_job', 'not an array')['isError'] === true, 'bad arguments are answered with an error, not a crash');

// the log: the address the server saw, and the Cloudflare header apart (round 2 N4)
$_SERVER['REMOTE_ADDR'] = '203.0.113.9'; $_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.7';
$call('list_jobs', []);
$ll = mcp_read(mcp_log_file()); $ll = end($ll);
ok(($ll['ip'] ?? '') === '203.0.113.9' && ($ll['cf'] ?? '') === '198.51.100.7', 'the log keeps the server\'s address and the Cloudflare header apart');
unset($_SERVER['HTTP_CF_CONNECTING_IP']);
$log = mcp_read(mcp_log_file());
ok(count($log) >= 10 && !str_contains(json_encode($log), $k2) && in_array('add_note', array_column($log, 'tool'), true), 'every call is in the connector log, and the key never is');
ok(!str_contains(json_encode(load_job($slug)), $k2), 'the key is nowhere in the job');

// the Logins card
$_SESSION['mcp_key_once'] = $k2; $card = mcp_admin_card('tok');
ok(str_contains($card, $k2) && str_contains($card, 'shown only this once') && str_contains($card, 'mcp.php') && str_contains($card, 'Authorization: Bearer'), 'the Logins card shows a new key once, with the setup steps');
ok(!str_contains(mcp_admin_card('tok'), $k2), 'the card never shows the key again');
ok(str_contains($card, 'Key ending ' . substr($k2, -4)) && str_contains($card, 'Turn off'), 'the card shows the key\'s last 4 characters and a Turn off button');

// clean up
@unlink(mcp_key_file()); @unlink(mcp_log_file()); @unlink(mcp_rate_file()); @unlink(mcp_rate_file() . '.lock'); @unlink(mcp_count_file()); @unlink(mcp_count_file() . '.lock');
foreach (glob(DATA_DIR . "/$slug/*") as $f) @unlink($f); foreach (glob(DATA_DIR . "/$slug/files/*") as $f) @unlink($f);
@rmdir(DATA_DIR . "/$slug/files"); @rmdir(DATA_DIR . "/$slug");
save_jobs_index(array_values(array_filter(jobs_index(), fn($s) => $s !== $slug)));
if (function_exists('wt_mutate')) wt_mutate(wt_file(), fn($list) => array_values(array_filter($list, fn($x) => ($x['job'] ?? '') !== $slug)));

echo "\n$pass passed, $fail failed\n", $fail ? "FAILED\n" : "PASSED\n";
exit($fail ? 1 : 0);
