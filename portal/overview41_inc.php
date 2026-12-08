<?php
// overview41_inc.php (pack v4.1, 2026-10-05; v4.3: Holds up permit tag) - the job Overview, rebuilt around "what do I do next".
//   - the header shows the job's stages (from its to-do list). Tap one and the list below shows that stage;
//     "All stages" shows everything. Anything late or due this week in another stage still shows underneath.
//   - "Do next" mixes the job's to-dos, things waiting on other people (from the schedule), things waiting on the
//     client (to sign, to approve, their own to-dos) and what the portal works out by itself (send the contract,
//     set up payments, fix past dates ...). Ticking something or pressing Got it takes it off the list, with Undo.
// Included by job_shell_inc.php, on the Overview only, with $job and the job_shell_inc helpers in scope.
// overview41.js draws the interactive list; without it this page prints a plain list of the same things.
// Delete this file and the v2.5 Overview comes back.
// N1 (2026-10-07): each to-do carries its notes (wt_ov_enrich in todos_lib.php), and the add box is one write box with
// a To-do / Note switch (overview41.js). Long Recent activity lines are cut short here; the full words stay in Activity.
if (empty($job) || !is_array($job) || !function_exists('ov41_model')) return;
$__m = ov41_model($job);
if (function_exists('wt_ov_enrich')) $__m = wt_ov_enrich($__m, (string)($job['slug'] ?? ''));   // N1
$__money = function_exists('money_totals') ? money_totals($job) : ['total' => 0, 'paid' => 0, 'balance' => 0];
$__dueNow = 0.0;
foreach (($job['money']['payments'] ?? []) as $__p) if (($__p['status'] ?? 'due') !== 'paid') $__dueNow += (float)($__p['amount'] ?? 0);
foreach (($job['money']['changes'] ?? []) as $__c) if (($__c['status'] ?? 'due') !== 'paid' && (float)($__c['amount'] ?? 0) > 0) $__dueNow += (float)$__c['amount'];
$__fmt = fn($n) => '$' . number_format((float)$n, 0);
$__brand = function_exists('job_brand') ? (job_brand($job)['name'] ?? '') : '';
$__clientUrl = (defined('PORTAL_BASE_URL') ? PORTAL_BASE_URL : '') . '/' . $__slug . '?k=' . urlencode((string)($job['clientkey'] ?? ''));
$__today = strtotime('today');
// coming up: dated schedule lines that have not happened yet
$__coming = [];
foreach ($__sched as $__r){
  if (($__r['status'] ?? '') === 'done') continue;
  $__t = !empty($__r['start']) ? strtotime((string)$__r['start']) : 0;
  if ($__t && $__t >= $__today) $__coming[] = [$__t, (string)($__r['title'] ?? ''), !empty($__r['milestone'])];
}
usort($__coming, fn($a, $b) => $a[0] <=> $b[0]);
$__next = $__coming[0] ?? null;
$__act = array_slice(array_reverse($job['activity'] ?? []), 0, 5);
$__ms1 = function_exists('ms1_on') && ms1_on();   // MS1
if ($__ms1) $__act = ms1_history($job);
$__line = [];
$__line[] = ($__money['total'] ?? 0) > 0 ? 'Contract ' . $__fmt($__money['total']) : 'Contract not set up';
$__line[] = $__fmt($__money['paid'] ?? 0) . ' paid';
if ($__next) $__line[] = 'next: ' . strtolower(mb_substr($__next[1], 0, 1)) . mb_substr($__next[1], 1) . ' ' . date('M j', $__next[0]);
$__people = function_exists('wt_people') ? array_map(fn($p) => ['id' => $p['id'], 'first' => $p['first'], 'role' => $p['role']], wt_people()) : [];
$__cfg41 = ['v' => OV41_VERSION, 'slug' => $__slug, 'csrf' => function_exists('csrf_token') ? csrf_token() : '', 'model' => $__m,
  'me' => function_exists('wt_actor') ? wt_actor()['id'] : '', 'people' => $__people,
  'todos' => function_exists('todos_enabled') && todos_enabled(), 'endpoint' => 'overview41_act.php', 'todosEndpoint' => 'todos.php',
  'tplHref' => $__u('todos')];
