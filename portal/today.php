<?php
// today.php - the morning screen. What needs a hand today, across every job
// this login can see. v1, 2026-09-07 (WallabyPortal Redesign, "Today").
//
// Reads only. Every card links to the place where the thing gets done.
// Sales logins see just their own jobs (user_job_slugs); costs never appear here.
require_once __DIR__ . '/lib.php';
if (is_file(__DIR__ . '/lead_lib.php')) require_once __DIR__ . '/lead_lib.php';
if (is_file(__DIR__ . '/partner_lib.php')) require_once __DIR__ . '/partner_lib.php';
if (is_file(__DIR__ . '/bid_lib.php')) require_once __DIR__ . '/bid_lib.php';
if (is_file(__DIR__ . '/digest.php')) require_once __DIR__ . '/digest.php';
if (is_file(__DIR__ . '/tools/backup.php')) require_once __DIR__ . '/tools/backup.php';
require_admin();
// v1.4: the morning digest goes out once a day, from cron or from the first office visit here; the owner can back up the records from this screen
if (function_exists('digest_maybe_run')) digest_maybe_run();
if (is_file(__DIR__ . '/nx_lib.php')){ require_once __DIR__ . '/nx_lib.php'; register_shutdown_function('nx_remind_after_page'); }   // NX1: client reminder emails, once a day, only when switched on, after this page has gone to the browser
$bkMsg = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['act'] ?? '') === 'backup_now' && user_can('portal_settings') && function_exists('portal_backup_run')){
  csrf_check();
  [$bkOk, $bkMsg] = portal_backup_run('records');
}

$me    = current_user();
$slugs = function_exists('user_job_slugs') ? user_job_slugs(jobs_index()) : jobs_index();
$now   = time();
$week  = $now + 7 * 86400;
$roofDue = [];
if (function_exists('user_can') && user_can('roof_leads') && function_exists('lead_quote_due_open')){
  $roofDue = lead_quote_due_open();
}
$partnerNew = [];
if (function_exists('user_can') && user_can('partners') && function_exists('partner_attention')){
  $partnerNew = partner_attention();
}
$bidAtt = null;
if (function_exists('user_can') && user_can('bid_send') && function_exists('bid_attention')){
  $bidAtt = bid_attention();
}

$sig = []; $publish = []; $msgs = []; $due = []; $sched = []; $acts = []; $stale = [];
$nActive = 0; $nQuoting = 0; $nArchived = 0; $nRoof = 0;

