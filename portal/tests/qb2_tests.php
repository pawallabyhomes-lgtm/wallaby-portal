<?php
// tests/qb2_tests.php - change QB2 (9 Dec 2026): a QuickBooks invoice paid in full marks its linked payment paid.
// Run from the portal folder:   php tests/qb2_tests.php      Must print PASSED.
// The parts that write a job only run inside a test portal (DATA_DIR under /wallaby-rigs/): they make a throwaway job.
if (PHP_SAPI !== 'cli'){ http_response_code(404); exit; }   // command line only, never from the web
error_reporting(E_ALL);
ini_set('display_errors', '1');
require_once dirname(__DIR__) . '/lib.php';
if (session_status() === PHP_SESSION_NONE) @session_start();   // before any output, so the portal's own session start stays quiet

$GLOBALS['WT_ACTOR'] = ['id' => 'owner', 'name' => 'Test Owner', 'first' => 'Test', 'role' => 'owner'];   // who is acting, without a browser session
$pass = 0; $fail = 0;
function ok($cond, $what){ global $pass, $fail; if ($cond){ $pass++; echo "  ok  $what\n"; } else { $fail++; echo "FAIL  $what\n"; } }
function inv($qid, $doc, $amount, $balance){ return ['qid' => (string)$qid, 'doc' => (string)$doc, 'label' => '', 'date' => '2026-11-01', 'due' => '2026-11-15', 'amount' => $amount, 'balance' => $balance, 'payments' => []]; }

// ---------------------------------------------------------------- 1. the small pieces
ok(qb2_key(['qid' => '123']) === '123' && qb2_key(['qid' => '', 'doc' => '1042']) === 'doc:1042' && qb2_key(['qid' => 'x1', 'doc' => '']) === '', 'an invoice is known by its QuickBooks id, else its number');
ok(qb2_is_paid(inv(1, 'A', 100, 0)) && qb2_is_paid(inv(1, 'A', 100, 0.003)), 'paid in full: a total over $0 and nothing owing');
ok(!qb2_is_paid(inv(1, 'A', 100, 50)) && !qb2_is_paid(inv(1, 'A', 0, 0)) && !qb2_is_paid(inv(1, 'A', 100, 0.01)), 'not paid: money still owing, or a $0 invoice');
ok(qb2_same_amount(5000, '5000.00') && qb2_same_amount(10.004, 10) && !qb2_same_amount(5000, 5000.01), 'amounts match to the cent');

// ---------------------------------------------------------------- 2. suggestions by amount
$job = ['slug' => 'x', 'money' => ['payments' => [
  ['label' => 'Deposit', 'amount' => 5000, 'status' => 'due'],
  ['label' => 'Progress 1', 'amount' => 10000, 'status' => 'due'],
  ['label' => 'Progress 2', 'amount' => 10000, 'status' => 'due'],
  ['label' => 'Permit fee', 'amount' => 2000, 'status' => 'paid'],
  ['label' => 'Final', 'amount' => 7500, 'status' => 'due'],
  ['label' => 'Linked', 'amount' => 900, 'status' => 'due', 'qb' => ['key' => '55', 'doc' => '1050']],
  ['label' => 'No amount', 'amount' => 0, 'status' => 'due'],
]]];
$invs = [inv(51, '1046', 5000, 5000), inv(52, '1047', 10000, 0), inv(53, '1048', 2000, 0), inv(54, '1049', 7500, 7500), inv(56, '1051', 7500, 7500), inv(55, '1050', 900, 0)];
$s = qb2_suggest($job, $invs);
ok(($s[0] ?? '') === '51', 'one invoice and one payment with the same amount: suggested');
ok(!isset($s[1]) && !isset($s[2]), 'two payments with the same amount: no suggestion (Winston picks)');
ok(!isset($s[4]), 'two invoices with the same amount: no suggestion (Winston picks)');
ok(!isset($s[3]) && !isset($s[5]) && !isset($s[6]), 'no suggestion for a paid payment, a linked one, or one with no amount');
ok(count(qb2_used($job)) === 1 && isset(qb2_used($job)['55']), 'an invoice already linked is not offered again');