$__ico = function($k){
  $p = ['doc' => '<path d="M6 3h9l4 4v14H6zM14 3v5h5M9 13h7M9 17h5"/>', 'clock' => '<circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/>', 'home' => '<path d="M4 11l8-6 8 6v9H4z"/><path d="M10 20v-5h4v5"/>'];
  return '<svg class="ov41-i" viewBox="0 0 24 24" aria-hidden="true">' . ($p[$k] ?? $p['doc']) . '</svg>';
};
$__vj = @filemtime(__DIR__ . '/overview41.js') ?: 1; $__vc = @filemtime(__DIR__ . '/ov41.css') ?: 1;
?>
<div id="wj-overview" class="ov41" hidden>
  <div class="wj-hero ov41-hero">
    <small><?=$__e(trim($__brand . (!empty($job['archived']) ? ' · Archived' : '')))?></small>
    <h1><?=$__e($job['name'] ?? '')?></h1>
    <p class="ov41-line"><?=$__e(implode(' · ', $__line))?></p>
    <div class="wj-qa">
      <a href="<?=$__e($__u('files'))?>">+ Upload files</a>
      <a href="<?=$__e($__u('updates'))?>">Send an update</a>
      <a href="<?=$__e($__u('money'))?>">Record a payment</a>
      <a href="<?=$__e($__u('share'))?>">Share &amp; QR</a>
      <a href="<?=$__e($__clientUrl)?>" target="_blank" rel="noopener">View as client</a>
    </div>
    <div id="ov41-stages" class="ov41-stages" role="group" aria-label="Pick a stage"></div>
  </div>
  <div class="ov41-cols<?=$__ms1 ? ' ms1-cols' : ''?>">
    <section class="ov41-card ov41-do" id="ov41-do" aria-labelledby="ov41-h">
      <h2 id="ov41-h">Do next on this job</h2>
      <div class="ov41-list">
      <?php if (!$__m['items']){ ?><p class="ov41-empty">Nothing needs you on this job right now.</p><?php } ?>
      <?php foreach ($__m['items'] as $__it){ ?>
        <div class="ov41-row">
          <span class="ov41-ic k-<?=$__e($__it['kind'])?>"><?=$__ico($__it['kind'] === 'wait' ? 'clock' : ($__it['kind'] === 'client' ? 'home' : 'doc'))?></span>
          <div class="ov41-t"><div class="ov41-h"><strong><?=$__e($__it['title'])?></strong><?php if (($__it['chip'] ?? '') !== ''){ ?><span class="ov41-chip c-<?=$__e($__it['cls'] ?? 'plain')?>"><?=$__e($__it['chip'])?></span><?php } ?><?php if (!empty($__it['gate'])){ ?><span class="ov41-chip c-gate">Holds up permit</span><?php } ?></div><?php if (($__it['sub'] ?? '') !== ''){ ?><small><?=$__e($__it['sub'])?></small><?php } ?><?php if (!empty($__it['notes'])){ $__ln = end($__it['notes']); ?><small class="ov41-nl"><?=$__e(trim(($__ln['when'] ?? '') . ' · ' . (function_exists('wt_short') ? wt_short($__ln['text'] ?? '', 160) : mb_substr((string)($__ln['text'] ?? ''), 0, 160)), ' ·'))?></small><?php } ?></div>
          <div class="ov41-acts"><?php if (!empty($__it['nudge'])){ ?><a class="ov41-btn" href="<?=$__e($__it['nudge']['href'])?>"><?=$__e($__it['nudge']['label'])?></a><?php } ?><?php if (!empty($__it['go'])){ ?><a class="ov41-btn<?=!empty($__it['go']['primary']) ? ' p' : ''?>" href="<?=$__e($__it['go']['href'])?>"><?=$__e($__it['go']['label'])?></a><?php } ?></div>
        </div>
      <?php } ?>
      </div>
    </section>
    <aside class="ov41-aside">
<?php if ($__ms1) echo ms1_overview_card($job, (string)($flash ?? ''));   // MS1: the conversation (the tag starts the line, so the page is byte for byte as before when MS1 is off) ?>
      <section class="ov41-card"><h2>Money</h2>
        <div class="wj-stats ov41-money">
          <div><small>Contract + changes</small><strong><?=$__fmt($__money['total'] ?? 0)?></strong></div>
          <div><small>Paid</small><strong><?=$__fmt($__money['paid'] ?? 0)?></strong></div>
          <div><small>To collect now</small><strong<?=$__dueNow > 0 ? ' class="wj-red"' : ''?>><?=$__fmt($__dueNow)?></strong></div>
          <div><small>Client last opened</small><strong class="wj-sm"><?=$__e(preg_replace('/,\s*\d{4}.*$/', '', (string)($job['client_last_view'] ?? '')) ?: 'Not yet')?></strong></div>
        </div>
      </section>
      <section class="ov41-card"><h2>Coming up</h2>
        <?php if ($__coming){ foreach (array_slice($__coming, 0, 4) as $__c){ ?><div class="ov41-kd"><span><?=$__e(date('M j', $__c[0]))?></span><span><?=$__e($__c[1])?></span></div><?php } } else { ?><p class="ov41-empty">Nothing dated ahead on the schedule.</p><?php } ?>
        <a class="ov41-link" href="<?=$__e($__u('sched'))?>">Schedule &rsaquo;</a>
      </section>
      <section class="ov41-card"><h2><?=$__ms1 ? 'Job history' : 'Recent activity'?></h2>
        <?php if ($__act){ foreach ($__act as $__a){ ?><div class="ov41-act"><span><?=$__e(function_exists('wt_short') ? wt_short($__a['text'] ?? '', 180) : (string)($__a['text'] ?? ''))?></span><small><?=$__e(preg_replace('/,\s*\d{4}.*$/', '', (string)($__a['date'] ?? '')))?></small></div><?php } } else { ?><p class="ov41-empty">No activity yet.</p><?php } ?>
        <a class="ov41-link" href="<?=$__e($__u('activity'))?>"><?=$__ms1 ? 'See everything' : 'All activity'?> &rsaquo;</a>
      </section>
    </aside>
  </div>
</div>
<script>window.WP_OV41=<?=json_encode($__cfg41, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR)?>;</script>
<link rel="stylesheet" href="ov41.css?v=<?=(int)$__vc?>">
<script src="overview41.js?v=<?=(int)$__vj?>" defer></script>
