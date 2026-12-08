<?php
/* sign_room.php (pack CX4, updated in CX5) - the signing room. A page of its own with no menu: the agreement on one side, a checklist
   on the other (read to the end, the ticks, the signature). It posts to job.php's client_approve, so the checks, the
   record and the signed PDF are exactly the ones the portal already uses; job.php sends the client back here, to a
   receipt. Every owner signs on the same login, one after the other (Winston's 1B).
   CX5 (Winston's A): summary cards above the agreement (the pool, the price, every line included, the drawings),
   and the agreement with every exhibit as one download, before and after signing (cx_terms.php, cx_book.js). */
require_once __DIR__ . '/lib.php';
$slug = (string)($_REQUEST['j'] ?? '');
$job = load_job($slug);
if (!$job) { http_response_code(404); exit('Job not found. Check the link or call the office.'); }
$b = job_brand($job);
if (is_file(__DIR__ . '/contract_sign.php')) require_once __DIR__ . '/contract_sign.php';
$isClient = !empty($job['clientkey']) && hash_equals((string)$job['clientkey'], (string)($_REQUEST['k'] ?? ''));
if (!$isClient) { http_response_code(403); exit('This link is for the client of this project. Use the link in your email, or call the office.'); }
portal_require_job_login($job);
portal_session();
$_SESSION['wp_files'][$job['slug']] = ['c' => true, 'p' => false, 't' => false, 'o' => is_admin()];   // the signed copy downloads through the same gate as the project page
if (!function_exists('cx4_room_url')) { http_response_code(500); exit('The signing room is not installed. Call the office.'); }

$cid = (string)($_GET['c'] ?? ''); $ver = (int)($_GET['v'] ?? 0);
$hit = cx4_find_item($job, $cid, $ver);
$h = 'cx4_h';
$project = cx4_project_url($job);
if ($hit && function_exists('cx4_finalise_retry')) cx4_finalise_retry($job, $hit[0], $hit[1], $b);   // the signed copy, if it failed the first time
$it = $hit ? $job['sections'][$hit[0]]['items'][$hit[1]] : null;
$sec = $hit ? $job['sections'][$hit[0]] : null;
$st = $it ? cx4_state($job, $it) : null;
$title = $it ? cx4_title($it) : 'Agreement';
$err = mb_substr((string)($_GET['err'] ?? ''), 0, 240);
$doneIdx = isset($_GET['done']) ? (int)$_GET['done'] : null;
$asIdx = isset($_GET['as']) ? (int)$_GET['as'] : null;
$files = 'cfile.php?j=' . rawurlencode($job['slug']) . '&f=';

