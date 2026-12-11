<?php
// job_shell_inc.php (v2.5, extended by v2.6, v2.7, v2.8.2 and v2.9) - included by admin.php just before the job editor's side menu.
// 1. loads the look that matches the client / team pages (job_shell.css + job_shell.js)
// 2. when the address says tab=overview, builds the job Overview and lets the script place it in the main pane.
// Every existing tab, link and form is left exactly as it is. Switch off: define('PORTAL_SHELL_OFF', true) in config.php.
if (defined('PORTAL_SHELL_OFF') && PORTAL_SHELL_OFF) return;
if (empty($job) || !is_array($job)) return;
$__e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$__slug = (string)($job['slug'] ?? '');
$__u = fn($t) => 'admin.php?job=' . urlencode($__slug) . '&tab=' . $t;
$__isOv = (($_GET['tab'] ?? '') === 'overview');
// Opening a job from anywhere else (Jobs list, Today, a bookmark) lands on Overview. Moving around INSIDE the job,
// or coming back from a save / upload, behaves exactly as before.
if (!$__isOv && !isset($_GET['tab']) && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && empty($flash) && empty($_GET['c']) && empty($_GET['preview'])){
  $__ref = (string)($_SERVER['HTTP_REFERER'] ?? '');
  if ($__ref === '' || (strpos($__ref, 'job=' . urlencode($__slug)) === false && strpos($__ref, 'job=' . $__slug) === false)) $__isOv = true;
}
if ($__isOv) $tab = 'overview';   // no other tab body prints; the side menu highlight is set by the script
$__v = @filemtime(__DIR__ . '/job_shell.js') ?: 1;

// ---- numbers every screen's side menu card uses ----
$__sched = is_array($job['schedule'] ?? null) ? $job['schedule'] : [];
$__done = 0; foreach ($__sched as $__r) if (($__r['status'] ?? '') === 'done') $__done++;
$__cfg = ['slug' => $__slug, 'job' => (string)($job['name'] ?? ''), 'overview' => $__isOv, 'ovUrl' => $__u('overview'),
  'steps' => count($__sched), 'done' => $__done, 'client' => (string)($job['client'] ?? ''),
  'clientTel' => (string)($job['client_phone'] ?? ''), 'clientEmail' => (string)($job['client_email'] ?? ''),
  'lastView' => (string)($job['client_last_view'] ?? '')];
if (function_exists('tc1_shell_cfg')) $__cfg += tc1_shell_cfg($job);   // TC1: Client 2 on the side menu's client card
?>
<script>window.WP_JOBSHELL=<?=json_encode($__cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)?>;</script>
<?php // v2.9: this page paints in the OLD look first and only switches to this one once job_shell.js
// has finished rebuilding the side menu, so every click showed the old sidebar for a beat and then
// snapped. Hold the side menu back until it is built. Everything here fails open: the class is only
// ever ADDED by script, so with scripting off nothing is ever hidden, and it comes off on a timer
// even if job_shell.js throws. The matching rule is one line in docmove.css. ?>
<script>(function(){var d=document.documentElement;d.classList.add('wj-pre');
var go=function(){d.classList.remove('wj-pre');};
if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',go);else go();
setTimeout(go,1200);})();</script>
<link rel="stylesheet" href="job_shell.css?v=<?=$__v?>">
<script src="job_shell.js?v=<?=$__v?>" defer></script>
<?php // v2.6: sorting documents into the right folder (drag and drop + "Move to"), and who uploads where.
// v2.8.2: the cache-buster used to be the SCRIPT's timestamp alone, so a release that changed only a
// stylesheet kept the same ?v= and every browser went on serving the old CSS. It is now the newest
// timestamp of the whole set, so changing any one file busts the cache for all of them.
$__dv = max((int)(@filemtime(__DIR__ . '/docmove.js') ?: 1), (int)(@filemtime(__DIR__ . '/docmove.css') ?: 1));
if (is_file(__DIR__ . '/docmove.js')){ ?>
<link rel="stylesheet" href="docmove.css?v=<?=$__dv?>">
<script src="docmove.js?v=<?=$__dv?>" defer></script>
<?php } ?>
<?php // v2.7: delivery record under each message on Updates, and the contact card stops scrolling away.
if (is_file(__DIR__ . '/msgs.js')){ $__mv = max((int)(@filemtime(__DIR__ . '/msgs.js') ?: 1), (int)(@filemtime(__DIR__ . '/msgs.css') ?: 1)); ?>
<link rel="stylesheet" href="msgs.css?v=<?=$__mv?>">
<script src="msgs.js?v=<?=$__mv?>" defer></script>
<?php } ?>
<?php if (!$__isOv) return;

