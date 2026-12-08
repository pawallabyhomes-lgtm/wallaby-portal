<?php
// analytics.php (pack A1, 2026-10-06) - the website scoreboard Winston picked (Option 2, 6 Oct).
//
//   ?days=7|30|90   the period (default 30), compared with the same number of days before it
//   ?site=1..5      open one site: where people arrive, where they were sent from, what to improve
//
// Two jobs (Winston, 6 Oct): help us improve the websites, and show which clients came through.
// Owner always sees it. Anyone else only when the owner switches them on, for the sites the owner picks.
// Numbers come from Matomo through analytics_lib.php and are cached for an hour.

require_once __DIR__ . '/analytics_lib.php';
date_default_timezone_set(AN_TZ);

portal_session();
require_admin();

$me = current_user();
$allowed = an_sites_for($me);
if (!$allowed){
  http_response_code(403);
  header('Content-Type: text/html; charset=utf-8');
  echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Analytics</title>'
     . '<style>body{margin:0;background:#f6f2ea;font:16px/1.6 system-ui,sans-serif;color:#23271f}.w{max-width:520px;margin:60px auto;background:#fff;border:1px solid #e0d8c8;border-radius:12px;padding:26px}h1{font-size:21px;margin:0 0 10px}a{color:#1b2a22}</style></head>'
     . '<body><div class="w"><h1>Analytics is not switched on for your login</h1><p>Winston decides who sees the website numbers. Ask him to switch it on for you.</p><p><a href="admin.php">Back to Jobs</a></p></div></body></html>';
  exit;
}
$isOwner = an_is_owner($me);
$csrf = csrf_token();
$flash = $_SESSION['wp_flash'] ?? ''; unset($_SESSION['wp_flash']);
$days = (int)($_GET['days'] ?? 30); if (!in_array($days, [7, 30, 90], true)) $days = 30;
$siteSel = (int)($_GET['site'] ?? 0); if (!in_array($siteSel, $allowed, true)) $siteSel = 0;
$self = 'analytics.php';
$q = function($over = []) use ($days, $siteSel){ $p = array_merge(['days' => $days, 'site' => $siteSel ?: null], $over); $p = array_filter($p, fn($v) => $v !== null && $v !== 0 && $v !== ''); return 'analytics.php' . ($p ? '?' . http_build_query($p) : ''); };

// ---------------------------------------------------------------- actions

$act = $_POST['act'] ?? '';
if ($act !== ''){
  csrf_check();
  $ajax = !empty($_POST['ajax']);
  if ($act === 'refresh'){
    $data = an_refresh($days, $err);
    if ($ajax){ header('Content-Type: application/json'); echo json_encode(['ok' => (bool)$data && !$err, 'err' => (string)$err, 'built' => (int)($data['built'] ?? 0)]); exit; }
    $_SESSION['wp_flash'] = $err ? ('Matomo did not answer: ' . $err . '. Showing the last numbers we have.') : 'Numbers updated from Matomo.';
    header('Location: ' . $q()); exit;
  }
  if ($act === 'token'){
    if (!$isOwner){ http_response_code(403); exit('Owner only.'); }
    [$ok, $msg] = an_token_save($_POST['token'] ?? '');
    $_SESSION['wp_flash'] = $msg;
    header('Location: ' . $q()); exit;
  }
  if ($act === 'access'){
    if (!$isOwner){ http_response_code(403); exit('Owner only.'); }
    $a = ['users' => [], 'updated' => time(), 'by' => (string)($me['id'] ?? 'owner')];
    $on = (array)($_POST['on'] ?? []); $sites = (array)($_POST['sites'] ?? []);
    foreach ((function_exists('users_all') ? users_all() : []) as $u){
      $id = (string)($u['id'] ?? ''); if ($id === '' || ($u['role'] ?? '') === 'owner') continue;
      if (!in_array($u['role'] ?? '', PORTAL_ADMIN_ROLES, true)) continue;
      $pick = array_values(array_intersect(array_map('intval', (array)($sites[$id] ?? [])), array_keys(AN_SITES)));
      if (!empty($on[$id])) $a['users'][$id] = ['on' => true, 'sites' => $pick ?: array_keys(AN_SITES)];
    }
    an_save_access($a);
    $_SESSION['wp_flash'] = 'Saved who can see Analytics.';
    header('Location: ' . $q() . '#access'); exit;
  }
  header('Location: ' . $q()); exit;
}

// ---------------------------------------------------------------- data