$view = 'missing';
if ($it) {
  if ($st['complete']) $view = 'complete';
  elseif ($st['superseded']) $view = 'superseded';
  elseif ($doneIdx !== null) $view = 'receipt';
  elseif ($st['expired']) $view = 'expired';
  elseif ($st['stale']) $view = 'stale';
  else $view = 'sign';
}
$left = $it ? array_values(array_filter($st['signers'], fn($s) => empty($s['ap']))) : [];
$just = null;
if ($it && $doneIdx !== null) foreach ($st['signers'] as $s) if ($s['idx'] === $doneIdx && !empty($s['ap'])) $just = $s;
if (is_file(__DIR__ . '/nx_lib.php')) require_once __DIR__ . '/nx_lib.php';   // NX1
$ivals = ($it && function_exists('contract_item_vals')) ? contract_item_vals($job, $it) : null;   // CX5: this version's values
$acks = ($it && function_exists('cx_ack_items')) ? cx_ack_items($it['contract'], $ivals) : [];
$cx = ($it && ($view === 'sign' || ($view === 'expired' && function_exists('nx_room_closed'))) && function_exists('contract_inline_html')) ? contract_inline_html($job, $it) : null;   // NX1: a closed one can still be read
if ($cx && !empty($cx['ok']) && function_exists('cx5_room_anchors')) $cx['body'] = cx5_room_anchors($cx['body']);   // CX5: the cards link into the agreement
$book = ($it && function_exists('cx5_book')) ? cx5_book($job, $it, $ivals) : null;   // CX5: everything as one PDF
$cards = ($it && $view === 'sign' && function_exists('cx5_room_cards')) ? cx5_room_cards($job, $it, $ivals, $book ? cx5_book_button($book, $it, $job, 'Download everything as one PDF') : '') : '';
$first = $left[0] ?? null;
if ($asIdx !== null) foreach ($left as $s) if ($s['idx'] === $asIdx) $first = $s;
if ($asIdx === null && $it && function_exists('tc1_room_first')) $first = tc1_room_first($job, $it, $left, $first);   // TC1: starts on the person signed in
$multi = !empty($it['signers']);
$me = function_exists('current_user') ? current_user() : null;
$staffNote = ($me && ($me['role'] ?? '') !== 'client') ? 'You are signed in as ' . trim((string)($me['name'] ?? 'the office')) . ', an office login. This is the room your client sees. A signature made here is recorded under your login on the certificate.' : '';
$bar = function($st){ $o = '<div class="sr-bar" aria-hidden="true">'; foreach ($st['signers'] as $s) $o .= '<i' . (!empty($s['ap']) ? ' class="on"' : '') . '></i>'; return $o . '</div>'; };
$chips = function($st, $next = null) use ($h){
  $o = '<div class="sr-chips">';
  foreach ($st['signers'] as $s) {
    if (!empty($s['ap'])) $o .= '<span class="sr-chip ok">&#10003; ' . $h($s['name']) . ': signed</span>';
    else $o .= '<span class="sr-chip">&#9675; ' . $h($s['name']) . ($next && $next['idx'] === $s['idx'] ? ': next' : ': to sign') . '</span>';
  }
  return $o . '</div>';
};
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="robots" content="noindex,nofollow">
<title><?=$h($title)?> &middot; <?=$h($b['name'] ?? 'Wallaby')?></title>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500;600&family=Jost:wght@400;500;600&display=swap" rel="stylesheet">
<?php if ($cx && !empty($cx['ok'])) echo '<style>' . str_replace('.cx-wrap', '.sr-doc', $cx['css']) . '</style>'; /* the agreement's own sheet first; the room's rules below come after it and win */ ?>
<style>
:root{--forest:#1b2a22;--green:#2c6437;--greenBg:#e8f1e8;--greenLine:#b9d6bd;--ivory:#f6f2ea;--paper:#fbf9f4;--sand:#ece4d6;--ink:#23271f;--muted:#6b6f64;--bronze:#b08850;--gold:#d8b878;--goldBg:#f7eedb;--line:#e0d8c8;--red:#a33b2e;--redBg:#f6e4df}
*{box-sizing:border-box}
html,body{margin:0;background:var(--ivory);color:var(--ink);font:16px/1.55 Jost,system-ui,-apple-system,"Segoe UI",sans-serif}
a{color:var(--green)}
:focus-visible{outline:2px solid var(--forest);outline-offset:2px}
.sr-top{background:var(--paper);border-bottom:2px solid var(--bronze);padding:12px max(16px,env(safe-area-inset-left)) 12px max(16px,env(safe-area-inset-right));display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
.sr-brand{font:600 24px/1.1 "Cormorant Garamond",Georgia,serif;color:var(--forest)}
.sr-back{font-size:15px;font-weight:500;text-decoration:none;display:inline-flex;align-items:center;min-height:44px}
.sr{max-width:1240px;margin:0 auto;padding:20px 16px 120px;display:flex;flex-direction:column;gap:18px}
.sr h1{font:600 32px/1.15 "Cormorant Garamond",Georgia,serif;color:var(--forest);margin:0;text-wrap:balance}
.sr-sub{color:var(--muted);font-size:15px}
.sr-grid{display:grid;grid-template-columns:minmax(0,1fr) 380px;gap:20px;align-items:start}
.sr-doc{background:#fff;border:1px solid var(--line);border-radius:12px;padding:22px 26px;max-height:calc(100vh - 170px);overflow:auto;font:15px/1.55 Calibri,Carlito,"Segoe UI",system-ui,sans-serif;color:#23271F}
.sr-doc .cx-doc{max-width:none;margin:0;padding:0;box-shadow:none;background:#fff}
.sr-end{margin-top:18px;padding:12px;border-top:1px dashed var(--line);text-align:center;color:var(--muted);font:14px/1.4 Jost,sans-serif}
.sr-panel{position:sticky;top:16px;background:#fff;border:1px solid var(--line);border-radius:12px;padding:18px;display:flex;flex-direction:column;gap:14px}
.sr-panel h2{font:600 24px/1.15 "Cormorant Garamond",Georgia,serif;color:var(--forest);margin:0}
.sr-chips{display:flex;gap:8px;flex-wrap:wrap}
.sr-chip{display:inline-flex;align-items:center;gap:6px;font-size:14px;font-weight:600;padding:4px 10px;border-radius:6px;background:var(--goldBg);color:#7a5a25}
.sr-chip.ok{background:var(--greenBg);color:var(--green)}
.sr-trk{display:flex;gap:6px}
.sr-trk span{flex:1;text-align:center;font-size:14px;font-weight:600;padding:6px 4px;border-radius:6px;background:var(--sand);color:var(--muted)}
.sr-trk span.on{background:var(--greenBg);color:var(--green)}
.sr-trk span.now{background:var(--goldBg);color:#7a5a25}
.sr-lbl{font-size:12px;font-weight:600;letter-spacing:.1em;text-transform:uppercase;color:var(--muted);margin:0}
.sr-field{display:flex;flex-direction:column;gap:6px}
.sr-field select,.sr-field input{font:inherit;font-size:16px;min-height:46px;padding:10px 12px;border:1px solid #cdbfa8;border-radius:10px;background:var(--paper);color:var(--ink);width:100%}
.sr-item{display:flex;gap:12px;align-items:flex-start;padding:10px;border:1px solid var(--line);border-radius:10px;cursor:pointer;background:var(--paper);min-height:48px}
.sr-item input{flex:0 0 auto;width:24px;height:24px;margin:1px 0 0;accent-color:var(--green)}
.sr-item b{display:block;font-size:16px}
.sr-item small{display:block;font-size:14px;color:var(--muted);line-height:1.45}
.sr-item.auto{cursor:default}
.sr-item.done{border-color:var(--greenLine);background:var(--greenBg)}
.sr-tolink{font-size:14px;background:none;border:0;padding:0;color:var(--green);text-decoration:underline;cursor:pointer;font-family:inherit;min-height:32px;text-align:left}
.sr-pad{position:relative;border:1px dashed var(--bronze);border-radius:10px;background:var(--paper);height:150px;touch-action:none}
.sr-pad canvas{width:100%;height:100%;display:block;border-radius:10px;cursor:crosshair}
.sr-ghost{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;color:var(--bronze);font-weight:600;pointer-events:none}
.sr-padrow{display:flex;justify-content:space-between;align-items:center;font-size:14px;color:var(--muted)}
.sr-padrow button{font:inherit;font-size:14px;background:#fff;border:1px solid var(--line);border-radius:8px;padding:8px 14px;min-height:40px;cursor:pointer}
.sr-go{font:600 17px/1 Jost,sans-serif;background:var(--green);color:#fff;border:0;border-radius:12px;min-height:52px;padding:14px 20px;cursor:pointer;width:100%}
.sr-go[disabled]{opacity:.45;cursor:not-allowed}
.sr-why{font-size:14px;color:var(--muted);text-align:center;margin:-6px 0 0}
.sr-err{background:var(--redBg);color:var(--red);border-radius:10px;padding:12px 14px;font-weight:500}
.sr-card{background:var(--greenBg);border:1px solid var(--greenLine);border-radius:16px;padding:22px;display:flex;flex-direction:column;gap:14px;max-width:640px;width:100%;margin:0 auto}
.sr-card.plain{background:#fff;border-color:var(--line)}
.sr-card h1 .tick{color:var(--green);margin-right:8px}
.sr-rows{display:grid;grid-template-columns:auto 1fr;gap:6px 18px;font-size:16px}
.sr-rows span{color:var(--muted)}
.sr-bar{display:flex;gap:6px}.sr-bar i{flex:1;height:8px;border-radius:4px;background:var(--sand)}.sr-bar i.on{background:var(--green)}
.sr-hand{display:flex;gap:12px;align-items:center;background:#fff;border:1px dashed var(--bronze);border-radius:12px;padding:12px 14px}
.sr-hand svg{flex:0 0 32px;height:32px;color:var(--bronze)}
.sr-btn{display:flex;align-items:center;justify-content:center;min-height:52px;background:var(--green);color:#fff;border-radius:12px;padding:14px 20px;font:600 17px/1.2 Jost,sans-serif;text-decoration:none;text-align:center}
.sr-btn.ghost{background:#fff;color:var(--green);border:1px solid var(--green)}
.sr-note{font-size:14px;color:var(--muted);text-align:center}
.sr-dock{display:none}
@media (max-width:900px){
  .sr-grid{grid-template-columns:minmax(0,1fr)}
  .sr-grid > *{min-width:0}
  .sr-doc{max-height:none;overflow:visible;padding:18px 16px;overflow-wrap:anywhere}
  .sr-doc .cx-doc{min-width:0;width:auto;margin:0;padding:0}
  .sr-doc table{max-width:100%}
  .sr-panel{position:static}
  .sr h1{font-size:28px}
  .sr-dock{display:flex;position:fixed;left:0;right:0;bottom:0;z-index:20;background:#fff;border-top:1px solid var(--line);box-shadow:0 -4px 16px rgba(27,42,34,.08);padding:10px 16px calc(10px + env(safe-area-inset-bottom,0px));gap:10px;align-items:center}
  .sr-dock .sr-trk{flex:1}
  .sr-dock button{font:600 15px/1 Jost,sans-serif;background:var(--green);color:#fff;border:0;border-radius:10px;min-height:44px;padding:10px 14px;cursor:pointer;white-space:nowrap}
  .sr-dock.hide{display:none}
}
@media (prefers-reduced-motion:no-preference){html{scroll-behavior:smooth}}
.sr-staff{background:var(--goldBg);border:1px solid var(--gold);border-radius:10px;padding:10px 12px;font-size:14px;color:#7a5a25}
.sr-left{display:flex;flex-direction:column;gap:16px;min-width:0}
.sr-alone{font-size:14px;text-align:center}
<?= function_exists('cx5_room_css') ? cx5_room_css() : '' /* CX5 */ ?>
</style>
</head>
<body>
<header class="sr-top"><span class="sr-brand"><?=$h($b['name'] ?? 'Wallaby')?></span><a class="sr-back" href="<?=$h($project)?>">&#8592; Back to my project</a></header>
<main class="sr">
<?php if ($view === 'missing'){ ?>
  <div class="sr-card plain"><h1>This agreement is not waiting for a signature</h1><p>It may have been replaced by a newer version. Your project page has everything that needs you.</p><a class="sr-btn" href="<?=$h($project)?>">Go to my project</a><p class="sr-note">Questions? Call the office at <?=CX4_OFFICE_TEL?>.</p></div>
<?php } elseif ($view === 'superseded'){ ?>
  <div class="sr-card plain"><h1><?=$h($title)?></h1><p><?=$h(cx4_superseded_msg())?></p><a class="sr-btn" href="<?=$h($project)?>">Go to my project</a><p class="sr-note">Questions? Call the office at <?=CX4_OFFICE_TEL?>.</p></div>
<?php } elseif ($view === 'expired' && function_exists('nx_room_closed')){ echo nx_room_closed($job, $it, $st, $title, $cx, $project);   /* NX1: read it, and ask for it again */ ?>
<?php } elseif ($view === 'expired' || $view === 'stale'){ ?>
  <div class="sr-card plain"><h1><?=$h($title)?></h1><p><?= $view === 'expired' ? 'This agreement was open for signature until ' . $h($st['until']) . ' and has now closed. Call the office at ' . CX4_OFFICE_TEL . ' and we will send it again.' : $h(function_exists('cx_stale_msg') ? cx_stale_msg() : '') ?></p><a class="sr-btn ghost" href="<?=$h($project)?>">Back to my project</a></div>
<?php } elseif ($view === 'complete'){ ?>
  <div class="sr-card">
    <?php if ($just){ ?><p class="sr-sub" style="margin:0">Thank you, <?=$h(cx4_first($just['name']))?>. Your signature is recorded.</p><?php } ?>
    <h1><span class="tick">&#10003;</span>Your <?=$h($title)?> is signed</h1>
    <div class="sr-rows">
      <?php foreach ($st['signers'] as $s){ ?><span><?=$h($s['name'])?></span><b><?=$h(cx4_when($s['ap']))?></b><?php } ?>
      <?php if (!empty($it['csig']['iso']) && ($t = strtotime((string)$it['csig']['iso']))){ ?><span><?=$h($b['name'] ?? 'Wallaby')?></span><b><?=$h(date('M j, Y', $t))?>, when sent</b><?php } ?>
    </div>
    <?=$bar($st)?>
    <?php if (!empty($it['signed_at']) || empty($it['csig'])){ /* an agreement signed before this update keeps its download as it was */ ?>
    <?php if ($book && !empty($it['signed_at'])){ /* CX5: the agreement, the drawings and the proposal, one PDF, the certificate last */ ?>
    <?=cx5_book_button($book, $it, $job, 'Download your signed agreement, with every exhibit', 'cx5-bk primary')?>
    <a class="sr-alone" href="<?=$h($files . rawurlencode((string)$it['file']))?>">Or just the signed agreement, without the drawings</a>
    <?php } else { ?>
    <a class="sr-btn" href="<?=$h($files . rawurlencode((string)$it['file']))?>">Download your signed agreement</a>
    <?php } ?>
    <p class="sr-note"><?= trim((string)($job['client_email'] ?? '')) !== '' ? 'We have emailed you a copy too. ' : '' ?>Your signed copy stays on your project page.</p>
    <?php } else { ?>
    <p class="sr-note">Every signature is recorded. Your signed copy is not ready yet. We will email it to you as soon as it is.</p>
    <?php } ?>
    <a class="sr-btn ghost" href="<?=$h($project)?>">Back to my project</a>
  </div>
<?php } elseif ($view === 'receipt'){ $next = $left[0] ?? null; ?>
  <div class="sr-card">
    <h1><span class="tick">&#10003;</span>Thank you<?= $just ? ', ' . $h(cx4_first($just['name'])) : '' ?></h1>
    <?php if ($just){ ?><div class="sr-rows"><span>Signed</span><b><?=$h(cx4_when($just['ap']))?></b><?php if (!empty($just['ap']['acks'])){ $tt = []; foreach ($acks as $a) if (isset($just['ap']['acks'][$a['key']])) $tt[] = $a['title']; if ($tt){ ?><span>Ticked</span><b><?=$h(implode(', ', $tt))?></b><?php } } ?></div><?php } ?>
    <?=$bar($st)?>
    <?=$chips($st, $next)?>
    <?php if ($next){ ?>
    <div class="sr-hand"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="7" y="2" width="10" height="20" rx="2"/><path d="M11 18h2"/></svg><div><b>Now hand this to <?=$h(cx4_first($next['name']))?></b><div class="sr-sub"><?=$h(cx4_first($next['name']))?> signs on this same screen.</div></div></div>
    <a class="sr-btn" href="<?=$h(cx4_room_url($job, $it['contract'], (int)$it['cver'], ['as' => $next['idx']]))?>"><?=$h(cx4_first($next['name']))?> signs now</a>
    <p class="sr-note"><?= (function_exists('tc1_receipt_note') && ($tc1R = tc1_receipt_note($job, $it, $next)) !== '') ? $h($tc1R) : 'Not together right now? ' . $h(cx4_first($next['name'])) . ' can sign later from the same login, from the card on your project page.' /* TC1 */ ?></p>
    <?php } ?>
    <a class="sr-btn ghost" href="<?=$h($project)?>">Back to my project</a>
  </div>
<?php } else { /* sign */ ?>
  <div><h1><?=$h($title)?></h1><div class="sr-sub"><?= $st['until'] !== '' ? 'Open for signature until ' . $h($st['until']) . '. ' : '' ?>Read it to the end, <?= $acks ? 'tick each box, ' : '' ?>then sign.</div></div>
  <?php if ($err !== ''){ ?><div class="sr-err" role="alert"><?=$h($err)?></div><?php } ?>
  <div class="sr-grid">
    <div class="sr-left"><?=$cards /* CX5: design A, the main points first */?>
    <div class="sr-doc" id="sr-doc" tabindex="0" aria-label="The agreement">
      <?php if ($cx && !empty($cx['ok'])){ ?><div class="cx-doc"><?=$cx['body']?></div><?php } else { ?><p>The agreement could not be shown here. <a href="<?=$h($files . rawurlencode((string)$it['file']))?>">Open it as a PDF</a>.</p><?php } ?>
      <div class="sr-end" id="sr-end">End of the agreement</div>
    </div></div>
    <form class="sr-panel" id="sr-form"<?= (function_exists('tc1_own_phone') && tc1_own_phone($job, $it)) ? ' data-tc1="1"' : '' /* TC1 */ ?> method="post" action="job.php?<?=$h(http_build_query(['j' => $job['slug'], 'k' => $job['clientkey']]))?>" novalidate>
      <h2>Sign the agreement</h2>
      <?php if ($staffNote !== ''){ ?><p class="sr-staff" id="sr-staff"><?=$h($staffNote)?></p><?php } ?>
      <?php if ($st['total'] > 1){ ?><?=$chips($st, $first)?><?php } ?>
      <div class="sr-trk" id="sr-trk"><span data-s="read">Read</span><span data-s="tick">Tick</span><span data-s="sign">Sign</span></div>
      <input type="hidden" name="act" value="client_approve">
      <input type="hidden" name="csrf" value="<?=$h(csrf_token())?>">
      <input type="hidden" name="j" value="<?=$h($job['slug'])?>">
      <input type="hidden" name="k" value="<?=$h($job['clientkey'])?>">
      <input type="hidden" name="sec" value="<?=$h($sec['id'] ?? '')?>">
      <input type="hidden" name="file" value="<?=$h($it['file'])?>">
      <input type="hidden" name="sig" id="sr-sig" value="">
      <input type="hidden" name="cx_room" value="1">
      <input type="hidden" name="cx_c" value="<?=$h($it['contract'])?>">
      <input type="hidden" name="cx_v" value="<?=(int)$it['cver']?>">
      <?php if ($multi){ ?>
      <div class="sr-field"><label class="sr-lbl" for="sr-who">Signing as</label>
        <select name="signer" id="sr-who"><?php foreach ($left as $s){ ?><option value="<?=(int)$s['idx']?>"<?= function_exists('tc1_option_attr') ? tc1_option_attr($job, $it, (int)$s['idx']) : '' /* TC1 */ ?><?= $first && $first['idx'] === $s['idx'] ? ' selected' : '' ?>><?=$h($s['name'])?></option><?php } ?></select></div>
      <?php } ?>
      <div class="sr-field"><label class="sr-lbl" for="sr-name">Your full name</label><input type="text" name="name" id="sr-name" autocomplete="name" value="<?=$h($first['name'] ?? '')?>"></div>
      <div class="sr-item auto" id="sr-read"><input type="checkbox" id="sr-readbox" disabled aria-label="Read to the end"><span><b>Read to the end</b><small id="sr-readhint">This ticks itself when you reach the end of the agreement.</small><button type="button" class="sr-tolink" id="sr-toend">Take me to the end</button></span></div>
      <?php foreach ($acks as $a){ ?>
      <label class="sr-item"><input type="checkbox" name="cx_ack[]" value="<?=$h($a['key'])?>" class="sr-ack"><span><b><?=$h($a['title'])?><?= $a['where'] !== '' ? ' <small style="display:inline;font-weight:400">' . $h($a['where']) . '</small>' : '' ?></b><small><?=$h($a['text'])?></small></span></label>
      <?php } ?>
      <div class="sr-field"><span class="sr-lbl">Your signature</span>
        <div class="sr-pad"><canvas id="sr-pad" aria-label="Draw your signature here"></canvas><div class="sr-ghost" id="sr-ghost">&#10007; Sign here</div></div>
        <div class="sr-padrow"><span>With your finger or mouse</span><button type="button" id="sr-clear">Clear</button></div>
      </div>
      <?php if (function_exists('si_code_send')){ /* SIGNIN: a 6-digit code emailed to the signer, typed in before the signature is taken */ ?>
      <div class="sr-field" id="sr-codebox"><span class="sr-lbl">Prove it is you</span>
        <div class="sr-coderow"><input type="text" name="si_code" id="sr-code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]*" placeholder="6-digit code"><button type="button" id="sr-getcode">Email me a code</button></div>
        <small class="sr-codehint" id="sr-codehint"><?= (function_exists('tc1_code_hint') && ($tc1H = tc1_code_hint($job, $it)) !== '') ? $h($tc1H) : 'We email a 6-digit code to the address on this project. Type it here, then sign. It is recorded on the signature page.' ?></small>
      </div>
      <style>.sr-coderow{display:flex;gap:8px}.sr-coderow input{flex:1;min-width:0;letter-spacing:.18em;font-size:18px}.sr-coderow button{font:600 15px/1 Jost,sans-serif;background:var(--paper);color:var(--ink);border:1px solid #cdbfa8;border-radius:10px;padding:0 14px;min-height:46px;cursor:pointer;white-space:nowrap}.sr-coderow button[disabled]{opacity:.55;cursor:default}.sr-codehint{display:block;font-size:14px;color:var(--muted);line-height:1.45}.sr-codehint.ok{color:var(--green)}.sr-codehint.bad{color:#7c2d21}</style>
      <script>(function(){ var b = document.getElementById('sr-getcode'), h = document.getElementById('sr-codehint'), f = document.getElementById('sr-form'); if (!b) return;
        b.addEventListener('click', function(){ b.disabled = true; b.textContent = 'Sending...'; var fd = new FormData(); fd.append('act', 'code'); fd.append('j', f.j.value); fd.append('k', f.k.value); <?= (function_exists('tc1_own_phone') && tc1_own_phone($job, $it)) ? "if (f.signer) fd.append('signer', f.signer.value); fd.append('sec', f.sec.value); fd.append('file', f.file.value); fd.append('cx_c', f.cx_c.value); fd.append('cx_v', f.cx_v.value); /* TC1 */ " : '' ?>fd.append('csrf', f.csrf.value);
          fetch('signin.php', {method: 'POST', body: fd, credentials: 'same-origin'}).then(function(r){ return r.json(); }).then(function(d){
            if (d && d.ok){ h.className = 'sr-codehint ok'; if (d.skip){ var ci = document.getElementById('sr-code'); ci.value = '000000'; ci.dispatchEvent(new Event('input')); } h.textContent = d.skip ? 'You are signed in with the owner passcode, so no code is needed.' : 'Code emailed to ' + d.to + '. Check spam if it is not there in a minute, then type it above.'; b.textContent = 'Send again'; var n = 30; var t = setInterval(function(){ n--; if (n <= 0){ clearInterval(t); b.disabled = false; } }, 1000); document.getElementById('sr-code').focus(); }
            else { h.className = 'sr-codehint bad'; h.textContent = (d && d.err) || 'The code could not be sent. Try again.'; b.disabled = false; b.textContent = 'Email me a code'; }
          }).catch(function(){ h.className = 'sr-codehint bad'; h.textContent = 'The code could not be sent. Check your connection and try again.'; b.disabled = false; b.textContent = 'Email me a code'; });
        });
      })();</script>
      <?php } ?>
      <button type="submit" class="sr-go" id="sr-go" disabled>Sign</button>
      <p class="sr-why" id="sr-why">Read to the end, tick each box and sign to continue.</p>
    </form>
  </div>
  <div class="sr-dock" id="sr-dock"><div class="sr-trk" id="sr-trk2"><span data-s="read">Read</span><span data-s="tick">Tick</span><span data-s="sign">Sign</span></div><button type="button" id="sr-tosign">Go to signing</button></div>
<script>
(function(){
  var f = document.getElementById('sr-form'), go = document.getElementById('sr-go'), why = document.getElementById('sr-why');
  var who = document.getElementById('sr-who'), nm = document.getElementById('sr-name'), acks = [].slice.call(document.querySelectorAll('.sr-ack'));
  var readBox = document.getElementById('sr-readbox'), readItem = document.getElementById('sr-read'), end = document.getElementById('sr-end'), doc = document.getElementById('sr-doc');
  var cv = document.getElementById('sr-pad'), ghost = document.getElementById('sr-ghost'), ctx = cv.getContext('2d'), strokes = 0, drawing = false, read = false;
  // the signature is kept as lines (in parts of the box's width and height) and drawn again at once whenever the box
  // changes size, so a phone's address bar or a turn of the phone never wipes it, not even for a moment
  var paths = [], cur = null, W = 0, Hh = 0;
  var names = who ? [].map.call(who.options, function(o){ return o.text; }) : [];
  function first(n){ return (n || '').trim().split(/\s+/)[0] || ''; }
  function pen(){ ctx.lineWidth = 2.6; ctx.lineCap = 'round'; ctx.lineJoin = 'round'; ctx.strokeStyle = '#1b2a22'; }
  function redraw(){ ctx.clearRect(0, 0, W, Hh); pen(); paths.forEach(function(pt){ if (!pt.length) return; ctx.beginPath(); ctx.moveTo(pt[0][0] * W, pt[0][1] * Hh); for (var i = 1; i < pt.length; i++) ctx.lineTo(pt[i][0] * W, pt[i][1] * Hh); ctx.stroke(); }); }
  function size(){ var r = cv.getBoundingClientRect(), d = window.devicePixelRatio || 1, w = Math.round(r.width * d), h = Math.round(r.height * d); if (!r.width || !r.height || (w === cv.width && h === cv.height)) return; cv.width = w; cv.height = h; W = r.width; Hh = r.height; ctx.setTransform(d, 0, 0, d, 0, 0); redraw(); }
  size(); window.addEventListener('resize', size);
  function pos(e){ var r = cv.getBoundingClientRect(), t = e.touches ? e.touches[0] : e; return [(t.clientX - r.left) / (r.width || 1), (t.clientY - r.top) / (r.height || 1)]; }
  function start(e){ e.preventDefault(); size(); drawing = true; ghost.style.display = 'none'; cur = [pos(e)]; paths.push(cur); }
  function move(e){ if (!drawing) return; e.preventDefault(); var p = pos(e), q = cur[cur.length - 1]; cur.push(p); pen(); ctx.beginPath(); ctx.moveTo(q[0] * W, q[1] * Hh); ctx.lineTo(p[0] * W, p[1] * Hh); ctx.stroke(); strokes++; if (strokes === 5) upd(); }
  function stop(){ if (drawing){ drawing = false; upd(); } }
  cv.addEventListener('mousedown', start); cv.addEventListener('mousemove', move); window.addEventListener('mouseup', stop);
  cv.addEventListener('touchstart', start, {passive:false}); cv.addEventListener('touchmove', move, {passive:false}); cv.addEventListener('touchend', stop);
  document.getElementById('sr-clear').addEventListener('click', function(){ paths = []; cur = null; strokes = 0; redraw(); ghost.style.display = 'flex'; upd(); });
  function setRead(){ if (read) return; read = true; readBox.checked = true; readItem.classList.add('done'); document.getElementById('sr-readhint').textContent = 'Done. You reached the end.'; upd(); }
  if ('IntersectionObserver' in window){ new IntersectionObserver(function(es){ es.forEach(function(x){ if (x.isIntersecting) setRead(); }); }, {threshold: 0.6}).observe(end); }
  else { readBox.disabled = false; readBox.addEventListener('change', function(){ if (readBox.checked) setRead(); }); }
  document.getElementById('sr-toend').addEventListener('click', function(){ end.scrollIntoView({block: 'center'}); });
  if (who) who.addEventListener('change', function(){ var t = who.options[who.selectedIndex].text;<?= (function_exists('tc1_own_phone') && tc1_own_phone($job, $it)) ? " var tcO = who.options[who.selectedIndex].getAttribute('data-tc1-own') === '1', tcC = document.getElementById('sr-code'), tcH = document.getElementById('sr-codehint'), tcB = document.getElementById('sr-getcode'); if (tcC){ tcC.value = ''; if (tcH){ tcH.className = 'sr-codehint'; tcH.textContent = 'Press \"Email me a code\". It goes to ' + (tcO ? first(t) + '\\'s own email.' : 'the email of the person signed in.'); } if (tcB){ tcB.disabled = false; tcB.textContent = 'Email me a code'; } }   /* TC1 */" : '' ?> if (nm.value.trim() === '' || names.indexOf(nm.value.trim()) >= 0) nm.value = t; upd(); });
  nm.addEventListener('input', upd); acks.forEach(function(a){ a.addEventListener('change', function(){ a.closest('.sr-item').classList.toggle('done', a.checked); upd(); }); });
  function mark(trk, s){ [].forEach.call(trk.children, function(x){ var k = x.getAttribute('data-s'); x.className = s[k] === 1 ? 'on' : (s[k] === 2 ? 'now' : ''); x.textContent = (s[k] === 1 ? '✓ ' : '') + {read:'Read', tick:'Tick', sign:'Sign'}[k]; }); }
  function upd(){
    var ticked = acks.every(function(a){ return a.checked; }), signed = strokes >= 5, named = nm.value.trim().length > 1;
    var cd = document.getElementById('sr-code'), coded = !cd || cd.value.replace(/\D/g, '').length === 6; if (cd && !cd.__si){ cd.__si = 1; cd.addEventListener('input', upd); }   // SIGNIN: the 6-digit code
    var s = {read: read ? 1 : 2, tick: ticked ? 1 : (read ? 2 : 0), sign: (signed && named) ? 1 : (read && ticked ? 2 : 0)};
    mark(document.getElementById('sr-trk'), s); mark(document.getElementById('sr-trk2'), s);
    var ok = read && ticked && signed && named && coded;   // SIGNIN
    go.disabled = !ok;
    var who1 = first(who ? who.options[who.selectedIndex].text : nm.value);
    go.textContent = who1 ? 'Sign as ' + who1 : 'Sign';
    why.textContent = ok ? 'Your signature and the time are recorded when you press the button.' : (!read ? 'Read to the end of the agreement first.' : (!ticked ? 'Tick each box above.' : (!named ? 'Type your full name.' : (!signed ? 'Sign in the box.' : 'Press "Email me a code", then type the 6-digit code.'))));   // SIGNIN
  }
  f.addEventListener('submit', function(e){ if (go.disabled){ e.preventDefault(); return; } redraw(); document.getElementById('sr-sig').value = cv.toDataURL('image/png'); go.disabled = true; go.textContent = 'Signing...'; });
  var dock = document.getElementById('sr-dock');
  document.getElementById('sr-tosign').addEventListener('click', function(){ f.scrollIntoView({block: 'start'}); });
  if ('IntersectionObserver' in window){ new IntersectionObserver(function(es){ es.forEach(function(x){ dock.classList.toggle('hide', x.isIntersecting); }); }, {threshold: 0.15}).observe(f); }
  upd();
  var more = document.querySelector('.rc-more'), list = document.getElementById('rc-list');   // CX5: the included lines, five to start
  if (more && list) { list.classList.add('rc-cut'); more.addEventListener('click', function(){ var cut = list.classList.toggle('rc-cut'); more.setAttribute('aria-expanded', String(!cut)); more.textContent = cut ? 'See all ' + more.getAttribute('data-n') + ' lines' : 'Show fewer'; }); }
})();
</script>
<?php } ?>
</main>
</body>
</html>