// ================= OVERVIEW =================
// v4.1: the Overview is built by overview41_inc.php (stage bar, Do next list, prompts). ?classic=1 or deleting that file prints the v2.5 Overview below.
if (empty($_GET['classic']) && is_file(__DIR__ . '/overview41_inc.php') && is_file(__DIR__ . '/prompts_lib.php')){ require_once __DIR__ . '/prompts_lib.php'; include __DIR__ . '/overview41_inc.php'; return; }
$__canInt = function_exists('user_can') ? user_can('see_internal') : true;
$__money = function_exists('money_totals') ? money_totals($job) : ['total'=>0,'paid'=>0,'balance'=>0];
$__dueNow = 0.0; $__nDue = 0;
foreach (($job['money']['payments'] ?? []) as $__p) if (($__p['status'] ?? 'due') !== 'paid'){ $__dueNow += (float)($__p['amount'] ?? 0); $__nDue++; }
foreach (($job['money']['changes'] ?? []) as $__c) if (($__c['status'] ?? 'due') !== 'paid' && (float)($__c['amount'] ?? 0) > 0){ $__dueNow += (float)$__c['amount']; $__nDue++; }
$__fmt = fn($n) => '$' . number_format((float)$n, 0);
$__newMsgs = max(0, count($job['messages'] ?? []) - (int)($job['msgs_seen_n'] ?? 0));
$__newNotes = max(0, count($job['teammsgs'] ?? []) - (int)($job['team_seen_n'] ?? 0));
$__waitSig = []; $__files = [];
foreach (($job['sections'] ?? []) as $__s){
  if (function_exists('sec_is_internal') && sec_is_internal($__s) && !$__canInt) continue;
  foreach (($__s['items'] ?? []) as $__it){
    if (!empty($__it['sig_req']) && empty($__it['approval'])) $__waitSig[] = [(string)(($__it['label'] ?? '') ?: ($__it['file'] ?? 'Document')), (string)($__s['name'] ?? '')];
    $__ts = strtotime((string)($__it['date'] ?? '')) ?: 0;
    $__files[] = [$__ts, (string)(($__it['label'] ?? '') ?: ($__it['file'] ?? '')), (string)($__s['name'] ?? ''), (string)($__it['date'] ?? ''), (string)($__it['by'] ?? ($__it['uploader'] ?? ''))];
  }
}
usort($__files, fn($a, $b) => $b[0] <=> $a[0]); $__files = array_slice($__files, 0, 5);
$__qs = (string)($job['quote']['status'] ?? '');
$__now = []; $__next = [];
foreach ($__sched as $__r){ $__st = $__r['status'] ?? 'next'; $__row = [(string)($__r['title'] ?? ''), trim((string)($__r['who'] ?? '') . ((string)($__r['when'] ?? '') !== '' ? ' · ' . $__r['when'] : ''))];
  if ($__st === 'now') $__now[] = $__row; elseif ($__st !== 'done') $__next[] = $__row; }
