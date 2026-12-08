<?php
// bid_install.php - installs the bid requests packs (owner only). 3.0: the new bid pages. 3.1: photos without location.
// Each pack waits outside the web root in <private>/_packs/bid-X.Y/ (manifest.json + files/). The newest is shown;
// ?pack=bid-3.0 shows an older one (for its Undo).
// Check runs by itself every time the page opens and changes nothing:
//   every staged file arrived whole (sha256), every PHP file parses, every file it replaces is exactly the
//   version the pack was built from (so nobody's newer edit is overwritten), every patch finds its spot once.
// Install runs the same checks again, backs up everything it touches, writes the files, moves the 15 suppliers.
// Undo puts back every file that has not been changed since, and the suppliers' old filing.
require_once __DIR__ . '/lib.php';
require_admin();
$me = function_exists('current_user') ? current_user() : null;
if (!$me || ($me['role'] ?? '') !== 'owner'){ http_response_code(403); exit('Owner only.'); }

$bi_packs = [];
foreach ((glob(PORTAL_PRIVATE_DIR . '/_packs/bid-*/manifest.json') ?: []) as $mf){ $pn = basename(dirname($mf)); if (preg_match('/^bid-\d+\.\d+$/', $pn)) $bi_packs[$pn] = dirname($mf); }
uksort($bi_packs, fn($a, $b) => version_compare(substr($b, 4), substr($a, 4)));   // newest first
$bi_pick = (string)($_POST['pack'] ?? ($_GET['pack'] ?? ''));
if (!isset($bi_packs[$bi_pick])) $bi_pick = (string)array_key_first($bi_packs);
define('BI_PACK', $bi_pick !== '' ? $bi_packs[$bi_pick] : PORTAL_PRIVATE_DIR . '/_packs/bid-3.0');
$csrf = csrf_token();
$msg = ''; $err = '';

