<?php
// leads.php (pack A2, 2026-10-06) - one Leads screen for every website form, and the roofing leads.
//
// Winston picked "a mix of 1 and 2" on 6 Oct (canvas "Portal Leads Designs"): one screen with a List / Board
// switch. List (the default): the leads down the left, the open lead on the right, stage buttons on top.
// Board: a column per stage; clicking a card opens the lead beside the board. Gold means nobody has replied yet.
//
//   ?view=list|board   ?g=customer|trade   ?site=pools|homes|dadu|deck|land|roof   ?stage=open|new|...|all
//   ?q=search          ?id=<lead id>       ?import=1 (owner: what the Odoo import would bring in)
//
// Who sees what: roofing leads keep their own rules (roof_leads, Sales sees its own). Website leads: the owner,
// plus anyone the owner switched on for that site on the Analytics screen. Checked on the server every time.
// Before A2 this was the Roofing leads board (v1.2); every roofing action still works the same way.
//
// N1 (2026-10-07, Winston's Option 3): "Notes and history" became "To-dos and notes". A lead has to-dos (the same
// to-dos as a job's, in data/todos.json, so they show on Today too) and one write box with a Note / To-do switch: write
// what happened, say what it is about, add the next step and tick off the one it was about, in one Save. The list, the
// board and the lead's header show the next step. The Edit form's Follow-up date and Notes box are gone: the first visit
// after the install turns each Follow-up date into a "Call back" to-do and each Notes box into a line in the history.
// "Make it a pool job" takes the lead's to-dos, with their notes, onto the job.

require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/lead_lib.php';
if (is_file(__DIR__ . '/roof_lib.php')) require_once __DIR__ . '/roof_lib.php';
require_admin();
require_cap('roof_leads');

$me = current_user();
$isOwner = ($me['role'] ?? '') === 'owner' || !empty($me['passcode']);
$csrf = csrf_token();
$flash = $_SESSION['wp_flash'] ?? ''; unset($_SESSION['wp_flash']);
$ok = function($m){ $_SESSION['wp_flash'] = $m; };
$self = 'leads.php';

$mySites = lead_sites_for($me);                       // website sites this login may see
$seesRoof = user_can('roof_leads');
$siteKeys = array_merge($mySites, $seesRoof ? ['roof'] : []);
$STAGE_KEYS = ['open', 'new', 'contacted', 'measured', 'quoted', 'contract_sent', 'won', 'lost', 'all'];

