<?php
// trades.php - the owner's side of a trade (TRADES pack): the trade opened, the contract editor, award-and-send in one
// go, countersign, sign off, punch list, payments, the subcontract template, and the private files (signed PDF, done
// photos, waivers). Owner and Staff (cap bid_send); award, countersign, sign-off and the template are owner only (bid_award).
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/trades_ui.php';
require_admin();
require_cap('bid_send');
tr_load_contract_libs();   // TR1.3: the job page loads the contract code; this page has to load it itself

$csrf = csrf_token();
$flash = $_SESSION['wp_flash'] ?? ''; unset($_SESSION['wp_flash']);
$ok = function($m){ $_SESSION['wp_flash'] = $m; };
$slug = (string)($_GET['job'] ?? $_POST['job'] ?? '');
$tid = (string)($_GET['t'] ?? $_POST['t'] ?? '');
$view = (string)($_GET['v'] ?? '');
$job = ($slug !== '' && valid_slug($slug)) ? load_job($slug) : null;
if ($job && function_exists('user_can_open_job') && !user_can_open_job($job)){ http_response_code(403); exit(!empty($job['archived']) ? 'This job is archived. Only an owner login can open it or bring it back.' : 'This job is not yours to open.'); }   // ARC1
$t = ($job && tr_valid_id($tid)) ? trade_get($job, $tid) : null;
$back = $job ? 'admin.php?job=' . rawurlencode($job['slug']) . '&tab=subs' : 'admin.php';
$here = $job ? 'trades.php?job=' . rawurlencode($job['slug']) . ($t ? '&t=' . rawurlencode($t['id']) : '') : 'trades.php';
trades_run_nudges();

/* ---------------------------------------------------------------- private files */
if ($job && $t && isset($_GET['dl'])){
  $dir = tr_private_dir($job['slug'], $t['id']); $f = basename((string)$_GET['dl']);
  if ($f === '' || !is_file($dir . '/' . $f)){ http_response_code(404); exit('Not here.'); }
  $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
  $mime = ['pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'heic' => 'image/heic'][$ext] ?? 'application/octet-stream';
  header('Content-Type: ' . $mime); header('Content-Length: ' . filesize($dir . '/' . $f)); header('Content-Disposition: ' . ($ext === 'pdf' ? 'inline' : 'inline') . '; filename="' . $f . '"'); header('X-Content-Type-Options: nosniff');
  readfile($dir . '/' . $f); exit;
}

/* ---------------------------------------------------------------- actions */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'){
  csrf_check();
  $act = (string)($_POST['act'] ?? '');
  $owner = tr_owner_ok();
  if ($act === 'template_save' && $owner){
    $tpl = trades_template_load(); $secs = [];
    foreach (($_POST['sec'] ?? []) as $i => $s){ if (!is_array($s)) continue; $id = preg_replace('/[^a-z0-9_-]/', '', strtolower((string)($s['id'] ?? ''))) ?: 's' . $i; $title = tr_clean($s['title'] ?? '', 80); $body = tr_clean($s['body'] ?? '', 6000); if ($title === '' && $body === '') continue; $secs[] = ['id' => $id, 'title' => $title, 'body' => $body]; }
    if ($secs){ $tpl['sections'] = $secs; $tpl['version'] = date('Y-m-d'); trades_template_save($tpl); $ok('Template saved. New contracts use it; contracts already drafted keep their wording until you press Rebuild on them.'); }
    header('Location: trades.php?v=template'); exit;
  }
  if ($act === 'manual_create' && $job && tr_staff_ok()){
    $nt = trades_create_manual($job, (string)($_POST['trade'] ?? ''), (string)($_POST['partner'] ?? ''), $_POST['price'] ?? '', $_POST['start'] ?? '', $_POST['end'] ?? '', (string)($_POST['scope'] ?? ''));
    if (!$nt){ $ok('That partner is marked Unapproved on Trade partners, so they cannot be given work. Lift the block there first (Owner), or pick someone else.'); header('Location: trades.php?job=' . rawurlencode($job['slug']) . '&v=manual'); exit; }   // TR1.3
    log_activity($job, 'trade', 'You added ' . $nt['partner_name'] . ' for ' . strtolower($nt['trade']) . ' at ' . tr_fmt0($nt['price']), 'You');
    save_job($job); $ok('Added. Read the contract and send it.');
    header('Location: trades.php?job=' . rawurlencode($job['slug']) . '&t=' . rawurlencode($nt['id']) . '&v=contract'); exit;
  }
  if ($act === 'award_send' && $job && $owner && function_exists('bid_award')){
    $r = load_bid((string)($_POST['bid'] ?? '')); $i = (int)($_POST['i'] ?? -1);
    if ($r && ($r['job'] ?? '') === $job['slug'] && function_exists('partner_bid_blocked') && partner_bid_blocked($r['recipients'][$i]['partner'] ?? '')){ $ok(($r['recipients'][$i]['name'] ?? 'That sub') . ' is marked Unapproved on Trade partners. Nothing was awarded. Lift the block there first (Owner), or award someone else.'); header('Location: bids.php?id=' . rawurlencode($r['id'])); exit; }   // TR1.3
    if ($r && ($r['job'] ?? '') === $job['slug']){
      [$good, $msg] = bid_award($r, $i, !empty($_POST['notify_others']));
      if ($good){ save_bid($r); $job = load_job($job['slug']); $nt = trade_find_by_bid($job, $r['id']); if (!$nt) $nt = trades_on_award($r, $i, $job); $job = load_job($job['slug']); $nt = trade_find_by_bid($job, $r['id']);
        if ($nt && !empty($_POST['send_now'])){ [$g2, $m2] = trades_send($job, $nt); trade_put($job, $nt); save_job($job); $msg .= ' ' . $m2; }
        $ok($msg); header('Location: trades.php?job=' . rawurlencode($job['slug']) . ($nt ? '&t=' . rawurlencode($nt['id']) : '')); exit; }
      $ok($msg);
    } else $ok('That bid request was not found.');
    header('Location: ' . $back); exit;
  }
  if ($act === 'from_award' && $job){   // TR1.4: a bid awarded before Subcontracts was on gets its contract now; nothing is sent
    if (!$owner){ $ok('Making a contract from an award is the owner\'s button.'); header('Location: ' . $back); exit; }
    $r = function_exists('load_bid') ? load_bid((string)($_POST['bid'] ?? '')) : null;
    if (!$r || ($r['job'] ?? '') !== $job['slug']){ $ok('That bid request was not found.'); header('Location: ' . $back); exit; }
    [$nt, $msg] = trades_from_old_award($job, $r); $ok($msg);
    if ($nt){ $job = load_job($job['slug']); log_activity($job, 'trade', 'You made the ' . strtolower($nt['trade']) . ' subcontract for ' . $nt['partner_name'] . ' from their bid (' . tr_fmt0($nt['price']) . ')', 'You'); save_job($job);
      header('Location: trades.php?job=' . rawurlencode($job['slug']) . '&t=' . rawurlencode($nt['id'])); exit; }
    header('Location: ' . $back); exit;
  }
  if ($job && $t){
    $go = $here;
    switch ($act){
      case 'scope_save': [$g, $m] = trades_update_scope($job, $t, $_POST); $ok($m); $go = $here . '&v=contract'; break;
      case 'scope_reload': [$g, $m] = trades_scope_reload($job, $t); $ok($m); $go = $here . '&v=contract'; break;   // TR1.4
      case 'terms_save': [$g, $m] = trades_update_terms($job, $t, (string)($_POST['sid'] ?? ''), (string)($_POST['body'] ?? '')); $ok($m); $go = $here . '&v=contract&s=' . rawurlencode((string)($_POST['sid'] ?? '')); break;
      case 'terms_reset': [$g, $m] = trades_update_terms($job, $t, (string)($_POST['sid'] ?? ''), ''); $ok($m); $go = $here . '&v=contract&s=' . rawurlencode((string)($_POST['sid'] ?? '')); break;
      case 'pay_save': [$g, $m] = trades_update_pay($job, $t, $_POST); $ok($m); $go = $here . '&v=contract&s=pay'; break;
      case 'attach_add': if (!tr_staff_ok()) break; [$g, $m] = trades_attach_add($job, $t, $_FILES['file'] ?? [], (string)($_POST['label'] ?? ''), (string)($_POST['note'] ?? '')); $ok($m); $go = $here . '#attach'; break;
      case 'attach_remove': if (!tr_staff_ok()) break; [$g, $m] = trades_attach_remove($job, $t, (string)($_POST['aid'] ?? '')); $ok($m); $go = $here . '#attach'; break;
      case 'client_save': [$g, $m] = trades_update_client($job, $t, $_POST); $ok($m); break;
      case 'rebuild': trades_build_contract($job, $t); $ok('Contract rebuilt from the current template and scope.'); $go = $here . '&v=contract'; break;
      case 'send': if (!tr_staff_ok()) break; [$g, $m] = trades_send($job, $t); $ok($m); break;
      case 'withdraw': if (!$owner) break; [$g, $m] = trades_withdraw($job, $t); $ok($m); break;
      case 'countersign': if (!$owner) break; [$g, $m] = trades_fwf_sign($job, $t, (string)($_POST['sig'] ?? '')); $ok($m); break;
      case 'make_pdf': if (!$owner) break; $p = trades_pdf_write($job, $t); if ($p['ok']){ $t['contract']['pdf'] = $p['file']; $t['contract']['pdf_sha'] = $p['sha256']; trades_file_into_documents($job, $t, $p['path']); $ok('Signed PDF made.'); } else $ok('Still no PDF: ' . $p['error']); break;
      case 'signoff': if (!$owner) break; [$g, $m] = trades_sign_off($job, $t); $ok($m); break;
      case 'punch': if (!tr_staff_ok()) break; [$g, $m] = trades_punch($job, $t, preg_split('/\r?\n/', (string)($_POST['items'] ?? ''))); $ok($m); break;
      case 'paid': if (!$owner) break; [$g, $m] = trades_mark_paid($job, $t, $_POST['amount'] ?? '', (string)($_POST['date'] ?? ''), 'hand'); $ok($m); break;
      case 'refresh_qb': trades_recalc_paid($job, $t); $ok('QuickBooks figures refreshed: ' . tr_fmt0($t['paid_qb'] ?? 0) . ' matched to ' . $t['vendor'] . '.'); break;
      case 'nudge': if ($t['stage'] === 'contract_sent' && !empty($t['last_link'])){ $first = tr_hi($t); trades_mail($t['email'], 'Still to sign: ' . $t['trade'] . ', ' . ($job['name'] ?? ''), "Hi $first,\n\nA reminder that your subcontract for the " . strtolower($t['trade']) . " work is waiting for your signature:\n" . $t['last_link'] . "\n\nThanks,\n" . tr_actor(), $t['last_link'], 'Read and sign'); trade_log($t, 'nudge', 'Reminder sent by hand'); $ok('Reminder sent.'); } break;
      case 'dates': $t['start'] = tr_ymd($_POST['start'] ?? ''); $t['end'] = tr_ymd($_POST['end'] ?? ''); trade_log($t, 'dates', 'Dates on site: ' . (tr_range($t['start'], $t['end']) ?: 'cleared')); trades_sched_sync($job, $t); $ok('Dates saved and on the Schedule.'); break;
    }
    trade_put($job, $t); save_job($job);
    header('Location: ' . $go); exit;
  }
  header('Location: ' . $back); exit;
}

