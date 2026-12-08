<?php
// bid_edit_lib.php - change a bid request after it exists, and finalise one by hand (pack v2.0).
//
// Before v2.0 a request could not be edited at all once created (only the due date), and Award only
// worked for a partner who had typed a price into their link. Real life: half the prices arrive by
// phone, text or a PDF on email. So:
//   bid_edit_apply       change title / scope / site walk / area / due / scope lines / drawings
//   bid_add_partners     add partners to a draft or an open request (open = they are emailed now)
//   bid_remove_partner   take a partner off (only while they have not bid)
//   bid_enter_office     enter a partner's price for them (phone / email / text) so Award works
//   bid_notify_change    tell everyone still in that the request changed, with fresh links
// Nothing here touches quote_lib or the job's money. Awarding still goes through bid_award().

if (!defined('BID_EDIT_LIB')){
  define('BID_EDIT_LIB', true);

  define('BID_OFFICE_HOW', ['phone' => 'By phone', 'email' => 'By email', 'text' => 'By text', 'paper' => 'On paper / in person']);   // define(), not const: const inside an if is a parse error

  /** Apply edits from the edit form. Returns a plain-English list of what changed (empty = nothing). */
  function bid_edit_apply(&$r, array $in, array $lines, array $fileIdx, $job){
    if (!in_array($r['status'] ?? '', ['draft', 'open'], true)) return [];
    $chg = [];
    $set = function($k, $v, $label) use (&$r, &$chg){ if ((string)($r[$k] ?? '') !== (string)$v){ $r[$k] = $v; $chg[] = $label; } };
    $set('title', trim(mb_substr((string)($in['title'] ?? ''), 0, 120)) ?: ($r['trade'] . ', ' . $r['job_name']), 'title');
    $set('scope', trim(mb_substr((string)($in['scope'] ?? ''), 0, 1500)), 'scope');
    $set('walk', trim(mb_substr((string)($in['walk'] ?? ''), 0, 120)), 'site walk');
    $set('area', trim(mb_substr((string)($in['area'] ?? ''), 0, 60)) ?: 'Middle TN', 'area');
    $due = trim((string)($in['due'] ?? ''));
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $due)) $set('due', $due, 'due date');
    // scope lines keep their ids, so prices already in stay attached to the right line
    $new = bid_clean_lines($lines);
    if (json_encode($new) !== json_encode($r['lines'] ?? [])){ $r['lines'] = $new; $chg[] = 'scope sheet'; }
    // drawings: re-read from the job so nothing internal can be attached
    if ($job){
      $all = bid_job_files($job); $files = [];
      foreach ($fileIdx as $i){ $i = (int)$i; if (isset($all[$i])) $files[] = $all[$i]; }
      $key = fn($f) => ($f['sec'] ?? '') . '|' . ($f['file'] ?? '');
      if (array_map($key, $files) !== array_map($key, $r['files'] ?? [])){ $r['files'] = $files; $chg[] = 'drawings'; }
    }
    if (function_exists('bid2_edit_apply')) $chg = array_merge($chg, bid2_edit_apply($r, $in));   // v3.0: plain words, Spanish, visit times, pricing
    if ($chg) bid_log($r, 'edit', 'Changed the ' . implode(', ', $chg));
    return $chg;
  }

  /** Which job-file rows are on the request now (indexes into bid_job_files($job)). */
  function bid_edit_file_idx($r, $job){
    $on = [];
    $have = [];
    foreach (($r['files'] ?? []) as $f) $have[($f['sec'] ?? '') . '|' . ($f['file'] ?? '')] = true;
    foreach (bid_job_files($job) as $i => $f) if (isset($have[($f['sec'] ?? '') . '|' . ($f['file'] ?? '')])) $on[] = $i;
    return $on;
  }

  /** Add partners. Drafts just line them up; open requests email them straight away. Returns how many were added. */
  function bid_add_partners(&$r, array $partnerIds){
    if (!in_array($r['status'] ?? '', ['draft', 'open'], true)) return 0;
    $already = array_column($r['recipients'] ?? [], 'partner');
    $raw = []; $n = 0;
    foreach (array_unique(array_map('strval', $partnerIds)) as $pid){
      if (in_array($pid, $already, true)) continue;
      $P = load_partner($pid); if (!$P || !partner_can_see($P)) continue;
      if (!empty($P['no_bids'])) continue;   // v3.0: never the office's own card
      if (function_exists('partner_is_unapproved') && partner_is_unapproved($P)) continue;   // v1.7: never an Unapproved partner
      $pk = function_exists('dir_kind') ? dir_kind($P) : 'trade';
      if (bid_is_price($r) ? $pk !== 'supplier' : $pk !== 'trade') continue;   // trades get bid-outs, suppliers get price requests, professionals neither
      $email = trim((string)($P['contact']['email'] ?? ''));
      if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) continue;
      $t = bid_token_new();
      $r['recipients'][] = ['partner' => $pid, 'name' => bid_partner_label($P), 'email' => $email, 'token_hash' => bid_token_hash($t),
                            'status' => 'sent', 'sent' => 0, 'opened' => 0, 'views' => [], 'nudges' => [], 'bid' => null, 'history' => [],
                            'declined_reason' => '', 'questions' => []];
      $raw[count($r['recipients']) - 1] = $t;
      $n++;
    }
    if (!$n) return 0;
    if (($r['status'] ?? '') === 'open'){
      $st = $r['status'];
      bid_send($r, $raw);            // only emails recipients that carry a raw token and have never been sent
      $r['status'] = $st;
    } else {
      bid_log($r, 'edit', 'Added ' . $n . ' partner' . ($n === 1 ? '' : 's') . ' to the draft');
    }
    return $n;
  }

  /** Take one partner off. Refused once they have bid, or once the request is awarded. */
  function bid_remove_partner(&$r, $i){
    if (($r['status'] ?? '') === 'awarded') return [false, 'This request is awarded. Reopen it first.'];
    $rc = $r['recipients'][$i] ?? null;
    if (!$rc) return [false, 'No such partner on this request.'];
    if (($rc['status'] ?? '') === 'bid') return [false, $rc['name'] . ' has already sent a price. Award someone else or close the request instead.'];
    array_splice($r['recipients'], $i, 1);
    bid_log($r, 'edit', 'Took ' . $rc['name'] . ' off the request');
    return [true, $rc['name'] . ' taken off. Their link no longer works.'];
  }

  /**
   * The office enters a partner's price for them. Every scope line is marked In (the partner priced
   * the job as a whole); the total, start, how long it holds and their exclusions are what you type.
   */
  function bid_enter_office(&$r, $i, array $in){
    if (($r['status'] ?? '') === 'awarded') return [false, 'This request is already awarded.'];
    if (!isset($r['recipients'][$i])) return [false, 'No such partner on this request.'];
    $rc = &$r['recipients'][$i];
    $total = bid_money($in['total'] ?? '');
    if ($total === null || $total <= 0){ unset($rc); return [false, 'Type the total they gave you.']; }
    $how = (string)($in['how'] ?? 'phone'); if (!isset(BID_OFFICE_HOW[$how])) $how = 'phone';
    $bid = ['mode' => 'one', 'lines' => [], 'materials' => bid_money($in['materials'] ?? ''), 'labour' => bid_money($in['labour'] ?? ''), 'equipment' => bid_money($in['equipment'] ?? ''),
            'total' => round($total, 2), 'lines_sum' => 0.0,
            'start' => trim(mb_substr((string)($in['start'] ?? ''), 0, 60)), 'valid_until' => trim(mb_substr((string)($in['valid_until'] ?? ''), 0, 40)),
            'exclusions' => trim(mb_substr((string)($in['exclusions'] ?? ''), 0, 2000)), 'attachments' => $rc['bid']['attachments'] ?? [],
            'submitted' => time(), 'ip' => '', 'revision' => 1 + count($rc['history'] ?? []),
            'office' => ['by' => function_exists('portal_actor_name') ? portal_actor_name() : 'Office', 'how' => $how, 'ts' => time(),
                         'note' => trim(mb_substr((string)($in['note'] ?? ''), 0, 300))]];
    foreach (($r['lines'] ?? []) as $ln) $bid['lines'][$ln['id']] = ['status' => 'in', 'price' => null, 'amount' => null, 'yes' => ($ln['price_as'] === 'yesno' ? true : null), 'note' => ''];
    if (!empty($rc['bid'])) $rc['history'][] = $rc['bid'];
    $rc['bid'] = $bid;
    $rc['status'] = 'bid';
    $rc['replied'] = time();
    if (empty($rc['sent'])) $rc['sent'] = time();   // a draft recipient who priced it before anything went out
    $name = $rc['name'];
    unset($rc);
    if (($r['status'] ?? '') === 'draft') $r['status'] = 'open';
    bid_log($r, 'bid', $name . '\'s price of ' . bid_fmt0($total) . ' entered by ' . $bid['office']['by'] . ' (' . strtolower(BID_OFFICE_HOW[$how]) . ')');
    return [true, 'Saved ' . $name . '\'s price of ' . bid_fmt0($total) . '. You can award it now.'];
  }

  /** Email everyone still in that the request changed. Fresh links (the old ones stop working). Returns how many were emailed. */
  function bid_notify_change(&$r, $what = ''){
    if (($r['status'] ?? '') !== 'open') return 0;
    $job = load_job($r['job']); $brand = $job ? (job_brand($job)['name'] ?? 'Wallaby Homes') : 'Wallaby Homes';
    $who = function_exists('portal_actor_name') ? portal_actor_name() : 'Winston';
    $n = 0;
    foreach ($r['recipients'] as $i => &$rc){
      if (!in_array($rc['status'] ?? '', ['sent', 'opened', 'bid', 'late'], true)) continue;
      if (!empty($rc['bid']['office'])) continue;   // they never used the link; the office is talking to them directly
      if (function_exists('partner_bid_blocked') && partner_bid_blocked($rc['partner'] ?? '')) continue;   // v1.7
      $P = load_partner($rc['partner']); $first = $P ? bid_partner_first($P) : 'there';
      $t = bid_token_new(); $rc['token_hash'] = bid_token_hash($t);
      $hasBid = (($rc['status'] ?? '') === 'bid');
      $plain = "Hi $first,\n\nWe have updated the " . strtolower($r['trade']) . ' ' . bid_noun($r) . " request for " . $r['area'] . ($what !== '' ? ' (' . $what . ')' : '') . ". "
             . ($hasBid ? "Your price is still on file; please open the link, check the changes, and re-send your price if anything moves." : "Please open the link below to see the current drawings and scope sheet.")
             . "\n\n" . ucfirst(bid_noun($r)) . "s are due " . bid_due_label($r) . ".\n\nThanks,\n$who\n$brand\n\n" . bid_link($t) . "\n";
      $ok = bid_mail($rc['email'], 'Updated: ' . $r['trade'] . ' ' . bid_noun($r) . ' request, ' . $r['area'], nl2br(esc($plain)), $plain,
                     ['brand' => $brand, 'cta' => [bid_link($t), 'Open the ' . bid_noun($r) . ' request'], 'sub' => ucfirst(bid_noun($r)) . ' request updated']);
      $rc['nudges'][] = ['ts' => time(), 'why' => 'request changed', 'ok' => (bool)$ok];
      $n++;
    }
    unset($rc);
    bid_log($r, 'edit', 'Told ' . $n . ' partner' . ($n === 1 ? '' : 's') . ' about the change');
    return $n;
  }
}
