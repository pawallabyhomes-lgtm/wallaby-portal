<?php
// tests/qb2_tests.php - change QB2 (9 Dec 2026): a QuickBooks invoice paid in full marks its linked payment paid.
// Run from the portal folder:   php tests/qb2_tests.php      Must print PASSED.
// The parts that write jobs only run inside a test portal (its config has the test passcode): throwaway jobs.
if (PHP_SAPI !== 'cli'){ http_response_code(404); exit; }   // command line only, never from the web
error_reporting(E_ALL);
ini_set('display_errors', '1');
require_once dirname(__DIR__) . '/lib.php';
if (session_status() === PHP_SESSION_NONE) @session_start();   // before any output, so the portal's own session start stays quiet
$GLOBALS['WT_ACTOR'] = ['id' => 'owner', 'name' => 'Test Owner', 'first' => 'Test', 'role' => 'owner'];   // who is acting, without a browser session
$IS_RIG = defined('PORTAL_PASSCODE') && PORTAL_PASSCODE === 'rig-passcode-2026';

$pass = 0; $fail = 0;
function ok($cond, $what){ global $pass, $fail; if ($cond){ $pass++; echo "  ok  $what\n"; } else { $fail++; echo "FAIL  $what\n"; } }
// an invoice as the pull writes it; $paidIn: a QuickBooks payment is linked to it (default: when nothing is owing)
function inv($qid, $doc, $amount, $balance, $paidIn = null, $cust = 'Test Family:Backyard Pool', $paidOn = '2026-12-05'){
  $paidIn = $paidIn ?? ($amount > 0 && $balance <= 0);
  return ['qid' => (string)$qid, 'doc' => (string)$doc, 'label' => '', 'date' => '2026-11-01', 'due' => '2026-11-15', 'amount' => $amount, 'balance' => $balance, 'payments' => [], 'cust' => $cust, 'paid_in' => $paidIn, 'paid_on' => $paidIn ? $paidOn : ''];
}

// ---------------------------------------------------------------- 1. the small pieces
ok(qb2_key(['qid' => '123']) === '123' && qb2_key(['qid' => '', 'doc' => '1042']) === 'doc:1042' && qb2_key(['qid' => 'x1', 'doc' => '']) === '', 'an invoice is known by its QuickBooks id, else its number');
ok(qb2_is_paid(inv(1, 'A', 100, 0)) && qb2_is_paid(inv(1, 'A', 100, 0.003, true)), 'paid in full: a total over $0, nothing owing, and a payment linked in QuickBooks');
ok(!qb2_is_paid(inv(1, 'A', 100, 50)) && !qb2_is_paid(inv(1, 'A', 0, 0)) && !qb2_is_paid(inv(1, 'A', 100, 0.01, true)), 'not paid: money still owing, or a $0 (voided) invoice');
ok(!qb2_is_paid(inv(1, 'A', 100, 0, false)), 'not paid: cleared by a credit memo or a write-off (no payment linked)');
$old = inv(1, 'A', 100, 0); unset($old['paid_in']);
ok(!qb2_is_paid($old), 'not paid: a list from before QB2 (it does not say whether a payment is linked)');
ok(qb2_same_amount(5000, '5000.00') && qb2_same_amount(10.004, 10) && !qb2_same_amount(5000, 5000.01), 'amounts match to the cent');
ok(qb2_fp(['label' => 'Deposit', 'amount' => 5000, 'due' => 'x']) === qb2_fp(['label' => 'Deposit', 'amount' => '5000.00', 'due' => 'x']) && qb2_fp(['label' => 'Deposit', 'amount' => 5000]) !== qb2_fp(['label' => 'Final', 'amount' => 5000]), 'a payment\'s fingerprint follows its name, amount and due date');
$pm = qb_paid_map([
  ['Id' => '1', 'TxnDate' => '2026-12-01', 'TotalAmt' => 2000, 'Line' => [['Amount' => 2000, 'LinkedTxn' => [['TxnId' => '901', 'TxnType' => 'Invoice']]]]],
  ['Id' => '2', 'TxnDate' => '2026-12-03', 'TotalAmt' => 0, 'Line' => [['Amount' => 7000, 'LinkedTxn' => [['TxnId' => '901', 'TxnType' => 'Invoice']]], ['Amount' => 7000, 'LinkedTxn' => [['TxnId' => '77', 'TxnType' => 'CreditMemo']]]]],
  ['Id' => '3', 'TxnDate' => '2026-12-04', 'TotalAmt' => 3000, 'Line' => [['Amount' => 1000, 'LinkedTxn' => [['TxnId' => '902', 'TxnType' => 'Invoice']]], ['Amount' => 2000, 'LinkedTxn' => [['TxnId' => '903', 'TxnType' => 'Invoice']]]]],
  ['Id' => '4', 'TxnDate' => '2026-12-02', 'TotalAmt' => 50, 'Line' => []]]);
