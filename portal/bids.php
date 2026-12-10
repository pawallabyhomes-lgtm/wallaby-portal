<?php
// bids.php - Bid requests: bid a job out to trade partners, compare what comes back, award (pack 3.0).
// Owner and Staff (cap bid_send). Award is owner only (cap bid_award).
// v3.0: a draft always goes through the check before Send; the list, the request page, Compare and the
// email editor live in bid2_admin.php; plain words, Spanish and visit times are on the Edit screen.
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/bid_lib.php';
if (is_file(__DIR__ . '/bid_edit_lib.php')) require_once __DIR__ . '/bid_edit_lib.php';   // v2.0: edit / add partners / office-entered prices
require_once __DIR__ . '/bid2_lib.php';
require_once __DIR__ . '/bid2_admin.php';
require_admin();
require_cap('bid_send');

$csrf = csrf_token();
$flash = $_SESSION['wp_flash'] ?? ''; unset($_SESSION['wp_flash']);
$ok = function($m){ $_SESSION['wp_flash'] = $m; };
$self = 'bids.php';
$view = (string)($_GET['view'] ?? 'list');
$id = (string)($_GET['id'] ?? '');
$jobPre = (string)($_GET['job'] ?? '');

bid_run_nudges();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'){
  csrf_check();
  $act = (string)($_POST['act'] ?? '');
  // where to land afterwards: only ever a bids.php address
  $back = (string)($_POST['back'] ?? '');
  if (!preg_match('/^bids\.php\?[A-Za-z0-9=&%._-]*$/', $back)) $back = '';

  if ($act === 'template_save'){
    $trade = trim((string)($_POST['tkey'] ?? ($_POST['trade'] ?? '')));   // v1.6: price requests save their item sheet under price:<category>
    if ($trade !== ''){ bid_template_save($trade, $_POST['lines'] ?? []); $ok('Saved as the scope sheet for ' . $trade . '.'); }
    header('Location: ' . $self . '?view=new&' . http_build_query(['job' => $_POST['job'] ?? '', 'trade' => $trade])); exit;
  }

  if ($act === 'send' || $act === 'draft'){
    // v3.0: nothing is sent from the form. It is saved as a draft and opens on the check before Send.
    $job = load_job((string)($_POST['job'] ?? ''));
    if (!$job){ $ok('Pick a job first.'); header('Location: ' . $self . '?view=new'); exit; }
    if (function_exists('user_can_open_job') && !user_can_open_job($job)){ http_response_code(403); exit('This job is not yours to open.'); }
    $partners = array_values(array_filter((array)($_POST['partners'] ?? []), 'is_string'));
    [$r, $raw] = bid_create($job, $_POST, $_POST['lines'] ?? [], (array)($_POST['files'] ?? []), $partners);
    if (!$r['lines']){ $ok('The scope sheet needs at least one line.'); header('Location: ' . $self . '?view=new&job=' . rawurlencode($job['slug'])); exit; }
    $r['recipients'] = array_values(array_filter($r['recipients'], function($rc){ $P = load_partner($rc['partner']); return $P && !bid2_no_bids($P) && !(function_exists('partner_is_unapproved') && partner_is_unapproved($P)); }));   // v1.7: Unapproved never make the list
    $r['pricing'] = 'either';
    bid_log($r, 'draft', 'Saved as a draft');
    save_bid($r);
    $ok('Saved as a draft. Nothing has been sent. Check it below, then send.');
    header('Location: ' . $self . '?id=' . rawurlencode($r['id'])); exit;
  }

  if ($act === 'delete_old'){
    // v3.0: clear out everything in "Old and cancelled" in one go (to the trash, nothing emailed)
    $n = 0;
    foreach (bids_all() as $x){
      if (bid2_group($x) !== 'old' || !bid2_can_delete($x)) continue;
      if (function_exists('user_can_open_job')){ $j = load_job($x['job']); if ($j && !user_can_open_job($j)) continue; }
      if (bid2_delete($x)) $n++;
    }
    $ok($n ? 'Deleted ' . $n . ' old request' . ($n === 1 ? '' : 's') . '. They are in the trash if you ever need one back.' : 'Nothing to delete.');
    header('Location: ' . $self); exit;
  }

  $r = load_bid((string)($_POST['id'] ?? ''));
  if ($r && function_exists('user_can_open_job')){ $j = load_job($r['job']); if ($j && !user_can_open_job($j)) $r = null; }
  if ($r){
    if ($act === 'delete'){
      if (($_POST['sure'] ?? '') === 'yes' && bid2_can_delete($r) && bid2_delete($r)){ $ok('Deleted "' . $r['title'] . '". It is in the trash if you need it back.'); header('Location: ' . $self); exit; }
      $ok(bid2_can_delete($r) ? 'Nothing deleted.' : 'Close it first. Subs are still pricing this one.');
    }
    if ($act === 'send_draft' && ($r['status'] ?? '') === 'draft'){
      if (($_POST['sure'] ?? '') !== 'yes'){ $ok('Nothing sent. Press Send, then Yes, send.'); }
      elseif (bid2_check_blocks(bid2_check($r, $self))){ $ok('Nothing sent. Fix the red items on the checklist first.'); }
      else {
        // v1.7: anyone Unapproved since the draft was saved comes off before anything goes out
        $gone = [];
        foreach ($r['recipients'] as $i => $rc0) if (empty($rc0['sent']) && function_exists('partner_bid_blocked') && partner_bid_blocked($rc0['partner'] ?? '')) $gone[] = $i;
        foreach (array_reverse($gone) as $i){ bid_log($r, 'edit', 'Took ' . $r['recipients'][$i]['name'] . ' off: Unapproved'); array_splice($r['recipients'], $i, 1); }
        // a draft's tokens were never issued, so mint fresh ones now
        $raw = [];
        foreach ($r['recipients'] as $i => &$rc){ if (!empty($rc['sent'])) continue; $t = bid_token_new(); $rc['token_hash'] = bid_token_hash($t); $raw[$i] = $t; }
        unset($rc);
        $n = bid2_send($r, $raw); save_bid($r);
        $job = load_job($r['job']);
        if ($job){ log_activity($job, 'bid', 'You sent a ' . strtolower($r['trade']) . ' ' . bid_noun($r) . ' request to ' . $n . ' ' . (bid_is_price($r) ? 'supplier' : 'sub') . ($n === 1 ? '' : 's'), 'You'); save_job($job); }
        $ok('Sent to ' . $n . ' ' . (bid_is_price($r) ? 'supplier' : 'sub') . ($n === 1 ? '' : 's') . '. Their prices will show here.');
      }
    }
    if ($act === 'nudge'){
      $i = (int)($_POST['i'] ?? -1);
      if (isset($r['recipients'][$i]) && in_array($r['recipients'][$i]['status'] ?? '', ['sent', 'opened', 'late'], true)){
        bid_send_nudge($r, $i, 'nudged by ' . portal_actor_name()); save_bid($r); $ok('Reminder sent to ' . $r['recipients'][$i]['name'] . '.');
      }
    }
    if ($act === 'plug'){
      bid_set_plug($r, (string)($_POST['line'] ?? ''), (string)($_POST['amount'] ?? ''), (string)($_POST['note'] ?? ''));
      bid_log($r, 'plug', 'Plug set for a line: ' . bid_fmt0(bid_money($_POST['amount'] ?? '')));
      save_bid($r); $ok('Plug saved. Totals updated.');
    }
    if ($act === 'answer'){
      $i = (int)($_POST['i'] ?? -1); $qi = (int)($_POST['q'] ?? -1);
      $ans = trim(mb_substr((string)($_POST['answer'] ?? ''), 0, 800));
      if (isset($r['recipients'][$i]['questions'][$qi]) && $ans !== ''){
        $r['recipients'][$i]['questions'][$qi]['answer'] = $ans; $r['recipients'][$i]['questions'][$qi]['answered'] = time();
        $rc = $r['recipients'][$i]; $P = load_partner($rc['partner']);
        $brand = bid2_brand($r)['name'];
        $plain = "Hi " . ($P ? bid_partner_first($P) : 'there') . ",\n\nYou asked: " . $rc['questions'][$qi]['text'] . "\n\n" . $ans . "\n\nThanks,\n" . portal_actor_name() . "\n" . $brand;
        bid_mail($rc['email'], 'Re: your question on the ' . strtolower($r['trade']) . ' job, ' . $r['area'], nl2br(esc($plain)), $plain, ['brand' => $brand, 'sub' => 'Your question']);
        bid_log($r, 'answer', 'Answered ' . $rc['name'] . ': ' . $ans);
        save_bid($r); $ok('Answer sent to ' . $rc['name'] . '.');
      }
    }
    if ($act === 'ask_all'){
      $q = trim(mb_substr((string)($_POST['text'] ?? ''), 0, 800));
      if ($q !== ''){
        $brand = bid2_brand($r)['name'];
        $n = 0;
        foreach ($r['recipients'] as $rc){
          if (!in_array($rc['status'] ?? '', ['bid', 'opened', 'sent'], true) || empty($rc['sent'])) continue;
          if (function_exists('partner_bid_blocked') && partner_bid_blocked($rc['partner'] ?? '')) continue;   // v1.7
          $P = load_partner($rc['partner']);
          $plain = "Hi " . ($P ? bid_partner_first($P) : 'there') . ",\n\nOne question on the " . strtolower($r['trade']) . " job in " . $r['area'] . ":\n\n" . $q . "\n\nYou can reply to this email.\n\nThanks,\n" . portal_actor_name() . "\n" . $brand;
          bid_mail($rc['email'], 'Question on the ' . strtolower($r['trade']) . ' job, ' . $r['area'], nl2br(esc($plain)), $plain, ['brand' => $brand, 'sub' => 'One question']);
          $n++;
        }
        bid_log($r, 'question', 'Asked ' . $n . ' partner' . ($n === 1 ? '' : 's') . ': ' . $q);
        save_bid($r); $ok('Sent to ' . $n . ' sub' . ($n === 1 ? '' : 's') . '.');
      }
    }
    // ---- v2.0: change a request after it exists, and finalise by hand ----
    if ($act === 'edit_save' && function_exists('bid_edit_apply')){
      $job = load_job($r['job']);
      $chg = bid_edit_apply($r, $_POST, $_POST['lines'] ?? [], (array)($_POST['files'] ?? []), $job);
      if (!$r['lines'] && bid2_pricing($r) !== 'one'){ $ok('The item list needs at least one line.'); header('Location: ' . $self . '?id=' . rawurlencode($r['id']) . '&edit=1'); exit; }
      $langN = 0;
      foreach ((array)($_POST['langs'] ?? []) as $i => $l){
        $rc = $r['recipients'][(int)$i] ?? null; if (!$rc) continue;
        $P = load_partner($rc['partner']); $l = bid2_lang((string)$l);
        if ($P && bid2_partner_lang($P) !== $l){ $P['lang'] = $l; if (function_exists('partner_log')) partner_log($P, 'edit', 'Language: ' . ($l === 'es' ? 'Spanish' : 'English'), 'office', portal_actor_name()); save_partner($P); $langN++; }
      }
      // v3.0: take people off and add people in the same Save, so nothing typed above is lost
      $off = array_map('intval', (array)($_POST['remove'] ?? [])); rsort($off); $offN = [];
      foreach (array_unique($off) as $i){ [$good, $msg] = bid_remove_partner($r, $i); if ($good) $offN[] = $msg; }
      $add = array_values(array_filter((array)($_POST['add'] ?? []), fn($x) => is_string($x) && $x !== ''));
      $added = $add ? bid_add_partners($r, $add) : 0;
      $told = 0;
      if ($chg && !empty($_POST['notify'])) $told = bid_notify_change($r, implode(', ', $chg));
      save_bid($r);
      $bits = [];
      if ($chg) $bits[] = 'Changed the ' . implode(', ', array_unique($chg)) . '.';
      if ($offN) $bits[] = count($offN) . ' taken off.';
      if ($added) $bits[] = 'Added ' . $added . (($r['status'] ?? '') === 'open' ? ' and emailed them their link.' : '.');
      if ($told) $bits[] = $told . ' emailed a fresh link.';
      if ($langN) $bits[] = $langN . ' language' . ($langN === 1 ? '' : 's') . ' changed.';
      $ok($bits ? 'Saved. ' . implode(' ', $bits) : 'Nothing changed.');
      header('Location: ' . $self . '?id=' . rawurlencode($r['id']) . (!empty($_POST['stay']) ? '&edit=1' : '')); exit;
    }
    if ($act === 'add_partners' && function_exists('bid_add_partners')){
      $ids = array_values(array_filter((array)($_POST['partners'] ?? []), fn($x) => is_string($x) && $x !== ''));
      $n = bid_add_partners($r, $ids);
      save_bid($r);
      $ok($n ? 'Added ' . $n . ' partner' . ($n === 1 ? '' : 's') . (($r['status'] ?? '') === 'open' ? ' and emailed them their link.' : ' to the draft.') : 'Nobody added. Pick at least one partner with an email address.');
      header('Location: ' . $self . '?id=' . rawurlencode($r['id']) . '&edit=1'); exit;
    }
    if ($act === 'rm_partner' && function_exists('bid_remove_partner')){
      [$good, $msg] = bid_remove_partner($r, (int)($_POST['i'] ?? -1));
      if ($good) save_bid($r);
      $ok($msg);
      header('Location: ' . $self . '?id=' . rawurlencode($r['id']) . '&edit=1'); exit;
    }
    if ($act === 'enter_bid' && function_exists('bid_enter_office')){
      [$good, $msg] = bid_enter_office($r, (int)($_POST['i'] ?? -1), $_POST);
      if ($good) save_bid($r);
      $ok($msg);
    }
    if ($act === 'award'){
      require_cap('bid_award');
      [$good, $msg] = bid_award($r, (int)($_POST['i'] ?? -1), !empty($_POST['notify_others']));
      save_bid($r); $ok($msg);
    }
    if ($act === 'close'){
      bid_close($r, trim((string)($_POST['why'] ?? ''))); save_bid($r); $ok('Closed. Nobody was emailed.');
    }
    if ($act === 'reopen' && in_array($r['status'] ?? '', ['closed'], true)){
      $r['status'] = 'open'; bid_log($r, 'reopen', 'Reopened'); save_bid($r); $ok('Reopened.');
    }
    if ($act === 'redue'){
      $d = trim((string)($_POST['due'] ?? ''));
      if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)){ $r['due'] = $d; bid_log($r, 'due', 'Due date moved to ' . bid2_due($r)); save_bid($r); $ok('Due date moved. Links stay alive until ' . BID_LINK_GRACE_DAYS . ' days after it.'); }
    }
    // ---- v3.0 ----
    if ($act === 'email_save' && in_array($r['status'] ?? '', ['draft', 'open'], true)){
      $std = (string)($_POST['std'] ?? '');
      if ($std === 'load'){ unset($r['email']); bid_log($r, 'edit', 'Email back to the standard wording'); save_bid($r); $ok('Back to your standard wording.'); }
      else {
        bid2_email_from_post($r, $_POST);
        if ($std === 'save'){ bid2_std_save($r['email']); $ok('Saved. This is now your standard wording for new requests too.'); }
        else $ok('Email saved.');
        bid_log($r, 'edit', 'Changed the email text'); save_bid($r);
      }
      header('Location: ' . $self . '?id=' . rawurlencode($r['id']) . '&mail=1'); exit;
    }
    if ($act === 'pricing' && isset(BID2_PRICING[$_POST['pricing'] ?? '']) && in_array($r['status'] ?? '', ['draft', 'open'], true)){
      $r['pricing'] = (string)$_POST['pricing']; bid_log($r, 'edit', 'Subs give: ' . strtolower(BID2_PRICING[$r['pricing']])); save_bid($r); $ok('Saved: ' . BID2_PRICING[$r['pricing']] . '.');
    }
    if ($act === 'lang'){
      $i = (int)($_POST['i'] ?? -1); $l = bid2_lang((string)($_POST['lang'] ?? 'en'));
      if (isset($r['recipients'][$i])){
        $P = load_partner($r['recipients'][$i]['partner']);
        if ($P){ $P['lang'] = $l; if (function_exists('partner_log')) partner_log($P, 'edit', 'Language: ' . ($l === 'es' ? 'Spanish' : 'English'), 'office', portal_actor_name()); save_partner($P); $ok($r['recipients'][$i]['name'] . ' now gets ' . ($l === 'es' ? 'Spanish' : 'English') . '.'); }
      }
    }
    header('Location: ' . ($back !== '' ? $back : $self . '?id=' . rawurlencode($r['id']))); exit;
  }
  header('Location: ' . $self); exit;
}