foreach ($slugs as $s){
  $j = load_job($s); if (!$j) continue;
  if (!empty($j['archived'])){ $nArchived++; continue; }
  $stage = ($j['stage'] ?? '') === 'quote' ? 'quoting' : 'active';
  if ($stage === 'quoting') $nQuoting++; else $nActive++;
  if (($j['brand'] ?? '') === 'roof') $nRoof++;
  $link = 'admin.php?job=' . urlencode($s);
  $name = $j['name'] ?? $s;

  // awaiting signature: contracts and quotes released to the client
  foreach (($j['sections'] ?? []) as $sc) foreach (($sc['items'] ?? []) as $it){
    if (!empty($it['sig_req']) && empty($it['approval'])){
      $left = !empty($it['signers']) ? max(0, count($it['signers']) - count($it['approvals'] ?? [])) : 1;
      $exp = !empty($it['open_until']) && $it['open_until'] < $now;
      $sig[] = ['job'=>$name, 'link'=>$link . '&tab=contracts', 'what'=>$it['label'] ?? ($it['file'] ?? 'Document'), 'left'=>$left, 'expired'=>$exp, 'since'=>$it['sent'] ?? ($it['date'] ?? '')];
    }
  }
  $qs = $j['quote']['status'] ?? '';
  if ($qs === 'published') $sig[] = ['job'=>$name, 'link'=>'quote.php?job=' . urlencode($s), 'what'=>'Quote (' . ($j['quote']['model_label'] ?? 'proposal') . ')', 'left'=>1, 'expired'=>false, 'since'=>$j['quote']['published'] ?? ''];
  // drafts somebody else built and cannot publish
  if ($qs === 'draft' && user_can('publish_quote')){
    $by = (string)(($j['roof']['sold_by'] ?? '') ?: ($j['sales_name'] ?? ''));
    if ($by !== '' || !empty($j['quote']['ready'])) $publish[] = ['job'=>$name, 'link'=>(($j['brand'] ?? '') === 'roof' && is_file(__DIR__ . '/roof.php') ? 'roof.php' : 'quote.php') . '?job=' . urlencode($s), 'by'=>$by];
  }
  // messages the office has not opened
  $ms = $j['messages'] ?? [];
  if ($ms && count($ms) > ($j['msgs_seen_n'] ?? 0) && (end($ms)['from'] ?? 'client') !== 'owner'){
    $last = end($ms);
    $msgs[] = ['job'=>$name, 'link'=>$link . (function_exists('ms1_on') && ms1_on() ? '&tab=overview#ms1' : '&tab=updates'), 'text'=>mb_substr(trim((string)($last['text'] ?? '')), 0, 140), 'when'=>$last['date'] ?? '', 'n'=>count($ms) - (int)($j['msgs_seen_n'] ?? 0)];
  }
  $tm = $j['teammsgs'] ?? [];
  if ($tm && count($tm) > ($j['team_seen_n'] ?? 0) && (end($tm)['from'] ?? 'team') !== 'owner'){
    $last = end($tm);
    $msgs[] = ['job'=>$name, 'link'=>$link . '&tab=team', 'text'=>mb_substr(trim((string)($last['text'] ?? '')), 0, 140), 'when'=>$last['date'] ?? '', 'n'=>count($tm) - (int)($j['team_seen_n'] ?? 0), 'team'=>true];
  }
  // money to collect (retail figures only)
  if (function_exists('money_has') && money_has($j)){
    $tt = money_totals($j);
    if ($tt['balance'] > 0){
      $next = null;
      foreach (($j['money']['payments'] ?? []) as $p) if (($p['status'] ?? 'due') !== 'paid'){ $next = $p; break; }
      $due[] = ['job'=>$name, 'link'=>$link . '&tab=money', 'balance'=>$tt['balance'], 'next'=>$next];
    }
  }
  // this week on the schedule
  foreach (($j['schedule'] ?? []) as $row){
    $st = $row['status'] ?? '';
    $start = !empty($row['start']) ? strtotime($row['start']) : 0;
    $end = !empty($row['end']) ? strtotime($row['end']) : $start;
    $soon = $start && $start >= $now - 86400 && $start <= $week;
    $on = $start && $start <= $now && $end && $end >= $now - 86400;
    if ($st === 'now' || $soon || $on) $sched[] = ['job'=>$name, 'link'=>$link . '&tab=sched', 'title'=>$row['title'] ?? '', 'who'=>$row['who'] ?? '', 'start'=>$start, 'end'=>$end, 'status'=>$st, 'ms'=>!empty($row['milestone'])];
  }
  // quiet jobs: nothing has happened in three weeks
  $lastTs = 0; foreach (($j['activity'] ?? []) as $a) $lastTs = max($lastTs, (int)($a['ts'] ?? 0));
  if ($stage === 'active' && $lastTs && $now - $lastTs > 21 * 86400) $stale[] = ['job'=>$name, 'link'=>$link, 'days'=>(int)(($now - $lastTs) / 86400)];
  // recent activity
  foreach (array_slice($j['activity'] ?? [], -6) as $a) $acts[] = $a + ['job'=>$name, 'link'=>$link . '&tab=activity'];
}
usort($acts, fn($a, $b) => ($b['ts'] ?? 0) <=> ($a['ts'] ?? 0));
$acts = array_slice($acts, 0, 14);
$recentViews = function_exists('digest_recent_views') ? digest_recent_views($now - 48 * 3600) : [];   // v2.0: client / team / inspector page opens
usort($sched, fn($a, $b) => ($a['start'] ?: PHP_INT_MAX) <=> ($b['start'] ?: PHP_INT_MAX));
usort($due, fn($a, $b) => $b['balance'] <=> $a['balance']);
$nTodo = count($sig) + count($publish) + count($msgs);