ok(($pm['901']['cash'] ?? -1) == 2000 && ($pm['901']['date'] ?? '') === '2026-12-03', 'money paid per invoice: a credit memo applied as a $0 payment adds no money ($2,000 of $9,000 paid)');
ok(($pm['902']['cash'] ?? -1) == 1000 && ($pm['903']['cash'] ?? -1) == 2000 && !isset($pm['77']), 'one payment over two invoices is shared by the amounts applied; credit memos are not invoices');

// ---------------------------------------------------------------- 2. suggestions by amount (no other jobs involved)
$job = ['slug' => 'qb2-x-no-such-job', 'money' => ['payments' => [
  ['label' => 'Deposit', 'amount' => 5000, 'status' => 'due'],
  ['label' => 'Progress 1', 'amount' => 10000, 'status' => 'due'],
  ['label' => 'Progress 2', 'amount' => 10000, 'status' => 'due'],
  ['label' => 'Permit fee', 'amount' => 2000, 'status' => 'paid'],
  ['label' => 'Final', 'amount' => 7500, 'status' => 'due'],
  ['label' => 'Linked', 'amount' => 900, 'status' => 'due', 'qb' => ['key' => '55', 'doc' => '1050', 'amount' => 900]],
  ['label' => 'No amount', 'amount' => 0, 'status' => 'due'],
  ['label' => 'Sub-job', 'amount' => 3300, 'status' => 'due'],
]]];
$invs = [inv(51, '1046', 5000, 5000), inv(52, '1047', 10000, 0), inv(53, '1048', 2000, 0), inv(54, '1049', 7500, 7500), inv(56, '1051', 7500, 7500), inv(55, '1050', 900, 0), inv(57, '1052', 3300, 3300, null, 'Test Family:Kitchen')];
$s = qb2_suggest($job, $invs, 'Test Family:Backyard Pool');
ok(($s[0] ?? '') === '51', 'one invoice and one payment with the same amount: suggested');
ok(!isset($s[1]) && !isset($s[2]), 'two payments with the same amount: no suggestion (Winston picks)');
ok(!isset($s[4]), 'two invoices with the same amount: no suggestion (Winston picks)');
ok(!isset($s[3]) && !isset($s[5]) && !isset($s[6]), 'no suggestion for a paid payment, a linked one, or one with no amount');
ok(!isset($s[7]), 'an invoice of another customer under the same parent (a sub-job) is never suggested');
ok(count(qb2_used($job)) === 1 && isset(qb2_used($job)['55']), 'an invoice already linked is not offered again');