/* ---------------------------------------------------------------- pages */
if (!$t && $job && !in_array($view, ['award', 'manual', 'fromaward'], true)){ header('Location: ' . $back); exit; }   // a job with no trade picked: its Trades tab is the place
if ($job && $view === 'award' && function_exists('load_bid')){   // TR1.4: an awarded bid goes to its subcontract, or to making one
  $r0 = load_bid((string)($_GET['bid'] ?? ''));
  if ($r0 && ($r0['job'] ?? '') === $job['slug'] && ($r0['status'] ?? '') === 'awarded'){
    $t0 = trade_find_by_bid($job, (string)$r0['id']);
    header('Location: trades.php?job=' . rawurlencode($job['slug']) . ($t0 ? '&t=' . rawurlencode($t0['id']) : '&v=fromaward&bid=' . rawurlencode((string)$r0['id']))); exit;
  }
}
$title = $t ? $t['partner_name'] . ' · ' . $t['trade'] : ($view === 'template' ? 'Subcontract template' : ($view === 'award' ? 'Award and send' : ($view === 'fromaward' ? 'Make the subcontract' : 'Subcontracts')));
portal_simple_head($title);
portal_nav('subcontracts');   // TR1.1: the rail puts trades.php under Trades (rail.js patch) and lights this link
echo trades_css();
?>
<style>main{max-width:1180px}</style>
<main class="tr">
<?php if ($flash) echo '<div class="flash">' . esc($flash) . '</div>'; ?>

