<?php
// tests/em1_tests.php - change EM1 (9 Dec 2026): email subjects, each person's own link, who a group update goes to,
// the document on a group update, Sent history for client messages, where sign-ins are kept.
// Run from the portal folder:  php tests/em1_tests.php  (PASSED)
if (PHP_SAPI !== 'cli'){ http_response_code(404); exit; }   // command line only, never from the web
error_reporting(E_ALL);
ini_set('display_errors', '1');
require_once dirname(__DIR__) . '/lib.php';

$pass = 0; $fail = 0;
function ok($cond, $what){ global $pass, $fail; if ($cond){ $pass++; echo "  ok  $what\n"; } else { $fail++; echo "FAIL  $what\n"; } }

// 1. subjects
ok(em1_subject('') === 'A message from WallabyPortal' && em1_subject('  ', 'Project update - X') === 'Project update - X', 'an empty subject gets a fallback; never empty');
ok(em1_subject("Survey quotes\r\nBcc: x@evil.test") === 'Survey quotes Bcc: x@evil.test', 'a subject is one line (no header can be slipped in)');
ok(em1_subject_header('Survey quotes for 2413 Sample Ln') === 'Survey quotes for 2413 Sample Ln', 'a plain subject goes as it is');
$eh = em1_subject_header('Pool day: Thursday – crane at 8');
ok(str_contains($eh, '=?UTF-8?B?') && preg_match('/^[\x20-\x7E\r\n\t]*$/', $eh) === 1 && mb_decode_mimeheader($eh) === 'Pool day: Thursday – crane at 8', 'a subject with other characters is encoded so every mail program shows it');
$hdr = "From: Wallaby <office@example.test>\r\nMIME-Version: 1.0\r\nX-Mailer: WallabyPortal\r\n";
$d = em1_smtp_data($hdr, 'pat@example.test', 'Survey quotes for 2413 Sample Ln', 'BODY');
$head = substr($d, 0, strpos($d, "\r\n\r\n"));
ok(str_contains($head, "\r\nSubject: Survey quotes for 2413 Sample Ln") && str_contains($head, "\r\nTo: pat@example.test"), 'SMTP: To and Subject are in the headers (before EM1 a blank line pushed them into the message)');
ok(substr_count($d, "\r\n\r\n") === 1 && str_ends_with($d, "\r\n\r\nBODY"), 'SMTP: exactly one blank line, then the body');
$d2 = em1_smtp_data(rtrim($hdr, "\r\n"), 'pat@example.test', '', 'BODY');
ok(str_contains(substr($d2, 0, strpos($d2, "\r\n\r\n")), "\r\nSubject: A message from WallabyPortal"), 'SMTP: headers without a final line break work too, and an empty subject gets the fallback');
$enc = '=?UTF-8?B?' . base64_encode('Bid – roof') . '?=';
ok(str_contains(em1_smtp_data($hdr, 'a@example.test', $enc, 'B'), "Subject: $enc\r\n"), 'SMTP: a subject its caller already encoded is kept as it is');

// 2. each person's own link
$job = ['slug' => 'em1-test-job', 'name' => 'EM1 test job', 'clientkey' => 'ckem1test01', 'teamkey' => 'tkem1test01', 'client' => 'Pat Example', 'client_email' => 'pat@example.test',
        'team' => [['id' => 'tm1', 'name' => 'Rig Designer', 'role' => 'Designer', 'email' => 'designer@example.test'], ['id' => 'tm2', 'name' => 'No Email', 'email' => '']],
        'sections' => []];
ok(em1_client_url($job) === rtrim(PORTAL_BASE_URL, '/') . '/em1-test-job?k=ckem1test01', 'the client link is the full personal link (job and key), not a short code');
ok(em1_team_url($job, $job['team'][0]) === rtrim(PORTAL_BASE_URL, '/') . '/em1-test-job?t=tkem1test01&me=tm1', 'a team member gets the team page, opened as that person');
ok(em1_client_url(['slug' => 'em1-test-job', 'clientkey' => '']) === '' && em1_client_url(['slug' => '../x', 'clientkey' => 'ckem1test01']) === '' && em1_team_url(['slug' => 'em1-test-job', 'teamkey' => 'tk'], ['id' => 'tm1']) === '', 'no working key or job: no link (never a placeholder)');