$hasToken = an_token() !== '';
$data = $hasToken ? an_cached($days) : null;
$stale = $hasToken && an_is_stale($data);
$sites = [];
if ($data) foreach ($allowed as $id) if (isset($data['sites'][$id])) $sites[$id] = $data['sites'][$id];

// all allowed sites together
$all = ['visits' => 0, 'prev' => 0, 'people' => 0, 'bots' => 0, 'metro' => 0, 'leads' => 0, 'ai_visits' => 0, 'form_hits' => 0];
$srcAll = [];
foreach ($sites as $s){
  foreach ($all as $k => $v) $all[$k] += (int)$s[$k];
  foreach ($s['sources'] as $src){ $srcAll[$src['key']] = ['label' => $src['label'], 'n' => ($srcAll[$src['key']]['n'] ?? 0) + $src['n']]; }
}
uasort($srcAll, fn($a, $b) => $b['n'] <=> $a['n']);
$srcMax = 1; foreach ($srcAll as $x) $srcMax = max($srcMax, (int)$x['n']);

// who came through, newest first
$senders = [];
foreach ($sites as $s) foreach ($s['senders'] as $p) $senders[] = $p;
usort($senders, fn($a, $b) => $b['ts'] <=> $a['ts']);
$people = (array)($data['people'] ?? []);
$kindWords = ['job' => 'Client', 'lead' => 'Lead', 'odoo' => 'Lead in Odoo', 'partner' => 'Trade partner', 'applicant' => 'Job applicant', 'unmatched' => 'Not in the portal or Odoo'];
$custN = 0; $tradeN = 0;
foreach ($senders as $p){ $g = $people[$p['key'] ?? $p['email']]['group'] ?? 'unknown'; if ($g === 'customer') $custN++; elseif ($g === 'trade') $tradeN++; }

function an_pct_chip($now, $prev){
  if ($prev < 1) return '';
  $p = (int)round(($now - $prev) / $prev * 100);
  $cls = $p >= 0 ? 'up' : 'down';
  return '<span class="chip ' . $cls . '">' . ($p >= 0 ? '+' : '&minus;') . abs($p) . '%</span>';
}
function an_bars($daily){
  $max = 1; foreach ($daily as $d) $max = max($max, (int)$d['n']);
  $h = '';
  foreach ($daily as $d){
    $pct = max(4, (int)round($d['n'] / $max * 100));
    $label = date('M j', strtotime($d['d'])) . ': ' . (int)$d['n'] . ' visits';
    $h .= '<span style="height:' . $pct . '%" title="' . esc($label) . '"></span>';
  }
  return $h;
}
function an_ago($ts){
  $m = (int)floor((time() - (int)$ts) / 60);
  if ($m < 1) return 'just now';
  if ($m < 60) return $m . ' min ago';
  $h = intdiv($m, 60); return $h . ($h === 1 ? ' hour' : ' hours') . ' ago';
}
$d = $data['dates'] ?? an_period_dates($days);
$range = date('M j', strtotime($d['start'])) . ' – ' . date('M j', strtotime($d['end']));
$tagCls = ['AI' => 't-ai', 'Drop' => 't-drop', 'Local' => 't-drop', 'Page' => 't-page', 'Search' => 't-search'];
$srcColor = ['direct' => '#2c6437', 'search' => '#5c8a63', 'ai' => '#3d6aa3', 'website' => '#b08850', 'social' => '#8a6aa8', 'campaign' => '#9a7b4f'];
$srcShort = ['direct' => 'Typed in', 'search' => 'Search', 'ai' => 'AI', 'website' => 'Other sites', 'social' => 'Social', 'campaign' => 'Ads/email'];
?><!DOCTYPE html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">
<title>Analytics - websites</title>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500;600&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="analytics.css?v=<?=(int)@filemtime(__DIR__ . '/analytics.css')?>">
</head><body class="an">
<?php portal_nav('analytics'); ?>
<main class="an-main">
<?php if ($flash) echo '<div class="flash" role="status">' . esc($flash) . '</div>'; ?>