<?php /* ===================== every subcontract, every job (the Trades section page) ===================== */
if (!$job && $view !== 'template'){
  $all = []; $owedAll = 0.0;
  foreach (jobs_index() as $js){ $J = load_job($js); if (!$J || !empty($J['archived'])) continue; foreach (trades_all($J) as $tt){ [$sen, $who] = trades_sentence($J, $tt); $all[] = ['job' => $J, 't' => $tt, 'big' => trades_big($tt), 'sentence' => $sen, 'who' => $who]; if ($tt['stage'] !== 'paid') $owedAll += trades_owed($tt); } }
  $rank = ['you' => 0, 'sub' => 1, 'ok' => 2]; usort($all, fn($a, $b) => [$rank[$a['who']] ?? 3, $a['big'] === 4 && $a['t']['stage'] === 'paid' ? 1 : 0, -(int)$a['t']['updated']] <=> [$rank[$b['who']] ?? 3, $b['big'] === 4 && $b['t']['stage'] === 'paid' ? 1 : 0, -(int)$b['t']['updated']]);
  $olds = [];   // TR1.4: bids awarded before Subcontracts was on, with no contract yet
  if (function_exists('bids_all')) foreach (bids_all() as $rb){ if (($rb['status'] ?? '') !== 'awarded' || empty($rb['job']) || !valid_slug((string)$rb['job'])) continue; $J = load_job((string)$rb['job']); if (!$J || !empty($J['archived'])) continue; $oi = trades_old_award($J, $rb); if ($oi !== null) $olds[] = ['job' => $J, 'r' => $rb, 'rc' => $rb['recipients'][$oi]]; }
  $you = count(array_filter($all, fn($r) => $r['who'] === 'you')) + count($olds); $open = count(array_filter($all, fn($r) => $r['t']['stage'] !== 'paid')); ?>
  <div class="top"><div><h2>Subcontracts</h2><div class="sub"><?=$open?> open across your jobs<?=$owedAll > 0 ? ', ' . tr_fmt0($owedAll) . ' still to pay' : ''?><?=$you ? '. <b>' . $you . ' need' . ($you === 1 ? 's' : '') . ' you.</b>' : '. Nothing needs you.'?> A subcontract starts when you award a bid on a job, or from a job&rsquo;s Trades tab.</div></div><div style="display:flex;gap:8px;flex-wrap:wrap"><a class="btn plain" href="bids.php">Bid requests</a><?php if (tr_owner_ok()){ ?><a class="btn plain" href="trades.php?v=template">Subcontract template</a><?php } ?></div></div>
  <?php if ($olds){ ?><div class="lbl b">Awarded before Subcontracts was on &middot; <?=count($olds)?></div>
  <div class="card" style="padding:0;margin-bottom:14px">
    <?php foreach ($olds as $o){ $u = 'trades.php?job=' . rawurlencode($o['job']['slug']) . '&v=fromaward&bid=' . rawurlencode((string)$o['r']['id']); ?>
    <a class="row" href="<?=tr_h($u)?>" style="display:grid;grid-template-columns:minmax(0,1.2fr) minmax(0,2fr) 120px;gap:12px;align-items:center;padding:12px 16px;border-bottom:1px solid var(--line);text-decoration:none;color:inherit">
      <div><div style="font-weight:500"><?=tr_h($o['rc']['name'])?> <span style="color:var(--muted);font-weight:400">· <?=tr_h($o['r']['trade'])?></span></div><small style="color:var(--muted)"><?=tr_h($o['job']['name'] ?? $o['job']['slug'])?></small></div>
      <div class="sent" style="font-size:14px;margin:0">Awarded<?=!empty($o['r']['awarded_ts']) ? ' ' . tr_h(tr_nice(date('Y-m-d', (int)$o['r']['awarded_ts']))) : ''?>, no contract yet. Make it from their bid.</div>
      <div style="text-align:right"><div style="font-weight:500"><?=tr_fmt0((float)($o['r']['awarded_amount'] ?? 0))?></div><span class="btn" style="margin-top:4px;height:32px">Make it</span></div>
    </a>
    <?php } ?>
  </div>
  <?php } ?>
  <?php if (!$all){ ?><?php if (!$olds){ ?><div class="card">No subcontracts yet. Award a bid on a job and the first one drafts itself.</div><?php } ?><?php } else { ?>
  <div class="card" style="padding:0">
    <?php $lastJob = ''; foreach ($all as $r){ $t2 = $r['t']; $J = $r['job']; $u = 'trades.php?job=' . rawurlencode($J['slug']) . '&t=' . rawurlencode($t2['id']); ?>
    <a class="row" href="<?=tr_h($u)?>" style="display:grid;grid-template-columns:minmax(0,1.2fr) minmax(0,2fr) 120px;gap:12px;align-items:center;padding:12px 16px;border-bottom:1px solid var(--line);text-decoration:none;color:inherit">
      <div><div style="font-weight:500"><?=tr_h($t2['partner_name'])?> <span style="color:var(--muted);font-weight:400">· <?=tr_h($t2['trade'])?></span></div><small style="color:var(--muted)"><?=tr_h($J['name'] ?? $J['slug'])?><?=$t2['start'] ? ' · ' . tr_h(tr_range($t2['start'], $t2['end'])) : ''?></small></div>
      <div class="sent <?=$r['who'] === 'you' ? '' : ($r['who'] === 'sub' ? 'sub' : 'ok')?>" style="font-size:14px;margin:0"><?=tr_h($r['sentence'])?></div>
      <div style="text-align:right"><div style="font-weight:500"><?=tr_fmt0($t2['price'])?></div><?=trades_bar_html($r['big'], $t2['stage'] === 'paid', $t2['stage'] === 'paid')?></div>
    </a>
    <?php } ?>
  </div>
  <?php } ?>

<?php /* ===================== the subcontract template (Setup) ===================== */
} elseif ($view === 'template'){ $tpl = trades_template_load(); ?>
  <div class="top"><div><h2>Subcontract template</h2><div class="sub">The standard terms every new subcontract starts from. {{PAY_DAYS}}, {{NON_SOLICIT_MONTHS}}, {{SUB_LEGAL_NAME}}, {{JOB_ADDRESS}}, {{PRICE}}, {{WINDOW}} and {{TRADE}} fill themselves in. Exhibits A and B come from each trade.</div></div><a class="btn plain" href="today.php">Back</a></div>
  <?php if (!tr_owner_ok()){ ?><div class="card">Owner only.</div><?php } else { ?>
  <form method="post"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="act" value="template_save">
  <?php foreach ($tpl['sections'] as $i => $s){ ?>
  <div class="card" style="margin-bottom:10px"><input type="hidden" name="sec[<?=$i?>][id]" value="<?=tr_h($s['id'])?>"><label class="fl">Section <?=$i + 1?> title</label><input type="text" name="sec[<?=$i?>][title]" value="<?=tr_h($s['title'])?>"><label class="fl">Wording</label><textarea name="sec[<?=$i?>][body]" style="min-height:120px"><?=tr_h($s['body'])?></textarea></div>
  <?php } ?>
  <div class="card" style="margin-bottom:10px;border-style:dashed"><label class="fl">New section title (leave empty to add nothing)</label><input type="text" name="sec[new][title]"><label class="fl">Wording</label><textarea name="sec[new][body]"></textarea></div>
  <div style="display:flex;gap:10px;justify-content:flex-end"><button class="btn big">Save the template</button></div>
  <p class="sub" style="margin-top:10px">Research behind these terms, and what Tennessee law will not let a subcontract do, is in the project notes (SUBCONTRACT-FLOW-AND-TERMS). Have a Tennessee construction attorney read the template once before the first live use.</p>
  </form>
  <?php } ?>
<?php } elseif (!$job){ ?>
  <div class="card">Open a job first, then its Trades tab.</div>

<?php /* ===================== award and send, one go ===================== */
} elseif ($view === 'award'){
  $r = function_exists('load_bid') ? load_bid((string)($_GET['bid'] ?? '')) : null; $i = (int)($_GET['i'] ?? -1); $rc = $r['recipients'][$i] ?? null;
  if (!$r || !$rc || ($r['job'] ?? '') !== $job['slug'] || ($rc['status'] ?? '') !== 'bid'){ ?><div class="card">That bid is not open to award. <a href="<?=tr_h($back)?>">Back to Trades</a></div><?php } else {
    $probe = trade_blank(); $probe['trade'] = (string)$r['trade']; $probe['partner'] = (string)($rc['partner'] ?? ''); $probe['partner_name'] = (string)$rc['name']; $probe['price'] = round((float)($rc['bid']['total'] ?? 0), 2);
    $probe['scope'] = trades_scope_from_bid($r, $rc); $probe['pay'] = ['mode' => 'end', 'days' => TRADES_PAY_DAYS, 'draws' => [['label' => 'end', 'amount' => $probe['price']]]];
    $probe['allowance'] = trades_allowance_guess($job, $probe); $probe['start'] = tr_ymd($rc['bid']['start'] ?? '');
    $checks = trades_checks($job, $probe); $all = !in_array(false, array_column($checks, 1), true);
    $others = []; foreach ($r['recipients'] as $k => $o) if ($k !== $i && in_array($o['status'] ?? '', ['bid', 'opened', 'sent'], true)) $others[] = $o['name'];
    $bids = []; foreach ($r['recipients'] as $o) if (($o['status'] ?? '') === 'bid') $bids[] = (float)$o['bid']['total']; sort($bids);
    $email = (string)($rc['email'] ?? '');
  ?>
  <div class="top"><div><div class="lbl" style="margin:0 0 4px"><?=tr_h($r['trade'])?> &middot; <?=tr_h($job['name'])?></div><h2>Give it to <?=tr_h($rc['name'])?>?</h2><div class="sub"><?=tr_fmt0($probe['price'])?><?=count($bids) > 1 ? ' &middot; ' . ($probe['price'] <= $bids[0] + 0.5 ? 'the lowest' : 'not the lowest') . ' of ' . count($bids) . ' bids' : ''?><?=$probe['allowance'] !== null ? ' &middot; ' . tr_fmt0(abs($probe['allowance'] - $probe['price'])) . ($probe['price'] <= $probe['allowance'] ? ' under' : ' over') . ' what the quote set aside' : ''?></div></div><a class="btn plain" href="bids.php?id=<?=rawurlencode($r['id'])?>">Back to the bids</a></div>
  <div class="ed" style="grid-template-columns:1fr 380px">
    <div>
      <div class="checks">
      <?php foreach ($checks as $c){ ?><div class="ck<?=$c[1] ? '' : ' no'?>"><i><?=$c[1] ? '&#10003;' : '!'?></i><div><?=tr_h($c[2])?></div></div><?php } ?>
      </div>
      <div class="card" style="background:#f6f2ea"><div class="lbl" style="margin:0 0 6px">When you press the green button</div>
        <div>1. <?=tr_h($rc['name'])?> gets an email with their link and reads and signs on their phone<?=$email === '' ? ' <b style="color:var(--red)">(they have no email on file: add one on Trade partners first)</b>' : ''?>.</div>
        <?php if ($others){ ?><div>2. <?=tr_h(implode(', ', $others))?> get<?=count($others) === 1 ? 's' : ''?> a polite "not this time" email (untick below to skip).</div><?php } ?>
        <div><?=$others ? 3 : 2?>. You get an email when they sign, and countersign with one tap.</div>
        <div><?=$others ? 4 : 3?>. The dates go on the Schedule and the homeowner's page as "Being booked", then "Booked" once both have signed.</div>
      </div>
      <?php if (!$all){ ?><div class="warn">One of the checks did not pass, so the contract will be drafted but not sent. You read and fix it in the editor, then send.</div><?php } ?>
    </div>
    <div class="card">
      <div class="lbl" style="margin:0 0 8px">Scope from their bid, <?=count(array_filter($probe['scope'], fn($l) => !empty($l['in'])))?> lines</div>
      <ul class="sc"><?php foreach ($probe['scope'] as $l){ if (empty($l['in'])) continue; ?><li><?=tr_h($l['title'])?><?=$l['price'] !== null ? ' &middot; ' . tr_fmt0($l['price']) : ''?></li><?php } ?></ul>
      <?php $alts = array_filter($probe['scope'], fn($l) => !empty($l['alt']) && empty($l['in'])); if ($alts){ ?><div class="sub" style="margin-top:6px">Alternates left out: <?=tr_h(implode('; ', array_map(fn($l) => $l['title'], $alts)))?></div><?php } ?>
      <div class="kv t" style="margin-top:8px"><span>Subcontract price</span><b style="color:var(--ink)"><?=tr_fmt0($probe['price'])?></b></div>
      <form method="post" style="margin-top:14px"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="act" value="award_send"><input type="hidden" name="job" value="<?=tr_h($job['slug'])?>"><input type="hidden" name="bid" value="<?=tr_h($r['id'])?>"><input type="hidden" name="i" value="<?=$i?>">
        <?php if ($others){ ?><label style="display:flex;gap:8px;align-items:center;font-size:14px;margin-bottom:10px"><input type="checkbox" name="notify_others" value="1" checked style="width:18px;height:18px">Tell <?=tr_h(implode(' and ', $others))?> they did not get it</label><?php } ?>
        <?php if (!tr_owner_ok()){ ?><div class="warn">Awarding is the owner's button.</div><?php } elseif ($all && $email !== ''){ ?>
        <input type="hidden" name="send_now" value="1"><button class="btn big" style="width:100%">Award and send the contract</button>
        <?php } else { ?><button class="btn big" style="width:100%">Award, then fix</button><?php } ?>
      </form>
      <div class="sub" style="margin-top:10px"><a href="bids.php?id=<?=rawurlencode($r['id'])?>">I want to look at the bids again</a></div>
    </div>
  </div>
  <?php } ?>

<?php /* ===================== TR1.4: make the subcontract for a bid awarded before Subcontracts was on ===================== */
} elseif ($view === 'fromaward'){
  $r = function_exists('load_bid') ? load_bid((string)($_GET['bid'] ?? '')) : null;
  $done = ($r && ($r['job'] ?? '') === $job['slug']) ? trade_find_by_bid($job, (string)$r['id']) : null;
  $i = ($r && !$done) ? trades_old_award($job, $r) : null; $rc = $i !== null ? $r['recipients'][$i] : null;
  if ($done){ ?><div class="card">This bid already has its subcontract. <a href="trades.php?job=<?=rawurlencode($job['slug'])?>&amp;t=<?=rawurlencode($done['id'])?>">Open it</a></div><?php }
  elseif (!$rc){ ?><div class="card">That bid request has no award waiting for a contract. <a href="<?=tr_h($back)?>">Back to Trades</a></div><?php }
  else {
    $probe = trade_blank(); $probe['trade'] = (string)$r['trade']; $probe['partner'] = (string)($rc['partner'] ?? ''); $probe['partner_name'] = (string)$rc['name']; $probe['email'] = (string)($rc['email'] ?? '');
    $probe['price'] = round((float)($r['awarded_amount'] ?? ($rc['bid']['total'] ?? 0)), 2);
    $probe['scope'] = trades_scope_from_bid($r, $rc); $probe['pay'] = ['mode' => 'end', 'days' => TRADES_PAY_DAYS, 'draws' => [['label' => 'end', 'amount' => $probe['price']]]];
    $probe['allowance'] = trades_allowance_guess($job, $probe); $probe['start'] = tr_ymd($rc['bid']['start'] ?? '');
    $checks = trades_checks($job, $probe); $blocked = tr_partner_blocked($probe);
    $when = !empty($r['awarded_ts']) ? tr_nice(date('Y-m-d', (int)$r['awarded_ts']), true) : '';
    $nIn = count(array_filter($probe['scope'], fn($l) => !empty($l['in'])));
  ?>
  <div class="top"><div><div class="lbl" style="margin:0 0 4px"><?=tr_h($r['trade'])?> &middot; <?=tr_h($job['name'])?></div><h2>Make the subcontract for <?=tr_h($rc['name'])?></h2><div class="sub"><?=tr_fmt0($probe['price'])?> &middot; awarded<?=$when !== '' ? ' ' . tr_h($when) : ''?>, before Subcontracts was on, so no contract was made then.</div></div>
    <div style="display:flex;gap:8px;flex-wrap:wrap"><a class="btn plain" href="bids.php?id=<?=rawurlencode($r['id'])?>">View bid request</a><a class="btn plain" href="<?=tr_h($back)?>">Back to Trades</a></div></div>
  <div class="ed" style="grid-template-columns:1fr 380px">
    <div>
      <div class="checks">
      <?php foreach ($checks as $c){ ?><div class="ck<?=$c[1] ? '' : ' no'?>"><i><?=$c[1] ? '&#10003;' : '!'?></i><div><?=tr_h($c[2])?></div></div><?php } ?>
      </div>
      <div class="card" style="background:#f6f2ea"><div class="lbl" style="margin:0 0 6px">When you press the button</div>
        <div>1. The contract is drafted from <?=tr_h($rc['name'])?>'s bid: <?=$nIn?> scope line<?=$nIn === 1 ? '' : 's'?>, <?=tr_fmt0($probe['price'])?>, paid when the work is done.</div>
        <div>2. Nothing is sent. No email goes to <?=tr_h($rc['name'])?> or the other subs, and the price is not added to the job a second time.</div>
        <div>3. You read the draft, attach any drawings, then press Send. From there it is the same as any other subcontract.</div>
      </div>
      <?php if ($blocked){ ?><div class="warn"><?=tr_h(tr_blocked_msg($probe))?></div><?php } ?>
    </div>
    <div class="card">
      <div class="lbl" style="margin:0 0 8px">Scope from their bid, <?=$nIn?> line<?=$nIn === 1 ? '' : 's'?></div>
      <ul class="sc"><?php foreach ($probe['scope'] as $l){ if (empty($l['in'])) continue; ?><li><?=tr_h($l['title'])?><?=$l['price'] !== null ? ' &middot; ' . tr_fmt0($l['price']) : ''?></li><?php } ?></ul>
      <?php $alts = array_filter($probe['scope'], fn($l) => !empty($l['alt']) && empty($l['in'])); if ($alts){ ?><div class="sub" style="margin-top:6px">Alternates left out: <?=tr_h(implode('; ', array_map(fn($l) => $l['title'], $alts)))?></div><?php } ?>
      <div class="kv t" style="margin-top:8px"><span>Subcontract price</span><b style="color:var(--ink)"><?=tr_fmt0($probe['price'])?></b></div>
      <?php if (!tr_owner_ok()){ ?><div class="warn">Making a contract from an award is the owner's button.</div><?php } elseif (!$blocked){ ?>
      <form method="post" style="margin-top:14px"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="act" value="from_award"><input type="hidden" name="job" value="<?=tr_h($job['slug'])?>"><input type="hidden" name="bid" value="<?=tr_h($r['id'])?>">
        <button class="btn big" style="width:100%">Make the contract</button></form>
      <div class="sub" style="margin-top:10px">Nothing is sent until you press Send on the draft.</div>
      <?php } ?>
    </div>
  </div>
  <?php } ?>

<?php /* ===================== add a sub without a bid ===================== */
} elseif ($view === 'manual'){ $parts = function_exists('partners_visible') ? partners_visible() : []; ?>
  <div class="top"><div><h2>Add a sub without a bid</h2><div class="sub">For a crew you already use at a known price. The contract is drafted the same way; you read it and send.</div></div><a class="btn plain" href="<?=tr_h($back)?>">Back</a></div>
  <form method="post" class="card" style="max-width:720px"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="act" value="manual_create"><input type="hidden" name="job" value="<?=tr_h($job['slug'])?>">
    <label class="fl">Trade</label><input type="text" name="trade" required placeholder="Crane set">
    <label class="fl">Trade partner</label><select name="partner" required><option value="">Pick one</option><?php foreach ($parts as $P){ if (in_array($P['stage'] ?? '', ['declined', 'inactive'], true) || (function_exists('partner_is_unapproved') && partner_is_unapproved($P))) continue; ?><option value="<?=tr_h($P['id'])?>"><?=tr_h(($P['company'] ?? '') ?: ($P['contact']['name'] ?? $P['id']))?><?=!empty($P['trades']) ? ' · ' . tr_h(implode(', ', array_slice((function_exists('tl_show_all') ? tl_show_all($P['trades']) : (array)($P['trades'])), 0, 3))) : ''?></option><?php } ?></select>
    <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:10px"><div><label class="fl">Price</label><input type="text" name="price" required placeholder="3200"></div><div><label class="fl">On site from</label><input type="date" name="start"></div><div><label class="fl">To</label><input type="date" name="end"></div></div>
    <label class="fl">What they are doing (one scope line; add more in the editor)</label><textarea name="scope" placeholder="Set the pool shell with a 100 ton crane, one day, including road plates and the lift plan."></textarea>
    <div style="display:flex;justify-content:flex-end;margin-top:12px"><button class="btn big">Add and draft the contract</button></div>
  </form>

<?php } elseif (!$t){ ?>
  <div class="card">That trade was not found. <a href="<?=tr_h($back)?>">Back to Trades</a></div>

<?php /* ===================== countersign ===================== */
} elseif ($view === 'sign'){ $hasSaved = function_exists('cx4_mysig_has') && cx4_mysig_has(); ?>
  <div class="top"><div><div class="lbl" style="margin:0 0 4px"><?=tr_h($t['trade'])?> &middot; <?=tr_h($job['name'])?></div><h2>Sign for FWF Construction LLC</h2><div class="sub"><?=tr_h($t['partner_name'])?> signed <?=tr_h(!empty($t['contract']['sub_signed']['ts']) ? date('M j, g:i A', (int)$t['contract']['sub_signed']['ts']) : '')?> as <?=tr_h(($t['contract']['sub_signed']['name'] ?? '') . ', ' . ($t['contract']['sub_signed']['title'] ?? ''))?>. Your signature makes it final and books the dates.</div></div><a class="btn plain" href="<?=tr_h($here)?>">Back</a></div>
  <?php if ($t['stage'] !== 'sub_signed'){ ?><div class="card">This contract is not waiting for your signature.</div><?php } elseif (!tr_owner_ok()){ ?><div class="card">Countersigning is the owner's button.</div><?php } else { ?>
  <div class="ed" style="grid-template-columns:1fr 360px">
    <div class="card" style="max-height:70vh;overflow:auto"><style><?=trades_contract_css()?></style><?=trades_contract_html($job, $t)?></div>
    <div class="card">
      <form method="post" id="csf"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="act" value="countersign"><input type="hidden" name="job" value="<?=tr_h($job['slug'])?>"><input type="hidden" name="t" value="<?=tr_h($t['id'])?>"><input type="hidden" name="sig" id="sigdata" value="">
        <?php if ($hasSaved){ ?><div class="lbl" style="margin:0 0 6px">Your saved contract signature</div><img src="<?=tr_h(cx4_datauri(cx4_mysig_path()))?>" alt="" style="max-height:60px;display:block;margin-bottom:10px"><button class="btn big" style="width:100%">Sign with my saved signature</button><div class="sub" style="margin:10px 0">or draw it below</div><?php } else { ?><div class="sub" style="margin-bottom:8px">Draw your signature</div><?php } ?>
        <canvas class="sigpad" id="sigpad" width="320" height="120" style="width:100%"></canvas>
        <div style="display:flex;gap:8px;margin-top:8px"><button type="button" class="btn plain" onclick="trClear()">Clear</button><button type="button" class="btn" style="flex:1" onclick="trSubmit()">Sign the drawn signature</button></div>
      </form>
      <div class="sub" style="margin-top:12px">After this: the signed PDF goes under Documents (Subcontracts folder), <?=tr_h($t['partner_name'])?> gets it by email, they join the Team tab and their dates go on the Schedule.</div>
    </div>
  </div>
  <script>
  (function(){var c=document.getElementById('sigpad'),x=c.getContext('2d'),d=false,has=false;x.lineWidth=2.2;x.lineCap='round';x.strokeStyle='#1b2a22';
  function p(e){var r=c.getBoundingClientRect(),s=c.width/r.width,t=e.touches?e.touches[0]:e;return[(t.clientX-r.left)*s,(t.clientY-r.top)*s];}
  function st(e){d=true;has=true;var q=p(e);x.beginPath();x.moveTo(q[0],q[1]);e.preventDefault();}function mv(e){if(!d)return;var q=p(e);x.lineTo(q[0],q[1]);x.stroke();e.preventDefault();}function en(){d=false;}
  c.addEventListener('mousedown',st);c.addEventListener('mousemove',mv);window.addEventListener('mouseup',en);c.addEventListener('touchstart',st,{passive:false});c.addEventListener('touchmove',mv,{passive:false});c.addEventListener('touchend',en);
  window.trClear=function(){x.clearRect(0,0,c.width,c.height);has=false;};window.trSubmit=function(){if(!has){alert('Draw your signature first.');return;}document.getElementById('sigdata').value=c.toDataURL('image/png');document.getElementById('csf').submit();};})();
  </script>
  <?php } ?>

<?php /* ===================== the contract editor ===================== */
} elseif ($view === 'contract'){
  $secs = trades_sections($job, $t); $sid = (string)($_GET['s'] ?? 'scope'); $locked = !in_array($t['stage'], ['awarded', 'contract_draft'], true);
  $checks = trades_checks($job, $t); $sum = trades_scope_total($t); $qb = trades_qb_paid($job, $t); $wide = $sid === 'scope' ? ' xa-wide' : '';   // TR1.4
?>
  <div class="top"><div><div class="lbl" style="margin:0 0 4px"><?=tr_h($job['name'])?> &middot; <?=tr_h($t['trade'])?></div><h2>Subcontract with <?=tr_h($t['partner_name'])?> &middot; draft <?=(int)($t['contract']['version'] ?? 1)?></h2><?php if ($locked){ ?><div class="sub">Sent <?=tr_h(!empty($t['contract']['sent']) ? date('M j', (int)$t['contract']['sent']) : '')?>. Locked while it is out for signature<?=$t['stage'] === 'contract_sent' ? '; take it back to edit' : ''?>.</div><?php } ?></div>
    <div style="display:flex;gap:8px;flex-wrap:wrap"><a class="btn plain" href="<?=tr_h($here)?>">Back to the trade</a><?php $bidHref = trades_bid_href($t); if ($bidHref !== ''){ ?><a class="btn plain" href="<?=tr_h($bidHref)?>" target="_blank" rel="noopener" title="Opens in a new tab, so nothing here is lost">View bid request</a><?php } ?><a class="btn plain" href="<?=tr_h($here)?>&v=preview" target="_blank" rel="noopener">Preview as the sub sees it</a>
    <?php if (!$locked){ ?><form method="post" class="inl"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="act" value="send"><input type="hidden" name="job" value="<?=tr_h($job['slug'])?>"><input type="hidden" name="t" value="<?=tr_h($t['id'])?>"><button class="btn"<?=abs($sum - (float)$t['price']) > 0.5 ? ' disabled title="Lines and price do not agree"' : ''?>>Send to <?=tr_h(tr_who($t))?></button></form><?php } elseif ($t['stage'] === 'contract_sent' && tr_owner_ok()){ ?><form method="post" class="inl"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="act" value="withdraw"><input type="hidden" name="job" value="<?=tr_h($job['slug'])?>"><input type="hidden" name="t" value="<?=tr_h($t['id'])?>"><button class="btn plain" onclick="return confirm('Take the contract back? Their link stops working.')">Take it back to edit</button></form><?php } ?></div></div>
  <div class="ed<?=$wide?>">
    <div class="card seclist" style="padding:12px">
      <div class="lbl" style="margin:0 0 6px">This job only</div>
      <a class="<?=$sid === 'scope' ? 'on' : ''?>" href="<?=tr_h($here)?>&v=contract&s=scope">Exhibit A &middot; Scope of works <small><?=abs($sum - (float)$t['price']) > 0.5 ? '<span style="color:var(--red)">check</span>' : 'ready'?></small></a>
      <a class="<?=$sid === 'pay' ? 'on' : ''?>" href="<?=tr_h($here)?>&v=contract&s=pay">Exhibit B &middot; Price and payment <small><?=($t['pay']['mode'] ?? 'end') === 'end' ? 'at the end' : count($t['pay']['draws']) . ' draws'?></small></a>
      <a href="<?=tr_h($here)?>#attach">Exhibit C &middot; Attachments <small><?php $na = count(array_filter(trades_attachments($t), fn($a) => empty($a['after_send']))); echo $na ? $na . ' in' : 'none'; ?></small></a>
      <a class="<?=$sid === 'dates' ? 'on' : ''?>" href="<?=tr_h($here)?>&v=contract&s=dates">Dates on site <small><?=tr_h(tr_range($t['start'], $t['end']) ?: 'not set')?></small></a>
      <div class="lbl">Standard terms &middot; every subcontract</div>
      <?php foreach ($secs as $n => $s){ ?><a class="<?=$sid === $s['id'] ? 'on' : ''?>" href="<?=tr_h($here)?>&v=contract&s=<?=tr_h($s['id'])?>"><?=$n + 1?> <?=tr_h($s['title'])?> <?=$s['edited'] ? '<small><span class="chip b">edited</span></small>' : ''?></a><?php } ?>
      <div class="sub" style="padding:10px;border-top:1px solid var(--line);margin-top:8px">Edits here change this contract only. For every future subcontract: <a href="trades.php?v=template" style="display:inline;padding:0;background:none">Setup &rsaquo; Subcontract template</a>.</div>
    </div>

    <div>
    <?php if ($sid === 'scope'){ ?>
      <div class="top" style="margin-bottom:10px"><div><h2 style="font-size:24px">Exhibit A &middot; Scope of works</h2><div class="sub"><?=$bidHref !== '' ? 'Built from <a href="' . tr_h($bidHref) . '" target="_blank" rel="noopener">the bid</a>.' : ($t['bid'] ? 'Built from the bid.' : 'Typed in when the sub was added.')?> Read every line as if you were on site. Untick a line to leave it out; tick an alternate to include it.<?php $atts = trades_attachments($t); if ($atts){ echo ' Point at a drawing by its number: '; echo implode(', ', array_map(fn($a) => '<b>Attachment ' . (int)$a['n'] . '</b> (' . tr_h($a['label']) . ')', $atts)); echo '.'; } else { echo ' Need to show them where the work goes? <a href="' . tr_h($here) . '#attach">Attach a marked-up drawing</a> and say "per Attachment 1" in the line.'; } ?></div></div></div>
      <?php $doc = function($k, $l, $isNew = false) use ($locked){   /* TR1.4: one written point per line; click it to change it */
        $isAlt = !empty($l['alt']); $pts = trades_scope_points($l['included']); $pr = $l['price'] !== null && abs((float)$l['price']) >= 0.005 ? tr_fmt0($l['price']) : 'included';
        $cls = 'xa-li' . (empty($l['in']) ? ' out' : '') . ($isAlt ? ' alt' : '') . ($isNew ? ' new' : '');
        $h = '<li class="' . $cls . '" data-k="' . tr_h($k) . '"' . ($isAlt ? ' data-alt="1"' : '') . '>';
        $face = '<span class="xa-c">' . tr_h($l['code']) . '</span><span class="xa-b"><span class="xa-t">' . tr_h($l['title'] !== '' ? $l['title'] : 'New line: say what they do') . '</span>'
          . '<ul class="xa-sub">' . implode('', array_map(fn($p) => '<li>' . tr_h($p) . '</li>', $pts)) . '</ul>'
          . '<span class="xa-x"' . ($l['excluded'] === '' ? ' hidden' : '') . '>Not included: <span>' . tr_h($l['excluded']) . '</span></span>'
          . '<span class="xa-tag"' . (!$isAlt && !empty($l['in']) ? ' hidden' : '') . '>' . ($isAlt ? 'Alternate' . (empty($l['in']) ? ', not in the contract' : ', in the contract') : 'Left out of the contract') . '</span>'
          . (!empty($l['edited']) && ($l['bid_text'] ?? '') !== '' && $l['bid_text'] !== $l['title'] ? '<span class="xa-flag">Changed from the bid. They priced: &ldquo;' . tr_h($l['bid_text']) . '&rdquo;</span>' : '')
          . '</span><span class="xa-p"><span class="xa-amt">' . tr_h($pr) . '</span>' . ($locked ? '' : '<span class="xa-pen">Edit</span>') . '</span>';
        if ($locked) return $h . '<div class="xa-face">' . $face . '</div></li>';
        $h .= '<details' . ($isNew ? ' open' : '') . '><summary class="xa-face" title="Click to change this line">' . $face . '</summary><div class="xa-ed">';
        $h .= '<label class="fl">Wording in the contract</label><textarea class="xa-grow" data-f="title" name="sc[' . tr_h($k) . '][title]" rows="2" placeholder="What they do, in plain words. For example: Slope the new pad so water runs to the left, per Attachment 1.">' . tr_h($l['title']) . '</textarea>';
        $h .= '<label class="fl">Details under it, one per line (optional)</label><textarea class="xa-grow" data-f="included" name="sc[' . tr_h($k) . '][included]" rows="2" placeholder="Each line here shows as a point under this one">' . tr_h($l['included']) . '</textarea>';
        $h .= '<div class="xa-row"><div><label class="fl">Not included (optional)</label><input type="text" data-f="excluded" name="sc[' . tr_h($k) . '][excluded]" value="' . tr_h($l['excluded']) . '" placeholder="Optional"></div>';
        $h .= '<div><label class="fl">Price for this line</label><input type="text" data-f="price" inputmode="decimal" name="sc[' . tr_h($k) . '][price]" value="' . ($l['price'] !== null ? tr_h(number_format((float)$l['price'], 2, '.', '')) : '') . '" placeholder="blank = included" style="text-align:right">' . (!empty($l['from']) && !$isNew ? '<div class="sub" style="font-size:12px">their bid: ' . tr_h($l['price'] !== null ? tr_fmt0($l['price']) : 'no price') . '</div>' : '') . '</div></div>';
        $h .= '<div class="xa-row2"><label><input type="checkbox" data-f="in" name="sc[' . tr_h($k) . '][in]" value="1"' . (!empty($l['in']) ? ' checked' : '') . '> ' . ($isAlt ? 'Include this alternate in the contract' : 'In the contract') . '</label><button type="button" class="btn plain xa-del">Delete this line</button></div>';
        return $h . '</div></details></li>';
      }; ?>
      <form method="post" id="xaf" class="xa"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="act" value="scope_save"><input type="hidden" name="job" value="<?=tr_h($job['slug'])?>"><input type="hidden" name="t" value="<?=tr_h($t['id'])?>">
      <div class="xa-doc">
        <div class="xa-lead">The subcontractor will do the following work at <?=tr_h(trades_merge_fields($job, $t)['JOB_ADDRESS'])?><?=trades_attachments($t) ? ', per the attachments in Exhibit C' : ''?>:<?=!$locked ? '<span class="sub" style="display:block;margin-top:2px">Click any line to change its wording, price or details.</span>' : ''?></div>
        <ol class="xa-list" id="xalist"><?php foreach ($t['scope'] as $k => $l) echo $doc($k, $l); ?></ol>
        <?php if (!$locked){ ?><button type="button" class="xa-add" id="xaadd" data-next="<?=count($t['scope'])?>">+ Add a line</button><?php } ?>
        <?php $exAll = []; foreach ($t['scope'] as $l){ if (empty($l['in'])){ if (empty($l['alt'])) $exAll[] = $l['title']; continue; } foreach (trades_scope_points(str_replace(';', "\n", (string)$l['excluded'])) as $p) $exAll[] = $p; } if ($exAll){ ?><div class="xa-not"><b>Not part of this subcontract:</b> <?=tr_h(implode('; ', array_unique($exAll)))?></div><?php } ?>
      </div>
      <?php if (!$locked){ ?><template id="xatpl"><?=$doc('__K__', ['code' => 'A', 'title' => '', 'included' => '', 'excluded' => '', 'price' => null, 'bid_text' => '', 'from' => '', 'edited' => true, 'alt' => false, 'in' => true], true)?></template><?php } ?>
      <div class="xa-bar"><div>Lines in the contract add up to <b id="xasum" style="font-weight:500"><?=tr_fmt0($sum)?></b><span id="xadirty" class="xa-dirty" hidden> &middot; not saved yet</span></div><div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><span>Subcontract price</span><input type="text" name="price" id="xaprice" value="<?=tr_h(number_format((float)$t['price'], 2, '.', ''))?>" style="width:120px;text-align:right;font-weight:500"<?=$locked ? ' readonly' : ''?>><?php if (!$locked){ ?><button class="btn">Save the scope</button><?php } ?></div></div>
      <div class="warn" id="xawarn"<?=abs($sum - (float)$t['price']) > 0.5 ? '' : ' hidden'?>>The lines and the price do not agree. Fix one of them; Send stays off until they do.</div>
      </form>
      <?php if (!$locked && trades_bid_href($t) !== ''){ ?><form method="post" style="margin-top:14px"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="act" value="scope_reload"><input type="hidden" name="job" value="<?=tr_h($job['slug'])?>"><input type="hidden" name="t" value="<?=tr_h($t['id'])?>">
        <details class="xa-rl"><summary>Start the lines again from their bid</summary><div class="sub" style="margin:6px 0 8px">Puts back every line exactly as they priced it, full wording. Your changes to the lines are lost; the price and the rest of the contract stay.</div><button class="btn plain">Yes, reload the lines from the bid</button></details></form><?php } ?>
      <?php if (!$locked){ ?><script>
      (function(){var f=document.getElementById('xaf'),list=document.getElementById('xalist'),add=document.getElementById('xaadd'),tpl=document.getElementById('xatpl'),dirty=false;
      function money(v){v=String(v||'').replace(/[$,\s]/g,'');return v===''||isNaN(+v)?null:+v;}
      function fmt0(n){return (n<0?'-':'')+'$'+Math.round(Math.abs(n)).toLocaleString('en-US');}
      function grow(t){t.style.height='auto';t.style.height=(t.scrollHeight+2)+'px';}
      function esc(s){var d=document.createElement('div');d.textContent=s;return d.innerHTML;}
      function points(s){return String(s||'').split(/\r?\n/).map(function(p){return p.replace(/^\s*([-*•]|\d+[.)])\s+/,'').trim();}).filter(Boolean);}
      function mark(){dirty=true;document.getElementById('xadirty').hidden=false;}
      function codes(){var n=0;list.querySelectorAll('li.xa-li').forEach(function(li){if(li.hidden)return;n++;li.querySelector('.xa-c').textContent='A'+n;});}
      function total(){var s=0;list.querySelectorAll('li.xa-li').forEach(function(li){if(li.hidden)return;var c=li.querySelector('[data-f=in]'),p=li.querySelector('[data-f=price]');if(c&&c.checked&&p){var m=money(p.value);if(m!==null)s+=m;}});
        document.getElementById('xasum').textContent=fmt0(s);var pr=money(document.getElementById('xaprice').value);document.getElementById('xawarn').hidden=!(pr!==null&&Math.abs(s-pr)>0.5);}
      function face(li){var g=function(f){var e=li.querySelector('[data-f='+f+']');return e?e:null;};
        var t=g('title').value.trim();li.querySelector('.xa-t').textContent=t||'New line: say what they do';
        li.querySelector('.xa-sub').innerHTML=points(g('included').value).map(function(p){return '<li>'+esc(p)+'</li>';}).join('');
        var x=li.querySelector('.xa-x'),ex=g('excluded').value.trim();x.hidden=!ex;x.querySelector('span').textContent=ex;
        var m=money(g('price').value);li.querySelector('.xa-amt').textContent=m!==null&&Math.abs(m)>=0.005?fmt0(m):'included';
        var on=g('in').checked,tg=li.querySelector('.xa-tag');li.classList.toggle('out',!on);
        if(li.dataset.alt){tg.textContent='Alternate, '+(on?'in':'not in')+' the contract';tg.hidden=false;}else{tg.textContent='Left out of the contract';tg.hidden=on;}}
      function wire(li){li.querySelectorAll('textarea.xa-grow').forEach(function(t){grow(t);});
        li.querySelector('details').addEventListener('toggle',function(){li.querySelectorAll('textarea.xa-grow').forEach(grow);});
        li.querySelector('.xa-del').addEventListener('click',function(){var tt=li.querySelector('[data-f=title]');
          if(li.classList.contains('new')){li.remove();}else{if(!confirm('Delete this line from the contract? It goes when you save.'))return;tt.value='';li.hidden=true;}
          mark();codes();total();});}
      list.querySelectorAll('li.xa-li').forEach(wire);
      f.addEventListener('input',function(e){var li=e.target.closest('li.xa-li');if(e.target.classList.contains('xa-grow'))grow(e.target);if(li)face(li);mark();total();});
      f.addEventListener('change',function(e){var li=e.target.closest('li.xa-li');if(li)face(li);mark();total();});
      add.addEventListener('click',function(){var k=+add.dataset.next;add.dataset.next=k+1;
        var box=document.createElement('div');box.innerHTML=tpl.innerHTML.replace(/__K__/g,String(k));var li=box.firstElementChild;list.appendChild(li);wire(li);codes();mark();
        var ta=li.querySelector('[data-f=title]');ta.focus();li.scrollIntoView({block:'center',behavior:'smooth'});});
      f.addEventListener('submit',function(){dirty=false;});
      window.addEventListener('beforeunload',function(e){if(dirty){e.preventDefault();e.returnValue='';}});
      })();
      </script><?php } ?>

    <?php } elseif ($sid === 'pay'){ $mode = $t['pay']['mode'] ?? 'end'; ?>
      <div class="top" style="margin-bottom:10px"><div><h2 style="font-size:24px">Exhibit B &middot; Price and payment</h2><div class="sub">Your default is one payment at the end. Split it only if you agree to a materials deposit with this sub.</div></div></div>
      <form method="post" class="card"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="act" value="pay_save"><input type="hidden" name="job" value="<?=tr_h($job['slug'])?>"><input type="hidden" name="t" value="<?=tr_h($t['id'])?>">
        <label style="display:flex;gap:8px;align-items:center;margin-bottom:8px"><input type="radio" name="mode" value="end"<?=$mode === 'end' ? ' checked' : ''?><?=$locked ? ' disabled' : ''?>> One payment of <b style="font-weight:500"><?=tr_fmt0($t['price'])?></b> at the end: after your sign-off and their final lien waiver</label>
        <label style="display:flex;gap:8px;align-items:center;margin-bottom:8px"><input type="radio" name="mode" value="split"<?=$mode === 'split' ? ' checked' : ''?><?=$locked ? ' disabled' : ''?>> Split into draws (each against a lien waiver; the last one on sign-off)</label>
        <div style="display:grid;grid-template-columns:1fr 140px;gap:10px;margin:8px 0">
        <?php $dr = $mode === 'split' ? $t['pay']['draws'] : [['label' => 'Materials deposit, on signing', 'amount' => ''], ['label' => 'Work complete, Wallaby sign-off, final lien waiver in', 'amount' => '']]; foreach (array_pad($dr, 3, ['label' => '', 'amount' => '']) as $k => $d){ ?>
          <input type="text" name="dr[<?=$k?>][label]" value="<?=tr_h($d['label'])?>" placeholder="Draw <?=$k + 1?>: when it is due"<?=$locked ? ' readonly' : ''?>><input type="text" name="dr[<?=$k?>][amount]" value="<?=$d['amount'] !== '' && $d['amount'] !== null ? tr_h(number_format((float)$d['amount'], 2, '.', '')) : ''?>" placeholder="$" style="text-align:right"<?=$locked ? ' readonly' : ''?>>
        <?php } ?>
        </div>
        <div style="display:flex;gap:10px;align-items:center"><span>Paid within</span><input type="number" name="days" value="<?=(int)($t['pay']['days'] ?? TRADES_PAY_DAYS)?>" min="1" max="60" style="width:80px"<?=$locked ? ' readonly' : ''?>><span>days of sign-off (or of approving a draw), by QuickBooks bank transfer or check</span></div>
        <?php if (!$locked){ ?><div style="display:flex;justify-content:flex-end;margin-top:12px"><button class="btn big">Save payment terms</button></div><?php } ?>
      </form>

    <?php } elseif ($sid === 'dates'){ ?>
      <div class="top" style="margin-bottom:10px"><div><h2 style="font-size:24px">Dates on site</h2><div class="sub">These go into the contract, onto the Schedule and onto the homeowner's page (as "Being booked" until both have signed).</div></div></div>
      <form method="post" class="card"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="act" value="dates"><input type="hidden" name="job" value="<?=tr_h($job['slug'])?>"><input type="hidden" name="t" value="<?=tr_h($t['id'])?>">
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;max-width:420px"><div><label class="fl">From</label><input type="date" name="start" value="<?=tr_h($t['start'])?>"></div><div><label class="fl">To</label><input type="date" name="end" value="<?=tr_h($t['end'])?>"></div></div>
        <div style="display:flex;justify-content:flex-end;margin-top:12px"><button class="btn">Save dates</button></div>
      </form>

    <?php } else { $cur = null; foreach ($secs as $n => $s) if ($s['id'] === $sid){ $cur = $s; $cur['n'] = $n + 1; } if (!$cur){ ?><div class="card">Pick a section on the left.</div><?php } else { ?>
      <div class="top" style="margin-bottom:10px"><div><h2 style="font-size:24px"><?=$cur['n']?>. <?=tr_h($cur['title'])?></h2><div class="sub"><?=$cur['edited'] ? 'Edited for this contract only.' : 'Standard wording from the template.'?> Plain English; say why a clause exists.</div></div></div>
      <form method="post" class="card"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="act" value="terms_save"><input type="hidden" name="job" value="<?=tr_h($job['slug'])?>"><input type="hidden" name="t" value="<?=tr_h($t['id'])?>"><input type="hidden" name="sid" value="<?=tr_h($cur['id'])?>">
        <textarea name="body" style="min-height:260px;line-height:1.5"<?=$locked ? ' readonly' : ''?>><?=tr_h($cur['body'])?></textarea>
        <?php if (!$locked){ ?><div style="display:flex;justify-content:space-between;gap:10px;margin-top:12px;flex-wrap:wrap"><?php if ($cur['edited']){ ?><button class="btn plain" name="act" value="terms_reset">Reset to the template</button><?php } else { ?><span></span><?php } ?><button class="btn big">Save this section</button></div><?php } ?>
      </form>
    <?php } } ?>
    </div>

    <div>
      <div class="card checks"><div class="lbl" style="margin:0 0 8px">Before Send</div>
        <?php foreach ($checks as $c){ ?><div class="ck<?=$c[1] ? '' : ' no'?>"><i><?=$c[1] ? '&#10003;' : '!'?></i><div><?=tr_h($c[2])?></div></div><?php } ?>
        <div class="sub">A failed check does not stop Send; it is there so you read that part first.</div>
      </div>
      <div class="card" style="margin-top:12px"><div class="lbl" style="margin:0 0 8px">Paid vs owed &middot; from QuickBooks</div>
        <div class="kv"><span style="color:var(--muted)">Contract</span><b style="font-weight:500"><?=tr_fmt0($t['price'])?></b></div>
        <div class="kv"><span style="color:var(--muted)">Paid to <?=tr_h($t['partner_name'])?></span><b style="font-weight:500"><?=tr_fmt0($t['paid_total'] ?? 0)?></b></div>
        <div class="kv"><span style="color:var(--muted)">Still owed</span><b style="font-weight:500"><?=tr_fmt0(trades_owed($t))?></b></div>
        <div class="sub" style="border-top:1px solid var(--line);padding-top:8px;margin-top:4px">Read only. Purchases on this job's QuickBooks customer whose vendor is "<?=tr_h($t['vendor'])?>" count as paid<?=$qb['n'] ? ' (' . $qb['n'] . ' found)' : ' (none yet)'?>. Nothing is written to QuickBooks.</div>
      </div>
    </div>
  </div>