// ---------------------------------------------------------------- 3. the Money tab line
$ctx = [$invs, '', time(), $s];
$h0 = qb2_row_html($job, 0, 'tok', $ctx);
ok(str_contains($h0, 'Invoice 1046</b> ($5,000.00) looks like this payment') && str_contains($h0, 'Confirm match') && str_contains($h0, 'value="51" selected'), 'a suggestion: names the invoice, pre-picks it, asks to confirm');
ok(str_contains($h0, 'name="act" value="pay_qb_link"') && str_contains($h0, 'name="csrf" value="tok"') && str_contains($h0, 'name="i" value="0"'), 'the confirm form carries the action, the form token and the payment number');
$h1 = qb2_row_html($job, 1, 'tok', $ctx);
ok(str_contains($h1, 'link an invoice to this payment') && str_contains($h1, 'Pick an invoice') && str_contains($h1, 'Link it') && !str_contains($h1, 'selected'), 'no suggestion: a picker with nothing pre-picked');
ok(!str_contains($h1, 'value="55"'), 'the picker leaves out the invoice already linked elsewhere');
ok(qb2_row_html($job, 3, 'tok', $ctx) === '', 'a paid payment with no link shows no QuickBooks line');
$h5 = qb2_row_html($job, 5, 'tok', $ctx);
ok(str_contains($h5, 'Invoice 1050</b> &middot; paid in full in QuickBooks') && str_contains($h5, 'pay_qb_unlink'), 'a linked payment: says what QuickBooks shows, with Unlink');
ok(qb2_row_html($job, 0, 'tok', [[], 'none', 0, []]) === '', 'no QuickBooks list for the job: nothing shown');
$bad = $invs; $bad[] = inv(60, '<b>x</b>"', 5, 5);
ok(!str_contains(qb2_row_html($job, 1, 'tok', [$bad, '', time(), []]), '<b>x</b>"'), 'invoice numbers are escaped on the page');
$jw = $job; $jw['money']['payments'][5]['status'] = 'paid'; $jw['money']['payments'][5]['paid_by'] = 'QuickBooks';
$iw = $invs; $iw[5]['balance'] = 300;
ok(str_contains(qb2_row_html($jw, 5, 'tok', [$iw, '', time(), []]), 'QuickBooks now shows $300.00 still owed. This payment stays marked paid'), 'QuickBooks shows money owing again: a warning, the payment stays paid');
$ig = array_slice($invs, 0, 5);
ok(str_contains(qb2_row_html($job, 5, 'tok', [$ig, '', time(), []]), "no longer in QuickBooks' list"), 'the linked invoice is gone from QuickBooks: a warning');

// ---------------------------------------------------------------- 4. rules in the code
$src = (string)file_get_contents(dirname(__DIR__) . '/qb2_lib.php');
ok(!str_contains($src, 'portal_notify_client') && !str_contains($src, 'mail(') && !str_contains($src, 'smtp'), 'QB2 never emails anyone');
ok(!preg_match("/'status'\]\s*=\s*'due'/", $src), 'QB2 never sets a payment back to due');
ok(!preg_match('/qb_get\s*\(|qb_http\s*\(|qb_query\s*\(|curl_/', $src), 'QB2 never calls QuickBooks (it reads the file the read-only link wrote)');
$ql = (string)file_get_contents(dirname(__DIR__) . '/qb_lib.php');
ok(str_contains($ql, "qb2_sync(\$slug, \$list)") && strpos($ql, "qb2_sync(\$slug, \$list)") > strpos($ql, "\$dir . '/payments.json', \$data"), 'the pull runs QB2 right after it writes the job\'s invoice list');
$adm = (string)file_get_contents(dirname(__DIR__) . '/admin.php');
ok(str_contains($adm, "\$act === 'pay_qb_link'") && str_contains($adm, "\$act === 'pay_qb_unlink'") && str_contains($adm, 'qb2_hold_on_unpaid($job, $i)'), 'admin.php: link, unlink, and the hold on "Set back to due"');