function bi_manifest(){
  $f = BI_PACK . '/manifest.json';
  if (!is_file($f)) return null;
  $m = json_decode((string)file_get_contents($f), true);
  return is_array($m) ? $m : null;
}
function bi_parse_ok($code, &$why){
  try { token_get_all($code, TOKEN_PARSE); return true; }
  catch (\Throwable $e){ $why = $e->getMessage() . ' (line ' . $e->getLine() . ')'; return false; }
}
function bi_live($path){ return __DIR__ . '/' . $path; }
function bi_safe_path($p){ return is_string($p) && preg_match('#^[a-z0-9_]+(/[a-z0-9_]+)?\.(php|css|js)$#', $p) && !str_contains($p, '..'); }
/** Everything the install would write: [path => content], plus rows for the screen. Nothing is written here. */
function bi_plan($m, &$rows, &$good){
  $rows = []; $good = true; $out = [];
  $add = function($ok, $t, $d = '') use (&$rows, &$good){ $rows[] = [$ok, $t, $d]; if ($ok === false) $good = false; };
  foreach (($m['files'] ?? []) as $f){
    $p = (string)($f['path'] ?? '');
    if (!bi_safe_path($p)){ $add(false, 'Bad file name in the pack', $p); continue; }
    $src = BI_PACK . '/files/' . $p;
    if (!is_file($src)){ $add(false, $p, 'missing from the pack'); continue; }
    $code = (string)file_get_contents($src);
    if (hash('sha256', $code) !== ($f['sha256'] ?? '')){ $add(false, $p, 'did not arrive whole (checksum)'); continue; }
    $why = '';
    if (str_ends_with($p, '.php') && !bi_parse_ok($code, $why)){ $add(false, $p, 'does not parse: ' . $why); continue; }
    $live = bi_live($p);
    if (($f['mode'] ?? '') === 'new'){
      if (is_file($live) && hash_file('sha256', $live) === $f['sha256']){ $add(null, $p, 'already installed'); continue; }
      if (is_file($live)){ $add(false, $p, 'a file with this name already exists and is different'); continue; }
      $add(true, $p, 'new file');
    } else {
      if (!is_file($live)){ $add(false, $p, 'the file to replace is missing'); continue; }
      $h = hash_file('sha256', $live);
      if ($h === $f['sha256']){ $add(null, $p, 'already installed'); continue; }
      if ($h !== ($f['base_sha256'] ?? '')){ $add(false, $p, 'someone changed it since the pack was built, so it is left alone. Ask Claude to rebuild the pack.'); continue; }
      $add(true, $p, 'replaced (the live copy is exactly the one the pack was built from)');
    }
    $out[$p] = $code;
  }
  $byFile = [];
  foreach (($m['patches'] ?? []) as $pt) $byFile[(string)$pt['file']][] = $pt;
  foreach ($byFile as $p => $list){
    if (!bi_safe_path($p) || !is_file(bi_live($p))){ $add(false, $p, 'missing'); continue; }
    $code = (string)file_get_contents(bi_live($p)); $n = 0; $already = 0; $bad = [];
    foreach ($list as $pt){
      if (str_contains($code, $pt['replace'])){ $already++; continue; }   // in already (some patches only add lines, so look for the result first)
      $c = substr_count($code, $pt['find']);
      if ($c === 1){ $code = str_replace($pt['find'], $pt['replace'], $code); $n++; }
      else $bad[] = $pt['why'] . ($c ? ' (found ' . $c . ' times)' : ' (spot not found)');
    }
    if ($bad){ $add(false, $p, 'patch does not fit: ' . implode('; ', $bad)); continue; }
    $why = '';
    if (!bi_parse_ok($code, $why)){ $add(false, $p, 'would not parse after patching: ' . $why); continue; }
    if (!$n){ $add(null, $p, 'already patched'); continue; }
    $add(true, $p, $n . ' small change' . ($n === 1 ? '' : 's') . ($already ? ', ' . $already . ' already in' : ''));
    $out[$p] = $code;
  }
  return $out;
}
function bi_moves($m){
  $rows = [];
  foreach (($m['suppliers'] ?? []) as $id => $cats){
    $P = function_exists('load_partner') ? load_partner($id) : null;
    $rows[] = ['id' => $id, 'name' => $P ? (trim((string)($P['company'] ?? '')) ?: (string)($P['contact']['name'] ?? $id)) : '', 'found' => (bool)$P,
               'done' => $P && ($P['kind'] ?? '') === 'supplier' && (array)($P['cats'] ?? []) === $cats, 'from' => $P ? ((string)($P['kind'] ?? '') ?: 'trade') . ', ' . (implode(', ', (array)($P['cats'] ?? [])) ?: 'no category') : '', 'to' => 'supplier, ' . implode(', ', $cats), 'cats' => $cats, 'nb' => false];
  }
  foreach (($m['no_bids'] ?? []) as $id){
    $P = function_exists('load_partner') ? load_partner($id) : null;
    $rows[] = ['id' => $id, 'name' => $P ? (string)($P['company'] ?? $id) : '', 'found' => (bool)$P, 'done' => $P && !empty($P['no_bids']), 'from' => 'offered for bids', 'to' => 'never offered for bids (your own company)', 'cats' => null, 'nb' => true];
  }
  return $rows;
}
function bi_write($path, $code){
  $live = bi_live($path);
  if (!is_dir(dirname($live))) @mkdir(dirname($live), 0755, true);
  $tmp = $live . '.bi-' . bin2hex(random_bytes(3));
  if (file_put_contents($tmp, $code, LOCK_EX) === false) return false;
  @chmod($tmp, 0644);
  if (!@rename($tmp, $live)){ @unlink($tmp); return false; }
  if (function_exists('opcache_invalidate')) @opcache_invalidate($live, true);
  return true;
}

