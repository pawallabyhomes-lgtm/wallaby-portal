<?php
// api.php (pack v3.5; v3.4 + the cost door) - a small, key-gated door for Claude and the morning / weekly briefs.
//
// READ  (GET)   ?what=today | todos[&job=slug][&done=1] | templates | jobs | job&slug=... | suggestions | people
//               v3.5: costs&job=slug (planned, spent, margin, lines) | unassigned (QuickBooks purchases with no job yet)
// WRITE (POST)  act=suggest | todo_add | todo_update | todo_done | template_save | template_apply | template_from_job
//               v3.5: cost_suggest (row key + job: "this purchase looks like job X", lands in the Suggested strip; accepting counts it)
//               fields as form data or a JSON body. Claude's normal path is "suggest": it lands in the Suggested
//               strip on Today for Winston to accept or dismiss with one tap. "todo_add" with direct=1 adds it outright.
//
// Rules:
//   - the key is sent in the X-Portal-Key header (or Authorization: Bearer ...), never in the address;
//   - compared with hash_equals; wrong or missing key answers 404, the same as "no such page";
//   - 60 calls a minute, then 429; every call is logged to data/api-log.json (time, ip, what, ok), never the key;
//   - no delete, no publish, no money, no send: this door can only read and add or change to-dos and templates;
//   - the key lives OUTSIDE the web root in wallaby-secure/portal-api-key.php (the installer makes one), or as
//     PORTAL_API_KEY in config.php. Off switch: define('PORTAL_API_OFF', true) in config.php.
require_once __DIR__ . '/lib.php';
if (is_file(__DIR__ . '/api_partners.php')) require_once __DIR__ . '/api_partners.php';   // v3.9: the trade partner search's own door