$open = $id !== '' ? load_bid($id) : null;
if ($open && function_exists('user_can_open_job')){ $j = load_job($open['job']); if ($j && !user_can_open_job($j)) $open = null; }

portal_simple_head($open ? $open['title'] : 'Bid requests');
portal_nav('bids');
?>
<link rel="stylesheet" href="bid2.css?v=<?=@filemtime(__DIR__ . '/bid2.css') ?: 1?>">
<style>
main{max-width:1180px}
main.bids3,body.wp-on .wp-main > main.bids3{width:100%;max-width:1180px;min-width:0}   /* v3.0: wide tables scroll inside their box instead of pushing the page sideways */
.v1 button:not(.logout),.v1 .btn{background:var(--forest)!important;color:var(--ivory)!important}   /* v2.0: leave the nav's Log out alone */
.v1 button.ghost:not(.logout),.v1 .btn.ghost{background:transparent!important;color:var(--forest)!important;border:1px solid var(--line)}
.v1 button.danger{background:#fff!important;color:var(--red)!important;border:1px solid #dcb4ac}
.hero{display:flex;justify-content:space-between;align-items:flex-end;gap:14px;flex-wrap:wrap;margin:18px 0 12px}
.hero h1{font-family:'Cormorant Garamond',serif;font-size:30px;color:var(--forest);margin:0}
.hero .sub{color:var(--muted);font-size:14px;max-width:66ch}
.tabs a{display:inline-flex;align-items:center;gap:6px;padding:8px 14px;border-radius:999px;border:1px solid var(--line);background:#fff;text-decoration:none;color:var(--ink);font-size:14px;min-height:40px}
.tabs a.on{background:var(--forest);color:var(--ivory);border-color:var(--forest)}
.pill{display:inline-block;border-radius:999px;font-size:11px;padding:2px 8px;background:var(--sand);color:var(--muted);margin-left:6px;white-space:nowrap}
.v1 .steps{display:grid;grid-template-columns:1fr 1fr;gap:14px}
.v1 .step{background:#fff;border:1px solid var(--line);border-radius:14px;padding:14px 16px}
.v1 .step.wide{grid-column:1 / -1}
.v1 .step .k{font-size:11px;letter-spacing:.1em;text-transform:uppercase;color:var(--bronze);font-weight:600}
.v1 .step h3{margin:2px 0 8px}
@media(max-width:860px){.v1 .steps{grid-template-columns:1fr}}
.v1 input[type=text],.v1 input[type=date],.v1 input[type=number],.v1 select,.v1 textarea{width:100%;border:1px solid var(--line);border-radius:9px;padding:9px 10px;font:inherit;font-size:14px;background:var(--paper);min-height:40px}
.v1 textarea{min-height:70px}
.v1 .grid2{display:grid;grid-template-columns:1fr 1fr;gap:10px}
@media(max-width:600px){.v1 .grid2{grid-template-columns:1fr}}
.v1 .plans div{display:flex;align-items:center;gap:9px;padding:6px 0;font-size:13.5px;border-top:1px solid #f0ece2}
.v1 .plans div:first-child{border-top:0}
.v1 .plans input{width:18px;height:18px;min-height:0;margin:0}
.v1 table.scope{width:100%;min-width:640px;border-collapse:collapse;font-size:13.5px}
.v1 table.scope th{text-align:left;font-size:11px;letter-spacing:.06em;text-transform:uppercase;color:var(--muted);padding:4px 6px;border-bottom:1px solid var(--line)}
.v1 table.scope td{padding:4px 6px;vertical-align:middle}
.v1 table.scope input,.v1 table.scope select{min-height:34px;padding:5px 8px;font-size:13px}
.v1 table.scope .rm{background:transparent!important;color:var(--muted)!important;border:0;min-height:0;padding:2px 6px;font-size:16px}
.v1 .m{display:grid;grid-template-columns:auto 1fr;gap:12px;align-items:center;padding:9px 12px;border:1px solid var(--line);border-radius:10px;background:var(--paper);margin:0 0 8px}
.v1 .m input{width:18px;height:18px;min-height:0;margin:0}
.v1 .m.off{opacity:.6}
.v1 .m .why{font-size:12.5px;color:var(--muted)}
/* v1.7: approval tiers in the partner pick list */
.v1 .tgrp{border:1px solid var(--line);border-radius:10px;overflow:hidden;margin:0 0 10px;background:#fff}
.v1 .tgrp .tgh{display:flex;justify-content:space-between;gap:8px;background:var(--sand);padding:8px 12px;font-size:13px;font-weight:600}
.v1 .tgrp .tgh span:last-child{color:var(--muted);font-weight:500}
.v1 .tgrp .m{border:0;border-top:1px solid #f0ece2;border-radius:0;margin:0;background:#fff}
.v1 .tgrp .mrow{display:flex;justify-content:space-between;gap:10px;align-items:center}
.v1 .tgrp .docs{color:var(--muted);font-size:13px;white-space:nowrap}
.v1 .tg-unapproved{background:#efede8}
.v1 .tg-unapproved .tgh{background:#e4e1da;color:#6b6f64}
.v1 .tg-unapproved .m,.v1 .m.blk{background:#f2f0eb;opacity:.7;cursor:not-allowed}
.v1 .tier{display:inline-block;border-radius:999px;font-size:11px;padding:1px 8px;margin-left:4px;font-weight:500}
.v1 .tier.ok{background:#e6efe6;color:#2c6437}
.v1 .tier.na{background:#f3e3c3;color:#7a5a25}
.v1 .tier.un{background:#e6e3dd;color:#7c2d21}
.v1 .tier.un::before{content:"\26D4  "}
.v1 .sendbar{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-top:12px}
.v1 .twrap{overflow-x:auto}
.muted{color:var(--muted)}
.tn{font-variant-numeric:tabular-nums}
</style>
<main class="bids3">
<?php if ($flash !== ''){ ?><div class="flash"><?=esc($flash)?></div><?php } ?>

<?php if ($open && ($_GET['edit'] ?? '') === '1' && is_file(__DIR__ . '/bid_edit_ui.php')){ $r = $open; ?><div class="b2"><?php require __DIR__ . '/bid_edit_ui.php'; ?></div>
<?php } elseif ($open && ($_GET['mail'] ?? '') === '1'){ ?><div class="b2"><?php bid2_view_email($open, $self, $csrf); ?></div>
<?php } elseif ($open && ($_GET['cmp'] ?? '') === '1'){ ?><div class="b2"><?php bid2_view_compare($open, $self, $csrf); ?></div>
<?php } elseif ($open && ($open['status'] ?? '') === 'draft'){ ?><div class="b2"><?php bid2_view_check($open, $self, $csrf); ?></div>
<?php } elseif ($open){ ?><div class="b2"><?php bid2_view_request($open, $self, $csrf); ?></div>
<?php } elseif ($view === 'new'){ ?><div class="v1"><?php
  // v1.6: mode=price sends a price request to suppliers in a category instead of a bid-out to trades
  $mode = (($_GET['mode'] ?? '') === 'price') ? 'price' : 'bid';
  $supCats = array_values(array_filter(cat_all('supplier'), fn($c) => !empty($c['bid'])));
  $cat = trim((string)($_GET['cat'] ?? ''));
  if ($mode === 'price' && ($cat === '' || !cat_get($cat))) $cat = $supCats[0]['id'] ?? '';
  // v2.0.2: the Trade list leads with the Setup > Categories (Winston's order), then every other trade word on the cards
  [$tradeCats, $tradeOther] = bid2_trade_options();   // v3.0: Setup > Categories first, then clean trade words only
  $trades = array_values(array_unique(array_merge($tradeCats, $tradeOther)));
  $trade = $mode === 'price' ? cat_name($cat) : trim((string)($_GET['trade'] ?? ($trades[0] ?? 'Concrete / flatwork')));
  $jobs = [];
  foreach (jobs_index() as $s){ $j = load_job($s); if (!$j) continue; if (function_exists('user_can_open_job') && !user_can_open_job($j)) continue; if (($j['status'] ?? '') === 'done' || ($j['status'] ?? '') === 'archived') continue; $jobs[] = $j; }
  usort($jobs, fn($a, $b) => strcasecmp($a['name'] ?? '', $b['name'] ?? ''));
  $job = $jobPre !== '' ? load_job($jobPre) : ($jobs[0] ?? null);
  if ($job && function_exists('user_can_open_job') && !user_can_open_job($job)) $job = null;
  $lines = bid_template_get($mode === 'price' ? 'price:' . $cat : $trade);
  $files = $job ? bid_job_files($job) : [];
  $area = (string)($_GET['area'] ?? '');
  $needCoi = !empty($_GET['coi']);
  $matches = bid_match_partners($trade, $area, $needCoi, $mode, $mode === 'price' ? $cat : '');
  $defaultDue = date('Y-m-d', strtotime('+7 days'));
  $isPrice = ($mode === 'price');
?>
  <div class="hero">
    <div><div class="tabs" style="margin-bottom:10px"><a href="<?=$self?>">&larr; All bid requests</a></div>
      <h1><?=$isPrice ? 'Request prices' : 'Bid this out'?></h1>
      <div class="sub"><?=$isPrice ? 'Pick the job, list the materials, choose the supplier category, and the portal lines up every supplier in it. Each one gets their own link to price the items.' : 'Pick the job and the drawings, set the scope sheet, choose the trade, and the portal picks every partner who does that work. You tidy the list, check the email, send once. Each partner gets their own private link.'?></div>
      <div class="tabs" style="margin-top:8px"><a href="<?=$self?>?view=new<?=$jobPre !== '' ? '&job=' . rawurlencode($jobPre) : ''?>" class="<?=$isPrice ? '' : 'on'?>">Bid to trades</a><a href="<?=$self?>?view=new&mode=price<?=$jobPre !== '' ? '&job=' . rawurlencode($jobPre) : ''?>" class="<?=$isPrice ? 'on' : ''?>">Prices from suppliers</a></div></div>
  </div>

  <form method="get" id="pick" style="margin:0"><input type="hidden" name="view" value="new"><?php if ($isPrice){ ?><input type="hidden" name="mode" value="price"><?php } ?></form>
  <form method="post" id="bidform" enctype="multipart/form-data"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="act" value="draft" id="actfield"><input type="hidden" name="mode" value="<?=$mode?>"><input type="hidden" name="cat" value="<?=esc($isPrice ? $cat : '')?>">
  <div class="steps">
    <div class="step">
      <div class="k">Job</div><h3>Which job is this for?</h3>
      <label for="jobsel">Job</label>
      <select id="jobsel" name="job" form="pick" onchange="repick()">
        <?php foreach ($jobs as $j){ ?><option value="<?=esc($j['slug'])?>"<?=$job && $j['slug'] === $job['slug'] ? ' selected' : ''?>><?=esc($j['name'])?></option><?php } ?>
      </select>
      <input type="hidden" name="job" value="<?=esc($job['slug'] ?? '')?>">
      <?php // v2.0.1: the hidden trade/job fields that used to sit in the reload form are gone. The hidden JOB came
            // after the dropdown, so the server always kept the OLD job and the dropdown looked dead. Typed text now
            // survives a reload too (see repick()).
        $keepT = trim((string)($_GET['t'] ?? '')); $keepS = (string)($_GET['sc'] ?? ''); $keepW = (string)($_GET['wk'] ?? '');
        $keepD = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['dd'] ?? '')) ? (string)$_GET['dd'] : $defaultDue;
        $defTitle = $trade . ', ' . ($job['name'] ?? ''); ?>
      <label style="margin-top:10px" for="title">Title (for your list only; partners see the trade and the area)</label>
      <input type="text" id="title" name="title" value="<?=esc($keepT !== '' ? $keepT : $defTitle)?>" data-def="<?=esc($defTitle)?>" maxlength="120">
      <label style="margin-top:10px" for="scope">Scope in a sentence or two</label>
      <textarea id="scope" name="scope" maxlength="1500" placeholder="e.g. Pour and finish a 24 x 60 ft broom-finish driveway with a 4 ft flare at the road, remove existing gravel."><?=esc($keepS)?></textarea>
      <div class="grid2" style="margin-top:10px">
        <div><label for="due"><?=$isPrice ? 'Prices due by' : 'Bids due by'?></label><input type="date" id="due" name="due" value="<?=esc($keepD)?>" required></div>
        <div><label for="walk">Site walk</label><input type="text" id="walk" name="walk" value="<?=esc($keepW)?>" placeholder="e.g. Tue 15 Sep, 8 to 10 am" maxlength="120"></div>
        <div><label for="area">Area shown to bidders (suburb only, never the address)</label><input type="text" id="area" name="area" value="<?=esc($area)?>" placeholder="e.g. Brentwood" maxlength="60"></div>
      </div>
    </div>

    <div class="step">
      <div class="k">Plans</div><h3>Attach the drawings they need</h3>
      <p class="intro" style="margin:0 0 6px">Files already on the job. Nothing is ticked for you: tick only what subs need. Ticked files go out as private links that stop working <?=BID_LINK_GRACE_DAYS?> days after the due date. Internal-only sections are never offered.</p>
      <div class="plans">
        <?php if (!$files){ ?><div class="muted">No files on this job yet.</div><?php } ?>
        <?php
        // v1.4: bidders see file labels. Flag any label that carries the client's name so it can be unticked or renamed first.
        $nameWords = [];
        foreach ([(string)($job['client'] ?? ''), (string)(strpos((string)($job['name'] ?? ''), ' - ') !== false ? substr($job['name'], strpos($job['name'], ' - ') + 3) : '')] as $cn)
          foreach (preg_split('/[^A-Za-z]+/', $cn) as $w) if (strlen($w) >= 4) $nameWords[] = strtolower($w);
        foreach ($files as $i => $f){
          $flag = false; foreach ($nameWords as $w) if ($w !== '' && stripos($f['label'], $w) !== false) $flag = true;
        ?><div><input type="checkbox" name="files[]" value="<?=$i?>" id="f<?=$i?>"<?=$flag ? ' disabled title="Rename it first"' : ''?>><label for="f<?=$i?>" style="margin:0;text-transform:none;letter-spacing:0;font-size:13.5px;color:var(--ink)"><b><?=esc($f['label'])?></b> <span class="muted">in <?=esc($f['secname'])?><?=$f['size'] ? ' &middot; ' . esc(human_size($f['size'])) : ''?></span><?php if ($flag){ ?> <span style="color:var(--red);font-size:12px;font-weight:600">client's name in the file name - rename it on Documents before sharing</span><?php } ?></label></div><?php } ?>
      </div>
    </div>

    <div class="step wide">
      <div class="k"><?=$isPrice ? 'Items' : 'Scope sheet'?></div><h3><?=$isPrice ? 'What you want priced' : 'What exactly they must price'?></h3>
      <p class="intro" style="margin:0 0 8px"><?=$isPrice ? 'One line per item with the quantity and unit. Each supplier prices every line, so the totals compare. Save it as the sheet for the category and it is there next time.' : 'Subs can give one price for the whole job, or price these items one by one.'?> Write each item the way you would say it. Plain words and Spanish come on the next screen. This starts from your saved sheet for the trade; edit it for this job, or save it back as the template.</p>
      <div class="twrap"><table class="scope" id="scope-t">
        <tr><th style="width:44%">Scope line</th><th>Qty</th><th>Unit</th><th>Price as</th><th>Required</th><th>Optional extra</th><th></th></tr>
        <?php foreach ($lines as $n => $ln){ ?>
        <tr><td><input type="text" name="lines[<?=$n?>][text]" value="<?=esc($ln['text'])?>" maxlength="200"><input type="hidden" name="lines[<?=$n?>][id]" value="<?=esc($ln['id'])?>"></td>
          <td><input type="text" name="lines[<?=$n?>][qty]" value="<?=esc($ln['qty'])?>" style="width:80px" maxlength="20"></td>
          <td><input type="text" name="lines[<?=$n?>][unit]" value="<?=esc($ln['unit'])?>" style="width:70px" maxlength="12"></td>
          <td><select name="lines[<?=$n?>][price_as]"><?php foreach (BID_PRICE_AS as $k => $v){ ?><option value="<?=$k?>"<?=$ln['price_as'] === $k ? ' selected' : ''?>><?=$v?></option><?php } ?></select></td>
          <td style="text-align:center"><input type="checkbox" name="lines[<?=$n?>][required]" value="1" <?=$ln['required'] ? 'checked' : ''?> style="width:18px;min-height:0"></td>
          <td style="text-align:center"><input type="checkbox" name="lines[<?=$n?>][optional]" value="1" <?=$ln['optional'] ? 'checked' : ''?> style="width:18px;min-height:0"></td>
          <td style="white-space:nowrap"><button type="button" class="rm" title="Move up" onclick="mvLine(this,-1)">&uarr;</button><button type="button" class="rm" title="Move down" onclick="mvLine(this,1)">&darr;</button><button type="button" class="rm" title="Remove line" onclick="this.closest('tr').remove()">&times;</button></td></tr>
        <?php } ?>
      </table></div>
      <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:10px;align-items:center">
        <button type="button" class="small ghost" onclick="addLine()">+ Add a line</button>
        <button class="small ghost" onclick="document.getElementById('actfield').value='template_save'">Save as the sheet for <?=esc($trade)?></button>
        <span class="muted" style="font-size:12.5px"><?=$isPrice ? 'Always asked as well: lead time, how long the price holds, anything they cannot supply, their own quote as an attachment.' : 'Also asked, all of it optional: when they can start, what is not in their price, a photo of their quote.'?></span>
      </div>
      <input type="hidden" name="trade" value="<?=esc($trade)?>"><input type="hidden" name="tkey" value="<?=esc($isPrice ? 'price:' . $cat : $trade)?>">
    </div>

    <div class="step">
      <div class="k"><?=$isPrice ? 'Suppliers' : 'Trade'?></div><h3>Who should price it?</h3>
      <?php if ($isPrice){ ?>
      <label for="catsel">Supplier category</label>
      <select id="catsel" form="pick" name="cat" onchange="repick()">
        <?php foreach ($supCats as $c){ ?><option value="<?=esc($c['id'])?>"<?=$c['id'] === $cat ? ' selected' : ''?>><?=esc($c['name'])?></option><?php } ?>
      </select>
      <?php if (!$supCats){ ?><p class="muted">No supplier categories yet. Add one under Setup, Categories.</p><?php } ?>
      <?php } else { ?>
      <label for="tradesel">Trade</label>
      <select id="tradesel" form="pick" name="trade" onchange="repick()">
        <?php if ($tradeCats){ ?><optgroup label="Your categories"><?php foreach ($tradeCats as $t){ ?><option<?=$t === $trade ? ' selected' : ''?>><?=esc($t)?></option><?php } ?></optgroup><?php } ?>
        <?php if ($tradeOther){ ?><optgroup label="Other trade words on partner cards"><?php foreach ($tradeOther as $t){ ?><option<?=$t === $trade ? ' selected' : ''?>><?=esc($t)?></option><?php } ?></optgroup><?php } ?>
      </select>
      <?php } ?>
      <?php /* v2.0.1: hidden job field removed - it overrode the Job dropdown on every reload */ ?>
      <div class="grid2" style="margin-top:10px">
        <div><label for="areasel">Near</label><input type="text" id="areasel" form="pick" name="area" value="<?=esc($area)?>" placeholder="e.g. Franklin" onchange="repick()"></div>
        <div><label for="coisel">Paperwork</label><select id="coisel" form="pick" name="coi" onchange="repick()"><option value="">Include everyone, flag gaps</option><option value="1"<?=$needCoi ? ' selected' : ''?>>Only partners with insurance on file</option></select></div>
      </div>
      <p class="muted" style="font-size:12.5px;margin-top:8px">Only partners at Approved or Active are ticked. Not approved partners (Applied, Reviewing, Vetted) show with an amber tag and can be ticked. Unapproved partners show greyed and can never be sent a request.</p>
    </div>

    <div class="step">
      <div class="k"><?=$isPrice ? 'Suppliers' : 'Partners'?></div><h3 id="mtitle"><?=count($matches)?> <?=$isPrice ? 'supplier' : 'partner'?><?=count($matches) === 1 ? '' : 's'?> <?=$isPrice ? 'in ' . esc($trade) : 'do ' . esc(strtolower($trade))?></h3>
      <?php if (!$matches){ ?><p class="muted"><?=$isPrice ? 'No supplier in that category yet. Add one on Trade partners (Kind: Supplier) and tick the category.' : 'Nobody in Trade partners does this trade yet. Add or approve someone there, then come back.'?></p><?php } ?>
      <?php
        // v1.7: three stacked groups. Approved pre-ticked; Not approved can be ticked (amber tag); Unapproved greyed, never tickable.
        $tierGroups = ['approved' => [], 'not_approved' => [], 'unapproved' => []];
        foreach ($matches as $m) $tierGroups[$m['tier'] ?? 'approved'][] = $m;
        $tierHead = ['approved' => 'Approved', 'not_approved' => 'Not approved: can be invited', 'unapproved' => 'Unapproved: cannot be invited'];
        foreach ($tierGroups as $tg => $tlist){ if (!$tlist) continue;
          $nTick = count(array_filter($tlist, fn($m) => $m['on'] && filter_var($m['partner']['contact']['email'] ?? '', FILTER_VALIDATE_EMAIL)));
      ?>
      <div class="tgrp tg-<?=$tg?>"><div class="tgh"><span><?=esc($tierHead[$tg])?> &middot; <?=$tg === 'approved' ? $nTick . ' ticked' : count($tlist)?></span><span><?=$tg === 'unapproved' ? 'greyed out' : 'paperwork'?></span></div>
      <?php foreach ($tlist as $m){ $P = $m['partner']; $hasEmail = filter_var($P['contact']['email'] ?? '', FILTER_VALIDATE_EMAIL); $blk = !empty($m['blocked']); [$pd, $pt] = partner_docs_status($P); ?>
      <?php if ($blk){ ?>
      <div class="m off blk" title="<?=esc($m['why'])?>"><input type="checkbox" disabled aria-label="Unapproved, cannot be invited">
        <div class="mrow"><span><b><?=esc(bid_partner_label($P))?></b> <span class="tier un">Unapproved</span> <span class="why"><?=esc(partner_unapproved_reason_label($P))?></span></span><span class="docs"><?=$pt ? $pd . '/' . $pt : ''?></span></div></div>
      <?php } else { ?>
      <div class="m <?=$m['on'] && $hasEmail ? '' : 'off'?>"><input type="checkbox" name="partners[]" value="<?=esc($P['id'])?>" <?=$m['on'] && $hasEmail ? 'checked' : ''?> <?=$hasEmail ? '' : 'disabled title="No email address on file"'?> onchange="this.closest('.m').classList.toggle('off',!this.checked);countSel()">
        <div class="mrow"><div><b><?=esc(bid_partner_label($P))?></b> <span class="tier <?=$tg === 'approved' ? 'ok' : 'na'?>"><?=$tg === 'approved' ? 'Approved' : 'Not approved'?></span> <span class="muted"><?=esc($P['contact']['name'] ?? '')?></span> <a href="partners.php?id=<?=esc($P['id'])?>" class="muted" style="font-size:12px" target="_blank">profile</a><div class="why"><?=esc($m['why'])?><?=$hasEmail ? '' : ' - no email on file'?></div></div><span class="docs"><?=$pt ? $pd . '/' . $pt : ''?></span></div></div>
      <?php } } ?>
      </div>
      <?php } ?>
      <?php if ($tierGroups['unapproved']){ ?><p class="muted" style="font-size:12.5px;margin:4px 0 0">Unapproved partners are never sent a request, even if someone ticks them.</p><?php } ?>
      <?php
        // v2.0.2: everyone else in the directory, grouped by category, so any partner can be picked for any request
        $inM = array_column(array_map(fn($m) => $m['partner'], $matches), 'id');
        $others = [];
        foreach (partners_visible() as $P){
          if (in_array($P['id'], $inM, true)) continue;
          $pk = function_exists('dir_kind') ? dir_kind($P) : 'trade';
          if ($isPrice ? $pk !== 'supplier' : $pk !== 'trade') continue;
          if (in_array($P['stage'] ?? 'applied', ['declined', 'inactive'], true) || !empty($P['no_bids'])) continue;
          if (function_exists('partner_is_unapproved') && partner_is_unapproved($P)) continue;   // v1.7: shown greyed above when they match, never tickable here
          $cids = function_exists('cat_of') ? cat_of($P) : [];
          $g = $cids ? (function_exists('cat_name') ? cat_name($cids[0]) : $cids[0]) : 'No category yet';
          $others[$g][] = $P;
        }
        $order = function_exists('cat_all') ? array_map(fn($c) => $c['name'], cat_all($isPrice ? 'supplier' : 'trade')) : [];
        uksort($others, function($a, $b) use ($order){ $ia = array_search($a, $order, true); $ib = array_search($b, $order, true); $ia = $ia === false ? 999 : $ia; $ib = $ib === false ? 999 : $ib; return $ia <=> $ib ?: strcasecmp($a, $b); });
        $nOthers = array_sum(array_map('count', $others));
      ?>
      <?php if ($nOthers){ ?>
      <details style="margin-top:12px" <?=$matches ? '' : 'open'?>><summary style="cursor:pointer;color:var(--forest);font-weight:600">Everyone else in the directory (<?=$nOthers?>) - tick anyone to add them</summary>
        <input type="text" id="pfilter" placeholder="Type to filter by name or category" style="margin:8px 0" oninput="pfilter(this.value)" data-ps-url="psearch.php?set=partners" data-ps-list="#pothers">
        <div id="pothers"><?php /* PS1: the close-match search moves rows inside this box */ ?>
        <?php foreach ($others as $g => $list){ usort($list, fn($a, $b) => strcasecmp(bid_partner_label($a), bid_partner_label($b))); ?>
        <div class="pgrp" data-g="<?=esc(strtolower($g))?>" data-ps-group><div class="k" style="margin:10px 0 4px"><?=esc($g)?> <span class="pill"><?=count($list)?></span></div>
        <?php foreach ($list as $P){ $hasEmail = filter_var($P['contact']['email'] ?? '', FILTER_VALIDATE_EMAIL); $st = $P['stage'] ?? 'applied'; $ok = in_array($st, ['approved', 'active'], true); ?>
        <div class="m off prow" data-ps-key="<?=esc($P['id'])?>" data-n="<?=esc(strtolower(bid_partner_label($P) . ' ' . ($P['contact']['name'] ?? '') . ' ' . (function_exists('tl_words') ? tl_words($P['trades'] ?? []) : implode(' ', (array)($P['trades'] ?? [])))))?>"><input type="checkbox" name="partners[]" value="<?=esc($P['id'])?>" <?=$hasEmail ? '' : 'disabled title="No email address on file"'?> onchange="this.closest('.m').classList.toggle('off',!this.checked);countSel()">
          <div><b><?=esc(bid_partner_label($P))?></b> <span class="muted"><?=esc($P['contact']['name'] ?? '')?></span> <a href="partners.php?id=<?=esc($P['id'])?>" class="muted" style="font-size:12px" target="_blank">profile</a><div class="why"><?=esc(implode(', ', array_slice(function_exists('tl_show_all') ? tl_show_all($P['trades'] ?? []) : (array)($P['trades'] ?? []), 0, 3)) ?: 'no trades listed')?><?=$ok ? '' : ' - ' . esc(function_exists('partner_stage_label') ? partner_stage_label($st) : $st)?><?=$hasEmail ? '' : ' - no email on file'?></div></div></div>
        <?php } ?>
        </div>
        <?php } ?>
        </div>
      </details>
      <?php } ?>
    </div>
  </div>

  <div class="sendbar">
    <button<?=$job ? '' : ' disabled'?> onclick="document.getElementById('actfield').value='draft'">Save and check it before sending</button>
    <span class="muted" style="font-size:13px"><span id="ncount"><?=count(array_filter($matches, fn($m) => $m['on'] && filter_var($m['partner']['contact']['email'] ?? '', FILTER_VALIDATE_EMAIL)))?></span> ticked. Nothing goes out yet. Next you see the checklist, the email and the page the subs see, then you send.</span>
  </div>
  </form>
  <script src="psearch.js?v=ps1" defer></script>
  <script>
  document.getElementById('bidform').addEventListener('keydown', function(e){ if (e.key === 'Enter' && e.target.tagName === 'INPUT') e.preventDefault(); });
  function countSel(){ document.getElementById('ncount').textContent = document.querySelectorAll('input[name="partners[]"]:checked').length; }
  // v2.0.1: reload the page (job / trade / area / paperwork changed) without losing what was typed
  function repick(){
    var f = document.getElementById('pick');
    var add = function(n, v){ if (v === '' || v == null) return; var i = document.createElement('input'); i.type = 'hidden'; i.name = n; i.value = v; f.appendChild(i); };
    var t = document.getElementById('title'); if (t && t.value !== t.getAttribute('data-def')) add('t', t.value);
    var s = document.getElementById('scope'); if (s) add('sc', s.value);
    var w = document.getElementById('walk'); if (w) add('wk', w.value);
    var d = document.getElementById('due'); if (d) add('dd', d.value);
    f.submit();
  }
  function pfilter(q){ q = q.toLowerCase().trim(); document.querySelectorAll('.prow').forEach(function(r){ var g = r.closest('.pgrp'); r.style.display = (!q || r.getAttribute('data-n').indexOf(q) >= 0 || (g && g.getAttribute('data-g').indexOf(q) >= 0)) ? '' : 'none'; }); document.querySelectorAll('.pgrp').forEach(function(g){ g.style.display = [...g.querySelectorAll('.prow')].some(function(r){ return r.style.display !== 'none'; }) ? '' : 'none'; }); }
  var lineN = 1000;   // v3.0: never reuse a row number, so two new lines can never overwrite each other
  function addLine(){
    var t = document.getElementById('scope-t'), n = lineN++;
    var tr = document.createElement('tr');
    tr.innerHTML = '<td><input type="text" name="lines[' + n + '][text]" maxlength="200"></td><td><input type="text" name="lines[' + n + '][qty]" style="width:80px"></td><td><input type="text" name="lines[' + n + '][unit]" value="ea" style="width:70px"></td><td><select name="lines[' + n + '][price_as]"><option value="lump">One price</option><option value="unit">Price per unit</option><option value="yesno">Yes / no</option></select></td><td style="text-align:center"><input type="checkbox" name="lines[' + n + '][required]" value="1" checked style="width:18px;min-height:0"></td><td style="text-align:center"><input type="checkbox" name="lines[' + n + '][optional]" value="1" style="width:18px;min-height:0"></td><td style="white-space:nowrap"><button type="button" class="rm" title="Move up" onclick="mvLine(this,-1)">&uarr;</button><button type="button" class="rm" title="Move down" onclick="mvLine(this,1)">&darr;</button><button type="button" class="rm" onclick="this.closest(\'tr\').remove()">&times;</button></td>';
    t.appendChild(tr); tr.querySelector('input').focus();
  }
  function mvLine(btn, d){ var tr = btn.closest('tr'), sib = d < 0 ? tr.previousElementSibling : tr.nextElementSibling; if (!sib || !sib.querySelector('input')) return; if (d < 0) sib.before(tr); else sib.after(tr); }
  </script>
  </div>
<?php } else { ?><div class="b2"><?php bid2_view_list($self, $csrf); ?></div>
<?php } ?>
</main>
</body></html>