<header class="an-head">
  <div class="an-title">
    <h1>Websites</h1>
    <p class="sub">Last <?=$days?> days · <?=esc($range)?> · compared with the <?=$days?> days before<?php if ($data){ ?> · updated <?=esc(an_ago($data['built']))?><?php } ?></p>
  </div>
  <nav class="seg" aria-label="Period">
    <?php foreach ([7, 30, 90] as $p){ ?><a href="<?=esc($q(['days' => $p]))?>"<?=$p === $days ? ' class="on" aria-current="true"' : ''?>><?=$p?> days</a><?php } ?>
  </nav>
  <?php if ($hasToken){ ?>
  <form method="post" class="inline" id="an-refresh"><input type="hidden" name="csrf" value="<?=esc($csrf)?>"><input type="hidden" name="act" value="refresh"><button class="btn" type="submit">Refresh</button></form>
  <?php } ?>
</header>

<?php if (!$hasToken){ ?>
<section class="card">
  <h2>Connect Matomo</h2>
  <?php if ($isOwner){ ?>
  <p>The portal reads your website numbers from Matomo (stats.wallabyhomes.com). It needs a Matomo token once.</p>
  <ol class="steps">
    <li>Open <a href="https://stats.wallabyhomes.com/index.php?module=UsersManager&amp;action=userSecurity" target="_blank" rel="noopener">Matomo &gt; Personal &gt; Security</a> and sign in.</li>
    <li>Under <b>Auth tokens</b>, press <b>Create new token</b>, confirm your password, and call it "Wallaby portal".</li>
    <li>Copy the token, paste it below and press Save. The portal checks it with Matomo first and keeps it in a locked file outside the website. It is never shown again.</li>
  </ol>
  <form method="post" class="tok"><input type="hidden" name="csrf" value="<?=esc($csrf)?>"><input type="hidden" name="act" value="token">
    <label for="tok">Matomo token</label><input id="tok" name="token" type="password" autocomplete="off" spellcheck="false" required>
    <button class="btn go" type="submit">Save</button></form>
  <?php } else { ?>
  <p>Winston needs to connect Matomo before the numbers can show here.</p>
  <?php } ?>
</section>
<?php } elseif (!$data){ ?>
<section class="card" id="an-loading" data-auto="1">
  <h2>Getting the numbers from Matomo</h2>
  <p class="muted">The first time takes up to a minute. This page reloads by itself when they are in.</p>
</section>
<?php } else { ?>

<div class="grid">
  <div class="card scard allc">
    <div class="lbl"><?=count($sites) === 5 ? 'All five sites' : (count($sites) === 1 ? 'Your site' : 'All ' . count($sites) . ' of your sites')?></div>
    <div class="big"><span class="num"><?=number_format($all['visits'])?></span><span class="unit">visits</span><?=an_pct_chip($all['visits'], $all['prev'])?></div>
    <div class="tiles">
      <div><small>Real visitors</small><b><?=number_format($all['people'])?></b></div>
      <div><small>Nashville area</small><b><?=number_format($all['metro'])?><?php if ($all['people']){ ?> <i>· <?=(int)round($all['metro'] / $all['people'] * 100)?>%</i><?php } ?></b></div>
      <div><small>Website leads</small><b><?=number_format($all['leads'])?></b></div>
      <div><small>From AI assistants</small><b><?=number_format($all['ai_visits'])?> <i>visits</i></b></div>
    </div>
    <p class="muted small">Real visitors leaves out bots and the form submissions themselves. Bots from cloud servers are blocked from Oct 6 on.</p>
  </div>
<?php foreach ($sites as $s){
  $base = max(1, $s['visits']);
  $wM = $s['metro'] / $base * 100; $wO = ($s['rest_tn'] + $s['elsewhere']) / $base * 100; $wB = ($s['bots'] + $s['form_hits']) / $base * 100; ?>
  <a class="card scard<?=$siteSel === $s['id'] ? ' sel' : ''?>" href="<?=esc($q(['site' => $s['id']]))?>#site">
    <div class="sh"><div><div class="sn"><?=esc($s['name'])?></div><div class="muted small"><?=esc($s['domain'])?></div></div><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg></div>
    <div class="big"><span class="num"><?=number_format($s['visits'])?></span><span class="unit">visits</span><?=an_pct_chip($s['visits'], $s['prev'])?></div>
    <div class="bars" title="Visits per day"><?=an_bars($s['daily'])?></div>
    <div>
      <div class="loc" aria-hidden="true"><span class="m" style="width:<?=round($wM, 1)?>%"></span><span class="o" style="width:<?=round($wO, 1)?>%"></span><span class="b" style="width:<?=round($wB, 1)?>%"></span></div>
      <div class="legend"><span><i class="m"></i><?=$s['metro']?> Nashville area</span><span><i class="o"></i><?=$s['rest_tn'] + $s['elsewhere']?> elsewhere</span><span><i class="b"></i><?=$s['bots']?> bots</span></div>
    </div>
    <div class="trio"><div><small>Leads</small><b><?=$s['leads']?></b></div><div><small>From AI</small><b><?=$s['ai_visits']?></b></div><div><small>Avg visit</small><b><?=esc(an_dur($s['avg']))?></b></div></div>
    <?php if ($s['best']){ ?><div class="best">Best page: <?=esc($s['best']['name'])?>, people stay about <?=esc(an_dur($s['best']['time']))?></div><?php } ?>
  </a>
<?php } ?>
</div>

<div class="cols">
<section class="card">
  <h2>How people found you</h2>
  <p class="muted small"><?=count($sites) === 5 ? 'All five sites' : (count($sites) === 1 ? esc(reset($sites)['name']) : 'Your sites')?>, visits</p>
  <?php foreach ($srcAll as $key => $src){ ?>
  <div class="hb"><span><?=esc($src['label'])?><?php if ($key === 'ai'){ ?> <em class="tag t-ai">AI</em><?php } ?></span><span class="trk"><span style="width:<?=round($src['n'] / $srcMax * 100, 1)?>%" title="<?=esc($src['label'] . ': ' . $src['n'])?>"></span></span><span class="n"><?=$src['n']?></span></div>
  <?php } ?>
  <p class="muted small">Typed in also covers texts, bookmarks and apps that hide where the visitor came from.</p>
</section>

<section class="card" id="who">
  <h2>Who came through</h2>
  <p class="muted small"><?=count($senders)?> form<?=count($senders) === 1 ? '' : 's'?> sent<?php if ($senders){ ?> · <?=$custN?> customer<?=$custN === 1 ? '' : 's'?> · <?=$tradeN?> trade or job<?php } ?></p>
  <?php if (!$senders){ ?><p class="muted">Nobody sent a form in this period.</p><?php } ?>
  <ul class="who">
  <?php foreach (array_slice($senders, 0, 15) as $p){
    $rec = $people[$p['key'] ?? $p['email']] ?? ['kind' => 'unmatched', 'label' => '', 'url' => '', 'group' => 'unknown'];
    $name = $rec['label'] !== '' ? $rec['label'] : ($p['email'] !== '' ? $p['email'] : 'Name not known');
    $kind = (string)($rec['kind_word'] ?? '') !== '' ? (string)$rec['kind_word'] : ($kindWords[$rec['kind']] ?? 'Not matched');
    $via = (string)($p['via'] ?? '') !== '' ? (string)$p['via'] : ((string)($rec['via'] ?? '') !== '' ? (string)$rec['via'] : 'Not known yet');
    $gcls = $rec['group'] === 'customer' ? 't-cust' : ($rec['group'] === 'trade' ? 't-trade' : 't-none'); ?>
    <li>
      <div class="wn"><?php if ($rec['url'] !== ''){ ?><a href="<?=esc($rec['url'])?>"<?=str_starts_with($rec['url'], 'http') ? ' target="_blank" rel="noopener"' : ''?>><?=esc($name)?></a><?php } else { ?><?=esc($name)?><?php } ?>
        <em class="tag <?=$gcls?>"><?=esc($kind)?></em></div>
      <div class="muted small"><?=esc(AN_SITES[$p['site']]['short'])?> · <?=esc($via)?> · <?=esc(date('M j, g:i a', $p['ts']))?></div>
    </li>
  <?php } ?>
  </ul>
  <p class="muted small">Open a name to see what they asked and the pages they looked at before and after the form.</p>
</section>
</div>

<?php if ($siteSel && isset($sites[$siteSel])){ $s = $sites[$siteSel]; ?>
<section class="card" id="site">
  <div class="sh"><h2><?=esc($s['name'])?>: where people arrive</h2><a class="btn" href="<?=esc($q(['site' => null]))?>">Close</a></div>
  <p class="muted small">The first page each visit landed on, where those visitors came from, and one thing to work on.</p>
  <div class="tblwrap"><table class="land">
    <thead><tr><th scope="col">Page</th><th scope="col">Arrivals</th><th scope="col">Sent from</th><th scope="col">Left without a second page</th><th scope="col">Time on page</th><th scope="col">What to improve</th></tr></thead>
    <tbody>
    <?php foreach ($s['landing'] as $e){ $tot = max(1, array_sum($e['from'])); ?>
      <tr>
        <td><b><?=esc($e['name'])?></b><div class="muted small"><a href="https://<?=esc($s['domain'] . $e['path'])?>" target="_blank" rel="noopener"><?=esc($e['path'])?></a></div></td>
        <td data-l="Arrivals"><?=$e['n']?></td>
        <td data-l="Sent from"><div class="mix"><?php foreach ($e['from'] as $k => $n){ ?><span style="width:<?=round($n / $tot * 100, 1)?>%;background:<?=$srcColor[$k] ?? '#999'?>" title="<?=esc(($srcShort[$k] ?? $k) . ': ' . $n)?>"></span><?php } ?></div>
          <div class="muted small"><?php $parts = []; arsort($e['from']); foreach (array_slice($e['from'], 0, 3, true) as $k => $n) $parts[] = ($srcShort[$k] ?? $k) . ' ' . $n; echo esc(implode(' · ', $parts)); ?></div></td>
        <td data-l="Left without a second page"><?=$e['leave']?>%</td>
        <td data-l="Time on page"><?=$e['time'] ? esc(an_dur($e['time'])) : '<span class="muted">not measured</span>'?></td>
        <td class="fix" data-l="What to improve"><?=esc($e['fix'] ?: 'Nothing urgent.')?></td>
      </tr>
    <?php } ?>
    </tbody>
  </table></div>
  <?php $ar = $data['ai_reads'] ?? []; if (!empty($ar['ready']) && empty($ar['empty'])){ $by = $ar['by'][$s['id']] ?? []; ?>
  <h3>AI reading your pages</h3>
  <p class="muted small">From the server logs, last <?=$days?> days.</p>
  <div class="trio wide"><div><small>Opened while someone was asking</small><b><?=(int)($by['live'] ?? 0)?></b></div><div><small>Read by AI search engines</small><b><?=(int)($by['search'] ?? 0)?></b></div><div><small>Read by AI training crawlers</small><b><?=(int)($by['training'] ?? 0)?></b></div></div>
  <?php if (!empty($ar['pages'][$s['id']])){ ?><p class="small">Pages AI opened for people: <?=esc(implode(', ', array_map(fn($p, $n) => an_page_name($p) . " ($n)", array_keys($ar['pages'][$s['id']]), $ar['pages'][$s['id']])))?></p><?php } ?>
  <?php } else { ?><p class="muted small">AI reading your pages: the first numbers arrive tomorrow morning, once the server has filed a day of its logs.</p><?php } ?>
</section>
<?php } ?>

<section class="card">
  <h2>Worth acting on</h2>
  <?php
  // One list across the sites shown. The same advice for several sites (Search Console) becomes one line.
  // Most urgent first; after six, the rest fold away so the list stays short.
  $rank = ['Drop' => 1, 'AI' => 2, 'Page' => 3, 'Local' => 4, 'Search' => 5];
  $rows = []; $same = [];
  foreach ($sites as $s){ if ($siteSel && $s['id'] !== $siteSel) continue;
    foreach ($s['flags'] as $f){
      if ($f['tag'] === 'Search'){ $same[$f['text']][] = $s; continue; }
      $ctx = $s['visits'] . ' visits in ' . $days . ' days (' . $s['prev'] . ' the period before), ' . $s['metro'] . ' from the Nashville area, ' . $s['leads'] . ' website leads. ' . $f['text'];
      $rows[] = ['tag' => $f['tag'], 'who' => $s['short'], 'text' => $f['text'], 'url' => an_claude_url($s['name'], AN_SITES[$s['id']]['what'], $ctx)];
    }
  }
  foreach ($same as $text => $list){
    $names = array_map(fn($x) => $x['short'], $list);
    $who = count($names) > 1 ? implode(', ', array_slice($names, 0, -1)) . ' and ' . end($names) : $names[0];
    $rows[] = ['tag' => 'Search', 'who' => $who, 'text' => $text,
               'url' => an_claude_url(count($list) > 1 ? 'Wallaby (' . count($list) . ' websites)' : $list[0]['name'], count($list) > 1 ? 'pools, homes and backyard building' : AN_SITES[$list[0]['id']]['what'], $text)];
  }
  usort($rows, fn($a, $b) => ($rank[$a['tag']] ?? 9) <=> ($rank[$b['tag']] ?? 9));
  $flagRow = function($r) use ($tagCls){ ?>
  <div class="flag"><em class="tag <?=$tagCls[$r['tag']] ?? 't-page'?>"><?=esc($r['tag'])?></em><div><b><?=esc($r['who'])?>:</b> <?=esc($r['text'])?></div>
    <a href="<?=esc($r['url'])?>" target="_blank" rel="noopener">Ask Claude</a></div>
  <?php };
  foreach (array_slice($rows, 0, 6) as $r) $flagRow($r);
  if (count($rows) > 6){ ?>
  <details class="more"><summary><?=count($rows) - 6?> more</summary><?php foreach (array_slice($rows, 6) as $r) $flagRow($r); ?></details>
  <?php }
  if (!$rows){ ?><p class="muted">Nothing stands out in this period.</p><?php } ?>
</section>

<?php } ?>