$gone = function(){ http_response_code(404); header('Content-Type: text/plain'); exit('Not found.'); };
if (defined('PORTAL_API_OFF') && PORTAL_API_OFF) $gone();
if (!function_exists('todos_enabled') || !todos_enabled()) $gone();
$key = wt_api_key();
if ($key === '' || strlen($key) < 24) $gone();
$sent = (string)($_SERVER['HTTP_X_PORTAL_KEY'] ?? '');
if ($sent === '' && preg_match('/^Bearer\s+(\S+)$/i', (string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''), $m)) $sent = $m[1];
$scope = 'full';   // v3.9: a second key, for the trade partner search, that can only read and add trade partners
if ($sent === '' || !hash_equals($key, $sent)){
  $pk = function_exists('api_partners_key') ? api_partners_key() : '';
  if ($sent !== '' && strlen($pk) >= 24 && hash_equals($pk, $sent)) $scope = 'partners';
  else { usleep(300000); $gone(); }
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
$ip = (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ($_SERVER['REMOTE_ADDR'] ?? ''));
$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
$body = [];
if ($method === 'POST'){
  $raw = (string)file_get_contents('php://input');
  if ($raw !== '' && str_contains((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'json')){ $j = json_decode($raw, true); if (is_array($j)) $body = $j; }
  $body = array_merge($_POST, $body);
}
$what = (string)($method === 'POST' ? ($body['act'] ?? '') : ($_GET['what'] ?? ''));

// ---- 60 a minute, whoever holds the key
$rateFile = DATA_DIR . '/.api-rate.json';
$minute = date('YmdHi');
$rate = is_file($rateFile) ? json_decode((string)file_get_contents($rateFile), true) : [];
if (!is_array($rate)) $rate = [];
$rate = array_filter($rate, fn($k) => (string)$k === $minute, ARRAY_FILTER_USE_KEY);
$rate[$minute] = (int)($rate[$minute] ?? 0) + 1;
@file_put_contents($rateFile, json_encode($rate), LOCK_EX);
@chmod($rateFile, 0600);
$log = function($ok, $note = '') use ($ip, $method, $what){
  $f = DATA_DIR . '/api-log.json';
  $l = is_file($f) ? json_decode((string)file_get_contents($f), true) : [];
  if (!is_array($l)) $l = [];
  $l[] = ['ts' => time(), 'at' => date('Y-m-d H:i:s'), 'ip' => $ip, 'method' => $method, 'what' => $what, 'ok' => (bool)$ok, 'note' => mb_substr((string)$note, 0, 120)];
  @file_put_contents($f, json_encode(array_slice($l, -500), JSON_UNESCAPED_UNICODE), LOCK_EX);
  @chmod($f, 0600);
};
$out = function($arr, $code = 200) use ($log){ http_response_code($code); $log(!empty($arr['ok']), (string)($arr['error'] ?? '')); echo json_encode($arr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; };
if ($rate[$minute] > 60) $out(['ok' => false, 'error' => 'Too many calls this minute. Wait a moment.'], 429);
if (function_exists('api_partners_handle')) api_partners_handle($scope, $method, $what, $body, $out);   // v3.9: what=partners, act=partner_add

// the API acts as Claude: an owner-level actor with a name on every activity line it writes
$GLOBALS['WT_ACTOR'] = ['id' => 'api', 'name' => 'Claude', 'first' => 'Claude', 'role' => 'owner'];

// ---- a compact picture of a job for the briefs (retail figures only; costs come with pack B, owner only)
$jobCard = function($slug) {
  $j = load_job($slug); if (!$j) return null;
  $q = is_array($j['quote'] ?? null) ? $j['quote'] : [];
  $tt = function_exists('money_totals') ? money_totals($j) : ['total' => 0, 'paid' => 0, 'balance' => 0];
  $sched = [];
  foreach (($j['schedule'] ?? []) as $r) $sched[] = ['title' => (string)($r['title'] ?? ''), 'status' => (string)($r['status'] ?? ''), 'start' => (string)($r['start'] ?? ''), 'end' => (string)($r['end'] ?? ''), 'who' => (string)($r['who'] ?? '')];
  $acts = [];
  foreach (array_slice(array_reverse($j['activity'] ?? []), 0, 8) as $a) $acts[] = ['date' => (string)($a['date'] ?? ''), 'text' => (string)($a['text'] ?? ''), 'who' => (string)($a['who'] ?? '')];
  $js = wt_job_summary($slug);
  return [
    'slug' => $slug, 'name' => $js['name'], 'client' => $js['client'], 'brand' => $js['brand'], 'stage' => $js['stage'], 'archived' => $js['archived'],
    'quote' => ['status' => (string)($q['status'] ?? ''), 'sent' => (string)($q['published'] ?? ''), 'expires' => (string)($q['expires'] ?? ''), 'model' => (string)($q['model_label'] ?? '')],
    'followup' => is_array($j['followup'] ?? null) ? ['date' => (string)($j['followup']['date'] ?? ''), 'note' => (string)($j['followup']['note'] ?? '')] : null,
    'notnow' => is_array($j['notnow'] ?? null) ? ['date' => (string)($j['notnow']['date'] ?? ''), 'note' => (string)($j['notnow']['note'] ?? '')] : null,
    'won' => (string)($j['won']['date'] ?? ''), 'lost' => (string)($j['lost']['label'] ?? ''),
    'money' => ['total' => (float)($tt['total'] ?? 0), 'paid' => (float)($tt['paid'] ?? 0), 'balance' => (float)($tt['balance'] ?? 0)],
    'client_last_opened' => (string)($j['client_last_view'] ?? ''),
    'schedule' => $sched, 'todo_template' => $j['todo_tpl'] ?? null, 'next' => todos_next_for_job($slug), 'open_todos' => todos_open_count($slug), 'activity' => $acts,
  ];
};

if ($method === 'GET'){
  switch ($what){
    case 'today':
      $all = todos_visible();
      $today = []; $late = []; $wait = []; $soon = [];
      foreach ($all as $t){
        if ($t['done']) continue;
        if ($t['wait'] !== ''){ $wait[] = $t; continue; }
        if ($t['days'] === null) continue;
        if ($t['days'] < 0) $late[] = $t; elseif ($t['days'] === 0) $today[] = $t; elseif ($t['days'] <= 7) $soon[] = $t;
      }
      $out(['ok' => true, 'date' => date('Y-m-d'), 'late' => $late, 'today' => $today, 'waiting' => $wait, 'this_week' => $soon, 'suggestions' => todo_suggestions_visible()]);
    case 'todos':
      $job = (string)($_GET['job'] ?? '');
      $opts = $job !== '' ? ['job' => $job] : [];
      if (!empty($_GET['done'])) $opts['done'] = true;
      $list = todos_visible($opts);
      if (!empty($opts['done'])) $list = array_values(array_filter($list, fn($t) => !$t['done'] || $t['done_ts'] >= time() - 30 * 86400));
      $out(['ok' => true, 'todos' => $list]);
    case 'templates':
      $out(['ok' => true, 'templates' => todo_templates_all(), 'anchors' => WT_ANCHORS]);
    case 'suggestions':
      $out(['ok' => true, 'suggestions' => todo_suggestions_visible()]);
    case 'jobs':
      $rows = [];
      foreach (jobs_index() as $s){ $c = $jobCard($s); if ($c){ unset($c['schedule'], $c['activity']); $rows[] = $c; } }
      $out(['ok' => true, 'jobs' => $rows]);
    case 'job':
      $s = wt_slug((string)($_GET['slug'] ?? ''));
      $c = $s !== '' ? $jobCard($s) : null;
      if (!$c) $out(['ok' => false, 'error' => 'No such job.'], 404);
      $c['todos'] = todos_visible(['job' => $s, 'done' => true]);
      $out(['ok' => true, 'job' => $c]);
    case 'people':
      $out(['ok' => true, 'people' => array_map(fn($p) => ['id' => $p['id'], 'name' => $p['name'], 'role' => $p['role']], wt_people())]);
    case 'costs':   // v3.5, owner-level: the job's cost picture
      if (!function_exists('costs_enabled') || !costs_enabled()) $out(['ok' => false, 'error' => 'Costs are switched off.'], 404);
      $s = wt_slug((string)($_GET['job'] ?? $_GET['slug'] ?? ''));
      $j = $s !== '' ? load_job($s) : null;
      if (!$j) $out(['ok' => false, 'error' => 'No such job.'], 404);
      $sum = wc_summary($j);
      foreach ($sum['lines'] as &$ln) unset($ln['entries']); unset($ln);
      $out(['ok' => true, 'job' => $s, 'name' => (string)($j['name'] ?? ''), 'costs' => $sum]);
    case 'unassigned':   // v3.5: purchases QuickBooks could not tie to a job, with the portal's own guess
      if (!function_exists('costs_enabled') || !costs_enabled()) $out(['ok' => false, 'error' => 'Costs are switched off.'], 404);
      $rows = [];
      foreach (wc_unassigned() as $r) $rows[] = ['key' => $r['key'], 'date' => $r['date'], 'type' => $r['type'], 'name' => $r['name'], 'memo' => $r['memo'], 'account' => $r['account'], 'amount' => $r['amount'], 'customer' => $r['customer'], 'guess' => $r['guess']];
      $jobs = []; foreach (wc_job_index() as $sl => $jx) if ($jx['active']) $jobs[] = ['slug' => $sl, 'name' => $jx['name'], 'client' => $jx['client'], 'qb_customer' => $jx['qb_customer']];
      $out(['ok' => true, 'unassigned' => $rows, 'jobs' => $jobs]);
    default:
      $out(['ok' => false, 'error' => 'Say what you want: today, todos, templates, jobs, job, suggestions, people, costs, unassigned.'], 400);
  }
}

if ($method !== 'POST') $out(['ok' => false, 'error' => 'GET or POST only.'], 405);
$f = function($k, $d = null) use ($body){ return array_key_exists($k, $body) ? $body[$k] : $d; };
$todoFields = function() use ($body){ $in = []; foreach (['title', 'job', 'stage', 'due', 'who', 'wait', 'client_vis', 'note', 'repeat', 'top', 'nudge', 'at'] as $k) if (array_key_exists($k, $body)) $in[$k] = is_scalar($body[$k]) ? (string)$body[$k] : ''; if (array_key_exists('tags', $body)) $in['tags'] = is_array($body['tags']) ? implode(',', array_map(fn($x) => is_scalar($x) ? (string)$x : '', $body['tags'])) : (is_scalar($body['tags']) ? (string)$body['tags'] : ''); return $in; };   // HO1: at and tags
switch ($what){
  case 'cost_suggest':   // v3.5: "this purchase looks like job X" -> the Suggested strip on Today; accepting counts it, never touches QuickBooks
    if (!function_exists('costs_enabled') || !costs_enabled()) $out(['ok' => false, 'error' => 'Costs are switched off.'], 404);
    $key = (string)$f('key', ''); $slug = wt_slug((string)$f('job', ''));
    $row = wc_ledger()['rows'][$key] ?? null;
    if (!$row || $row['kind'] !== 'cost') $out(['ok' => false, 'error' => 'No such purchase.'], 404);
    if ($row['job'] !== '') $out(['ok' => false, 'error' => 'That purchase already counts on a job.'], 400);
    $jx = wc_job_index()[$slug] ?? null; if (!$jx) $out(['ok' => false, 'error' => 'No such job.'], 404);
    $title = ($row['name'] ?: 'A purchase') . ' ' . wc_fmt2($row['amount']) . ' on ' . date('M j', strtotime($row['date'])) . ' has no job. Count it on ' . $jx['name'] . '?';
    [$sg, $err] = todo_suggest(['title' => $title, 'job' => $slug, 'why' => (string)$f('why', ''), 'src' => (string)$f('src', 'Claude'), 'when' => (string)$f('when', ''), 'kind' => 'cost', 'row' => $key, 'line' => (string)$f('line', '')]);
    if (!$sg) $out(['ok' => false, 'error' => $err], 400);
    $out(['ok' => true, 'suggestion' => $sg]);
  case 'suggest':
    [$s, $err] = todo_suggest(array_map(fn($v) => is_scalar($v) ? (string)$v : '', array_intersect_key($body, array_flip(['title', 'job', 'due', 'who', 'why', 'quote', 'src', 'when', 'flag', 'client_vis']))));
    if (!$s) $out(['ok' => false, 'error' => $err], 400);
    $out(['ok' => true, 'suggestion' => $s]);
  case 'todo_add':
    if (empty($body['direct'])) { [$s, $err] = todo_suggest(['title' => (string)$f('title', ''), 'job' => (string)$f('job', ''), 'due' => (string)$f('due', ''), 'who' => (string)$f('who', ''), 'why' => (string)$f('note', ''), 'src' => (string)$f('src', 'Claude')]); if (!$s) $out(['ok' => false, 'error' => $err], 400); $out(['ok' => true, 'suggestion' => $s, 'note' => 'Landed as a suggestion on Today. Send direct=1 to add it outright.']); }
    [$t, $err] = todo_add($todoFields() + ['src_kind' => 'api', 'src_label' => wt_clean((string)$f('src', 'Claude'), 120)]);
    if (!$t) $out(['ok' => false, 'error' => $err], 400);
    $out(['ok' => true, 'todo' => $t]);
  case 'todo_update':
    $id = (string)$f('id', '');
    if ($id === '' || (!str_starts_with($id, 'fu:') && !todo_get($id))) $out(['ok' => false, 'error' => 'No such to-do.'], 404);
    [$t, $err] = todo_update($id, $todoFields());
    if (!$t) $out(['ok' => false, 'error' => $err], 400);
    $out(['ok' => true, 'todo' => $t]);
  case 'todo_done':
    $id = (string)$f('id', '');
    if ($id === '' || (!str_starts_with($id, 'fu:') && !todo_get($id))) $out(['ok' => false, 'error' => 'No such to-do.'], 404);
    [$t, $err] = todo_set_done($id, !in_array((string)$f('done', '1'), ['0', 'false', ''], true)) + [null, ''];
    if (!$t) $out(['ok' => false, 'error' => $err], 400);
    $out(['ok' => true, 'todo' => $t]);
  case 'template_save':
    $tpl = $f('template', null); if (is_string($tpl)) $tpl = json_decode($tpl, true);
    if (!is_array($tpl)) $out(['ok' => false, 'error' => 'Send the template as JSON: {id?, name, kind, stages:[{name, steps:[{title, from, days, who, client_vis}]}]}'], 400);
    [$t, $err] = todo_template_save($tpl);
    if (!$t) $out(['ok' => false, 'error' => $err], 400);
    $out(['ok' => true, 'template' => $t]);
  case 'template_apply':
    $anch = $f('anchors', []); if (is_string($anch)) $anch = json_decode($anch, true);
    if (!is_array($anch)) $anch = [];
    foreach (array_keys(WT_ANCHORS) as $k) if (!empty($body['a_' . $k])) $anch[$k] = (string)$body['a_' . $k];
    [$n, $err] = todo_template_apply((string)$f('template', ''), (string)$f('job', ''), $anch);
    if (!$n) $out(['ok' => false, 'error' => $err ?: 'Nothing to load.'], 400);
    $out(['ok' => true, 'added' => $n, 'todos' => todos_visible(['job' => (string)$f('job', '')])]);
  case 'template_from_job':
    [$t, $err] = todo_template_from_job((string)$f('job', ''), wt_clean((string)$f('name', ''), 80), wt_clean((string)$f('kind', 'other'), 20), (string)$f('into', ''));
    if (!$t) $out(['ok' => false, 'error' => $err], 400);
    $out(['ok' => true, 'template' => $t]);
  default:
    $out(['ok' => false, 'error' => 'Unknown act. This door only reads, suggests, adds and changes to-dos and templates.'], 400);
}