$m = bi_manifest();
$act = (string)($_POST['act'] ?? '');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $m){
  csrf_check();
  if ($act === 'install' && ($_POST['sure'] ?? '') === 'yes'){
    $rows = []; $good = true;
    $write = bi_plan($m, $rows, $good);
    if (!$good){ $err = 'Nothing installed. The check found a problem (see below).'; }
    else {
      $ts = date('Ymd-His');
      $bk = BI_PACK . '/backup-' . $ts;
      @mkdir($bk . '/files', 0700, true); @mkdir($bk . '/partners', 0700, true);
      $log = ['ts' => time(), 'backup' => $bk, 'files' => [], 'partners' => [], 'by' => (string)($me['name'] ?? 'Owner')];
      $fail = '';
      foreach ($write as $p => $code){
        $live = bi_live($p);
        $was = is_file($live);
        if ($was){ @mkdir(dirname($bk . '/files/' . $p), 0700, true); if (!@copy($live, $bk . '/files/' . $p)){ $fail = 'Could not back up ' . $p; break; } }
        $log['files'][$p] = ['new' => !$was];
      }
      if ($fail === ''){
        foreach ($write as $p => $code){
          if (!bi_write($p, $code)){ $fail = 'Could not write ' . $p; break; }
          $log['files'][$p]['sha256'] = hash('sha256', $code);
        }
      }
      if ($fail === ''){
        foreach (bi_moves($m) as $mv){
          if (!$mv['found'] || $mv['done']) continue;
          $P = load_partner($mv['id']); if (!$P) continue;
          $log['partners'][$mv['id']] = ['kind' => $P['kind'] ?? null, 'cats' => $P['cats'] ?? null, 'no_bids' => $P['no_bids'] ?? null];
          @copy(partner_data_dir() . '/' . $mv['id'] . '/partner.json', $bk . '/partners/' . $mv['id'] . '.json');
          if ($mv['nb']){ $P['no_bids'] = true; partner_log($P, 'edit', 'Never offered for bid requests (own company)', 'office', 'Portal'); }
          else { $P['kind'] = 'supplier'; $P['cats'] = $mv['cats']; partner_log($P, 'edit', 'Filed as a supplier (bid requests pack 3.0)', 'office', 'Portal'); }
          save_partner($P);
        }
      }
      file_put_contents(BI_PACK . '/installed.json', json_encode($log, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
      if ($fail !== ''){ $err = $fail . '. Press Undo to put back what was written.'; }
      else { $msg = 'Installed. ' . count($write) . ' file' . (count($write) === 1 ? '' : 's') . ' written' . ($log['partners'] ? ', ' . count($log['partners']) . ' directory cards refiled' : '') . '. A backup is kept, and Undo is below.'; }
    }
  }
  if ($act === 'undo' && ($_POST['sure'] ?? '') === 'yes'){
    $log = json_decode((string)@file_get_contents(BI_PACK . '/installed.json'), true);
    if (!is_array($log) || empty($log['backup'])){ $err = 'Nothing to undo.'; }
    else {
      $back = 0; $kept = [];
      foreach (($log['files'] ?? []) as $p => $f){
        if (!bi_safe_path($p)) continue;
        $live = bi_live($p);
        if (empty($f['sha256'])) continue;
        if (is_file($live) && hash_file('sha256', $live) !== $f['sha256']){ $kept[] = $p; continue; }   // changed since: leave it
        if (!empty($f['new'])){ if (is_file($live)){ @mkdir(dirname($log['backup'] . '/removed/' . $p), 0700, true); @rename($live, $log['backup'] . '/removed/' . $p); } $back++; }   // out of the web root, never left as a readable copy
        elseif (is_file($log['backup'] . '/files/' . $p)){ bi_write($p, (string)file_get_contents($log['backup'] . '/files/' . $p)); $back++; }
      }
      $pn = 0;
      foreach (($log['partners'] ?? []) as $id => $old){
        $P = load_partner($id); if (!$P) continue;
        foreach (['kind', 'cats', 'no_bids'] as $k){ if ($old[$k] === null) unset($P[$k]); else $P[$k] = $old[$k]; }
        partner_log($P, 'edit', 'Filing put back (bid requests pack 3.0 undone)', 'office', 'Portal');
        save_partner($P); $pn++;
      }
      $log['undone'] = time();
      @rename(BI_PACK . '/installed.json', BI_PACK . '/undone-' . date('Ymd-His') . '.json');
      $msg = 'Undone. ' . $back . ' file' . ($back === 1 ? '' : 's') . ' put back, ' . $pn . ' directory cards put back.' . ($kept ? ' Left alone because they changed since: ' . implode(', ', $kept) . '.' : '');
    }
  }
}

$rows = []; $good = false;
$write = $m ? bi_plan($m, $rows, $good) : [];
$moves = $m ? bi_moves($m) : [];
$installed = is_file(BI_PACK . '/installed.json') ? json_decode((string)file_get_contents(BI_PACK . '/installed.json'), true) : null;
$todo = count(array_filter($rows, fn($x) => $x[0] === true)) + count(array_filter($moves, fn($x) => $x['found'] && !$x['done']));

$biTitle = (string)($m['title'] ?? ('Bid requests ' . ($m['version'] ?? '3.0')));
portal_simple_head('Install: ' . $biTitle);
if (function_exists('portal_nav')) portal_nav('bids');
?>
<style>
main{max-width:900px}
.bi-row{display:grid;grid-template-columns:26px minmax(0,1fr);gap:10px;padding:9px 0;border-top:1px solid var(--line);font-size:14.5px}
.bi-row:first-child{border-top:0}
.bi-ic{width:22px;height:22px;border-radius:50%;display:grid;place-items:center;color:#fff;font-weight:700;font-size:13px}
.bi-ok{background:var(--green)}.bi-no{background:var(--red)}.bi-skip{background:#b9b2a3}
.bi-d{color:var(--muted);font-size:13.5px}
.bi-what li{margin:4px 0}
details.bi-conf[open] summary{display:none}
.bi-confirm{border:1px solid #dcb4ac;background:#f6e6e2;border-radius:12px;padding:12px 14px;margin-top:10px}
.bi-confirm p{margin:0 0 10px;color:#6d2a20}
</style>
<main>
  <h2>Install: <?=esc($biTitle)?></h2>
  <p class="intro"><?=esc((string)($m['intro'] ?? 'The new bid pages you approved: plain words and Spanish for subs, one price or item by item, site visit times, the email you write, the check before Send, Compare, deleting old requests, and the bug fixes. This page checks everything first. Nothing changes until you press Install.'))?></p>
  <?php if (count($bi_packs) > 1){ ?><p class="bi-d">Packs: <?php foreach (array_keys($bi_packs) as $k => $pn){ ?><?=$k ? ' &middot; ' : ''?><?php if ($pn === $bi_pick){ ?><b><?=esc($pn)?></b><?php } else { ?><a href="bid_install.php?pack=<?=esc($pn)?>"><?=esc($pn)?></a><?php } ?><?=is_file($bi_packs[$pn] . '/installed.json') ? ' (installed)' : ''?><?php } ?></p><?php } ?>
  <?php if ($msg !== ''){ ?><div class="flash"><?=esc($msg)?></div><?php } ?>
  <?php if ($err !== ''){ ?><div class="err"><?=esc($err)?></div><?php } ?>
  <?php if (!$m){ ?><div class="err">The pack is not on the server yet (<?=esc(BI_PACK)?>).</div><?php } else { ?>

  <div class="card">
    <h3>What it does</h3>
    <ul class="bi-what">
      <?php if (!empty($m['what']) && is_array($m['what'])){ foreach ($m['what'] as $w){ ?><li><?=esc((string)$w)?></li><?php } } else { ?>
      <li>Subs get a 4 step page in plain English or Spanish. One price for the whole job is enough. Item by item if they want.</li>
      <li>You set site visit times; a sub taps one and it is gone for the others. You get an email to text them the address.</li>
      <li>You write the email (fill-ins, bullets, a Spanish version). The new email is charcoal and amber and stays readable in dark mode.</li>
      <li>Drafts open on a checklist before Send: drawings, visit, wording, reading level, paperwork, private details, due date.</li>
      <li>New list, request page and Compare. Old and cancelled requests can be deleted (they go to the trash).</li>
      <li>Fixes: "+ Add a line" overwriting, drafts showing "Sent, not opened", files ticked for you, Enter sending, rate-only prices counted as amounts, "every line priced", junk in the trade list, suppliers filed as trades, your own company in the picker.</li>
      <?php } ?>
    </ul>
  </div>

  <div class="card">
    <h3>Check <?=$good ? '<span class="tag sales">all good</span>' : '<span class="tag off">needs a look</span>'?></h3>
    <?php foreach ($rows as [$ok, $t, $d]){ ?><div class="bi-row"><span class="bi-ic <?=$ok === true ? 'bi-ok' : ($ok === false ? 'bi-no' : 'bi-skip')?>"><?=$ok === true ? '&#10003;' : ($ok === false ? '&#10005;' : '&middot;')?></span><div><b><?=esc($t)?></b><div class="bi-d"><?=esc($d)?></div></div></div><?php } ?>
  </div>

  <?php if ($moves){ ?>
  <div class="card">
    <h3>Directory cards to refile</h3>
    <?php foreach ($moves as $mv){ ?><div class="bi-row"><span class="bi-ic <?=!$mv['found'] ? 'bi-skip' : ($mv['done'] ? 'bi-skip' : 'bi-ok')?>"><?=$mv['found'] && !$mv['done'] ? '&#10003;' : '&middot;'?></span><div><b><?=esc($mv['name'] !== '' ? $mv['name'] : $mv['id'])?></b><div class="bi-d"><?=!$mv['found'] ? 'not in the directory, skipped' : ($mv['done'] ? 'already done' : esc($mv['from']) . ' &rarr; ' . esc($mv['to']))?></div></div></div><?php } ?>
  </div>
  <?php } ?>

  <div class="card">
    <?php if ($good && $todo){ ?>
    <details class="bi-conf"><summary class="btn" style="display:inline-block">Install</summary>
      <form method="post" class="bi-confirm"><input type="hidden" name="csrf" value="<?=esc($csrf)?>"><input type="hidden" name="act" value="install"><input type="hidden" name="pack" value="<?=esc($bi_pick)?>"><input type="hidden" name="sure" value="yes">
        <p><b>Install now?</b> Everything it touches is backed up first, and Undo puts it back.</p>
        <button type="button" class="ghost" onclick="this.closest('details').open=false">Go back</button> <button>Yes, install</button></form></details>
    <?php } elseif ($good){ ?><p><b>Installed.</b> Nothing left to do. <a href="bids.php">Open Bid requests</a></p>
    <?php } else { ?><p>Install is off until the check is all green.</p><?php } ?>
    <?php if ($installed && empty($installed['undone'])){ ?>
    <details class="bi-conf" style="margin-top:12px"><summary class="btn ghost" style="display:inline-block">Undo the install</summary>
      <form method="post" class="bi-confirm"><input type="hidden" name="csrf" value="<?=esc($csrf)?>"><input type="hidden" name="act" value="undo"><input type="hidden" name="pack" value="<?=esc($bi_pick)?>"><input type="hidden" name="sure" value="yes">
        <p><b>Put everything back?</b> Files changed since the install are left alone.</p>
        <button type="button" class="ghost" onclick="this.closest('details').open=false">Go back</button> <button class="danger">Yes, undo</button></form></details>
    <p class="bi-d">Installed <?=esc(date('D M j, g:i a', (int)$installed['ts']))?> by <?=esc($installed['by'] ?? '')?>. Backup: <?=esc(basename((string)$installed['backup']))?></p>
    <?php } ?>
  </div>
  <?php } ?>
</main></body></html>