$__act = array_slice(array_reverse($job['activity'] ?? []), 0, 7);
$__brand = function_exists('job_brand') ? (job_brand($job)['name'] ?? '') : '';
$__clientUrl = (defined('PORTAL_BASE_URL') ? PORTAL_BASE_URL : '') . '/' . $__slug . '?k=' . urlencode((string)($job['clientkey'] ?? ''));
$__ic = ['pen'=>'<path d="M4 20h4L19 9l-4-4L4 16zM14 6l4 4"/>','msg'=>'<path d="M4 5h16v11H9l-5 4z"/>','card'=>'<rect x="3" y="6" width="18" height="13" rx="2"/><path d="M3 10h18M7 15h4"/>','cal'=>'<rect x="4" y="5" width="16" height="15" rx="2"/><path d="M4 10h16M9 3v4M15 3v4"/>','doc'=>'<path d="M6 3h9l4 4v14H6zM14 3v5h5M9 13h7M9 17h5"/>'];
$__svg = fn($k) => '<svg class="wj-i" viewBox="0 0 24 24" aria-hidden="true">' . $__ic[$k] . '</svg>';
$__todo = function($icon, $title, $sub, $href, $btn, $ghost = false) use ($__e, $__svg){
  return '<div class="wj-todo"><div class="wj-ic">' . $__svg($icon) . '</div><div class="wj-t"><strong>' . $__e($title) . '</strong><small>' . $__e($sub) . '</small></div><a class="wj-btn' . ($ghost ? ' wj-ghost' : '') . '" href="' . $__e($href) . '">' . $__e($btn) . '</a></div>';
};
?>
<div id="wj-overview" hidden>
  <div class="wj-hero">
    <small><?=$__e(trim($__brand . (!empty($job['archived']) ? ' · Archived and locked' : '')))?></small>
    <h1><?=$__e($job['name'] ?? '')?></h1>
    <p><?php if (!empty($job['client'])) echo 'Client: ' . $__e($job['client']) . '. '; ?><?=$__now ? 'Happening now: ' . $__e(implode(' and ', array_slice(array_column($__now, 0), 0, 2))) . '.' : ''?></p>
    <?php if ($__sched){ $__n = count($__sched); if ($__n <= 7){ ?>
    <div class="wj-steps"><?php foreach ($__sched as $__i => $__r){ $__st = $__r['status'] ?? ''; ?><div class="wj-st <?=$__st === 'done' ? 'done' : ($__st === 'now' ? 'now' : '')?>"><b><?=$__st === 'done' ? '&#10003;' : ($__i + 1)?></b><?=$__e($__r['title'] ?? '')?></div><?php } ?></div>
    <?php } else { ?>
    <div class="wj-prog"><div class="wj-bar"><i style="width:<?=round($__done / $__n * 100)?>%"></i></div><span><?=$__done?> of <?=$__n?> steps done</span></div>
    <?php } } ?>
    <div class="wj-qa">
      <a href="<?=$__e($__u('files'))?>">+ Upload files</a>
      <a href="<?=$__e($__u('updates'))?>">Send an update</a>
      <a href="<?=$__e($__u('money'))?>">Record a payment</a>
      <a href="<?=$__e($__u('share'))?>">Share &amp; QR</a>
      <a href="<?=$__e($__clientUrl)?>" target="_blank" rel="noopener">View as client</a>
    </div>
  </div>
  <div class="wj-stats">
    <div><small>Contract + changes</small><strong><?=$__fmt($__money['total'] ?? 0)?></strong></div>
    <div><small>Paid</small><strong><?=$__fmt($__money['paid'] ?? 0)?></strong></div>
    <div><small>To collect now</small><strong<?=$__dueNow > 0 ? ' class="wj-red"' : ''?>><?=$__fmt($__dueNow)?></strong></div>
    <div><small>Client last opened</small><strong class="wj-sm"><?=$__e(($job['client_last_view'] ?? '') ?: 'Not yet')?></strong></div>
  </div>
  <div class="wj-cols">
    <div>
      <div class="wj-card"><h2>Needs you</h2>
        <?php $__any = false;
        if ($__newMsgs){ $__any = true; echo $__todo('msg', $__newMsgs . ' new client message' . ($__newMsgs > 1 ? 's' : ''), 'Open Updates to read and reply', $__u('updates'), 'Open'); }
        if ($__newNotes){ $__any = true; echo $__todo('msg', $__newNotes . ' new team note' . ($__newNotes > 1 ? 's' : ''), 'On the Team screen', $__u('team'), 'Open'); }
        if ($__qs === 'draft'){ $__any = true; echo $__todo('doc', 'Quote is still a draft', 'Your client cannot see it until you publish', 'quote.php?job=' . urlencode($__slug), 'Open quote'); }
        if ($__nDue){ $__any = true; echo $__todo('card', $__fmt($__dueNow) . ' to collect', $__nDue . ' open payment' . ($__nDue > 1 ? 's' : ''), $__u('money'), 'Payments', true); }
        if (!$__any) echo '<p class="wj-muted">Nothing needs you on this job right now.</p>'; ?>
      </div>
      <div class="wj-card"><h2>Waiting on others</h2>
        <?php if ($__waitSig){ foreach (array_slice($__waitSig, 0, 4) as $__w) echo $__todo('pen', 'Client to sign: ' . $__w[0], 'In ' . $__w[1], $__u('files'), 'Open', true); }
        foreach (array_slice($__now, 0, 3) as $__r) echo $__todo('cal', $__r[0], $__r[1] !== '' ? $__r[1] : 'In progress', $__u('sched'), 'Schedule', true);
        if (!$__waitSig && !$__now) echo '<p class="wj-muted">Nothing is out with anyone right now.</p>'; ?>
      </div>
    </div>
    <div>
      <div class="wj-card"><h2>Recent activity</h2>
        <?php if ($__act){ echo '<div class="wj-feed">'; foreach ($__act as $__a) echo '<div><span>' . $__e($__a['text'] ?? '') . '</span><small>' . $__e($__a['date'] ?? '') . '</small></div>'; echo '</div><a class="wj-link" href="' . $__e($__u('activity')) . '">All activity &rsaquo;</a>'; } else echo '<p class="wj-muted">No activity yet.</p>'; ?>
      </div>
      <?php if ($__next){ ?><div class="wj-card"><h2>Coming up</h2><?php foreach (array_slice($__next, 0, 4) as $__r) echo '<div class="wj-kd"><span class="wj-dot"></span><div><strong>' . $__e($__r[0]) . '</strong>' . ($__r[1] !== '' ? '<small>' . $__e($__r[1]) . '</small>' : '') . '</div></div>'; ?><a class="wj-link" href="<?=$__e($__u('sched'))?>">Schedule &rsaquo;</a></div><?php } ?>
    </div>
  </div>
  <?php if ($__files){ ?>
  <div class="wj-subh">Latest uploads <a class="wj-link" href="<?=$__e($__u('files'))?>">Documents &rsaquo;</a></div>
  <div class="wj-list"><?php foreach ($__files as $__f) echo '<a class="wj-row" href="' . $__e($__u('files')) . '"><span class="wj-ft">' . $__svg('doc') . '</span><span class="wj-fn"><strong>' . $__e($__f[1]) . '</strong><small>' . $__e(trim($__f[2] . ' · ' . $__f[3] . ($__f[4] !== '' ? ' · by ' . $__f[4] : ''), ' ·')) . '</small></span></a>'; ?></div>
  <?php } ?>
</div>
<?php