// Board is the main view (Winston's pick: "Board view, lead open beside it"); List is one click away.
// The last one picked is remembered in a cookie. Roofing-only logins keep the list they had before.
$vq = (string)($_GET['view'] ?? '');
if ($vq === 'list' || $vq === 'board'){
  $view = $vq;
  if (($_COOKIE['ld_view'] ?? '') !== $vq && !headers_sent())
    setcookie('ld_view', $vq, ['expires' => time() + 31536000, 'path' => rtrim(dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/portal/leads.php')), '/') . '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
} else {
  $cv = (string)($_COOKIE['ld_view'] ?? '');
  $view = ($cv === 'list' || $cv === 'board') ? $cv : ($mySites ? 'board' : 'list');
}
$g     = (($_GET['g'] ?? '') === 'trade') ? 'trade' : 'customer';
$site  = in_array((string)($_GET['site'] ?? ''), $siteKeys, true) ? (string)$_GET['site'] : '';
$stage = in_array((string)($_GET['stage'] ?? ''), $STAGE_KEYS, true) ? (string)$_GET['stage'] : 'open';
$q     = trim(mb_substr((string)($_GET['q'] ?? ''), 0, 80));
$id    = (string)($_GET['id'] ?? '');
$url = function(array $over = []) use ($self, $view, $g, $site, $stage, $q, $id){
  $p = array_merge(['view' => $view, 'g' => $g === 'customer' ? null : $g, 'site' => $site ?: null,
    'stage' => $stage === 'open' ? null : $stage, 'q' => $q ?: null, 'id' => $id ?: null], $over);
  $p = array_filter($p, fn($v) => $v !== null && $v !== '');
  return $self . ($p ? '?' . http_build_query($p) : '');
};
$back = function($leadId = null) use ($url){ header('Location: ' . $url(['id' => $leadId])); exit; };

// ---------------------------------------------------------------------------------------------- actions
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'){
  csrf_check();
  $act = (string)($_POST['act'] ?? '');

  if ($act === 'lead_create'){
    $where = (string)($_POST['site'] ?? 'roof');
    if (!in_array($where, $siteKeys, true)){ $ok('You cannot add leads for that website.'); $back(); }
    $in = ['name' => $_POST['name'] ?? '', 'email' => $_POST['email'] ?? '', 'phone' => $_POST['phone'] ?? '', 'street' => $_POST['address'] ?? '',
      'message' => $_POST['message'] ?? '', 'assigned_to' => (string)($_POST['assigned_to'] ?? '')];
    if ($where === 'roof'){
      $L = lead_create($in + ['source' => 'Office', 'source_detail' => 'Manual entry'], ['source_side' => 'office', 'notify' => false]);
    } else {
      $L = lead_intake_site($in + ['source' => 'Office', 'meta' => ['site' => $where, 'form' => 'Added by hand']]);
      if ($L){
        $merged = !empty($L['_merged']); unset($L['_merged'], $L['_photos']);
        $L['source'] = $merged ? $L['source'] : 'Office';
        if (empty($L['replied'])) $L['replied'] = time();   // you are already talking to them
        save_lead($L);
      }
    }
    if ($L){ $ok(!empty($merged) ? 'They were already a lead on that site, so this joined their lead.' : 'Lead added.'); $back($L['id']); }
    $ok('Could not add the lead.'); $back();
  }

  if ($act === 'import_run'){
    if (!$isOwner){ http_response_code(403); exit('Owner only.'); }
    require_once __DIR__ . '/lead_import_lib.php';
    $r = lead_import_run(90);
    if ($r['err'] !== ''){ $ok('Odoo did not answer, nothing was brought in: ' . $r['err']); header('Location: ' . $self . '?import=1'); exit; }
    $prev = is_file(DATA_DIR . '/leads-import.json') ? (array)json_decode((string)@file_get_contents(DATA_DIR . '/leads-import.json'), true) : [];
    $info = ($r['made'] + $r['linked'] > 0 || !$prev)
      ? ['ran' => time(), 'by' => (string)($me['id'] ?? 'owner'), 'made' => (int)($prev['made'] ?? 0) + $r['made'], 'linked' => (int)($prev['linked'] ?? 0) + $r['linked'], 'web' => $r['web']]
      : $prev;
    $info['checked'] = time();
    if (function_exists('portal_write_json')) portal_write_json(DATA_DIR . '/leads-import.json', $info);
    $ok('Brought in ' . $r['made'] . ' lead' . ($r['made'] === 1 ? '' : 's') . ' from Odoo' . ($r['linked'] ? ', linked ' . $r['linked'] . ' to leads already here' : '') . ($r['web'] ? ', and found the pages ' . $r['web'] . ' of them looked at' : '') . '. Odoo is unchanged.');
    header('Location: ' . $self); exit;
  }

  $lead = load_lead((string)($_POST['id'] ?? ''));
  if (!$lead || !lead_can_see($lead)){ $ok('Lead not found.'); $back(); }
  $isSite = lead_is_site($lead);

  if ($act === 'lead_save'){
    $lead['contact']['name'] = trim(mb_substr((string)($_POST['name'] ?? ''), 0, 120));
    $lead['contact']['email'] = trim(mb_substr((string)($_POST['email'] ?? ''), 0, 160));
    $lead['contact']['phone'] = trim(mb_substr((string)($_POST['phone'] ?? ''), 0, 40));
    $lead['property']['address'] = trim(mb_substr((string)($_POST['address'] ?? ''), 0, 200));
    if (array_key_exists('notes', $_POST)) $lead['notes'] = trim(mb_substr((string)$_POST['notes'], 0, 4000));
    if (array_key_exists('assigned_to', $_POST)) $lead['assigned_to'] = trim(mb_substr((string)$_POST['assigned_to'], 0, 120));
    if (array_key_exists('follow_up', $_POST)){ $fu = trim((string)$_POST['follow_up']); $lead['follow_up'] = $fu !== '' ? strtotime($fu) : null; }
    if ($isSite && in_array((string)($_POST['group'] ?? ''), ['customer', 'trade'], true)) $lead['group'] = (string)$_POST['group'];
    save_lead($lead); $ok('Saved.'); $back($lead['id']);
  }

  if ($act === 'lead_note'){
    if (function_exists('todo_note_and_next')){   // N1: the write box in Note mode
      $in = ['lead' => $lead['id'], 'text' => (string)($_POST['text'] ?? ($_POST['note_line'] ?? '')), 'about' => (string)($_POST['about'] ?? '')];
      $nt = trim((string)($_POST['next_title'] ?? ''));
      if ($nt !== ''){ $in['next_title'] = $nt; $in['next_due'] = (string)($_POST['next_due'] ?? ''); $in['next_who'] = (string)($_POST['next_who'] ?? 'me'); $in['tick'] = !empty($_POST['tick']) ? '1' : ''; }
      [$r, $err] = todo_note_and_next($in);
      if ($r) $ok(($r['note'] || $r['general'] ? 'Note saved' : 'Saved') . ($r['ticked'] ? ', "' . $r['ticked']['title'] . '" ticked off' : '') . ($r['next'] ? ', next step added: ' . $r['next']['title'] . ($r['next']['due'] !== '' ? ' by ' . date('D M j', strtotime($r['next']['due'])) : '') : '') . '.');
      else $ok($err);
      header('Location: ' . $url(['id' => $lead['id']]) . '#todos'); exit;
    }
    $t = trim(mb_substr((string)($_POST['note_line'] ?? ($_POST['text'] ?? '')), 0, 500));
    if ($t !== ''){
      lead_log($lead, 'note', $t, 'office');
      if ($isSite && empty($lead['replied'])) $lead['replied'] = time();   // a note means somebody is on it
      save_lead($lead); $ok('Note added.');
    }
    $back($lead['id']);
  }

  // N1: a to-do on the lead (the write box in To-do mode), and ticking one off or back on
  if ($act === 'lead_todo_add' && function_exists('todo_add')){
    $who = (string)($_POST['who'] ?? 'me');
    [$t, $err] = todo_add(['lead' => $lead['id'], 'title' => (string)($_POST['title'] ?? ''), 'due' => (string)($_POST['due'] ?? ''), 'who' => $who !== '' ? $who : 'me',
      'note' => (string)($_POST['note'] ?? ''), 'src_kind' => 'manual', 'src_label' => 'Added on the lead']);
    $ok($t ? 'To-do added: ' . $t['title'] . ($t['due'] !== '' ? ' by ' . date('D M j', strtotime($t['due'])) : '') . '. It shows on Today too.' : $err);
    header('Location: ' . $url(['id' => $lead['id']]) . '#todos'); exit;
  }
  if (in_array($act, ['lead_todo_done', 'lead_todo_undone'], true) && function_exists('todo_set_done')){
    $cur = todo_get((string)($_POST['tid'] ?? ''));
    if (!$cur || ($cur['lead'] ?? '') !== $lead['id']){ $ok('That to-do is not on this lead any more.'); $back($lead['id']); }
    [$t, $err] = todo_set_done($cur['id'], $act === 'lead_todo_done') + [null, ''];
    $ok($t ? ($act === 'lead_todo_done' ? 'Ticked off: ' . $t['title'] . '.' : 'Back on the list: ' . $t['title'] . '.') : $err);
    header('Location: ' . $url(['id' => $lead['id']]) . '#todos'); exit;
  }

  if ($act === 'lead_replied'){
    lead_mark_replied($lead, 'Replied.');
    save_lead($lead); $ok('Marked as replied.'); $back($lead['id']);
  }

  if ($act === 'lead_stage'){
    $st = (string)($_POST['stage'] ?? '');
    $reason = (string)($_POST['lost_reason'] ?? '');
    if (lead_set_stage($lead, $st, $reason)){ save_lead($lead); $ok('Stage updated.'); }
    else $ok('That stage is not valid.');
    $back($lead['id']);
  }

  if ($act === 'lead_measure' && !$isSite){
    $r = lead_measure($lead, ['solar' => !empty($_POST['solar'])]);
    save_lead($lead);
    $ok(!empty($r['ok']) ? 'Measurement stored.' : ('Measure failed: ' . ($r['error'] ?? 'unknown')));
    $back($lead['id']);
  }

  if ($act === 'lead_web' && $isSite && lead_can_see_web($lead)){
    $done = lead_web_refresh($lead, true);
    if ($done) save_lead($lead);
    $ok($done ? 'Pages updated from Matomo.' : 'Matomo did not answer. Showing what we had.');
    $back($lead['id']);
  }

  if ($act === 'lead_convert'){
    if (!user_can('create_job')) require_cap('create_job');
    $err = null;
    $job = $isSite ? lead_convert_site_job($lead, $err) : lead_convert_to_job($lead, $err);
    if ($job && function_exists('wt_lead_todos_to_job')){ $nTd = wt_lead_todos_to_job($lead['id'], $job['slug']); if ($nTd){ $ok('Job made: ' . $job['slug'] . '. ' . $nTd . ' to-do' . ($nTd === 1 ? '' : 's') . ' came across with ' . ($nTd === 1 ? 'its' : 'their') . ' notes.'); header('Location: ' . ($isSite ? 'quote.php?job=' : 'admin.php?job=') . rawurlencode($job['slug'])); exit; } }   // N1
    if ($job){ $ok('Job made: ' . $job['slug'] . '.'); header('Location: ' . ($isSite ? 'quote.php?job=' : 'admin.php?job=') . rawurlencode($job['slug'])); exit; }
    $ok($err ?: 'Could not make the job.'); $back($lead['id']);
  }

  if ($act === 'lead_delete'){
    if (!user_can('delete_job')){ $ok('Only the owner can delete a lead.'); $back($lead['id']); }
    lead_soft_delete($lead['id']); $ok('Lead moved to trash.'); $back();
  }

  $back();
}

// ---------------------------------------------------------------------------------------------- data
if (function_exists('wt_leads_migrate_once')) wt_leads_migrate_once();   // N1: once, after the install
$nextMap = function_exists('wt_lead_next_map') ? wt_lead_next_map() : [];
// N1: the next step, as a short line on the list and the board
$nextLine = function($r) use ($nextMap){
  if (!function_exists('wt_lead_next_map')) return '';
  $t = $nextMap[$r['id']] ?? null;
  if (!$t){
    if (in_array($r['stage'], ['won', 'lost'], true) || $r['job'] !== '') return '';
    return '<span class="nx muted">No next step yet</span>';
  }
  $d = $t['days'];
  if ($d === null) $chip = '<em class="tag t-plain">Next</em>';
  elseif ($d < 0) $chip = '<em class="tag t-late">' . abs($d) . ' day' . (abs($d) === 1 ? '' : 's') . ' late</em>';
  elseif ($d === 0) $chip = '<em class="tag t-wait">Today</em>';
  else $chip = '<em class="tag t-wait">Next</em>';
  return '<span class="nx">' . $chip . ' ' . esc(mb_strimwidth($t['title'], 0, 48, '…')) . ($t['due'] !== '' && ($d === null || $d > 0) ? ', ' . esc(date($d !== null && $d <= 6 ? 'D' : 'M j', strtotime($t['due']))) : '') . '</span>';
};
$open = null;
if ($id !== ''){
  $open = load_lead($id);
  if (!$open || !lead_can_see($open)) $open = null;
}
if ($open && lead_is_site($open)){
  $changed = false;
  if (lead_can_see_web($open) && !empty($open['web']['vid']) && lead_web_refresh($open, false, 12)) $changed = true;   // at most every 30 minutes
  if (user_can('all_jobs') && empty($open['odoo']['url']) && empty($open['odoo']['looked'])){ lead_odoo_link($open); $changed = true; }
  if ($changed) save_lead($open);
}

$base = ['group' => $g, 'site' => $site, 'q' => $q];
$rows = leads_rows($me, $base + ['stage' => $view === 'board' ? 'all' : $stage]);
$countG = ['customer' => 0, 'trade' => 0]; foreach (leads_rows($me, ['site' => $site, 'stage' => 'open', 'q' => $q]) as $r) $countG[$r['group'] === 'trade' ? 'trade' : 'customer']++;
$countSite = []; foreach (leads_rows($me, ['stage' => 'open', 'group' => $g, 'q' => $q]) as $r) $countSite[$r['site']] = ($countSite[$r['site']] ?? 0) + 1;
$all = leads_rows($me, ['group' => $g, 'site' => $site, 'q' => $q, 'stage' => 'all']);
$countStage = array_fill_keys(LEAD_STAGES, 0); $openN = 0; $waitN = 0;
foreach ($all as $r){ $countStage[$r['stage']] = ($countStage[$r['stage']] ?? 0) + 1; if (!in_array($r['stage'], ['won', 'lost'], true)) $openN++; if ($r['waiting']) $waitN++; }
$stageWord = function($st) use ($site, $mySites){ return $st === 'measured' ? (($site === 'roof' || !$mySites) ? 'Measured' : 'Site visit') : lead_stage_label($st); };
$ago = function($ts){
  $ts = (int)$ts; if (!$ts) return '';
  $d = time() - $ts;
  if ($d < 3600) return max(1, (int)floor($d / 60)) . 'm';
  if ($d < 86400 && date('Ymd', $ts) === date('Ymd')) return (int)floor($d / 3600) . 'h';
  if (date('Ymd', $ts) === date('Ymd', time() - 86400)) return 'Yesterday';
  return date(date('Y', $ts) === date('Y') ? 'M j' : 'M j, Y', $ts);
};
$viaCls = fn($k) => $k === 'ai' ? 't-ai' : 't-plain';
$viaShort = fn($r) => (($r['via_key'] ?? '') === 'direct' || ($r['via'] ?? '') === 'Typed in or a saved link') ? 'Typed in' : (string)$r['via'];
$siteName = fn($k) => LEAD_SITES[$k]['short'] ?? $k;
$importInfo = is_file(DATA_DIR . '/leads-import.json') ? json_decode((string)@file_get_contents(DATA_DIR . '/leads-import.json'), true) : null;
$showImport = $isOwner && isset($_GET['import']);
$preview = null;
if ($showImport){ require_once __DIR__ . '/lead_import_lib.php'; $preview = lead_import_preview(90); }
$hasOpen = (bool)$open;

?><!DOCTYPE html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">
<title>Leads</title>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500;600&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="leads.css?v=<?=(int)@filemtime(__DIR__ . '/leads.css')?>">
</head><body class="ld<?=$hasOpen ? ' ld-has-open' : ''?>">
<?php portal_nav('leads'); ?>
<?php $importBox = function() use ($isOwner, $mySites, $importInfo, $self){ if (!($isOwner && $mySites)) return; ?>
    <div class="imp-box">
      <?php if ($importInfo){ ?><p class="small muted">Website leads were brought in from Odoo on <?=esc(date('M j, g:i a', (int)$importInfo['ran']))?> (<?=(int)$importInfo['made']?> new, <?=(int)$importInfo['linked']?> linked).<?php if ((int)($importInfo['checked'] ?? 0) > (int)$importInfo['ran'] + 60) echo ' Last checked ' . esc(date('M j, g:i a', (int)$importInfo['checked'])) . '.'; ?></p><?php } ?>
      <a class="btn" href="<?=esc($self)?>?import=1#import"><?=$importInfo ? 'Check Odoo again' : 'Bring in the last 90 days from Odoo'?></a>
    </div>
<?php }; ?>
<main class="ld-main ld-v-<?=$view?>">
<?php if ($flash) echo '<div class="flash" role="status">' . esc($flash) . '</div>'; ?>

<header class="ld-head">
  <div class="ld-title">
    <h1>Leads</h1>
    <p class="sub"><?php
      if (!$mySites) echo 'Roofing leads' . ($view === 'board' ? ', by stage.' : ', newest first.') . ' Quote due within 24 hours of the enquiry.';
      elseif ($view === 'board') echo 'Every website form, by stage. A gold edge means nobody has replied yet. Click a card to open it.';
      else echo 'Every website form, newest first. Odoo still gets its own copy.'; ?></p>
  </div>
  <form method="get" class="ld-find" role="search">
    <?php foreach (['view' => $view, 'g' => $g === 'customer' ? '' : $g, 'site' => $site, 'stage' => $stage === 'open' ? '' : $stage] as $k => $v) if ($v !== '') echo '<input type="hidden" name="' . esc($k) . '" value="' . esc($v) . '">'; ?>
    <label for="ld-q">Find</label><input id="ld-q" type="search" name="q" value="<?=esc($q)?>" placeholder="Name, e-mail or phone">
  </form>
  <a class="btn go" href="#add" onclick="var d=document.getElementById('add');if(d){d.open=true;}">Add a lead</a>
</header>

<div class="ld-filters">
  <?php if ($mySites){ ?>
  <nav class="seg" aria-label="Who">
    <a href="<?=esc($url(['g' => null, 'id' => null]))?>"<?=$g === 'customer' ? ' class="on" aria-current="true"' : ''?>>Customers <span class="n"><?=$countG['customer']?></span></a>
    <a href="<?=esc($url(['g' => 'trade', 'id' => null, 'site' => $site === 'roof' ? null : $site]))?>"<?=$g === 'trade' ? ' class="on" aria-current="true"' : ''?>>Trade and partners <span class="n"><?=$countG['trade']?></span></a>
  </nav>
  <?php } ?>
  <nav class="chips" aria-label="Website">
    <a class="chip<?=$site === '' ? ' on' : ''?>" href="<?=esc($url(['site' => null, 'id' => null]))?>"<?=$site === '' ? ' aria-current="true"' : ''?>>All sites</a>
    <?php foreach ($siteKeys as $k){ if ($k === 'roof' && $g === 'trade') continue; ?>
    <a class="chip<?=$site === $k ? ' on' : ''?>" href="<?=esc($url(['site' => $k, 'id' => null]))?>"<?=$site === $k ? ' aria-current="true"' : ''?>><?=esc($siteName($k))?><?php if (!empty($countSite[$k])) echo ' <span class="n">' . (int)$countSite[$k] . '</span>'; ?></a>
    <?php } ?>
  </nav>
  <nav class="seg view" aria-label="View">
    <a href="<?=esc($url(['view' => 'list']))?>"<?=$view === 'list' ? ' class="on" aria-current="true"' : ''?>>List</a>
    <a href="<?=esc($url(['view' => 'board']))?>"<?=$view === 'board' ? ' class="on" aria-current="true"' : ''?>>Board</a>
  </nav>
</div>

<?php if ($view === 'list'){ ?>
<nav class="chips stages" aria-label="Stage">
  <a class="chip<?=$stage === 'open' ? ' on' : ''?>" href="<?=esc($url(['stage' => null, 'id' => null]))?>">Open <span class="n"><?=$openN?></span></a>
  <?php foreach (LEAD_STAGES as $st){ if (in_array($st, ['won', 'lost'], true) && !$countStage[$st]) continue; ?>
  <a class="chip<?=$stage === $st ? ' on' : ''?>" href="<?=esc($url(['stage' => $st, 'id' => null]))?>"><?=esc($stageWord($st))?> <span class="n"><?=(int)$countStage[$st]?></span></a>
  <?php } ?>
  <a class="chip<?=$stage === 'all' ? ' on' : ''?>" href="<?=esc($url(['stage' => 'all', 'id' => null]))?>">All</a>
</nav>
<?php } ?>

<?php if ($showImport && $preview){ ?>
<section class="card imp" id="import">
  <div class="sh"><h2>Website leads from the last 90 days in Odoo</h2><a class="btn" href="<?=esc($self)?>">Close</a></div>
  <?php if ($preview['err'] !== ''){ ?><p class="err"><?=esc($preview['err'])?></p><?php } else { $c = $preview['counts']; ?>
  <p class="small">Odoo is only read. <b><?=$c['import']?></b> will be brought in, <b><?=$c['link']?></b> will be linked to a lead already here, <b><?=$c['skip']?></b> are skipped. Brought-in leads keep Odoo's stage and do not count as waiting for a reply. Photos stay in Odoo: each lead links to its Odoo record.</p>
  <div class="tblwrap"><table class="imp-t">
    <thead><tr><th scope="col">Who</th><th scope="col">Site</th><th scope="col">Sent</th><th scope="col">Odoo stage</th><th scope="col">Here</th><th scope="col">What happens</th></tr></thead>
    <tbody>
    <?php foreach ($preview['rows'] as $r){ ?>
      <tr class="a-<?=esc($r['action'])?>"><td><?=esc($r['name'] !== '' ? $r['name'] : ($r['email'] ?: 'No name'))?><?php if ($r['group'] === 'trade') echo ' <em class="tag t-trade">Trade</em>'; ?></td>
        <td><?=esc($r['site'] !== '' ? $siteName($r['site']) : '-')?></td><td><?=esc(date('M j', $r['created']))?></td><td><?=esc($r['odoo_stage'] ?: '-')?></td>
        <td><?=$r['action'] === 'skip' ? '-' : esc($stageWord($r['stage']))?></td>
        <td><?=$r['action'] === 'import' ? 'Brought in' : ($r['action'] === 'link' ? 'Linked: ' . esc($r['why']) : 'Skipped: ' . esc($r['why']))?></td></tr>
    <?php } ?>
    <?php if (!$preview['rows']) echo '<tr><td colspan="6" class="muted">Odoo has no website leads from the last 90 days.</td></tr>'; ?>
    </tbody></table></div>
  <?php if ($c['import'] + $c['link'] > 0){ ?>
  <form method="post" class="inline" onsubmit="return confirm('Bring these leads in from Odoo? Odoo stays exactly as it is.');">
    <input type="hidden" name="csrf" value="<?=esc($csrf)?>"><input type="hidden" name="act" value="import_run">
    <button class="btn go" type="submit">Bring in <?=$c['import']?> lead<?=$c['import'] === 1 ? '' : 's'?></button>
  </form>
  <?php } ?>
  <?php } ?>
</section>
<?php } ?>

<div class="ld-body">
<?php if ($view === 'list'){ ?>
  <section class="ld-list card" aria-label="Leads">
    <div class="ld-listhead"><span><?=count($rows)?> <?=$stage === 'open' ? 'open' : esc(strtolower($stage === 'all' ? 'in all' : $stageWord($stage)))?></span><?php if ($waitN){ ?><span class="waitn"><i class="dot"></i><?=$waitN?> waiting for a reply</span><?php } ?></div>
    <?php if (!$rows){ ?><p class="empty muted"><?=$q !== '' ? 'Nobody matches that.' : 'No leads here yet.'?></p><?php } ?>
    <?php foreach ($rows as $r){
      $nm = $r['name'] !== '' ? $r['name'] : ($r['email'] !== '' ? $r['email'] : $r['id']);
      $sel = $open && $open['id'] === $r['id']; ?>
      <a class="row<?=$sel ? ' sel' : ''?>" href="<?=esc($url(['id' => $r['id']]))?>"<?=$sel ? ' aria-current="true"' : ''?>>
        <i class="dot<?=$r['waiting'] ? '' : ' off'?>"<?=$r['waiting'] ? ' title="Waiting for a reply"' : ''?>></i>
        <span class="rb">
          <span class="r1"><b><?=esc($nm)?></b><span class="age"><?=esc($ago(max($r['last'], $r['created'])))?></span></span>
          <span class="r2"><?=esc($r['form'] !== '' ? $r['form'] : ($r['site'] === 'roof' ? 'Roof replacement' : 'Website form'))?><?=$r['nforms'] > 1 ? ' · ' . (int)$r['nforms'] . ' forms' : ''?></span>
          <span class="r3"><em class="tag t-site"><?=esc($siteName($r['site']))?></em><?php if ($r['via'] !== '') echo '<em class="tag ' . $viaCls($r['via_key']) . '">' . esc($viaShort($r)) . '</em>'; ?><em class="tag t-plain"><?=esc($r['site'] === 'roof' && $r['stage'] === 'measured' ? 'Measured' : lead_stage_label($r['stage'], ['site' => $r['site']]))?></em><?php if ($r['job'] !== '') echo '<em class="tag t-job">Job</em>'; ?></span>
          <?=$nextLine($r)?>
        </span>
      </a>
    <?php } ?>
  </section>
<?php } else { ?>
  <section class="ld-board" aria-label="Board">
    <div class="cols">
    <?php foreach (['new', 'contacted', 'measured', 'quoted', 'contract_sent'] as $st){
      $col = array_values(array_filter($rows, fn($r) => $r['stage'] === $st)); ?>
      <div class="col" aria-label="<?=esc($stageWord($st))?>">
        <h2 class="colh"><span><?=esc($stageWord($st))?></span><span class="n"><?=count($col)?></span></h2>
        <?php if (!$col) echo '<p class="muted small">Empty</p>'; ?>
        <?php foreach ($col as $r){ $nm = $r['name'] !== '' ? $r['name'] : ($r['email'] !== '' ? $r['email'] : $r['id']); $sel = $open && $open['id'] === $r['id']; ?>
        <a class="bc<?=$r['waiting'] ? ' wait' : ''?><?=$sel ? ' sel' : ''?>" href="<?=esc($url(['id' => $r['id']]))?>"<?=$r['waiting'] ? ' title="Waiting for a reply"' : ''?>>
          <span class="r1"><b><?=esc($nm)?></b><span class="age"><?=esc($ago(max($r['last'], $r['created'])))?></span></span>
          <span class="r2"><?=esc($r['form'] !== '' ? $r['form'] : ($r['site'] === 'roof' ? 'Roof replacement' : 'Website form'))?></span>
          <span class="r3"><em class="tag t-site"><?=esc($siteName($r['site']))?></em><?php if ($r['via'] !== '') echo '<em class="tag ' . $viaCls($r['via_key']) . '">' . esc($viaShort($r)) . '</em>'; ?></span>
          <?=$nextLine($r)?>
        </a>
        <?php } ?>
      </div>
    <?php } ?>
    </div>
    <p class="muted small wl"><a href="<?=esc($url(['view' => 'list', 'stage' => 'won', 'id' => null]))?>">Won <?=(int)$countStage['won']?></a> · <a href="<?=esc($url(['view' => 'list', 'stage' => 'lost', 'id' => null]))?>">Lost <?=(int)$countStage['lost']?></a></p>
    <?php if (!$open) $importBox(); ?>
  </section>
<?php } ?>

<?php if ($open){
  $L = $open; $isSite = lead_is_site($L); $info = lead_site_info($L);
  $nm = trim((string)($L['contact']['name'] ?? '')) !== '' ? $L['contact']['name'] : ($L['contact']['email'] ?: 'Lead');
  $phone = trim((string)($L['contact']['phone'] ?? '')); $pd = lead_norm_phone($phone);
  $email = trim((string)($L['contact']['email'] ?? ''));
  $forms = (array)($L['forms'] ?? []); $first = $forms ? $forms[0] : null; $lastF = $forms ? $forms[count($forms) - 1] : null;
  $waiting = lead_waiting($L);
  $seeWeb = $isSite && lead_can_see_web($L);
  $visits = (array)($L['web']['visits'] ?? []);
  $related = lead_related($L);
  $odooUrl = (string)($L['odoo']['url'] ?? '');
  $due = (int)($L['quote_due'] ?? 0);
  $overdue = !$isSite && $due && $due < time() && empty($L['job']) && !in_array($L['stage'] ?? '', ['won', 'lost'], true);
  $fields = (array)($L['enquiry']['fields'] ?? []);
  $hideF = ['Name', 'Phone', 'Email', 'Address', 'Details', 'Consent', 'Page', 'Requested', 'RequestedFile', 'MarketingConsent', 'SmsOptIn'];
  $ltodos = function_exists('wt_lead_todos') ? wt_lead_todos($L['id']) : [];   // N1
  $lopen = array_values(array_filter($ltodos, fn($t) => !$t['done']));
  $lnext = $lopen[0] ?? null;
  $tdChip = function($t){ $d = $t['days']; if ($t['done']) return ''; if ($d === null) return ''; if ($d < 0) return '<em class="tag t-late">' . abs($d) . ' day' . (abs($d) === 1 ? '' : 's') . ' late</em>'; if ($d === 0) return '<em class="tag t-wait">Today</em>'; return '<em class="tag ' . ($d <= 7 ? 't-wait' : 't-plain') . '">' . esc(date($d <= 6 ? 'D M j' : 'M j', strtotime($t['due']))) . '</em>'; };
  $people = function_exists('wt_people') ? wt_people() : [];
  $meId = function_exists('wt_actor') ? wt_actor()['id'] : '';
?>
  <article class="ld-rec" aria-label="Lead">
    <a class="ld-backlink" href="<?=esc($url(['id' => null]))?>">&#8249; All leads</a>
    <section class="card rec-top">
      <div class="rt">
        <div class="rt-who">
          <h2 class="nm"><?=esc($nm)?></h2>
          <div class="tags">
            <em class="tag t-site"><?=esc($info['name'])?></em>
            <?php if ($waiting) echo '<em class="tag t-wait">Waiting for a reply</em>'; ?>
            <?php if (($L['group'] ?? '') === 'trade') echo '<em class="tag t-trade">Trade or partner</em>'; ?>
            <?php if (!empty($L['web']['via'])) echo '<em class="tag ' . $viaCls($L['web']['via_key'] ?? '') . '">Found us via ' . esc($L['web']['via']) . '</em>'; ?>
            <?php if ($overdue) echo '<em class="tag t-late">Quote due</em>'; ?>
            <?php if (!empty($L['dupe_of'])) echo '<em class="tag t-late">Maybe the same as ' . esc($L['dupe_of']) . '</em>'; ?>
            <?php if (!empty($L['job'])) echo '<em class="tag t-job">Job</em>'; ?>
            <?php if ($lnext){ $d = $lnext['days']; echo '<a class="tag ' . ($d !== null && $d < 0 ? 't-late' : 't-wait') . ' nexttag" href="#todos">' . ($d !== null && $d < 0 ? 'Late: ' : 'Next: ') . esc(mb_strimwidth($lnext['title'], 0, 48, '…')) . ($lnext['due'] !== '' ? ', ' . esc(date('D M j', strtotime($lnext['due']))) : '') . '</a>'; } ?>
          </div>
          <p class="muted small"><?=esc($isSite ? ('Sent ' . ($lastF ? ($lastF['form'] ?? 'a form') : 'a form') . ', ' . date('M j, g:i a', (int)($lastF['ts'] ?? $L['created']))) : ('Roofing lead from ' . ($L['source'] ?: 'the website') . ', ' . date('M j, g:i a', (int)$L['created'])))?><?php if ($isSite && count($forms) > 1) echo ' · ' . count($forms) . ' forms in all'; ?></p>
        </div>
        <form method="post" class="stage">
          <input type="hidden" name="csrf" value="<?=esc($csrf)?>"><input type="hidden" name="act" value="lead_stage"><input type="hidden" name="id" value="<?=esc($L['id'])?>">
          <label for="st-<?=esc($L['id'])?>">Stage</label>
          <select id="st-<?=esc($L['id'])?>" name="stage" onchange="this.form.querySelector('.lr').hidden = this.value !== 'lost'">
            <?php foreach (LEAD_STAGES as $st) echo '<option value="' . esc($st) . '"' . (($L['stage'] ?? '') === $st ? ' selected' : '') . '>' . esc(lead_stage_label($st, $L)) . '</option>'; ?>
          </select>
          <span class="lr"<?=($L['stage'] ?? '') === 'lost' ? '' : ' hidden'?>><label for="lr-<?=esc($L['id'])?>">Why lost</label>
          <select id="lr-<?=esc($L['id'])?>" name="lost_reason"><option value="">-</option><?php foreach (LEAD_LOST_REASONS as $k => $lb){ if ($isSite && in_array($k, ['insurance_denied'], true)) continue; echo '<option value="' . esc($k) . '"' . (($L['lost_reason'] ?? '') === $k ? ' selected' : '') . '>' . esc($isSite && $k === 'went_with_another' ? 'Went with someone else' : $lb) . '</option>'; } ?></select></span>
          <button class="btn" type="submit">Save stage</button>
        </form>
      </div>
      <div class="acts">
        <?php if ($pd !== '') echo '<a class="btn go" href="tel:+1' . esc($pd) . '">Call ' . esc($phone) . '</a>'; ?>
        <?php if ($email !== '') echo '<a class="btn" href="mailto:' . esc($email) . '">Email</a>'; ?>
        <?php if ($pd !== '') echo '<a class="btn" href="sms:+1' . esc($pd) . '">Text</a>'; ?>
        <?php if ($waiting){ ?><form method="post" class="inline"><input type="hidden" name="csrf" value="<?=esc($csrf)?>"><input type="hidden" name="act" value="lead_replied"><input type="hidden" name="id" value="<?=esc($L['id'])?>"><button class="btn" type="submit">I have replied</button></form><?php } ?>
        <?php if (empty($L['job']) && user_can('create_job')){ ?>
        <form method="post" class="inline" onsubmit="return confirm('Make this lead a <?=esc($info['job'])?>? This can only happen once.');"><input type="hidden" name="csrf" value="<?=esc($csrf)?>"><input type="hidden" name="act" value="lead_convert"><input type="hidden" name="id" value="<?=esc($L['id'])?>"><button class="btn" type="submit">Make it a <?=esc($info['job'])?></button></form>
        <?php } elseif (!empty($L['job'])){ ?><a class="btn" href="admin.php?job=<?=esc(rawurlencode($L['job']))?>">Open the job</a><?php } ?>
        <?php if (!$isSite){ ?>
        <form method="post" class="inline"><input type="hidden" name="csrf" value="<?=esc($csrf)?>"><input type="hidden" name="act" value="lead_measure"><input type="hidden" name="id" value="<?=esc($L['id'])?>"><label class="cb"><input type="checkbox" name="solar" value="1"> with Solar</label><button class="btn" type="submit">Measure the roof</button></form>
        <?php } ?>
        <?php if ($odooUrl !== '' && user_can('all_jobs')) echo '<a class="odoo" href="' . esc($odooUrl) . '" target="_blank" rel="noopener">Also in Odoo</a>'; ?>
      </div>
    </section>

    <div class="rec-grid">
      <section class="card">
        <h3>What they asked</h3>
        <dl class="kv">
          <?php if (trim((string)($L['property']['address'] ?? '')) !== '') echo '<dt>Address</dt><dd>' . esc($L['property']['address']) . '</dd>'; ?>
          <?php if ($email !== '') echo '<dt>E-mail</dt><dd>' . esc($email) . '</dd>'; ?>
          <?php foreach ($fields as $k => $v){ if (in_array($k, $hideF, true) || trim((string)$v) === '') continue; echo '<dt>' . esc(preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', (string)$k)) . '</dt><dd>' . esc($v) . '</dd>'; } ?>
          <?php if (!empty($fields['Consent'])) echo '<dt>Texts and e-mails</dt><dd>' . esc($fields['Consent']) . '</dd>'; ?>
        </dl>
        <?php if (trim((string)($L['enquiry']['message'] ?? '')) !== ''){ ?><p class="msg"><?=nl2br(esc($L['enquiry']['message']))?></p><?php } ?>
        <?php if (!empty($L['photos'])){ ?>
        <div class="photos"><?php foreach ($L['photos'] as $ph){ $u = 'lead_file.php?id=' . rawurlencode($L['id']) . '&f=' . rawurlencode($ph['file'] ?? '');
          if (preg_match('/\.(jpe?g|png|webp|gif)$/i', (string)($ph['file'] ?? ''))) echo '<a href="' . esc($u) . '"><img src="' . esc($u) . '" alt="Photo they sent"></a>';
          else echo '<a class="file" href="' . esc($u) . '">' . esc($ph['name'] ?? $ph['file']) . '</a>'; } ?></div>
        <?php } ?>
        <?php if (!empty($L['enquiry']['page'])) echo '<p class="muted small">Sent from <a href="' . esc($L['enquiry']['page']) . '" target="_blank" rel="noopener">' . esc(preg_replace('#^https?://(www\.)?#', '', (string)$L['enquiry']['page'])) . '</a></p>'; ?>
      </section>

      <?php if ($isSite){ ?>
      <section class="card">
        <div class="sh"><h3><?=$seeWeb ? 'Before and after the form' : 'How they found us'?></h3>
        <?php if ($seeWeb && !empty($L['web']['vid'])){ ?><form method="post" class="inline"><input type="hidden" name="csrf" value="<?=esc($csrf)?>"><input type="hidden" name="act" value="lead_web"><input type="hidden" name="id" value="<?=esc($L['id'])?>"><button class="btn sm" type="submit">Refresh</button></form><?php } ?></div>
        <?php if (!$seeWeb){ ?>
          <p class="muted small">The pages each person looked at are shown to the people Winston switches on for this site.</p>
        <?php } elseif (empty($L['web']['vid'])){ ?>
          <p class="muted small">Their browser did not let the website count the visit (no Matomo cookie), so there are no pages to show.</p>
        <?php } elseif (!$visits){ ?>
          <p class="muted small">Matomo has nothing for this visitor yet. Try Refresh in a minute.</p>
        <?php } else { ?>
          <p class="muted small"><?=esc(lead_web_summary($L))?></p>
          <ol class="visits">
          <?php foreach (array_reverse($visits) as $v){ $names = []; foreach ((array)$v['pages'] as $p){ if (!empty($p['form'])) { $names[] = '<b>sent the form</b>'; continue; } $names[] = esc($p['name']) . ($p['secs'] >= 20 ? ' <span class="muted">(' . esc(function_exists('an_dur') ? an_dur($p['secs']) : $p['secs'] . 's') . ')</span>' : ''); } ?>
            <li><span class="when"><?=esc(date('M j', (int)$v['ts']))?></span><span><b class="via"><?=esc($v['via'])?></b> to <?=implode(', then ', array_slice($names, 0, 8))?><?=count($names) > 8 ? ', and ' . (count($names) - 8) . ' more' : ''?></span></li>
          <?php } ?>
          </ol>
        <?php } ?>
      </section>
      <?php } else if (!empty($L['measurement'])){ $m = $L['measurement']; ?>
      <section class="card">
        <h3>Measurement</h3>
        <p class="muted small"><?=esc($m['source'] ?? '')?><?php if (!empty($m['squares'])) echo ' · ' . esc((string)$m['squares']) . ' squares'; ?><?php if (!empty($m['error'])) echo ' · ' . esc($m['error']); ?></p>
        <div class="photos"><?php if (!empty($m['aerial'])) echo '<img src="' . esc($m['aerial']) . '" alt="Aerial">'; if (!empty($m['streetview'])) echo '<img src="' . esc($m['streetview']) . '" alt="Street">'; ?></div>
      </section>
      <?php } ?>
    </div>

    <?php if ($isSite && count($forms) > 1){ ?>
    <section class="card">
      <h3>Every form they sent</h3>
      <ul class="plain"><?php foreach (array_reverse($forms) as $f) echo '<li><span class="when">' . esc(date('M j, g:i a', (int)$f['ts'])) . '</span> ' . esc(($f['form'] ?? 'Form') . ' (' . (LEAD_SITES[$f['site'] ?? '']['short'] ?? '') . ')') . (!empty($f['message']) ? '<div class="muted small">' . esc(mb_substr((string)$f['message'], 0, 200)) . '</div>' : '') . '</li>'; ?></ul>
    </section>
    <?php } ?>

    <?php if ($related){ ?>
    <section class="card">
      <h3>Also in the portal</h3>
      <ul class="plain"><?php foreach ($related as $rr) echo '<li><a href="' . esc($rr['url']) . '">' . esc($rr['label']) . '</a></li>'; ?></ul>
    </section>
    <?php } ?>

    <section class="card td-card" id="todos">
<?php if (!function_exists('wt_lead_todos')){ ?>
      <h3>Notes and history</h3>
      <form method="post" class="note-add"><input type="hidden" name="csrf" value="<?=esc($csrf)?>"><input type="hidden" name="act" value="lead_note"><input type="hidden" name="id" value="<?=esc($L['id'])?>">
        <label for="nl-<?=esc($L['id'])?>">Add a note</label><input id="nl-<?=esc($L['id'])?>" type="text" name="note_line" placeholder="Called, left a voicemail" maxlength="500"><button class="btn" type="submit">Add</button></form>
<?php } else { ?>
      <div class="sh"><h3>To-dos and notes</h3><span class="muted small"><?=count($lopen) ? count($lopen) . ' open' : 'Nothing open'?></span></div>
      <?php if ($ltodos){ ?>
      <div class="tdl">
        <?php foreach ($ltodos as $t){ $ns = (array)($t['notes'] ?? []); $ln = $ns ? $ns[count($ns) - 1] : null; ?>
        <div class="tdr<?=$t['done'] ? ' done' : ''?>">
          <form method="post" class="tdf"><input type="hidden" name="csrf" value="<?=esc($csrf)?>"><input type="hidden" name="act" value="<?=$t['done'] ? 'lead_todo_undone' : 'lead_todo_done'?>"><input type="hidden" name="id" value="<?=esc($L['id'])?>"><input type="hidden" name="tid" value="<?=esc($t['id'])?>">
            <button type="submit" class="tk" aria-label="<?=$t['done'] ? 'Not done: ' : 'Mark done: '?><?=esc($t['title'])?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg></button></form>
          <div class="tdt">
            <div class="tdh"><strong><?=esc($t['title'])?></strong><?=$tdChip($t)?><?php if ($t['who_name'] !== '' && $t['who'] !== $meId) echo '<span class="muted small">for ' . esc(explode(' ', $t['who_name'])[0]) . '</span>'; ?><?php if ($t['done']) echo '<span class="muted small">Done ' . esc(date('M j', (int)$t['done_ts'])) . ' · press the tick to put it back</span>'; ?></div>
            <?php if ($ln && !$t['done']){ $long = mb_strlen($ln['text']) > 160; ?>
            <p class="nl"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 4v8a3 3 0 0 0 3 3h10"/><path d="M15 11l4 4-4 4"/></svg><span><b><?=esc($ln['ts'] ? date('M j', (int)$ln['ts']) : 'Note')?></b> · <?=esc(function_exists('wt_short') ? wt_short($ln['text'], 160) : mb_substr($ln['text'], 0, 160))?></span></p>
            <?php if (count($ns) > 1 || $long){ ?>
            <details class="nall"><summary><?=count($ns) > 1 ? 'See all ' . count($ns) . ' notes' : 'Read it all'?></summary>
              <?php foreach ($ns as $n) echo '<div class="nfull"><span class="muted small">' . esc(($n['ts'] ? date('M j, g:i a', (int)$n['ts']) : '') . ($n['who'] !== '' ? ' · ' . $n['who'] : '')) . '</span><p>' . nl2br(esc($n['text'])) . '</p></div>'; ?>
            </details>
            <?php } ?>
            <?php } ?>
          </div>
        </div>
        <?php } ?>
      </div>
      <?php } else { ?>
      <p class="muted small tdnone">No to-dos yet. Write what happened below and add the next step.</p>
      <?php } ?>

      <div class="wb">
        <input type="radio" name="wbm" id="wbm-n" class="wbr" checked>
        <input type="radio" name="wbm" id="wbm-t" class="wbr">
        <div class="wbsw" role="group" aria-label="What are you adding"><label for="wbm-n">Note</label><label for="wbm-t">To-do</label></div>

        <form method="post" class="wbf wb-note"><input type="hidden" name="csrf" value="<?=esc($csrf)?>"><input type="hidden" name="act" value="lead_note"><input type="hidden" name="id" value="<?=esc($L['id'])?>">
          <div class="full"><label for="wb-text">What happened</label><textarea id="wb-text" name="text" rows="3" placeholder="Called, left a voicemail. Or paste their email."></textarea></div>
          <div class="full"><label for="wb-about">About</label><select id="wb-about" name="about"><option value="">The lead in general</option><?php foreach ($lopen as $i => $t) echo '<option value="' . esc($t['id']) . '"' . ($i === 0 ? ' selected' : '') . '>' . esc(mb_strimwidth($t['title'], 0, 70, '…')) . ($t['due'] !== '' ? ' (' . esc(date('D M j', strtotime($t['due']))) . ')' : '') . '</option>'; ?></select></div>
          <div class="nextrow full">
            <div class="grow"><label for="wb-next">Next step <span class="opt">(optional)</span></label><input id="wb-next" type="text" name="next_title" maxlength="200" list="wb-quick" placeholder="Call back" autocomplete="off">
              <datalist id="wb-quick"><option value="Call back"><option value="Book a site visit"><option value="Send prices"><option value="Send the brochure"><option value="Send the quote"></datalist></div>
            <div><label for="wb-due">By</label><input id="wb-due" type="date" name="next_due"></div>
            <div><label for="wb-who">Who</label><select id="wb-who" name="next_who"><option value="me">Me</option><?php foreach ($people as $p) if ($p['id'] !== $meId) echo '<option value="' . esc($p['id']) . '">' . esc($p['first']) . '</option>'; ?></select></div>
            <?php if ($lopen){ ?><label class="cbx full"><input type="checkbox" name="tick" value="1" checked> and tick off the to-do this note is about, when a next step is added</label><?php } ?>
          </div>
          <div class="full btns"><button class="btn go" type="submit">Save</button></div>
        </form>

        <form method="post" class="wbf wb-todo"><input type="hidden" name="csrf" value="<?=esc($csrf)?>"><input type="hidden" name="act" value="lead_todo_add"><input type="hidden" name="id" value="<?=esc($L['id'])?>">
          <div class="grow"><label for="wt-title">What needs doing</label><input id="wt-title" type="text" name="title" maxlength="200" list="wb-quick" placeholder="Book a site visit" required></div>
          <div><label for="wt-who">Who</label><select id="wt-who" name="who"><option value="me">Me</option><?php foreach ($people as $p) if ($p['id'] !== $meId) echo '<option value="' . esc($p['id']) . '">' . esc($p['first']) . '</option>'; ?></select></div>
          <div><label for="wt-due">By</label><input id="wt-due" type="date" name="due"></div>
          <div class="full"><label for="wt-note">First note <span class="opt">(optional)</span></label><textarea id="wt-note" name="note" rows="2" placeholder="Anything worth remembering"></textarea></div>
          <div class="full btns"><button class="btn go" type="submit">Add to-do</button><span class="muted small">It shows on Today too.</span></div>
        </form>
      </div>
<?php } ?>
      <h4 class="histh">History</h4>
      <ul class="hist">
        <?php foreach (array_reverse(array_slice((array)($L['activity'] ?? []), -40)) as $a){ $side = $a['side'] ?? 'office'; ?>
        <li><span class="when"><?=esc(date(date('Y', (int)($a['ts'] ?? 0)) === date('Y') ? 'M j, g:i a' : 'M j, Y', (int)($a['ts'] ?? 0)))?></span><span><em class="side <?=esc($side)?>"><?=$side === 'client' ? 'Them' : ($side === 'system' ? 'Portal' : 'Office')?></em> <?=esc($a['text'] ?? '')?><?php if (trim((string)($a['who'] ?? '')) !== '' && $side === 'office') echo ' <span class="muted">· ' . esc($a['who']) . '</span>'; ?></span></li>
        <?php } ?>
      </ul>
      <details class="edit">
        <summary>Edit their details</summary>
        <form method="post" class="grid2"><input type="hidden" name="csrf" value="<?=esc($csrf)?>"><input type="hidden" name="act" value="lead_save"><input type="hidden" name="id" value="<?=esc($L['id'])?>">
          <div><label for="e-n">Name</label><input id="e-n" type="text" name="name" value="<?=esc($L['contact']['name'] ?? '')?>"></div>
          <div><label for="e-p">Phone</label><input id="e-p" type="text" name="phone" value="<?=esc($phone)?>"></div>
          <div><label for="e-e">E-mail</label><input id="e-e" type="email" name="email" value="<?=esc($email)?>"></div>
          <div><label for="e-a">Address</label><input id="e-a" type="text" name="address" value="<?=esc($L['property']['address'] ?? '')?>"></div>
          <?php if (!$isSite){ ?>
          <div><label for="e-as">Assigned to</label><input id="e-as" type="text" name="assigned_to" value="<?=esc($L['assigned_to'] ?? '')?>" placeholder="login id or e-mail"></div>
          <?php if (!function_exists('wt_lead_todos')){ ?><div><label for="e-f">Follow up</label><input id="e-f" type="text" name="follow_up" value="<?=!empty($L['follow_up']) ? esc(date('Y-m-d', (int)$L['follow_up'])) : ''?>" placeholder="YYYY-MM-DD"></div><?php } ?>
          <?php } else { ?>
          <div><label for="e-g">This is</label><select id="e-g" name="group"><option value="customer"<?=($L['group'] ?? '') !== 'trade' ? ' selected' : ''?>>A customer</option><option value="trade"<?=($L['group'] ?? '') === 'trade' ? ' selected' : ''?>>Trade or partner</option></select></div>
          <?php } ?>
          <?php if (!function_exists('wt_lead_todos') || trim((string)($L['notes'] ?? '')) !== ''){ ?><div class="full"><label for="e-no">Notes</label><textarea id="e-no" name="notes" rows="3"><?=esc($L['notes'] ?? '')?></textarea></div><?php } ?>
          <div class="full btns"><button class="btn go" type="submit">Save</button>
          <?php if (user_can('delete_job')){ ?></div></form>
          <form method="post" class="inline del" onsubmit="return confirm('Move this lead to the trash?');"><input type="hidden" name="csrf" value="<?=esc($csrf)?>"><input type="hidden" name="act" value="lead_delete"><input type="hidden" name="id" value="<?=esc($L['id'])?>"><button class="btn danger" type="submit">Delete the lead</button></form>
          <?php } else { ?></div></form><?php } ?>
      </details>
      <p class="muted small id">Lead <?=esc($L['id'])?></p>
    </section>
  </article>
<?php } elseif ($view === 'list'){ ?>
  <aside class="ld-rec ld-empty card">
    <h2>Pick a lead to open it</h2>
    <p class="muted">What they asked, how they found us<?=$mySites ? ', the pages they looked at before and after the form' : ''?>, and your to-dos and notes.</p>
    <?php if ($waitN) echo '<p><span class="waitn"><i class="dot"></i>' . $waitN . ' waiting for a reply</span></p>'; ?>
    <?php $importBox(); ?>
  </aside>
<?php } ?>
</div>

<details class="card add" id="add">
  <summary><h2>Add a lead</h2></summary>
  <form method="post" class="grid2">
    <input type="hidden" name="csrf" value="<?=esc($csrf)?>"><input type="hidden" name="act" value="lead_create">
    <div><label for="a-s">Website</label><select id="a-s" name="site"><?php foreach ($siteKeys as $k) echo '<option value="' . esc($k) . '"' . ($k === ($site ?: ($mySites[0] ?? 'roof')) ? ' selected' : '') . '>' . esc(LEAD_SITES[$k]['name']) . '</option>'; ?></select></div>
    <div><label for="a-n">Name</label><input id="a-n" type="text" name="name" required></div>
    <div><label for="a-p">Phone</label><input id="a-p" type="text" name="phone"></div>
    <div><label for="a-e">E-mail</label><input id="a-e" type="email" name="email"></div>
    <div class="full"><label for="a-a">Address</label><input id="a-a" type="text" name="address"></div>
    <div class="full"><label for="a-m">What they asked</label><textarea id="a-m" name="message" rows="3"></textarea></div>
    <div class="full"><button class="btn go" type="submit">Add the lead</button></div>
  </form>
</details>
</main>
</body></html>