$hour = (int)date('G');
$greet = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
$first = function_exists('user_first_name') ? user_first_name() : '';
$side = function($a){   // which side of the job an activity line came from
  $t = $a['type'] ?? ''; $w = strtolower((string)($a['who'] ?? '')); $x = strtolower((string)($a['text'] ?? ''));
  if ($t === 'view') return str_contains($x, 'homeowner') ? ['client', 'Client'] : (str_contains($x, 'permitting') ? ['team', 'Inspector'] : ['team', 'Team']);   // v2.0: a page open is never the office
  if ($w === 'website') return ['sys', 'Website'];
  if ($t === 'message' || $t === 'approval' || strpos($w, 'client') !== false) return ['client', 'Client'];
  if ($t === 'note' && strpos((string)($a['text'] ?? ''), 'Pinned') === false) return ['team', 'Team'];
  if ($w === 'odoo' || $w === 'crm sync') return ['sys', 'Sync'];
  return ['office', 'Office'];
};

if (empty($_GET['classic']) && is_file(__DIR__ . '/today2_lib.php')){ require_once __DIR__ . '/today2_lib.php'; if (td2_on()){ td2_page(get_defined_vars()); exit; } }   // TD1: the new Today (Spotlight); ?classic=1 or PORTAL_TODAY2_OFF in config.php for this page as it was
portal_simple_head('Today');
portal_nav('today');
?>
<style>
main{max-width:1080px}
.hero{display:flex;justify-content:space-between;align-items:flex-end;gap:14px;flex-wrap:wrap;margin:22px 0 14px}
.hero h1{font-size:32px;margin:0}
.hero .sub{color:var(--muted);font-size:14px}
.counts{display:flex;gap:8px;flex-wrap:wrap}
.counts a{display:inline-flex;align-items:center;gap:6px;background:#fff;border:1px solid var(--line);border-radius:999px;padding:8px 14px;min-height:40px;text-decoration:none;color:var(--ink);font-size:14px}
.counts b{font-family:'Cormorant Garamond',serif;font-size:20px;color:var(--forest)}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:14px;align-items:start}
.card{margin:0}
.card h3{display:flex;align-items:center;gap:8px;margin:0 0 10px}
.card h3 .n{margin-left:auto;font-family:Jost;font-size:12px;background:var(--sand);border-radius:999px;padding:2px 10px;color:var(--muted)}
.row{display:flex;gap:10px;align-items:flex-start;padding:10px 0;border-top:1px solid #f0ece2}
.row:first-of-type{border-top:0}
.row a.j{color:var(--forest);font-weight:600;text-decoration:none}
.row .w{flex:1;min-width:0;font-size:14.5px;line-height:1.45}
.row .m{color:var(--muted);font-size:12.5px}
.row .amt{font-family:'Cormorant Garamond',serif;font-size:20px;color:var(--forest);white-space:nowrap}
.side{display:inline-block;font-size:10.5px;letter-spacing:.06em;text-transform:uppercase;border-radius:4px;padding:1px 6px;margin-right:6px;vertical-align:middle}
.side.client{background:#f3e3c3;color:#7a5a25}.side.team{background:#e7e2f2;color:#4a3b73}.side.office{background:#e6efe6;color:#2c6437}.side.sys{background:#f2efe8;color:#6b6f64}
.empty{color:var(--muted);font-size:14px;padding:6px 0}
.pill{display:inline-block;border-radius:999px;font-size:11px;padding:2px 8px;background:var(--sand);color:var(--muted);margin-left:6px}
.pill.red{background:#f8ecea;color:#7c2d21}.pill.gold{background:#f3e3c3;color:#7a5a25}
.allclear{background:#fff;border:1px solid var(--line);border-radius:12px;padding:22px;text-align:center;color:var(--muted);margin:0 0 14px}
.allclear b{display:block;font-family:'Cormorant Garamond',serif;font-size:24px;color:var(--forest);margin-bottom:4px}
</style>
<main>
  <div class="hero">
    <div><h1><?=esc($greet)?><?= $first !== '' ? ', ' . esc($first) : '' ?>.</h1>
      <div class="sub"><?=esc(date('l, F j'))?> &middot; <?= $nTodo ? $nTodo . ' thing' . ($nTodo === 1 ? '' : 's') . ' need' . ($nTodo === 1 ? 's' : '') . ' a hand' : 'nothing is waiting on you' ?></div></div>
    <div class="counts">
      <a href="admin.php"><b><?=$nActive?></b> in progress</a>
      <a href="admin.php"><b><?=$nQuoting?></b> quoting</a>
      <?php if ($nRoof) echo '<a href="admin.php"><b>' . $nRoof . '</b> roofs</a>'; ?>
      <?php if ($nArchived) echo '<a href="admin.php"><b>' . $nArchived . '</b> archived</a>'; ?>
    </div>
  </div>

  <?php if (empty($_GET['classic']) && is_file(__DIR__ . '/prompts_lib.php')){ require_once __DIR__ . '/prompts_lib.php'; if (function_exists('ov41_today_push')) ov41_today_push($slugs); }   // v4.1: Needs a push ?>
  <?php if (function_exists('todos_today_render')) todos_today_render(['sig' => count($sig), 'msgs' => count($msgs), 'due' => array_sum(array_column($due, 'balance')), 'nDue' => count($due), 'sched' => count($sched)]);   // v3.4: the to-do list sits above the cards ?>
  <?php if (!$nTodo && !$due && !$sched){ ?>
  <div class="allclear"><b>All clear.</b> Nothing is waiting for a signature, a publish or a reply. The jobs list is under Jobs.</div>
  <?php } ?>

  <div class="grid">
    <div class="card"><h3>&#9997;&#65039; Waiting for a signature <span class="n"><?=count($sig)?></span></h3>
      <?php if (!$sig) echo '<div class="empty">Nothing out for signature.</div>'; ?>
      <?php foreach ($sig as $r){ ?>
      <div class="row"><div class="w"><a class="j" href="<?=esc($r['link'])?>"><?=esc($r['job'])?></a><?php if ($r['expired']) echo '<span class="pill red">expired</span>'; elseif ($r['left'] > 1) echo '<span class="pill gold">' . $r['left'] . ' still to sign</span>'; ?><br><?=esc($r['what'])?><?php if ($r['since']) echo ' <span class="m">&middot; sent ' . esc($r['since']) . '</span>'; ?></div></div>
      <?php } ?>
    </div>

    <div class="card"><h3>&#128172; Unread messages <span class="n"><?=count($msgs)?></span></h3>
      <?php if (!$msgs) echo '<div class="empty">Inbox is clear.</div>'; ?>
      <?php foreach ($msgs as $r){ ?>
      <div class="row"><div class="w"><span class="side <?= !empty($r['team']) ? 'team' : 'client' ?>"><?= !empty($r['team']) ? 'Team' : 'Client' ?></span><a class="j" href="<?=esc($r['link'])?>"><?=esc($r['job'])?></a><?php if ($r['n'] > 1) echo '<span class="pill">' . $r['n'] . ' new</span>'; ?><br><?=esc($r['text'])?> <span class="m">&middot; <?=esc($r['when'])?></span></div></div>
      <?php } ?>
    </div>

    <?php if (user_can('publish_quote')){ ?>
    <div class="card"><h3>&#129534; Quotes ready to publish <span class="n"><?=count($publish)?></span></h3>
      <?php if (!$publish) echo '<div class="empty">No drafts waiting on you.</div>'; ?>
      <?php foreach ($publish as $r){ ?>
      <div class="row"><div class="w"><a class="j" href="<?=esc($r['link'])?>"><?=esc($r['job'])?></a><br><span class="m">draft<?= $r['by'] !== '' ? ' built by ' . esc($r['by']) : '' ?> &middot; open it to check and publish</span></div></div>
      <?php } ?>
    </div>
    <?php } ?>

    <?php if (user_can('see_cost') || $due){ ?>
    <div class="card"><h3>&#128176; To collect <span class="n"><?=count($due)?></span></h3>
      <?php if (!$due) echo '<div class="empty">Nothing outstanding.</div>'; ?>
      <?php foreach ($due as $r){ ?>
      <div class="row"><div class="w"><a class="j" href="<?=esc($r['link'])?>"><?=esc($r['job'])?></a><br><span class="m"><?= $r['next'] ? 'next: ' . esc($r['next']['label'] ?? 'payment') . (!empty($r['next']['due']) ? ' &middot; due ' . esc($r['next']['due']) : '') : 'balance outstanding' ?></span></div><div class="amt"><?=money_fmt($r['balance'])?></div></div>
      <?php } ?>
    </div>
    <?php } ?>

    <div class="card"><h3>&#128197; This week <span class="n"><?=count($sched)?></span></h3>
      <?php if (!$sched) echo '<div class="empty">Nothing dated in the next seven days.</div>'; ?>
      <?php foreach (array_slice($sched, 0, 12) as $r){ ?>
      <div class="row"><div class="w"><a class="j" href="<?=esc($r['link'])?>"><?=esc($r['job'])?></a><?php if ($r['status'] === 'now') echo '<span class="pill gold">now</span>'; if ($r['ms']) echo '<span class="pill">milestone</span>'; ?><br><?=esc($r['title'])?><?php if ($r['who'] !== '') echo ' <span class="m">&middot; ' . esc($r['who']) . '</span>'; ?><?php if ($r['start']) echo ' <span class="m">&middot; ' . esc(date('D M j', $r['start'])) . ($r['end'] && $r['end'] !== $r['start'] ? ' &ndash; ' . esc(date('D M j', $r['end'])) : '') . '</span>'; ?></div></div>
      <?php } ?>
    </div>

    <?php if ($stale){ ?>
    <div class="card"><h3>&#128564; Gone quiet <span class="n"><?=count($stale)?></span></h3>
      <div class="m" style="color:var(--muted);font-size:13px;margin:-4px 0 6px">Active jobs with nothing in the log for three weeks. Worth a call, or archive them.</div>
      <?php foreach ($stale as $r){ ?>
      <div class="row"><div class="w"><a class="j" href="<?=esc($r['link'])?>"><?=esc($r['job'])?></a> <span class="m">&middot; <?=$r['days']?> days</span></div></div>
      <?php } ?>
    </div>
    <?php } ?>

    <?php if (function_exists('user_can') && user_can('roof_leads')){ ?>
    <div class="card"><h3>&#127959; Roofing leads <span class="n"><?=count($roofDue)?></span></h3>
      <?php if (!$roofDue) echo '<div class="empty">No quotes due in the next day.</div>'; ?>
      <?php foreach (array_slice($roofDue, 0, 10) as $rl){
        $rnm = trim((string)(($rl['contact']['name'] ?? '') ?: ($rl['property']['address'] ?? $rl['id'])));
        $rdue = (int)($rl['quote_due'] ?? 0);
        $late = $rdue && $rdue < $now;
      ?>
      <div class="row"><div class="w"><a class="j" href="leads.php?id=<?=esc(urlencode($rl['id']))?>"><?=esc($rnm)?></a><?php if ($late) echo '<span class="pill red">overdue</span>'; ?><br><span class="m"><?=esc(lead_stage_label($rl['stage'] ?? 'new'))?><?php if ($rdue) echo ' &middot; due ' . esc(date('D M j, g:ia', $rdue)); ?></span></div></div>
      <?php } ?>
      <div class="row"><div class="w"><a class="j" href="leads.php">Open Roofing leads</a></div></div>
    </div>
    <?php } ?>

    <?php if (function_exists('user_can') && user_can('bid_send') && function_exists('trades_attention')){ $trA = trades_attention(); $trN = count($trA['you']) + count($trA['unsigned']) + count($trA['due']); ?>
    <div class="card"><h3>&#129309; Trades needing you <span class="n"><?=$trN?></span></h3>
      <?php if (!$trN) echo '<div class="empty">Nothing waiting on you.</div>'; ?>
      <?php foreach (array_slice($trA['you'], 0, 8) as $x){ ?><div class="row"><div class="w"><a class="j" href="admin.php?job=<?=esc(urlencode($x['slug']))?>&tab=subs"><?=esc($x['job'])?></a><br><?=esc($x['text'])?> <span class="m">&middot; <?=esc($x['sub'])?></span></div><div><a class="btn" href="<?=esc($x['href'])?>" style="padding:6px 10px;font-size:13px;min-height:0"><?=esc($x['btn'])?></a></div></div><?php } ?>
      <?php foreach (array_slice($trA['unsigned'], 0, 6) as $x){ ?><div class="row"><div class="w"><a class="j" href="trades.php?job=<?=esc(urlencode($x['slug']))?>&t=<?=esc(urlencode($x['t']['id']))?>"><?=esc($x['job'])?></a><span class="pill gold"><?=$x['days']?> days unsigned</span><br><?=esc($x['t']['partner_name'])?>, <?=esc(strtolower($x['t']['trade']))?></div></div><?php } ?>
      <?php foreach (array_slice($trA['due'], 0, 6) as $x){ ?><div class="row"><div class="w"><a class="j" href="trades.php?job=<?=esc(urlencode($x['slug']))?>&t=<?=esc(urlencode($x['t']['id']))?>"><?=esc($x['job'])?></a><span class="pill red">pay by <?=esc(tr_nice($x['t']['pay']['due_by'] ?? ''))?></span><br><?=esc($x['t']['partner_name'])?>: <?=esc(tr_fmt0(trades_owed($x['t'])))?></div></div><?php } ?>
      <?php foreach (array_slice($trA['expiring'], 0, 4) as $x){ ?><div class="row"><div class="w"><a class="j" href="trades.php?job=<?=esc(urlencode($x['slug']))?>&t=<?=esc(urlencode($x['t']['id']))?>"><?=esc($x['job'])?></a><span class="pill red">paperwork</span><br><?=esc($x['t']['partner_name'])?>: <?=esc(implode(', ', $x['warn']))?></div></div><?php } ?>
    </div>
    <?php } ?>
    <?php if (function_exists('user_can') && user_can('partners') && is_array($partnerNew)){ $pnList = $partnerNew['new'] ?? []; $pnExp = $partnerNew['expiring'] ?? []; ?>
    <div class="card"><h3>&#129309; Trade partners <span class="n"><?=count($pnList)?></span></h3>
      <?php if (!$pnList && !$pnExp) echo '<div class="empty">No applications waiting.</div>'; ?>
      <?php foreach (array_slice($pnList, 0, 8) as $pn){
        $pnm = trim((string)(($pn['company'] ?? '') ?: (($pn['contact']['name'] ?? '') ?: $pn['id'])));
      ?>
      <div class="row"><div class="w"><a class="j" href="partners.php?id=<?=esc(urlencode($pn['id']))?>"><?=esc($pnm)?></a><br><span class="m"><?=esc(partner_stage_label($pn['stage'] ?? 'applied'))?><?php if (!empty($pn['trades'])) echo ' &middot; ' . esc(implode(', ', array_slice((function_exists('tl_show_all') ? tl_show_all($pn['trades']) : (array)($pn['trades'])), 0, 3))); ?></span></div></div>
      <?php } ?>
      <?php foreach (array_slice($pnExp, 0, 5) as $px){ $pn = $px['partner']; $pnm = trim((string)(($pn['company'] ?? '') ?: (($pn['contact']['name'] ?? '') ?: $pn['id']))); ?>
      <div class="row"><div class="w"><a class="j" href="partners.php?id=<?=esc(urlencode($pn['id']))?>"><?=esc($pnm)?></a><span class="pill red">paperwork</span><br><span class="m"><?=esc(implode(', ', $px['warn']))?></span></div></div>
      <?php } ?>
      <div class="row"><div class="w"><a class="j" href="partners.php">Open Trade partners</a></div></div>
    </div>
    <?php } ?>

    <?php if (is_array($bidAtt)){ ?>
    <div class="card"><h3>&#128203; Bid requests <span class="n"><?=$bidAtt['open']?></span></h3>
      <?php if (!$bidAtt['open']) echo '<div class="empty">Nothing out for pricing.</div>'; ?>
      <?php foreach (array_slice($bidAtt['due_week'], 0, 6) as $br){ $bc = bid_counts($br); ?>
      <div class="row"><div class="w"><a class="j" href="bids.php?id=<?=esc($br['id'])?>"><?=esc($br['title'])?></a><br><span class="m">due <?=esc(bid_due_label($br))?> &middot; <?=$bc['replied']?> of <?=$bc['total']?> replied<?=$bc['bid'] ? ', ' . $bc['bid'] . ' bid' . ($bc['bid'] === 1 ? '' : 's') . ' in' : ''?></span></div></div>
      <?php } ?>
      <?php foreach (array_slice($bidAtt['silent'], 0, 4) as $br){ ?>
      <div class="row"><div class="w"><a class="j" href="bids.php?id=<?=esc($br['id'])?>"><?=esc($br['title'])?></a><span class="pill red">no replies</span><br><span class="m">nobody has answered in 3 days</span></div></div>
      <?php } ?>
      <div class="row"><div class="w"><a class="j" href="bids.php">Open Bid requests</a></div></div>
    </div>
    <?php } ?>

    <?php if (user_can('portal_settings') && function_exists('portal_backup_status')){ $bks = portal_backup_status(); ?>
    <div class="card"><h3>&#128190; Backups</h3>
      <?php if ($bkMsg !== ''){ ?><div class="row"><div class="w"><span class="m"><?=esc($bkMsg)?></span></div></div><?php } ?>
      <div class="row"><div class="w">Records (jobs, quotes, contracts, leads, partners, bids)<br><span class="m"><?=$bks['records'] ? 'last ' . date('D j M, g:i a', $bks['records']) : '<b style="color:#7c2d21">never</b>'?></span></div></div>
      <div class="row"><div class="w">Files (drawings, photos, signed PDFs)<br><span class="m"><?=$bks['files'] ? 'last ' . date('D j M, g:i a', $bks['files']) : '<b style="color:#7c2d21">never</b> (set up the weekly cron, see the v1.4 README)'?></span></div></div>
      <form method="post" style="margin-top:8px"><input type="hidden" name="act" value="backup_now"><input type="hidden" name="csrf" value="<?=csrf_token()?>"><button class="small">Back up the records now</button></form>
    </div>
    <?php } ?>

    <div class="card"><h3>&#128065;&#65039; Opened their page <span class="n">last 48 hours</span></h3>
      <?php if (!$recentViews) echo '<div class="empty">Nobody yet. Clients, team members and inspectors show here when they open their link, and you get an email the first time each of them does each day.</div>'; ?>
      <?php foreach (array_slice($recentViews, 0, 12) as $v){ ?>
      <div class="row"><div class="w"><a class="j" href="admin.php?job=<?=esc(urlencode($v['slug']))?>&tab=activity"><?=esc($v['job'])?></a> &middot; <?=esc($v['who'])?> <?=esc($v['what'])?><span class="m"> &middot; <?=esc(date('D g:i a', (int)$v['ts']))?></span></div></div>
      <?php } ?>
    </div>

    <div class="card" style="grid-column:1/-1"><h3>&#128220; Latest across your jobs</h3>
      <?php if (!$acts) echo '<div class="empty">Nothing logged yet.</div>'; ?>
      <?php foreach ($acts as $a){ [$sk, $sl] = $side($a); ?>
      <div class="row"><div class="w"><span class="side <?=$sk?>"><?=$sl?></span><a class="j" href="<?=esc($a['link'])?>"><?=esc($a['job'])?></a> &middot; <?=esc($a['text'] ?? '')?><span class="m"> &middot; <?=esc($a['date'] ?? '')?><?php if (trim((string)($a['who'] ?? '')) !== '') echo ' &middot; ' . esc($a['who']); ?></span></div></div>
      <?php } ?>
    </div>
  </div>
</main>
</body></html>