// ---------------------------------------------------------------- 5. on a real job (test portal only)
if (!str_contains(DATA_DIR, '/wallaby-rigs/')){
  echo "  --  the job part runs only inside a test portal\n";
} else {
  $slug = 'qb2-test-' . bin2hex(random_bytes(2));
  $cust = 'Test Family:Backyard Pool';
  $pays = [['label' => 'Deposit', 'amount' => 5000, 'due' => 'On signing', 'status' => 'due'],
           ['label' => 'Progress', 'amount' => 12000, 'due' => 'Dig day', 'status' => 'due'],
           ['label' => 'Final', 'amount' => 3000, 'due' => 'Swim day', 'status' => 'due']];
  save_job(['slug' => $slug, 'name' => 'QB2 test job', 'sections' => [], 'money' => ['contract' => 20000, 'payments' => $pays]]);
  $d = wc_load_or_blank($slug); $d['settings']['qb_customer'] = $cust; wc_save($slug, $d);
  $write = function(array $list, $updated = null, $customer = null) use ($slug, $cust){
    portal_write_json(DATA_DIR . "/$slug/payments.json", ['customer' => $customer ?? $cust, 'source' => 'QuickBooks Online, read only (portal link)', 'updated' => $updated ?? date('Y-m-d H:i T'), 'invoices' => $list]);
  };
  $A = inv(901, '2001', 5000, 5000); $B = inv(902, '2002', 12000, 12000); $C = inv(903, '2003', 3000, 0);
  $write([$A, $B, $C]);
  $j = load_job($slug);
  [$li, $why] = qb2_invoices($j);
  ok($why === '' && count($li) === 3, 'the job reads its 3 invoices from the portal\'s QuickBooks list');
  ok(qb2_suggest($j, $li) === [0 => '901', 1 => '902', 2 => '903'], 'each payment gets its matching invoice suggested');

  $m = qb2_link($j, 0, '901'); save_job($j); $j = load_job($slug);
  ok(($j['money']['payments'][0]['qb']['key'] ?? '') === '901' && $j['money']['payments'][0]['status'] === 'due', 'confirm: the Deposit is linked to invoice 2001 and stays due (2001 is open)');
  ok(str_contains($m, 'marked paid by itself') && str_contains($m, 'No email'), 'the message says what will happen, and that no email is sent');
  ok(str_contains(end($j['activity'])['text'] ?? '', 'linked QuickBooks Invoice 2001 to "Deposit"'), 'the link is in the job activity');

  $m = qb2_link($j, 1, '901');
  ok(str_contains($m, 'already linked to another payment') && empty($j['money']['payments'][1]['qb']), 'one invoice cannot be linked to two payments');
  $m = qb2_link($j, 0, '902');
  ok(str_contains($m, 'already linked') && $j['money']['payments'][0]['qb']['key'] === '901', 'a linked payment must be unlinked before linking another invoice');
  $m = qb2_link($j, 1, '999');
  ok(str_contains($m, 'not in the QuickBooks list') && empty($j['money']['payments'][1]['qb']), 'an invoice that is not in the list is refused');
  $m = qb2_link($j, 9, '902');
  ok(str_contains($m, 'not on the schedule'), 'a payment that is not there is refused');

  // a pull sees 2001 paid
  $A2 = $A; $A2['balance'] = 0; $write([$A2, $B, $C]);
  $mailBefore = is_file(dirname(DATA_DIR, 4) . '/mail.log') ? filesize(dirname(DATA_DIR, 4) . '/mail.log') : 0;
  $n = qb2_sync($slug, [$A2, $B, $C]); $j = load_job($slug);
  $p0 = $j['money']['payments'][0];
  ok($n === 1 && $p0['status'] === 'paid' && $p0['paid_by'] === 'QuickBooks' && $p0['paid_date'] === date('M j, Y'), 'the pull marks the Deposit paid, by QuickBooks, today');
  $act = end($j['activity']);
  ok(($act['who'] ?? '') === 'QuickBooks' && str_contains($act['text'], 'Invoice 2001 paid in full, so "Deposit" is marked paid. No email was sent.'), 'the job activity says so, signed QuickBooks');
  ok($j['money']['payments'][1]['status'] === 'due' && $j['money']['payments'][2]['status'] === 'due', 'payments with no link stay due, even when their invoice is paid (2003)');
  $mailAfter = is_file(dirname(DATA_DIR, 4) . '/mail.log') ? filesize(dirname(DATA_DIR, 4) . '/mail.log') : 0;
  ok($mailAfter === $mailBefore, 'no email was sent');
  ok(qb2_sync($slug, [$A2, $B, $C]) === 0, 'a second pull changes nothing');

  // Winston sets it back to due: the link goes on hold and the next pull leaves it
  $note = qb2_hold_on_unpaid($j, 0); $j['money']['payments'][0]['status'] = 'due'; save_job($j);
  ok(str_contains($note, 'will not mark it paid again') && !empty(load_job($slug)['money']['payments'][0]['qb']['hold']), 'set back to due: the link goes on hold');
  ok(qb2_sync($slug, [$A2, $B, $C]) === 0 && load_job($slug)['money']['payments'][0]['status'] === 'due', 'a pull leaves a held payment due');
  // linking again lifts the hold; the invoice is already paid and the list is fresh, so it is marked paid at once
  $j = load_job($slug); $m = qb2_link($j, 0, '901'); save_job($j); $j = load_job($slug);
  ok(empty($j['money']['payments'][0]['qb']['hold']) && $j['money']['payments'][0]['status'] === 'paid' && str_contains($m, 'already shows it paid in full'), 'link again: the hold is gone, and an invoice already paid marks the payment paid at once');

  // an old list (over a week) does not mark anything paid at link time
  $write([$A2, $B, inv(903, '2003', 3000, 0)], date('Y-m-d H:i T', time() - 10 * 86400));
  $j = load_job($slug); $m = qb2_link($j, 2, '903'); save_job($j); $j = load_job($slug);
  ok(($j['money']['payments'][2]['qb']['key'] ?? '') === '903' && $j['money']['payments'][2]['status'] === 'due' && str_contains($m, 'more than a week old'), 'an old QuickBooks list: linked, but stays due until the next refresh');
  // the next pull (fresh list) marks it
  $write([$A2, $B, $C]);
  ok(qb2_sync($slug, [$A2, $B, $C]) === 1 && load_job($slug)['money']['payments'][2]['status'] === 'paid', 'the next pull marks it paid');

  // a list for another customer (an earlier wrong pick) is never used
  $write([$A2, $B, $C], null, 'Someone Else');
  $j = load_job($slug); [$lx, $wx] = qb2_invoices($j);
  ok($wx === 'other' && !$lx && str_contains(qb2_link($j, 1, '902'), 'not in the QuickBooks list'), 'a list left from another customer is never used');
  $write([$A2, $B, $C]);

  // unlink keeps the paid mark
  $j = load_job($slug); $m = qb2_unlink($j, 0); save_job($j); $j = load_job($slug);
  ok(empty($j['money']['payments'][0]['qb']) && $j['money']['payments'][0]['status'] === 'paid' && str_contains($m, 'keeps its paid or due mark'), 'unlink: the link goes, the paid mark stays');
  ok(str_contains(qb2_unlink($j, 1), 'no QuickBooks invoice linked'), 'unlink on a payment with no link says so');

  // an edit made between the pull reading the job and saving it is kept
  $j = load_job($slug); qb2_link($j, 1, '902'); save_job($j);
  $B2 = $B; $B2['balance'] = 0;
  $j = load_job($slug); $j['money']['payments'][1]['due'] = 'Changed by Winston'; save_job($j);
  ok(qb2_sync($slug, [$A2, $B2, $C]) === 1 && load_job($slug)['money']['payments'][1]['due'] === 'Changed by Winston' && load_job($slug)['money']['payments'][1]['status'] === 'paid', 'the pull keeps the newest copy of the job (an edit made just before is kept)');

  // the off switch
  ok(qb2_on() === true, 'QB2 is on unless config.php switches it off');

  // clean up the throwaway job
  foreach (glob(DATA_DIR . "/$slug/*") as $f) @unlink($f); foreach (glob(DATA_DIR . "/$slug/files/*") as $f) @unlink($f);
  @rmdir(DATA_DIR . "/$slug/files"); @rmdir(DATA_DIR . "/$slug"); @unlink(wc_file($slug));
}

echo "\n$pass passed, $fail failed\n", $fail ? "FAILED\n" : "PASSED\n";
exit($fail ? 1 : 0);