// 3. who a group update goes to
[$pp, $nl, $ne] = em1_group_people($job, ['to_client' => '1', 'ids' => ['tm1', 'tm2']]);
ok(count($pp) === 2 && $pp[0]['client'] && $pp[0]['url'] === em1_client_url($job) && $pp[1]['url'] === em1_team_url($job, $job['team'][0]), 'the client and the ticked team member, each with their own link');
ok($ne === ['No Email'] && !$nl, 'a ticked person with no email is named, not sent');
[$pp] = em1_group_people($job, ['ids' => ['tm1']]);
ok(count($pp) === 1 && !$pp[0]['client'], 'only who was ticked: the client was not ticked, so not sent');
$nokey = $job; $nokey['clientkey'] = '';
[$pp, $nl] = em1_group_people($nokey, ['to_client' => '1', 'ids' => ['tm1']]);
ok($nl === ['Pat Example'] && count($pp) === 1, 'a client with no working link is reported (the send then stops)');
$twice = $job; $twice['team'][] = ['id' => 'tm3', 'name' => 'Pat again', 'email' => 'PAT@example.test'];
[$pp] = em1_group_people($twice, ['to_client' => '1', 'ids' => ['tm3']]);
ok(count($pp) === 1, 'the same email twice gets one email');
[, , $ne2] = em1_group_people($twice, ['to_client' => '1', 'ids' => ['tm3']]);
ok($ne2 && str_contains($ne2[0], 'same email as Pat Example'), 'and the repeat is named, not dropped without a word');
if (function_exists('mc1_one') && function_exists('mc1_store')){
  $GLOBALS['MC1_MODE_FORCE'] = 'on';
  $mj = $job; mc1_store($mj, [mc1_one(['name' => 'Pat Example', 'email' => 'pat@example.test'], 'c1'), mc1_one(['name' => 'Sam Example', 'email' => 'sam@example.test'], 'c2'), mc1_one(['name' => 'Jo Example', 'email' => 'jo@example.test'], 'c3')]);
  if (function_exists('mc1_on_job') && mc1_on_job($mj)){
    [$pp] = em1_group_people($mj, ['to_client' => '1', 'mc1_up' => ['c3']]);
    ok(array_column($pp, 'email') === ['pat@example.test', 'jo@example.test'] && $pp[0]['url'] === em1_client_url($mj) . '&me=c1' && $pp[1]['url'] === em1_client_url($mj) . '&me=c3' && $pp[1]['first'] === 'Jo', 'more clients (MC1): only the ticked ones, each with their own link (&me=) and first name');
  } else echo "  --  the client list could not be switched on here\n";
  unset($GLOBALS['MC1_MODE_FORCE']);
}

// 4. the document on a group update
$slug = 'em1-test-job';
@mkdir(DATA_DIR . "/$slug/files", 0755, true);
file_put_contents(DATA_DIR . "/$slug/files/plan-aa11.pdf", "%PDF-1.4\n% made-up\n%%EOF\n");
$job['sections'] = [
  ['id' => 's1', 'name' => 'Plans', 'vis' => 'team', 'items' => [['file' => 'plan-aa11.pdf', 'label' => 'Site plan rev 2', 'type' => 'pdf'], ['file' => 'gone-bb22.pdf', 'label' => 'Gone']]],
  ['id' => 's2', 'name' => 'Costs', 'vis' => 'owner', 'items' => [['file' => 'cost.pdf', 'label' => 'Margins']]],
  ['id' => 's3', 'name' => 'Agreements', 'vis' => 'client', 'items' => [['file' => 'agree.pdf', 'label' => 'Agreement', 'contract' => 1, 'sig_req' => 1]]],
];
[$doc, $why] = em1_doc($job, 's1|plan-aa11.pdf');
ok($doc && $doc['name'] === 'Site plan rev 2.pdf' && $doc['type'] === 'application/pdf' && is_file($doc['path']), 'a document is found, with its download name and type');
ok(em1_doc($job, '') === [null, ''], 'no document picked: nothing to attach, no error');
ok(em1_doc($job, 's2|cost.pdf')[0] === null && str_contains(em1_doc($job, 's2|cost.pdf')[1], 'Internal-only'), 'an Internal-only document is never attached');
ok(em1_doc($job, 's3|agree.pdf')[0] === null && str_contains(em1_doc($job, 's3|agree.pdf')[1], 'signed on'), 'an agreement waiting for a signature is not emailed');
ok(em1_doc($job, 's1|gone-bb22.pdf')[0] === null && em1_doc($job, 's1|../../config.php')[0] === null && em1_doc($job, 'nope|x.pdf')[0] === null, 'a missing file, a made-up path or folder: nothing attached');
$big = DATA_DIR . "/$slug/files/big-cc33.pdf"; $fh = fopen($big, 'w'); ftruncate($fh, em1_attach_max() + 1); fclose($fh);
$job['sections'][0]['items'][] = ['file' => 'big-cc33.pdf', 'label' => 'Big'];
ok(em1_doc($job, 's1|big-cc33.pdf')[0] === null && str_contains(em1_doc($job, 's1|big-cc33.pdf')[1], '15 MB'), 'a file over 15 MB is refused with a clear reason');