<?php if ($isOwner){ ?>
<details class="card" id="access">
  <summary><h2>Who can see leads and analytics</h2></summary>
  <p class="muted small">You always see everything. Switch someone on and pick their sites. They then see the numbers for those sites, who came through, and those sites' website leads on the Leads screen, with names and the pages each person looked at. Only switch on people you trust with client names. Roofing leads keep their own rules.</p>
  <form method="post"><input type="hidden" name="csrf" value="<?=esc($csrf)?>"><input type="hidden" name="act" value="access">
  <?php $acc = an_access()['users']; $listed = 0;
  foreach ((function_exists('users_all') ? users_all() : []) as $u){
    $id = (string)($u['id'] ?? ''); $role = (string)($u['role'] ?? '');
    if ($id === '' || $role === 'owner' || !in_array($role, PORTAL_ADMIN_ROLES, true) || empty($u['active'])) continue; $listed++;
    $row = $acc[$id] ?? ['on' => false, 'sites' => array_keys(AN_SITES)]; ?>
    <fieldset class="who-acc"><legend><label><input type="checkbox" name="on[<?=esc($id)?>]" value="1"<?=!empty($row['on']) ? ' checked' : ''?>> <b><?=esc($u['name'] ?? $u['email'] ?? 'Login')?></b> <span class="muted">(<?=esc(PORTAL_ROLES[$role] ?? $role)?>)</span></label></legend>
      <?php foreach (AN_SITES as $sid => $si){ ?><label class="pill"><input type="checkbox" name="sites[<?=esc($id)?>][]" value="<?=$sid?>"<?=in_array($sid, array_map('intval', (array)($row['sites'] ?? [])), true) ? ' checked' : ''?>> <?=esc($si['short'])?></label><?php } ?>
    </fieldset>
  <?php } if (!$listed){ ?><p class="muted">No other office logins yet. Add them on Logins first.</p><?php } else { ?>
    <button class="btn go" type="submit">Save</button><?php } ?>
  </form>
</details>
<?php if ($hasToken){ ?>
<details class="card">
  <summary><h2>Matomo connection</h2></summary>
  <p class="muted small">Connected. To use a different token, paste it here. The portal checks it with Matomo before saving.</p>
  <form method="post" class="tok"><input type="hidden" name="csrf" value="<?=esc($csrf)?>"><input type="hidden" name="act" value="token">
    <label for="tok2">New Matomo token</label><input id="tok2" name="token" type="password" autocomplete="off" spellcheck="false" required>
    <button class="btn" type="submit">Replace token</button></form>
</details>
<?php } } ?>

<p class="muted small foot">Nashville area means Davidson and the surrounding counties. Leads are website forms sent, trade partner and job applications included. Names next to browsing come from the form the person sent, and each website's privacy page says so.</p>
</main>
<script>
(function(){
  var f = document.querySelector('.flash'); if (f) setTimeout(function(){ f.style.display = 'none'; }, 6000);
  var stale = <?=($stale ? 'true' : 'false')?>;
  if (!stale) return;
  var form = document.getElementById('an-refresh'); if (!form) return;
  var note = document.querySelector('.an-title .sub');
  if (note) note.insertAdjacentHTML('beforeend', ' · <span class="upd">getting fresh numbers…</span>');
  var fd = new FormData(form); fd.append('ajax', '1');
  fetch(location.pathname + location.search, {method: 'POST', body: fd, credentials: 'same-origin'})
    .then(function(r){ return r.json(); })
    .then(function(j){ if (j && j.ok) location.reload(); else if (note) note.querySelector('.upd').textContent = 'Matomo did not answer, showing the last numbers'; })
    .catch(function(){ if (note && note.querySelector('.upd')) note.querySelector('.upd').textContent = 'could not reach Matomo'; });
})();
</script>
</body></html>