// ---------------------------------------------------------------- 3. the Money tab line
$ctx = [$invs, '', time(), $s];
$h0 = qb2_row_html($job, 0, 'tok', $ctx);
ok(str_contains($h0, 'Invoice 1046</b> ($5,000.00) looks like this payment') && str_contains($h0, 'Confirm match') && str_contains($h0, 'value="51" selected'), 'a suggestion: names the invoice, pre-picks it, asks to confirm');
ok(str_contains($h0, 'name="act" value="pay_qb_link"') && str_contains($h0, 'name="csrf" value="tok"') && str_contains($h0, 'name="i" value="0"') && str_contains($h0, 'name="pfp" value="' . qb2_fp($job['money']['payments'][0]) . '"'), 'the confirm form carries the action, the form token, the payment number and its fingerprint');
ok(str_contains($h0, 'QuickBooks as of'), 'the line says how fresh the QuickBooks list is');
$h1 = qb2_row_html($job, 1, 'tok', $ctx);
ok(str_contains($h1, 'link an invoice to this payment') && str_contains($h1, 'Pick an invoice') && str_contains($h1, 'Link it') && !str_contains($h1, 'selected'), 'no suggestion: a picker with nothing pre-picked');
ok(!str_contains($h1, 'value="55"'), 'the picker leaves out the invoice already linked elsewhere on the job');
ok(qb2_row_html($job, 3, 'tok', $ctx) === '', 'a paid payment with no link shows no QuickBooks line');
$h5 = qb2_row_html($job, 5, 'tok', $ctx);
ok(str_contains($h5, 'Invoice 1050</b> &middot; $900.00, paid in full in QuickBooks') && str_contains($h5, 'pay_qb_unlink'), 'a linked payment: says what QuickBooks shows, with Unlink');
ok(qb2_row_html($job, 0, 'tok', [[], 'none', 0, []]) === '', 'no QuickBooks list for the job: nothing shown');
$bad = $invs; $bad[] = inv(60, '<b>x</b>"', 5, 5);
ok(!str_contains(qb2_row_html($job, 1, 'tok', [$bad, '', time(), []]), '<b>x</b>"'), 'invoice numbers are escaped on the page');
$jw = $job; $jw['money']['payments'][5]['status'] = 'paid';
$iw = $invs; $iw[5]['balance'] = 300; $iw[5]['paid_in'] = true;
ok(str_contains(qb2_row_html($jw, 5, 'tok', [$iw, '', time(), []]), 'QuickBooks shows $300.00 still owed. This payment stays marked paid'), 'QuickBooks shows money owing again on a paid payment: a warning, it stays paid');
ok(str_contains(qb2_row_html($job, 5, 'tok', [array_slice($invs, 0, 5), '', time(), []]), "no longer in QuickBooks' list"), 'the linked invoice is gone from QuickBooks: a warning');
$ic = $invs; $ic[5] = inv(55, '1050', 900, 0, false);
ok(str_contains(qb2_row_html($job, 5, 'tok', [$ic, '', time(), []]), 'cleared in QuickBooks without that much money paid'), 'cleared by a credit or write-off: says so, not paid');
$in2 = $invs; $in2[5] = inv(55, '1050', 900, 0); unset($in2[5]['paid_in']);
ok(str_contains(qb2_row_html($job, 5, 'tok', [$in2, '', time(), []]), 'checked at the next QuickBooks refresh'), 'a list from before QB2 (no payment check yet): says it is checked at the next refresh');
$iv = $invs; $iv[5] = inv(55, '1050', 0, 0);
ok(str_contains(qb2_row_html($job, 5, 'tok', [$iv, '', time(), []]), 'voided or $0'), 'a voided invoice says so (not "$0.00 still owed")');
$ia = $invs; $ia[5] = inv(55, '1050', 950, 950);
ok(str_contains(qb2_row_html($job, 5, 'tok', [$ia, '', time(), []]), 'The amounts differ'), 'the invoice total changed since the link: "the amounts differ"');
ok(str_contains(qb2_row_html($job, 5, 'tok', [[], 'other', 0, []]), 'different customer'), 'a list for another customer pick says so');
$jh = $job; $jh['money']['payments'][5]['qb']['hold'] = true;
$hh = qb2_row_html($jh, 5, 'tok', $ctx);
ok(str_contains($hh, 'On hold') && str_contains($hh, 'Link again') && str_contains($hh, 'name="inv" value="55"'), 'a link on hold shows "Link again"');

// ---------------------------------------------------------------- 4. rules in the code
$src = (string)file_get_contents(dirname(__DIR__) . '/qb2_lib.php');
ok(!str_contains($src, 'portal_notify_client') && !str_contains($src, 'mail(') && !str_contains($src, 'smtp'), 'QB2 never emails anyone');
ok(!preg_match("/'status'\]\s*=\s*'due'/", $src), 'QB2 never sets a payment back to due');
ok(!preg_match('/qb_get\s*\(|qb_http\s*\(|qb_query\s*\(|curl_/', $src), 'QB2 never calls QuickBooks (it reads the file the read-only link wrote)');
ok(str_contains($src, 'job_update($slug, function(&$job)'), 'the background mark goes through job_update (the portal\'s job lock)');
$ql = (string)file_get_contents(dirname(__DIR__) . '/qb_lib.php');
ok(str_contains($ql, "qb2_sync(\$slug, \$list)") && strpos($ql, "qb2_sync(\$slug, \$list)") > strpos($ql, "\$dir . '/payments.json', \$data"), 'the pull runs QB2 right after it writes the job\'s invoice list');
ok(str_contains($ql, 'qb_query("select Id, TxnDate, TotalAmt, Line from Payment")') && str_contains($ql, "qb_http('GET', \$url"), 'the pull reads QuickBooks payments with the read-only query door (qb_query, GET only)');
$adm = (string)file_get_contents(dirname(__DIR__) . '/admin.php');
ok(str_contains($adm, "\$act === 'pay_qb_link'") && str_contains($adm, "\$act === 'pay_qb_unlink'") && str_contains($adm, 'qb2_hold_on_unpaid($job, $i)'), 'admin.php: link, unlink, and the hold on "Set back to due"');
ok(str_contains($adm, "\$pmWant") && str_contains($adm, 'already marked paid (QuickBooks may have just done it)'), 'admin.php: "Mark paid" changes nothing when the payment is already paid');