// 5. a message the portal emails carries its file when asked
$tmpLog = sys_get_temp_dir() . '/em1-mail-' . getmypid() . '.log'; @unlink($tmpLog);
// sendmail_path can only be set when PHP starts, so the send runs in its own small PHP
$code = 'chdir(' . var_export(dirname(__DIR__), true) . '); require "lib.php"; portal_notify("", "Plain words", ["to" => "pat@example.test", "heading" => "Wallaby Homes", "attach" => ' . var_export(DATA_DIR . "/$slug/files/plan-aa11.pdf", true) . ', "attach_name" => "Site plan rev 2.pdf", "attach_type" => "application/pdf"]);';
$fake = $tmpLog . '.sh'; file_put_contents($fake, "#!/bin/sh\ncat >> " . escapeshellarg($tmpLog) . "\n"); chmod($fake, 0700);   // mail() adds -f, which a plain cat refuses
exec('php -d sendmail_path=' . escapeshellarg($fake) . ' -r ' . escapeshellarg($code) . ' 2>&1', $out);
@unlink($fake);
$m = (string)@file_get_contents($tmpLog);
ok(preg_match('/^Subject: A message from Wallaby Homes\r?$/m', $m) === 1, 'portal_notify: an empty subject goes out as "A message from <brand>"');
ok(str_contains($m, 'multipart/mixed') && str_contains($m, 'filename="Site plan rev 2.pdf"') && str_contains($m, substr(base64_encode("%PDF-1.4\n% made-up\n"), 0, 16)), 'portal_notify: the file is attached');
@unlink($tmpLog);

// 6. Sent history for a client message, and the names it was emailed to
ok(em1_msg_names($job, ['mail_ids' => ['c1', 'c3'], 'to_full' => ['c1' => 'Pat Example', 'c3' => 'Jo Example']]) === ['Pat Example', 'Jo Example'], 'a client message names the people it was emailed to');
@file_put_contents(DATA_DIR . "/$slug/job.json", json_encode($job));
em1_log_send($slug, ['subject' => 'New message about your project - EM1 test job', 'count' => 1, 'to' => ['Pat Example'], 'kind' => 'message']);
$after = json_decode((string)file_get_contents(DATA_DIR . "/$slug/job.json"), true);
ok(($after['sends'][0]['kind'] ?? '') === 'message' && ($after['sends'][0]['to'] ?? []) === ['Pat Example'] && ($after['sends'][0]['date'] ?? '') !== '', 'it goes in Sent history');

// 7. where sign-ins are kept
$sd = em1_session_dir();
ok($sd !== '' && is_dir($sd) && (fileperms($sd) & 0077) === 0, 'sign-ins are kept in their own folder in wallaby-secure, closed to everyone but the portal');

// clean up
foreach (glob(DATA_DIR . "/$slug/files/*") as $f) @unlink($f); @rmdir(DATA_DIR . "/$slug/files"); foreach (glob(DATA_DIR . "/$slug/{,.}*", GLOB_BRACE) as $f) if (is_file($f)) @unlink($f); @rmdir(DATA_DIR . "/$slug");
echo "\n$pass passed, $fail failed\n", $fail ? "FAILED\n" : "PASSED\n";
exit($fail ? 1 : 0);