<?php /* ===================== preview ===================== */
} elseif ($view === 'preview'){ ?>
  <style><?=trades_contract_css()?> .trc{max-width:760px;margin:0 auto;background:#fff;padding:36px 40px;border:1px solid var(--line);border-radius:12px}</style>
  <?=trades_contract_html($job, $t)?>

<?php /* ===================== the trade opened ===================== */
} else {
  [$sentence, $who] = trades_sentence($job, $t); $big = trades_big($t); $P = ($t['partner'] !== '' && function_exists('load_partner')) ? load_partner($t['partner']) : null; $docs = trades_docs_status($P); $qb = trades_qb_paid($job, $t);
  $next = null;
  if (in_array($t['stage'], ['awarded', 'contract_draft'], true)) $next = ['Read and send the contract', $here . '&v=contract'];
  elseif ($t['stage'] === 'sub_signed') $next = [tr_owner_ok() ? 'Countersign with one tap' : 'Waiting for Winston to countersign', $here . '&v=sign'];
  elseif ($t['stage'] === 'done_claimed') $next = ['Sign off the work', '#signoff'];
  elseif ($t['stage'] === 'signed_off') $next = ['Pay ' . tr_fmt0(trades_owed($t)) . ' by ' . tr_nice($t['pay']['due_by'] ?? ''), '#pay'];
?>
  <div class="top"><div><a href="<?=tr_h($back)?>" style="font-size:14px;color:var(--muted);text-decoration:none">&larr; All trades on this job</a><div class="lbl" style="margin:6px 0 2px"><?=tr_h($t['trade'])?></div><h2><?=tr_h($t['partner_name'])?></h2><div class="sub"><?=tr_h(trim($t['contact'] . ($t['phone'] ? ' · ' . $t['phone'] : '') . ($t['email'] ? ' · ' . $t['email'] : '')))?><?=$t['start'] ? ' · on site ' . tr_h(tr_range($t['start'], $t['end'])) : ''?></div></div>
    <div style="display:flex;gap:8px;flex-wrap:wrap"><?php $bidHref = trades_bid_href($t); if ($bidHref !== ''){ ?><a class="btn plain" href="<?=tr_h($bidHref)?>">View bid request</a><?php } ?><?php if ($t['email']){ ?><a class="btn plain" href="mailto:<?=tr_h($t['email'])?>">Email <?=tr_h(tr_who($t))?></a><?php } if ($t['phone']){ ?><a class="btn plain" href="sms:<?=tr_h(preg_replace('/[^0-9+]/', '', $t['phone']))?>">Text</a><?php } if ($next){ ?><a class="btn" href="<?=tr_h($next[1])?>"><?=tr_h($next[0])?></a><?php } ?></div></div>

  <div class="stages">
    <?php $sub = [($t['bid'] ? 'Out to bid, awarded ' : 'No bid, added by hand ') . tr_nice(date('Y-m-d', (int)(($t['awarded_ts'] ?? 0) ?: $t['created']))), '', 'Dates ' . (tr_range($t['start'], $t['end']) ?: 'to set') . '. Goes on the Schedule and the homeowner\'s page by itself.', 'Their done report with photos, your sign-off, their final lien waiver, one payment within ' . (int)($t['pay']['days'] ?? TRADES_PAY_DAYS) . ' days.'];
    $steps2 = [[$t['bid'] ? 'Drafted from the bid' : 'Drafted', $big > 2 || in_array($t['stage'], ['contract_draft', 'contract_sent', 'sub_signed'], true)], ['You send it', $big > 2 || in_array($t['stage'], ['contract_sent', 'sub_signed'], true)], [tr_who($t) . ' signs', $big > 2 || $t['stage'] === 'sub_signed'], ['You countersign', $big > 2]];
    $steps4 = [[tr_who($t) . ' says done', !empty($t['done']['claimed'])], ['You sign off', !empty($t['done']['signed_off'])], ['Final lien waiver in', !empty($t['done']['waiver'])], ['Paid', $t['stage'] === 'paid']];
    for ($i = 1; $i <= 4; $i++){ $cls = $i < $big || $t['stage'] === 'paid' ? 'd' : ($i === $big ? 'c' : ''); ?>
    <div class="<?=$i === $big ? 'cur' : ''?>"><div class="sb <?=$cls?>"></div><b><?=$i?> <?=TRADES_BIG_LABELS[$i]?><?=$i === $big && $t['stage'] !== 'paid' ? ' · now' : ''?></b>
      <?php if ($i === 2 || $i === 4){ $st = $i === 2 ? $steps2 : $steps4; $seen = false; ?><div class="steps"><?php foreach ($st as $s){ $on = !$s[1] && !$seen && $i === $big; if ($on) $seen = true; ?><span class="<?=$s[1] ? 'ok' : ($on ? 'on' : '')?>"><i></i><?=tr_h($s[0])?></span><?php } ?></div><?php } else { ?><small><?=tr_h($sub[$i - 1])?></small><?php } ?></div>
    <?php } ?>
  </div>
  <div class="sent <?=$who === 'you' ? '' : ($who === 'sub' ? 'sub' : 'ok')?>" style="margin:10px 2px 0;font-size:16px"><?=tr_h($sentence)?></div>

  <div class="cols">
    <div class="card">
      <div style="display:flex;justify-content:space-between;align-items:center"><div class="lbl" style="margin:0">Subcontract<?=!empty($t['contract']['version']) ? ' · ' . ($big > 2 ? 'signed' : 'draft ' . (int)$t['contract']['version']) : ''?></div><a href="<?=tr_h($here)?>&v=<?=$big > 2 ? 'preview' : 'contract'?>" style="font-weight:500"><?=$big > 2 ? 'Read it' : 'Open the editor'?></a></div>
      <div style="font-size:16px;font-weight:500;margin:8px 0 4px"><?=tr_fmt0($t['price'])?><?=$t['start'] ? ' · ' . tr_h(tr_range($t['start'], $t['end'])) : ''?></div>
      <?php if ($bidHref !== ''){ ?><div class="sub" style="margin:0 0 4px">Drafted from the bid. <a href="<?=tr_h($bidHref)?>">View bid request</a> for its scope lines, drawings and files.</div><?php } ?>
      <div class="lbl">Exhibit A &middot; scope</div>
      <ul class="sc"><?php foreach ($t['scope'] as $l){ if (empty($l['in'])) continue; ?><li><?=tr_h($l['title'])?><?=$l['price'] !== null ? ' · ' . tr_fmt0($l['price']) : ''?></li><?php } $ex = array_filter($t['scope'], fn($l) => empty($l['in'])); if ($ex){ ?><li style="color:var(--muted)">Not included: <?=tr_h(implode(', ', array_map(fn($l) => $l['title'], $ex)))?></li><?php } ?></ul>
      <div class="lbl">Signatures</div>
      <div class="kv"><span><?=tr_h($t['partner_name'])?></span><span style="color:var(--muted)"><?=!empty($t['contract']['sub_signed']) ? tr_h(date('M j, g:i A', (int)$t['contract']['sub_signed']['ts'])) : ($t['stage'] === 'contract_sent' ? 'sent ' . tr_h(date('M j', (int)$t['contract']['sent'])) . ($t['opened'] ? ', opened' : ', not opened yet') : 'not yet sent')?></span></div>
      <div class="kv"><span>FWF Construction LLC</span><span style="color:var(--muted)"><?=!empty($t['contract']['fwf_signed']) ? tr_h(date('M j, g:i A', (int)$t['contract']['fwf_signed']['ts'])) : 'signs after the sub'?></span></div>
      <?php if (!empty($t['contract']['pdf'])){ ?><div style="margin-top:8px"><a class="btn plain" href="<?=tr_h($here)?>&dl=<?=rawurlencode($t['contract']['pdf'])?>" target="_blank" rel="noopener">Signed PDF</a></div><?php } elseif ($big > 2 && tr_owner_ok()){ ?><form method="post" style="margin-top:8px"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="act" value="make_pdf"><input type="hidden" name="job" value="<?=tr_h($job['slug'])?>"><input type="hidden" name="t" value="<?=tr_h($t['id'])?>"><button class="btn plain">Make the signed PDF</button></form><?php } ?>
      <?php if ($t['stage'] === 'contract_sent'){ ?><div style="display:flex;gap:8px;margin-top:10px;flex-wrap:wrap"><form method="post" class="inl"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="act" value="nudge"><input type="hidden" name="job" value="<?=tr_h($job['slug'])?>"><input type="hidden" name="t" value="<?=tr_h($t['id'])?>"><button class="btn plain">Send a reminder</button></form><?php if (tr_owner_ok()){ ?><form method="post" class="inl"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="act" value="withdraw"><input type="hidden" name="job" value="<?=tr_h($job['slug'])?>"><input type="hidden" name="t" value="<?=tr_h($t['id'])?>"><button class="btn plain" onclick="return confirm('Take it back? Their link stops working.')">Take it back</button></form><?php } ?></div><?php if (!empty($t['last_link'])){ ?><div class="sub" style="margin-top:8px">Their link, if the email did not land: <span class="mono"><?=tr_h($t['last_link'])?></span></div><?php } } ?>

      <div class="lbl" id="attach" style="margin-top:14px">Drawings and documents for <?=tr_h(tr_who($t))?></div>
      <?php $atts = trades_attachments($t); if (!$atts){ ?><div class="sub" style="margin:2px 0 6px">Nothing attached yet. A marked-up plan showing where the work goes, a photo, a spec sheet. Each one gets a number so the scope can say "per Attachment 1".</div><?php } ?>
      <?php foreach ($atts as $a){ ?><div class="kv" style="align-items:flex-start"><span><a href="<?=tr_h($here)?>&dl=<?=rawurlencode($a['file'])?>" target="_blank" rel="noopener" style="font-weight:500">Attachment <?=(int)$a['n']?> · <?=tr_h($a['label'])?></a><?=$a['note'] !== '' ? '<br><small style="color:var(--muted)">' . tr_h($a['note']) . '</small>' : ''?><?=!empty($a['after_send']) ? '<br><small><span class="chip b">added after the contract went out</span></small>' : ''?></span><span style="display:flex;gap:6px;align-items:center;flex-shrink:0"><span class="chip"><?=strtoupper(tr_h($a['ext']))?></span><?php if (tr_staff_ok() && (in_array($t['stage'], ['awarded', 'contract_draft'], true) || !empty($a['after_send']))){ ?><form method="post" class="inl"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="act" value="attach_remove"><input type="hidden" name="job" value="<?=tr_h($job['slug'])?>"><input type="hidden" name="t" value="<?=tr_h($t['id'])?>"><input type="hidden" name="aid" value="<?=tr_h($a['id'])?>"><button class="btn plain small" onclick="return confirm('Remove Attachment <?=(int)$a['n']?>?')">Remove</button></form><?php } ?></span></div><?php } ?>
      <?php if (tr_staff_ok() && $t['stage'] !== 'paid'){ ?>
      <form method="post" enctype="multipart/form-data" style="margin-top:8px;display:grid;gap:6px"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="act" value="attach_add"><input type="hidden" name="job" value="<?=tr_h($job['slug'])?>"><input type="hidden" name="t" value="<?=tr_h($t['id'])?>">
        <input type="file" name="file" accept=".pdf,.png,.jpg,.jpeg,.webp,.heic" required style="font-size:14px">
        <input type="text" name="label" placeholder="What is it? e.g. Deck layout, marked up" maxlength="120">
        <input type="text" name="note" placeholder="What to look at, e.g. Work area hatched in red. Keep off the pool shell." maxlength="600">
        <button class="btn plain small" style="justify-self:start">Attach</button>
        <div class="sub" style="margin:0"><?=in_array($t['stage'], ['awarded', 'contract_draft'], true) ? 'Goes into the contract as Exhibit C and onto their page.' : 'The contract is out, so this goes onto their page as a working document, not into the signed contract.'?></div>
      </form>
      <?php } ?>
    </div>

    <div>
      <div class="card">
        <div style="display:flex;justify-content:space-between;align-items:center"><div class="lbl" style="margin:0">Paying <?=tr_h($t['partner_name'])?></div><?php if ($big <= 2 && !in_array($t['stage'], ['contract_sent', 'sub_signed'], true)){ ?><a href="<?=tr_h($here)?>&v=contract&s=pay" style="font-weight:500">Edit</a><?php } ?></div>
        <?php foreach ($t['pay']['draws'] as $d){ ?><div class="kv" style="padding-top:8px"><span><?=tr_h($d['label'])?></span><span style="white-space:nowrap"><b style="font-weight:500"><?=tr_fmt0($d['amount'])?></b> <span class="chip <?=$d['status'] === 'paid' ? 'g' : ($d['status'] === 'due' ? 'b' : '')?>"><?=$d['status'] === 'paid' ? 'paid' : ($d['status'] === 'due' ? 'due' : 'not yet')?></span></span></div><?php } ?>
        <div class="kv" style="color:var(--muted)"><span>Paid so far<?=$qb['n'] ? ' (QuickBooks, ' . $qb['n'] . ' purchase' . ($qb['n'] === 1 ? '' : 's') . ')' : ''?></span><span><?=tr_fmt0($t['paid_total'] ?? 0)?></span></div>
        <div style="height:6px;border-radius:6px;background:var(--sand);overflow:hidden"><div style="width:<?=min(100, round(((float)($t['paid_total'] ?? 0)) / max(1, (float)$t['price']) * 100))?>%;height:100%;background:var(--tr-green)"></div></div>
        <?php if (!empty($t['pay']['due_by']) && trades_owed($t) > 0){ ?><div class="kv t"><span>Pay by</span><b style="font-weight:500;color:var(--ink)"><?=tr_h(tr_nice($t['pay']['due_by']))?></b></div><?php } ?>
        <?php if ($t['allowance'] !== null){ ?><div class="kv t"><span>Quote set aside <?=tr_fmt0($t['allowance'])?></span><span style="color:<?=$t['allowance'] >= $t['price'] ? 'var(--tr-green)' : 'var(--red)'?>;font-weight:500"><?=tr_fmt0(abs($t['allowance'] - $t['price']))?> <?=$t['allowance'] >= $t['price'] ? 'under' : 'over'?></span></div><?php } ?>
        <?php if (tr_owner_ok() && $t['stage'] !== 'paid' && $big >= 3){ ?><form method="post" id="pay" style="display:flex;gap:6px;margin-top:10px;flex-wrap:wrap"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="act" value="paid"><input type="hidden" name="job" value="<?=tr_h($job['slug'])?>"><input type="hidden" name="t" value="<?=tr_h($t['id'])?>"><input type="text" name="amount" placeholder="<?=tr_h(number_format(trades_owed($t), 0, '.', ''))?>" style="width:110px"><input type="date" name="date" value="<?=date('Y-m-d')?>" style="width:150px"><button class="btn plain">Mark paid by hand</button></form><?php } ?>
        <form method="post" style="margin-top:8px"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="act" value="refresh_qb"><input type="hidden" name="job" value="<?=tr_h($job['slug'])?>"><input type="hidden" name="t" value="<?=tr_h($t['id'])?>"><button class="btn plain" style="height:34px;font-size:13px">Refresh from QuickBooks</button> <span class="sub">vendor "<?=tr_h($t['vendor'])?>"</span></form>
      </div>
      <div class="card" style="margin-top:12px"><div class="lbl" style="margin:0 0 6px">Paperwork</div>
        <?php if (!empty($docs['unapproved'])){ ?><div class="kv"><span><b>Unapproved on Trade partners</b><br><small style="color:var(--muted)">Nothing is sent to them and their link is off until the block is lifted (Owner).</small></span><span class="chip r">Unapproved</span></div><?php } ?>
        <?php foreach (TRADES_SUB_DOCS as $k => $lb){ $d = $P['docs'][$k] ?? []; $okd = !empty($d['ok']) && (empty($d['expires']) || (int)$d['expires'] >= time()); ?><div class="kv"><span><?=tr_h(str_replace(' or TN exemption', '', $lb))?></span><span class="chip <?=$okd ? 'g' : 'r'?>"><?=$okd ? (!empty($d['expires']) ? 'to ' . tr_h(date('M Y', (int)$d['expires'])) : 'on file') : (!empty($d['ok']) ? 'expired' : 'missing')?></span></div><?php } ?>
        <div class="kv"><span>TN license</span><span class="chip <?=!empty($P['docs']['license']['ok']) ? 'g' : ''?>"><?=!empty($P['docs']['license']['ok']) ? 'on file' : ((float)$t['price'] >= 25000 ? 'needed at $25k+' : 'not needed under $25k')?></span></div>
        <div class="kv"><span>Final lien waiver</span><?php if (!empty($t['done']['waiver'])){ ?><a class="chip g" href="<?=tr_h($here)?>&dl=<?=rawurlencode($t['done']['waiver'])?>" target="_blank" rel="noopener">in, open</a><?php } else { ?><span class="chip"><?=$t['stage'] === 'signed_off' ? 'asked for' : 'due at the end'?></span><?php } ?></div>
        <?php if ($P){ ?><div class="sub" style="margin-top:6px"><a href="partners.php?id=<?=tr_h($P['id'])?>">Their Trade partners card</a></div><?php } ?>
      </div>
      <form method="post" class="card" style="margin-top:12px"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="act" value="client_save"><input type="hidden" name="job" value="<?=tr_h($job['slug'])?>"><input type="hidden" name="t" value="<?=tr_h($t['id'])?>">
        <div class="lbl" style="margin:0 0 6px">On the homeowner's schedule</div>
        <label style="display:flex;gap:8px;align-items:center;font-size:14px"><input type="checkbox" name="client_visible" value="1"<?=!empty($t['client_visible']) ? ' checked' : ''?> style="width:18px;height:18px">Show this trade to the homeowner (no prices ever)</label>
        <label class="fl">Words they see</label><input type="text" name="client_label" value="<?=tr_h($t['client_label'])?>">
        <label class="fl">A note for them (parking, noise, the gate)</label><input type="text" name="client_note" value="<?=tr_h($t['client_note'])?>">
        <label class="fl">QuickBooks vendor name to match</label><input type="text" name="vendor" value="<?=tr_h($t['vendor'])?>">
        <label style="display:flex;gap:8px;align-items:center;font-size:14px;margin-top:8px"><input type="checkbox" name="nudge_off" value="1"<?=!empty($t['nudge_off']) ? ' checked' : ''?> style="width:18px;height:18px">No automatic reminders to this sub</label>
        <div style="display:flex;justify-content:space-between;align-items:center;margin-top:10px"><a href="<?=tr_h(tr_base() . '/' . rawurlencode($job['slug']) . '?k=' . urlencode((string)($job['clientkey'] ?? '')))?>#schedule" target="_blank" rel="noopener" style="font-size:14px">See it as the homeowner</a><button class="btn plain">Save</button></div>
      </form>
    </div>

    <div class="card">
      <div class="lbl" style="margin:0 0 10px">What has happened</div>
      <?php if ($t['stage'] === 'done_claimed' || !empty($t['done']['photos'])){ ?>
      <div style="margin-bottom:12px"><div style="font-weight:500"><?=tr_h($t['partner_name'])?> says done<?=!empty($t['done']['claimed']) ? ' · ' . tr_h(date('M j, g:i A', (int)$t['done']['claimed'])) : ''?></div><?php if (!empty($t['done']['note'])){ ?><div class="sub">"<?=tr_h($t['done']['note'])?>"</div><?php } ?>
        <?php if (!empty($t['done']['photos'])){ ?><div style="display:grid;grid-template-columns:repeat(3,1fr);gap:6px;margin-top:6px"><?php foreach ($t['done']['photos'] as $ph){ ?><a href="<?=tr_h($here)?>&dl=<?=rawurlencode($ph)?>" target="_blank" rel="noopener"><img src="<?=tr_h($here)?>&dl=<?=rawurlencode($ph)?>" alt="" style="width:100%;aspect-ratio:1;object-fit:cover;border-radius:6px"></a><?php } ?></div><?php } ?>
        <?php if (tr_owner_ok() && in_array($t['stage'], ['done_claimed', 'working', 'booked'], true)){ ?>
        <form method="post" id="signoff" style="margin-top:10px"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="act" value="signoff"><input type="hidden" name="job" value="<?=tr_h($job['slug'])?>"><input type="hidden" name="t" value="<?=tr_h($t['id'])?>"><button class="btn" style="width:100%" onclick="return confirm('Sign off the work as complete? This starts the payment clock.')">Looks good, sign off</button></form>
        <details style="margin-top:8px"><summary style="cursor:pointer;font-size:14px;color:var(--tr-tand)">Not yet: send a punch list</summary><form method="post" style="margin-top:6px"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="act" value="punch"><input type="hidden" name="job" value="<?=tr_h($job['slug'])?>"><input type="hidden" name="t" value="<?=tr_h($t['id'])?>"><textarea name="items" placeholder="One thing per line&#10;Seal the coping joints at the steps&#10;Remove the form stakes by the gate"></textarea><button class="btn plain" style="margin-top:6px">Send the punch list</button></form></details>
        <?php } ?>
      </div>
      <?php } ?>
      <?php if (!empty($t['done']['punch'])){ ?><div style="margin-bottom:12px"><div style="font-weight:500">Punch list</div><?php foreach ($t['done']['punch'] as $p){ ?><div class="kv"><span><?=tr_h($p['text'])?></span><span class="chip <?=!empty($p['done']) ? 'g' : 'b'?>"><?=!empty($p['done']) ? 'done' : 'open'?></span></div><?php } ?></div><?php } ?>
      <ol class="act"><?php $acts = array_reverse($t['activity'] ?? []); foreach ($acts as $k => $a){ ?><li><div style="display:flex;flex-direction:column;align-items:center"><span class="dot<?=$k === 0 ? ' b' : ''?>"></span><?=$k < count($acts) - 1 ? '<em></em>' : ''?></div><div class="w"><b><?=tr_h($a['text'])?></b><small><?=tr_h(date('M j, g:i A', (int)$a['ts']))?><?=!empty($a['who']) ? ' · ' . tr_h($a['who']) : ''?></small></div></li><?php } ?></ol>
      <div class="sub" style="border-top:1px solid var(--line);padding-top:8px;margin-top:4px"><?php
        if (in_array($t['stage'], ['awarded', 'contract_draft'], true)) echo 'Next: you read the contract and press Send. ' . tr_h(tr_who($t)) . ' reads and signs on their phone, then you countersign with one tap.';
        elseif ($t['stage'] === 'contract_sent') echo 'Next: ' . tr_h(tr_who($t)) . ' signs. Reminders go by themselves at 2 and 5 days.';
        elseif ($t['stage'] === 'sub_signed') echo 'Next: your signature. Then the signed PDF files itself, they join the Team tab and the dates go on the Schedule.';
        elseif (in_array($t['stage'], ['booked', 'working'], true)) echo 'Next: when the work is finished ' . tr_h(tr_who($t)) . ' presses "I\'m done" on their page with photos, and you come to sign off.';
        elseif ($t['stage'] === 'done_claimed') echo 'Next: go and look. Sign off, or send a punch list.';
        elseif ($t['stage'] === 'signed_off') echo 'Next: ' . (!empty($t['done']['waiver']) ? 'pay ' . tr_fmt0(trades_owed($t)) . ' by ' . tr_h(tr_nice($t['pay']['due_by'] ?? '')) . '. QuickBooks picks it up, or mark it paid by hand.' : 'their final lien waiver, then pay by ' . tr_h(tr_nice($t['pay']['due_by'] ?? '')) . '.');
        else echo 'Done and paid.';
      ?></div>
    </div>
  </div>
<?php } ?>
</main></body></html>