// ---------------------------------------------------------------- 5. on real jobs (test portal only)
if (!$IS_RIG){
  echo "  --  the job part runs only inside a test portal\n";
} else {
  $slug = 'qb2-test-' . bin2hex(random_bytes(2)); $slug2 = $slug . '-b';
  $cust = 'Test Family:Backyard Pool';
  $pays = [['label' => 'Deposit', 'amount' => 5000, 'due' => 'On signing', 'status' => 'due'],
           ['label' => 'Progress', 'amount' => 12000, 'due' => 'Dig day', 'status' => 'due'],
           ['label' => 'Final', 'amount' => 3000, 'due' => 'Swim day', 'status' => 'due'],
           ['label' => 'Extras', 'amount' => 800, 'due' => 'Later', 'status' => 'due']];
  foreach ([$slug, $slug2] as $sl){
    save_job(['slug' => $sl, 'name' => 'QB2 test job', 'sections' => [], 'money' => ['contract' => 20000, 'payments' => $pays]]);
    $d = wc_load_or_blank($sl); $d['settings']['qb_customer'] = $cust; wc_save($sl, $d);   // a repeat client: the same customer on both jobs
  }
  $idx = jobs_index(); foreach ([$slug, $slug2] as $sl) if (!in_array($sl, $idx, true)) $idx[] = $sl; save_jobs_index($idx);
  $write = function($sl, array $list, $updated = null, $customer = null) use ($cust){
    portal_write_json(DATA_DIR . "/$sl/payments.json", ['customer' => $customer ?? $cust, 'source' => 'QuickBooks Online, read only (portal link)', 'updated' => $updated ?? date('Y-m-d H:i T'), 'invoices' => $list]);
  };
  $A = inv(901, '2001', 5000, 5000); $B = inv(902, '2002', 12000, 12000); $C = inv(903, '2003', 3000, 0); $D = inv(904, '2004', 900, 900);
  $write($slug, [$A, $B, $C, $D]); $write($slug2, [$A, $B, $C, $D]);
  $j = load_job($slug);
  [$li, $why] = qb2_invoices($j);
  ok($why === '' && count($li) === 4, 'the job reads its 4 invoices from the portal\'s QuickBooks list');
  ok(qb2_suggest($j, $li, $cust) === [0 => '901', 1 => '902', 2 => '903'], 'each payment with a matching amount gets its invoice suggested (Extras $800 has none)');

  $m = qb2_link($j, 0, '901'); save_job($j); $j = load_job($slug);
  ok(($j['money']['payments'][0]['qb']['key'] ?? '') === '901' && ($j['money']['payments'][0]['qb']['amount'] ?? 0) == 5000 && $j['money']['payments'][0]['status'] === 'due', 'confirm: the Deposit is linked to invoice 2001 (amount kept) and stays due (2001 is open)');
  ok(str_contains($m, 'marked paid by itself') && str_contains($m, 'No email'), 'the message says what will happen, and that no email is sent');
  ok(str_contains(end($j['activity'])['text'] ?? '', 'linked QuickBooks Invoice 2001 to "Deposit"'), 'the link is in the job activity');

  // a repeat client: the other job never gets 2001
  $j2 = load_job($slug2); [$l2] = qb2_invoices($j2);
  ok(!isset(qb2_suggest($j2, $l2, $cust)[0]), 'the same customer on another job: 2001 is not suggested there (it is linked here)');
  ok(str_contains(qb2_link($j2, 0, '901'), 'already linked to another payment') && empty($j2['money']['payments'][0]['qb']), 'and it cannot be linked there');
  ok(!str_contains(qb2_row_html($j2, 0, 'tok', qb2_ctx($j2)), 'value="901"'), 'and it is not in the picker there');

  $m = qb2_link($j, 1, '901');
  ok(str_contains($m, 'already linked to another payment') && empty($j['money']['payments'][1]['qb']), 'one invoice cannot be linked to two payments');
  ok(str_contains(qb2_link($j, 0, '902'), 'already linked') && $j['money']['payments'][0]['qb']['key'] === '901', 'a linked payment must be unlinked before linking another invoice');
  ok(str_contains(qb2_link($j, 1, '999'), 'not in the QuickBooks list') && empty($j['money']['payments'][1]['qb']), 'an invoice that is not in the list is refused');
  ok(str_contains(qb2_link($j, 9, '902'), 'not on the schedule'), 'a payment that is not there is refused');

  // a pull sees 2001 paid
  $A2 = inv(901, '2001', 5000, 0, true, $cust, '2026-12-08'); $write($slug, [$A2, $B, $C, $D]);
  $mailF = dirname(DATA_DIR, 4) . '/mail.log'; $mailBefore = is_file($mailF) ? filesize($mailF) : 0;
  $n = qb2_sync($slug, [$A2, $B, $C, $D]); $j = load_job($slug);
  $p0 = $j['money']['payments'][0];
  ok($n === 1 && $p0['status'] === 'paid' && $p0['paid_by'] === 'QuickBooks' && $p0['paid_date'] === 'Dec 8, 2026', 'the pull marks the Deposit paid, by QuickBooks, on the date QuickBooks has for the payment');
  $act = end($j['activity']);
  ok(($act['who'] ?? '') === 'QuickBooks' && str_contains($act['text'], 'Invoice 2001 paid in full, so "Deposit" is marked paid. No email was sent.'), 'the job activity says so, signed QuickBooks');
  ok($j['money']['payments'][1]['status'] === 'due' && $j['money']['payments'][2]['status'] === 'due', 'payments with no link stay due, even when their invoice is paid (2003)');
  ok((is_file($mailF) ? filesize($mailF) : 0) === $mailBefore, 'no email was sent');
  ok(qb2_sync($slug, [$A2, $B, $C, $D]) === 0, 'a second pull changes nothing');

  // a credit memo clears 2002: linked, balance $0, no payment -> not marked
  $j = load_job($slug); qb2_link($j, 1, '902'); save_job($j);
  $B0 = inv(902, '2002', 12000, 0, false); $write($slug, [$A2, $B0, $C, $D]);
  ok(qb2_sync($slug, [$A2, $B0, $C, $D]) === 0 && load_job($slug)['money']['payments'][1]['status'] === 'due', 'an invoice cleared by a credit memo (no payment) does not mark the payment paid');

  // amounts differ: Extras ($800) linked by hand to 2004 ($900) -> never marked by itself
  $j = load_job($slug); $m = qb2_link($j, 3, '904'); save_job($j);
  ok(str_contains($m, 'The amounts differ') && str_contains($m, 'will not mark it paid by itself'), 'linking amounts that differ: allowed, with a plain warning');
  $D2 = inv(904, '2004', 900, 0); $write($slug, [$A2, $B0, $C, $D2]);
  ok(qb2_sync($slug, [$A2, $B0, $C, $D2]) === 0 && load_job($slug)['money']['payments'][3]['status'] === 'due', 'amounts differ: QuickBooks does not mark it paid, even when the invoice is paid');
  // the invoice total edited after the link: not marked
  $j = load_job($slug); qb2_unlink($j, 1); save_job($j);
  $B1 = inv(902, '2002', 12000, 12000, false); $write($slug, [$A2, $B1, $C, $D2]);
  $j = load_job($slug); qb2_link($j, 1, '902'); save_job($j);
  $Bx = inv(902, '2002', 1.00, 0, true);
  ok(qb2_sync($slug, [$A2, $Bx, $C, $D2]) === 0 && load_job($slug)['money']['payments'][1]['status'] === 'due', 'an invoice whose total changed after the link ($1.00) does not mark a $12,000 payment paid');

  // Winston sets the Deposit back to due: the link goes on hold, "Link again" lifts it
  $j = load_job($slug); $note = qb2_hold_on_unpaid($j, 0); $j['money']['payments'][0]['status'] = 'due'; save_job($j);
  ok(str_contains($note, 'Link again') && !empty(load_job($slug)['money']['payments'][0]['qb']['hold']), 'set back to due: the link goes on hold');
  ok(qb2_sync($slug, [$A2, $B1, $C, $D2]) === 0 && load_job($slug)['money']['payments'][0]['status'] === 'due', 'a pull leaves a held payment due');
  $j = load_job($slug);
  ok(str_contains(qb2_link($j, 0, '902'), 'on hold with Invoice 2001'), 'on hold: another invoice cannot be linked without Unlink first');
  $write($slug, [$A2, $B1, $C, $D2]);
  $j = load_job($slug); $m = qb2_link($j, 0, '901'); save_job($j); $j = load_job($slug);
  ok(empty($j['money']['payments'][0]['qb']['hold']) && $j['money']['payments'][0]['status'] === 'paid' && str_contains($m, 'Linked again') && str_contains($m, 'already shows it paid in full'), '"Link again": the hold is gone, and the invoice already paid marks the payment paid at once');

  // an old list (over a week) does not mark anything paid at link time
  $write($slug, [$A2, $B1, $C, $D2], date('Y-m-d H:i T', time() - 10 * 86400));
  $j = load_job($slug); $m = qb2_link($j, 2, '903'); save_job($j); $j = load_job($slug);
  ok(($j['money']['payments'][2]['qb']['key'] ?? '') === '903' && $j['money']['payments'][2]['status'] === 'due' && str_contains($m, 'more than a week old'), 'an old QuickBooks list: linked, but stays due until the next refresh');
  $write($slug, [$A2, $B1, $C, $D2]);
  ok(qb2_sync($slug, [$A2, $B1, $C, $D2]) === 1 && load_job($slug)['money']['payments'][2]['status'] === 'paid', 'the next pull marks it paid');

  // a list for another customer (an earlier wrong pick) is never used
  $write($slug, [$A2, $B1, $C, $D2], null, 'Someone Else');
  $j = load_job($slug); [$lx, $wx] = qb2_invoices($j);
  ok($wx === 'other' && !$lx && qb2_ctx($j)[3] === [] && str_contains(qb2_row_html($j, 1, 'tok', qb2_ctx($j)), 'different customer'), 'a list left from another customer is never used (no suggestions, and the Money tab says so)');
  $write($slug, [$A2, $B1, $C, $D2]);

  // two invoices with the same number and no QuickBooks id cannot be told apart: left out
  $write($slug, [['doc' => '3001', 'amount' => 5, 'balance' => 5, 'cust' => $cust], ['doc' => '3001', 'amount' => 9, 'balance' => 0, 'paid_in' => true, 'cust' => $cust], ['doc' => '3002', 'amount' => 7, 'balance' => 7, 'cust' => $cust]]);
  [$ld] = qb2_invoices(load_job($slug));
  ok(array_map('qb2_key', $ld) === ['doc:3002'], 'two invoices sharing a number (old list, no id) are left out of the list');
  $write($slug, [$A2, $B1, $C, $D2]);

  // unlink keeps the paid mark
  $j = load_job($slug); $m = qb2_unlink($j, 0); save_job($j); $j = load_job($slug);
  ok(empty($j['money']['payments'][0]['qb']) && $j['money']['payments'][0]['status'] === 'paid' && str_contains($m, 'keeps its paid or due mark'), 'unlink: the link goes, the paid mark stays');
  ok(str_contains(qb2_unlink($j, 0), 'no QuickBooks invoice linked'), 'unlink on a payment with no link says so');

  // an edit made just before the pull is kept (the pull works on the newest copy, under the lock)
  $j = load_job($slug); $j['money']['payments'][1]['due'] = 'Changed by Winston'; save_job($j);
  $B2 = inv(902, '2002', 12000, 0, true);
  ok(qb2_sync($slug, [$A2, $B2, $C, $D2]) === 1 && load_job($slug)['money']['payments'][1]['due'] === 'Changed by Winston' && load_job($slug)['money']['payments'][1]['status'] === 'paid', 'the pull keeps the newest copy of the job (an edit made just before is kept)');

  ok(qb2_on() === true, 'QB2 is on unless config.php switches it off');

  // clean up the throwaway jobs
  foreach ([$slug, $slug2] as $sl){
    foreach (glob(DATA_DIR . "/$sl/{,.}*", GLOB_BRACE) as $f) if (is_file($f)) @unlink($f);
    foreach (glob(DATA_DIR . "/$sl/files/*") as $f) @unlink($f);
    @rmdir(DATA_DIR . "/$sl/files"); @rmdir(DATA_DIR . "/$sl"); @unlink(wc_file($sl));
  }
  save_jobs_index(array_values(array_filter(jobs_index(), fn($x) => $x !== $slug && $x !== $slug2)));
}

echo "\n$pass passed, $fail failed\n", $fail ? "FAILED\n" : "PASSED\n";
exit($fail ? 1 : 0);
