<?php
// notion_sync.php - push a quote's raw-cost breakdown into the Notion "Project Costs" database.
// Owner-only. Safe to include (defines functions) or open directly as a page (?job=slug).
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/quote_lib.php';
@include_once __DIR__ . '/notion_config.php'; // you create this: define('NOTION_TOKEN', 'ntn_...');

if (!defined('NOTION_VER'))          define('NOTION_VER', '2022-06-28');
if (!defined('NOTION_COSTS_DB'))     define('NOTION_COSTS_DB', 'e07256c3-b0c8-4d80-a90e-051fa767b0b8');
if (!defined('NOTION_PROJECTS_DB'))  define('NOTION_PROJECTS_DB', 'caf219484915497dbfdc545844d1113e');

function notion_ready(){
  return defined('NOTION_TOKEN') && NOTION_TOKEN && stripos(NOTION_TOKEN, 'PASTE') === false;
}

// low-level API call (cURL, with a stream fallback). Returns ['code'=>int,'body'=>array|null,'err'=>string].
function notion_api($method, $path, $body = null){
  $url  = 'https://api.notion.com/v1' . $path;
  $json = ($body !== null) ? json_encode($body) : null;
  $hdr  = ['Authorization: Bearer ' . NOTION_TOKEN, 'Notion-Version: ' . NOTION_VER, 'Content-Type: application/json'];
  if (function_exists('curl_init')){
    $ch = curl_init($url);
    curl_setopt_array($ch, [
      CURLOPT_CUSTOMREQUEST => $method,
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_HTTPHEADER => $hdr,
      CURLOPT_TIMEOUT => 15,
      CURLOPT_CONNECTTIMEOUT => 8,
    ]);
    if ($json !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
    $res  = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    return ['code' => $code, 'body' => $res ? json_decode($res, true) : null, 'err' => $err];
  }
  // fallback
  $ctx = stream_context_create(['http' => [
    'method' => $method,
    'header' => implode("\r\n", $hdr),
    'content' => $json,
    'timeout' => 15,
    'ignore_errors' => true,
  ]]);
  $res = @file_get_contents($url, false, $ctx);
  $code = 0;
  if (isset($http_response_header[0]) && preg_match('#\s(\d{3})\s#', $http_response_header[0], $m)) $code = (int) $m[1];
  return ['code' => $code, 'body' => $res ? json_decode($res, true) : null, 'err' => $res === false ? 'request failed' : ''];
}

// base-line id  =>  [Cost Category, Trade Category]  (both must be existing options in the Notion DB)
function notion_cost_map(){
  return [
    'shell'         => ['Plungie Shell', 'General'],
    'coping'        => ['Materials', 'General'],
    'cladding'      => ['Materials', 'General'],
    'equipment'     => ['Materials', 'Pool Equipment'],
    'crane'         => ['Subcontractor', 'Crane'],
    'transport'     => ['Delivery', 'General'],
    'delivery'      => ['Delivery', 'General'],
    'storage'       => ['Other', 'General'],
    'dumpster'      => ['Disposal', 'General'],
    'toilet'        => ['Other', 'General'],
    'excavation'    => ['Subcontractor', 'Excavation'],
    'plumbing'      => ['Subcontractor', 'Plumbing'],
    'plumb_stubout' => ['Subcontractor', 'Plumbing'],
    'standpipe'     => ['Materials', 'Plumbing'],
    'electrical'    => ['Subcontractor', 'Electrical'],
    'labour'        => ['Labor', 'General'],
    'heaterpad'     => ['Materials', 'Concrete'],
    'pep_standard'  => ['Materials', 'Concrete'],
  ];
}

function _n_trim($n){ return rtrim(rtrim(number_format((float)$n, 2), '0'), '.'); }

// build the list of cost rows from a saved quote's raw costs + margin cost-centers.
function notion_cost_rows($q){
  $map = notion_cost_map();
  $rows = [];
  $labor = 0.0;
  foreach (($q['base'] ?? []) as $bi){
    $amt  = (float) ($bi['cost'] ?? $bi['price'] ?? 0);
    $id   = $bi['id'] ?? '';
    $auto = !empty($bi['auto']);
    $kind = $bi['kind'] ?? ($auto ? 'auto' : 'material');
    if ($kind === 'labor') $labor += $amt;
    if ($amt <= 0) continue;
    if (isset($map[$id])){ $cat = $map[$id][0]; $trade = $map[$id][1]; }
    else { $cat = ($kind === 'labor') ? 'Labor' : 'Materials'; $trade = 'General'; }
    $rows[] = ['desc' => $bi['label'] ?? $id, 'amount' => $amt, 'cat' => $cat, 'trade' => $trade];
  }
  $p = quote_margin_params($q);
  $mgmt = $p['mgmt_hours'] * $p['mgmt_rate'];
  if ($mgmt > 0) $rows[] = ['desc' => 'Site supervision / management (' . _n_trim($p['mgmt_hours']) . ' hr @ $' . _n_trim($p['mgmt_rate']) . ')', 'amount' => $mgmt, 'cat' => 'Labor', 'trade' => 'General'];
  $oh = ($p['oh_pct'] / 100.0) * ($labor + $mgmt);
  if ($oh > 0) $rows[] = ['desc' => 'Overhead allocation (' . _n_trim($p['oh_pct']) . '%)', 'amount' => $oh, 'cat' => 'Other', 'trade' => 'General'];
  $pm = ($p['pm_pct'] / 100.0) * ($labor + $mgmt);
  if ($pm > 0) $rows[] = ['desc' => 'Project management allocation (' . _n_trim($p['pm_pct']) . '%)', 'amount' => $pm, 'cat' => 'Other', 'trade' => 'General'];
  return $rows; // note: profit is intentionally NOT synced - it is not a cost
}

// find the Notion Project page id for a job (explicit id wins, else title match).
function notion_find_project($job, $q){
  $pid = $q['notion']['project_id'] ?? ($job['notion_project_id'] ?? '');
  if ($pid) return $pid;
  $tries = array_filter([$job['name'] ?? '', $job['client_name'] ?? '', $job['client'] ?? '']);
  foreach ($tries as $needle){
    $needle = trim(mb_substr($needle, 0, 40));
    if ($needle === '') continue;
    $r = notion_api('POST', '/databases/' . NOTION_PROJECTS_DB . '/query', [
      'filter' => ['property' => 'Project Name', 'title' => ['contains' => $needle]],
      'page_size' => 3,
    ]);
    if ($r['code'] === 200 && !empty($r['body']['results'])) return $r['body']['results'][0]['id'];
  }
  return '';
}

// main entry: sync one job's quote. Idempotent - archives previously synced rows, then recreates.
function notion_sync_quote(&$job){
  if (!notion_ready()) return ['ok' => false, 'msg' => 'Notion token is not set yet (notion_config.php).'];
  $q = $job['quote'] ?? null;
  if (!$q || empty($q['base'])) return ['ok' => false, 'msg' => 'This job has no saved quote with raw costs yet.'];
  $rows = notion_cost_rows($q);
  if (!$rows) return ['ok' => false, 'msg' => 'No non-zero costs on this quote to sync.'];

  $pid  = notion_find_project($job, $q);
  $prev = $q['notion']['pages'] ?? [];
  foreach ($prev as $pageId){ notion_api('PATCH', '/pages/' . $pageId, ['archived' => true]); }

  $created = []; $errs = 0; $date = date('Y-m-d'); $jobName = $job['name'] ?? ($job['slug'] ?? 'Job');
  foreach ($rows as $row){
    $props = [
      'Description'   => ['title' => [['text' => ['content' => mb_substr($jobName . ' - ' . $row['desc'], 0, 190)]]]],
      'Amount'        => ['number' => round((float) $row['amount'], 2)],
      'Cost Category' => ['select' => ['name' => $row['cat']]],
      'Trade Category'=> ['select' => ['name' => $row['trade']]],
      'Date'          => ['date' => ['start' => $date]],
      'Paid'          => ['checkbox' => false],
      'Notes'         => ['rich_text' => [['text' => ['content' => 'Auto-synced from the Wallaby quote builder (estimate).']]]],
    ];
    if ($pid) $props['Project'] = ['relation' => [['id' => $pid]]];
    $r = notion_api('POST', '/pages', ['parent' => ['database_id' => NOTION_COSTS_DB], 'properties' => $props]);
    if ($r['code'] === 200 && !empty($r['body']['id'])) $created[] = $r['body']['id'];
    else $errs++;
  }

  // set the project's Contract Price to the client lump sum, only if it is currently empty
  if ($pid){
    $cp = (float) quote_client_base($q);
    if ($cp > 0){
      $pg  = notion_api('GET', '/pages/' . $pid);
      $cur = $pg['body']['properties']['Contract Price']['number'] ?? null;
      if ($cur === null) notion_api('PATCH', '/pages/' . $pid, ['properties' => ['Contract Price' => ['number' => round($cp, 2)]]]);
    }
  }

  $job['quote']['notion'] = ['project_id' => $pid, 'pages' => $created, 'synced_at' => date('c'), 'count' => count($created)];
  $msg = count($created) . ' cost line(s) synced to Notion'
       . ($pid ? ' and linked to the project.' : ' (no matching Project found - link them in Notion, or add a Notion project id to the job).')
       . ($errs ? " {$errs} line(s) failed - check the token has access to the database." : '');
  return ['ok' => count($created) > 0, 'msg' => $msg, 'count' => count($created), 'linked' => (bool) $pid, 'errors' => $errs];
}

// ---------- standalone page (owner opens notion_sync.php?job=slug) ----------
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)){
  require_admin();
  $slug = $_REQUEST['job'] ?? '';
  $job  = load_job($slug);
  if (!$job){ header('Location: admin.php'); exit; }
  $csrf = csrf_token();

  if (($_POST['act'] ?? '') === 'do_sync'){
    csrf_check();
    $res = notion_sync_quote($job);
    if ($res['ok']) save_job($job);
    $_SESSION['wp_flash'] = 'Notion sync - ' . $res['msg'];
    header('Location: quote.php?job=' . urlencode($slug)); exit;
  }

  $q       = $job['quote'] ?? [];
  $ready   = notion_ready();
  $rows    = ($ready && !empty($q['base'])) ? notion_cost_rows($q) : [];
  $last    = $q['notion'] ?? null;
  header('Content-Type: text/html; charset=utf-8');
  ?><!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Sync to Notion - <?=esc($job['name'] ?? $slug)?></title>
  <style>
    body{font-family:'Jost',system-ui,sans-serif;background:#fbf9f4;color:#23271f;max-width:640px;margin:0 auto;padding:24px 18px}
    h1{font-size:22px;color:#1b2a22;margin-bottom:4px}
    .muted{color:#6b6f64;font-size:13px}
    .card{background:#fff;border:1px solid #e0d8c8;border-radius:14px;padding:16px;margin:14px 0}
    table{width:100%;border-collapse:collapse;font-size:13px}
    td,th{text-align:left;padding:6px 8px;border-bottom:1px solid #f0ece2}
    th{color:#6b6f64;font-weight:600}
    td.r,th.r{text-align:right}
    button{background:#b08850;color:#fff;border:0;border-radius:9px;padding:11px 16px;font-size:15px;font-weight:600;cursor:pointer}
    a.btn{display:inline-block;color:#1b2a22;border:1px solid #e0d8c8;border-radius:9px;padding:10px 15px;text-decoration:none;font-size:14px}
    .warn{background:#fdf3e3;border:1px solid #e6c98a;border-radius:10px;padding:12px;color:#7a5a25;font-size:14px}
    .tot{font-weight:600;color:#1b2a22;border-top:2px solid #1b2a22}
  </style></head><body>
  <h1>Sync costs to Notion</h1>
  <div class="muted"><?=esc($job['name'] ?? $slug)?></div>
  <?php if (!$ready){ ?>
    <div class="card"><div class="warn">The Notion token is not set yet. Create <code>notion_config.php</code> in the portal folder with your integration secret, then reload this page.</div></div>
  <?php } elseif (!$rows){ ?>
    <div class="card"><div class="warn">This job has no saved quote with raw costs yet. Open the quote, enter your raw costs in the Margin &amp; buildup panel, Save, then come back.</div></div>
  <?php } else {
      $total = 0; foreach ($rows as $r0) $total += $r0['amount']; ?>
    <div class="card">
      <p class="muted" style="margin-bottom:8px">These cost lines will be created in your Project Costs database<?=($last ? ' (previous sync of ' . (int)($last['count'] ?? 0) . ' line(s) will be replaced)' : '')?>. Prices the client sees and your profit are never sent - costs only.</p>
      <table>
        <tr><th>Description</th><th>Cost Category</th><th>Trade</th><th class="r">Amount</th></tr>
        <?php foreach ($rows as $r0){ ?>
          <tr><td><?=esc($r0['desc'])?></td><td><?=esc($r0['cat'])?></td><td><?=esc($r0['trade'])?></td><td class="r">$<?=esc(_n_trim($r0['amount']))?></td></tr>
        <?php } ?>
        <tr class="tot"><td colspan="3">Total costs to Notion</td><td class="r">$<?=esc(_n_trim($total))?></td></tr>
      </table>
      <form method="post" style="margin-top:14px">
        <input type="hidden" name="act" value="do_sync">
        <input type="hidden" name="csrf" value="<?=$csrf?>">
        <input type="hidden" name="job" value="<?=esc($slug)?>">
        <button>Sync these <?=count($rows)?> cost line(s) to Notion</button>
      </form>
    </div>
  <?php } ?>
  <p><a class="btn" href="quote.php?job=<?=urlencode($slug)?>">&larr; Back to the quote</a></p>
  </body></html><?php
  exit;
}