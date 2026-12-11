<?php
// shell_inc.php (v2.4, extended by v2.7, v2.8 and v2.8.2) - included by job.php right after <body>. Turns on the side-menu layout for the
// CLIENT and TEAM pages only. Crew / inspector / owner preview pages are untouched.
// Switch it off for one visit with ?classic=1, or for everyone with define('PORTAL_SHELL_OFF', true) in config.php.
if (defined('PORTAL_SHELL_OFF') && PORTAL_SHELL_OFF) return;
if (!empty($_GET['classic'])) return;
$__role = !empty($isClient) ? 'client' : (!empty($isTeam) ? 'team' : (!empty($isPermit) ? 'permit' : 'crew'));
$__me = ''; $__meName = '';
if ($__role === 'team'){
  $__want = (string)($_GET['me'] ?? '');
  foreach (($job['team'] ?? []) as $__tm){ if ($__want !== '' && ($__tm['id'] ?? '') === $__want){ $__me = $__tm['id']; $__meName = (string)($__tm['name'] ?? ''); } }
}
$__v = @filemtime(__DIR__ . '/shell.js') ?: 1;
$__cfg = [
  'role' => $__role,
  'slug' => (string)($job['slug'] ?? ''),
  'job' => (string)($job['name'] ?? ''),
  'client' => $__role === 'client' ? (string)($job['client'] ?? '') : '',
  'member' => $__meName, 'me' => $__me,
  'tkey' => $__role === 'team' ? (string)($job['teamkey'] ?? '') : '',
  'ident' => ($__role === 'team' && is_file(__DIR__ . '/team_ident.php')) ? 'team_ident.php' : '',
  'owner' => !empty($owner),
  'contact' => 'Winston Farzan',
  'tel' => (string)($b['tel'] ?? ''),
  'email' => 'info@wallabyhomes.com',
  'today' => date('M j'),
];
?>
<script>document.documentElement.classList.add('wps-pre');window.WP_SHELL=<?=json_encode($__cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)?>;</script>
<link rel="stylesheet" href="shell.css?v=<?=$__v?>">
<script src="shell.js?v=<?=$__v?>" defer></script>
<?php if (function_exists('cb1_head_html')) echo cb1_head_html();   /* CB1: View on every file, Client & brief styles */ ?>
<?php // CP1.1 (3 Nov 2026): the client can add photos or files from every screen, and every PDF gets a preview picture (clientdocs.js, cthumb.php)
if ($__role === 'client' && is_file(__DIR__ . '/clientdocs.js')){
  $__cdv = max((int)(@filemtime(__DIR__ . '/clientdocs.js') ?: 1), (int)(@filemtime(__DIR__ . '/clientdocs.css') ?: 1));
  $__cdThumbs = []; $__cdDir = DATA_DIR . '/' . (string)($job['slug'] ?? '') . '/thumbs';
  // CORE2: a preview is offered for every file the rulebook lets the client open (their folders, an agreement released
  // to them, a document sent to them in a message), plus the switched-off folders the office sees on this page
  if (is_dir($__cdDir)) foreach (($job['sections'] ?? []) as $__cs){
    if (!is_array($__cs) || ($__cs['vis'] ?? 'all') === 'owner') continue;   // Internal: never
    $__csOn = !empty($owner) && acc_page_shows_folder($__cs, 'client', true);
    foreach (($__cs['items'] ?? []) as $__ci){
      $__cf = basename((string)($__ci['file'] ?? ''));
      if ($__cf === '' || !is_file($__cdDir . '/' . $__cf . '.jpg')) continue;
      if ($__csOn || acc_can_open_file($job, $__cf, ['client'])) $__cdThumbs[] = $__cf;
    }
  }
  $__cdMb = function($v){ $v = trim((string)$v); $n = (float)$v; $u = strtoupper(substr($v, -1)); if ($u === 'G') return $n * 1024; if ($u === 'M') return $n; if ($u === 'K') return $n / 1024; return $n / 1048576; };   // php.ini sizes (8M, 2G, 512K, 8388608) in MB; 0 = no limit
  $__cdPmb = $__cdMb(ini_get('post_max_size')); $__cdUmb = $__cdMb(ini_get('upload_max_filesize')); $__cdPortalMb = defined('PORTAL_MAX_UPLOAD_MB') ? (float)PORTAL_MAX_UPLOAD_MB : 25.0;
  $__cdMax = ($__cdUmb > 0) ? min($__cdPortalMb, $__cdUmb) : $__cdPortalMb;   // the per-file limit the client is shown is whichever is smaller
  $__cd = ['slug' => (string)($job['slug'] ?? ''), 'csrf' => function_exists('csrf_token') ? csrf_token() : '',
    'v' => 'CP1.1', 'maxMb' => round($__cdMax, 2), 'portalMb' => $__cdPortalMb, 'upMb' => round($__cdUmb, 2), 'postMb' => round($__cdPmb, 2), 'maxFiles' => max(0, (int)ini_get('max_file_uploads')),
    'ext' => defined('PORTAL_ALLOWED_EXT') ? array_values(PORTAL_ALLOWED_EXT) : ['jpg','jpeg','png','pdf'],
    'thumbs' => array_values(array_unique($__cdThumbs)), 'pdfjs' => 'cp1_pdf.min.js?v=3.11.174', 'worker' => 'cp1_pdf.worker.min.js?v=3.11.174'];
?>
<script>window.WP_CD=<?=json_encode($__cd, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)?>;</script>
<script>(function(){try{var mark=function(n){if(n.nodeType!==1)return;if(n.matches&&n.matches('.pdfthumb[data-pdf]'))n.setAttribute('data-done','1');if(n.querySelectorAll)[].forEach.call(n.querySelectorAll('.pdfthumb[data-pdf]'),function(t){t.setAttribute('data-done','1');});};var mo=new MutationObserver(function(ms){ms.forEach(function(m){[].forEach.call(m.addedNodes,mark);});});mo.observe(document.documentElement,{childList:true,subtree:true});document.addEventListener('DOMContentLoaded',function(){mark(document.body);setTimeout(function(){mo.disconnect();},0);});}catch(e){}})();</script><?php /* the older 96px drawer at the foot of job.php leaves the PDFs to clientdocs.js (it would download every PDF, even a 26 MB scan) */ ?>
<link rel="stylesheet" href="clientdocs.css?v=<?=$__cdv?>">
<script src="clientdocs.js?v=<?=$__cdv?>" defer></script>
<?php } ?>
<?php
// v2.8: an owner on the team page can draw it as any one of the team. Nobody else sees the bar.
if ($__role === 'team' && !empty($owner) && is_file(__DIR__ . '/teamview.js')){
  $__tv = ['owner' => true, 'me' => (string)($_GET['me'] ?? ''), 'team' => []];
  foreach (($job['team'] ?? []) as $__tm){
    $__id = (string)($__tm['id'] ?? '');
    if ($__id === '' || (function_exists('rl1_on_team') && !rl1_on_team($__tm))) continue;   // RL1: "view as" lists only people on the team page
    $__tv['team'][] = ['id' => $__id, 'name' => (string)($__tm['name'] ?? 'Team member'), 'role' => (string)($__tm['role'] ?? '')];
  }
  if ($__tv['team']){ $__tvv = max((int)(@filemtime(__DIR__ . '/teamview.js') ?: 1), (int)(@filemtime(__DIR__ . '/teamview.css') ?: 1)); ?>
<script>window.WP_TEAMVIEW=<?=json_encode($__tv, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)?>;</script>
<link rel="stylesheet" href="teamview.css?v=<?=$__tvv?>">
<script src="teamview.js?v=<?=$__tvv?>" defer></script>
<?php }
} ?>
<?php
// v2.7: an unread count on Messages and a banner, so a message from Wallaby is not sat on unnoticed.
if ($__role === 'client' && function_exists('wmsg_unread') && is_file(__DIR__ . '/msgs.js')){
  $__un = function_exists('mc1_unread_for') ? mc1_unread_for($job, wmsg_unread($job)) : wmsg_unread($job);   // MC1.2: each client's own count
  $__prev = '';
  if ($__un > 0){
    for ($__i = count($job['messages'] ?? []) - 1; $__i >= 0; $__i--){
      if ((($job['messages'][$__i]['from'] ?? 'client') === 'owner')){ $__prev = (string)($job['messages'][$__i]['text'] ?? ''); break; }
    }
    if (function_exists('mb_substr') && mb_strlen($__prev) > 90) $__prev = mb_substr($__prev, 0, 88) . '...';
  }
  $__mv = max((int)(@filemtime(__DIR__ . '/msgs.js') ?: 1), (int)(@filemtime(__DIR__ . '/msgs.css') ?: 1));  // v2.8.2
  $__mcfg = ['slug' => (string)($job['slug'] ?? ''), 'k' => (string)($job['clientkey'] ?? ''),
    'unread' => $__un, 'brand' => (string)($b['name'] ?? 'us'), 'preview' => $__prev] + ((function_exists('mc1_on_job') && mc1_on_job($job)) ? ['mc1' => 1] : []);   // MC1.2: every way into Messages counts (a job without MC1: the same as before)
?>
<script>window.WP_MSGS=<?=json_encode($__mcfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)?>;</script>
<?php } if (is_file(__DIR__ . '/msgs.js')){ $__mv2 = max((int)(@filemtime(__DIR__ . '/msgs.js') ?: 1), (int)(@filemtime(__DIR__ . '/msgs.css') ?: 1)); ?>
<link rel="stylesheet" href="msgs.css?v=<?=$__mv2?>">
<script src="msgs.js?v=<?=$__mv2?>" defer></script>
<?php } ?>
<noscript><style>html.wps-pre main, html.wps-pre body > .job{visibility:visible!important}</style></noscript>
<?php
