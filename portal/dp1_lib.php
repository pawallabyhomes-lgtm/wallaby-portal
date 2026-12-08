<?php
/* dp1_lib.php (pack DP1, 20 Nov 2026) - drag the schedule bars, and the Payments card with Zelle and QuickBooks.

   Winston, 20 Nov 2026 (screenshot of the Mason job's Client page): "move these bars by pulling and pushing, like a
   Gantt chart", and "a link on Payments that goes to the QuickBooks page". He picked B for the bars and C for payments.

   1. The bars (Option B). On "The next three weeks" (the client home, cph_b_days) and on the chart on the Schedule tab
      (render_gantt), Winston and the office can drag a bar to move it, drag its right end to make it longer or
      shorter, or click it for Earlier / Later / Shorter / Longer buttons (the way in on a phone or a keyboard). When a
      bar is dropped, the page asks once: "Move the N steps after it too?". Undo after every save. The three-week card
      moves in workdays (its grid has no weekends); the Schedule tab's chart moves in days. Clients and the team get
      exactly the page they had: nothing to drag and no new markup. A trade partner's booking (TR1.4) is never dragged
      (its dates come from the subcontract on the Trades tab) and is never moved with the steps after.
      Saved through dp1_api.php (act=set): each change carries the dates the page showed, and a date that changed
      since the page opened is refused ("reload"), so nothing is ever overwritten blind.
   2. Add to my calendar can also SUBSCRIBE (dp1_cal.php): the client's calendar then follows the dates as they move.
      The link carries a token made from the job's client key (a new client key means a new link). Download a file
      stays. Same content as cph_ics.php: task names and dates only, no address, no prices, no people.
   3. The Payments card (Option C). Above "Next payment", each open QuickBooks invoice of this job (from
      data/<job>/payments.json, written by the portal's own read-only QuickBooks link, never older than 7 days):
      the invoice number, what it is for, the amount and when it is due; then "Pay by Zelle" with the details Winston
      saves in Setup > Client portal and a Copy button; "I've sent it" (the client tells Winston: an email to the office,
      a to-do in To hand out, a line in the job's activity, and the card says so); and "Or pay by bank in QuickBooks",
      the invoice's own customer link (QuickBooks only makes it when online payment is on for that invoice).
      The QuickBooks link stays GET only: the pay link is read with include=invoiceLink. While Winston or the office
      use the portal, invoices are refreshed at most every 20 minutes, after the page has gone to the browser.
   Data written: the dragged tasks' start and end on the job; job['dp1_sent'] when a client presses I've sent it;
   data/dp1/settings.json (Zelle); data/dp1/state.json (when QuickBooks was last asked); payments.json gains each
   invoice's qid and pay_url. Off switch: define('PORTAL_DP1_OFF', true); in config.php (every page as before DP1).

   DP1.3 (25 Nov 2026). Winston, looking at the client's page signed in as himself: "it seems that the client can
   actually move the schedule around. This shouldn't be allowed." (A client never could: no markers, and dp1_api.php
   refuses anyone without an office login.) He chose: no dragging on the client's page for anyone, him included, so its
   schedule card looks the same to everyone. "The next three weeks" now drags on Winston's preview only (the Client page
   tab, cph_home_html mode 'preview', $o['edit']); the Schedule tab's chart, the save, Undo and everything else are as
   in DP1.2. dp1_lib.php is the only file that changes. */
if (PHP_SAPI !== 'cli' && basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === basename(__FILE__)){ http_response_code(404); exit('Not found.'); }   // a library, never a page
if (!function_exists('dp1_on')) {

define('DP1_V', 'DP1.3');
define('DP1_FRESH_DAYS', 7);       // a payments.json older than this is not shown to the client (it may be out of date)
define('DP1_QB_EVERY', 1200);      // seconds between QuickBooks invoice refreshes (20 minutes)
define('DP1_MAX_CHANGES', 80);
// Winston's Zelle details (Nov 20 2026): the Payments card uses these until he changes them in Setup, Client portal.
define('DP1_ZELLE_TO', '512-521-1759');
define('DP1_ZELLE_NAME', 'FWF Construction LLC');
define('DP1_ZELLE_BANK', 'Bank of America');
// Invoices over this show "Pay by bank in QuickBooks" first and Zelle second (Winston, Nov 20 2026): clients' banks cap
// Zelle at a few thousand dollars a day, and his QuickBooks bank-transfer fee is 1% capped at $10.
define('DP1_BANK_FIRST', 3500);

function dp1_on(){ return !(defined('PORTAL_DP1_OFF') && PORTAL_DP1_OFF); }
function dp1_e($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function dp1_ymd($s){ $s = trim((string)$s); return (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && checkdate((int)substr($s, 5, 2), (int)substr($s, 8, 2), (int)substr($s, 0, 4))) ? $s : ''; }
function dp1_nice($ymd, $f = 'D, M j'){ $ymd = dp1_ymd($ymd); if ($ymd === '') return ''; return (new DateTimeImmutable($ymd . ' 12:00:00', new DateTimeZone('America/Chicago')))->format($f); }
function dp1_range($s, $e, $ms){ return ($ms || $s === $e) ? dp1_nice($s) : dp1_nice($s) . ' to ' . dp1_nice($e); }
function dp1_dir(){ return DATA_DIR . '/dp1'; }
function dp1_json_read($f){ $d = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null; return is_array($d) ? $d : []; }
function dp1_json_write($f, array $d){ if (!is_dir(dirname($f))) @mkdir(dirname($f), 0755, true); return function_exists('portal_write_json') ? portal_write_json($f, $d) : (bool)@file_put_contents($f, json_encode($d, JSON_PRETTY_PRINT)); }
// the portal's own address for one of its files ("/dp1_api.php"): a client page can be /<job> or /<job>/
function dp1_url($file){ $p = rtrim((string)(parse_url(defined('PORTAL_BASE_URL') ? PORTAL_BASE_URL : '', PHP_URL_PATH) ?: ''), '/'); return $p . '/' . $file; }
function dp1_assets(){
  if (!dp1_on() || !is_file(__DIR__ . '/dp1.js')) return '';
  static $done = false; if ($done) return ''; $done = true;
  $v = max((int)@filemtime(__DIR__ . '/dp1.js'), (int)@filemtime(__DIR__ . '/dp1.css'), 1);
  return '<link rel="stylesheet" href="dp1.css?v=' . $v . '"><script src="dp1.js?v=' . $v . '" defer></script>';
}

/* ------------------------------------------------------------------ the schedule: who may drag, and the tasks */
// Winston and the office (owner or staff with all jobs), the same people who may change the client's page.
function dp1_can_drag($job){
  if (!dp1_on() || !is_array($job)) return false;
  static $memo = [];
  $k = (string)($job['slug'] ?? '');
  if (!array_key_exists($k, $memo)) $memo[$k] = function_exists('cph_can_edit') && cph_can_edit($job);
  return $memo[$k];
}
// Every dated task the way the client home reads it (cph_tasks): a milestone has one day; a bar's missing end is its
// start and the other way round; a backwards pair is turned round. Dates that are not YYYY-MM-DD count as undated.
function dp1_task_dates($t){
  $ms = !empty($t['milestone']);
  $s = dp1_ymd($t['start'] ?? ''); $e = dp1_ymd($t['end'] ?? '');
  if ($ms){ $s = $s !== '' ? $s : $e; $e = $s; }
  else { if ($s === '') $s = $e; if ($e === '') $e = $s; if ($s !== '' && $e < $s) [$s, $e] = [$e, $s]; }
  return [$s, $e, $ms];
}
function dp1_tasks($job){
  $out = [];
  foreach (array_values((array)($job['schedule'] ?? [])) as $i => $t){
    if (!is_array($t)) continue;
    [$s, $e, $ms] = dp1_task_dates($t);
    if ($s === '') continue;
    $id = (string)($t['id'] ?? '');
    $out[] = ['i' => $i, 'id' => preg_match('/^s-[a-f0-9]{8}$/', $id) ? $id : '', 'n' => mb_substr(trim((string)($t['title'] ?? '')), 0, 120), 's' => $s, 'e' => $e,
      'ms' => $ms ? 1 : 0, 'tr' => !empty($t['trade']) ? 1 : 0, 'done' => (($t['status'] ?? '') === 'done') ? 1 : 0];
  }
  return $out;
}
// Tasks need their stable id (s-xxxxxxxx) to be dragged. The client home gives them one when a job is opened
// (cph_open); a job that does not have them yet (a Roofing job) gets them here, under the job's lock. Order untouched.
function dp1_ensure_ids($job){
  $need = false;
  foreach ((array)($job['schedule'] ?? []) as $t) if (is_array($t) && !preg_match('/^s-[a-f0-9]{8}$/', (string)($t['id'] ?? ''))){ $need = true; break; }
  if (!$need) return $job;
  // written under the job's lock WITHOUT marking the job updated (opening the Schedule tab must not move it up the Jobs list)
  $write = function_exists('cph_job_write') ? 'cph_job_write' : function($slug, callable $fn){
    $dir = DATA_DIR . '/' . $slug; if (!function_exists('valid_slug') || !valid_slug($slug) || !is_file($dir . '/job.json')) return null;
    $lock = @fopen($dir . '/.lock', 'c'); if (!$lock) return null; flock($lock, LOCK_EX);
    $j = load_job($slug); $out = null; if ($j){ $r = $fn($j); $out = ($r === false || portal_write_json($dir . '/job.json', $j)) ? $j : null; }
    flock($lock, LOCK_UN); fclose($lock); return $out;
  };
  $fresh = $write((string)$job['slug'], function(&$j){
    $seen = []; $did = false;
    foreach ((array)($j['schedule'] ?? []) as $i => $t){
      if (!is_array($t)) continue;
      $id = (string)($t['id'] ?? '');
      if (!preg_match('/^s-[a-f0-9]{8}$/', $id) || isset($seen[$id])){ do { $id = 's-' . bin2hex(random_bytes(4)); } while (isset($seen[$id])); $j['schedule'][$i]['id'] = $id; $did = true; }
      $seen[$id] = true;
    }
    return $did ? true : false;
  });
  return $fresh ?: $job;
}

/* ------------------------------------------------------------------ "The next three weeks" (cph_b_days) */
// DP1.3: the card's bars drag on Winston's preview only (the Client page tab: cph_home_html mode 'preview', so
// $o['edit']), for Winston and the office. On the client's own page (job.php, mode 'client') nobody gets anything to
// drag, not even Winston or the office signed in, so the card there is the same for everyone. cph_b_days draws the grid
// (dp1_grid_attrs, which decides) before its bars (dp1_bar_attrs, which follows that decision), so one card is all or
// nothing. The decision is kept as the job's slug ('' = no): a bar follows it only for that same job. Before any grid
// has been drawn the answer is no.
function dp1_card_drag($set = null){
  static $slug = '';
  if ($set !== null) $slug = (string)$set;
  return $slug;
}
// On the grid: what dp1.js needs, on Winston's preview only. Nothing at all anywhere else.
function dp1_grid_attrs($vm, $o, $start){
  $job = $vm['job'] ?? null;
  if (dp1_card_drag(is_array($o) && !empty($o['edit']) && dp1_can_drag($job) ? (string)($job['slug'] ?? '') : '') === '') return '';
  $lbl = []; foreach ((array)($vm['stops'] ?? []) as $st) if (($st['id'] ?? '') !== '') $lbl[$st['id']] = (string)$st['label'];   // the card names a step the way the road does
  $tasks = array_values(array_filter(dp1_tasks($job), fn($t) => $t['id'] !== ''));
  foreach ($tasks as $i => $t) if (isset($lbl[$t['id']])) $tasks[$i]['n'] = mb_substr($lbl[$t['id']], 0, 120);
  return ' data-dp1-grid="wd" data-dp1-start="' . dp1_e($start) . '" data-dp1-slug="' . dp1_e($job['slug']) . '" data-dp1-csrf="' . dp1_e(csrf_token()) . '" data-dp1-api="' . dp1_e(dp1_url('dp1_api.php')) . '"'
       . ' data-dp1-tasks="' . dp1_e(json_encode($tasks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '"';
}
// On each bar or diamond: which task it is. A trade partner's booking is marked so it is never picked up.
function dp1_bar_attrs($vm, $r){
  $job = $vm['job'] ?? null;
  $slug = is_array($job) ? (string)($job['slug'] ?? '') : '';
  if ($slug === '' || dp1_card_drag() !== $slug || !dp1_can_drag($job) || (string)($r['id'] ?? '') === '') return '';
  if (!empty($r['trade'])) return ' data-dp1-id="' . dp1_e($r['id']) . '" data-dp1-tr="1" aria-label="' . dp1_e(($r['name'] ?? $r['title'] ?? '') . ': a trade partner\'s booking. Change it on the Trades tab.') . '"';
  $when = !empty($r['ms']) ? dp1_nice($r['start']) : dp1_range($r['start'], $r['end'], false);
  return ' data-dp1-id="' . dp1_e($r['id']) . '" tabindex="0" role="button" aria-label="' . dp1_e(($r['name'] ?? $r['title'] ?? 'Step') . ', ' . $when . '. Drag to move, or press Enter to change the dates.') . '"';
}

/* ------------------------------------------------------------------ the Schedule tab's chart (render_gantt) */
// The same tasks render_gantt draws, in the same order (its own filter, copied here), so dp1.js can find each bar and
// diamond. A row whose dates are not YYYY-MM-DD, or a trade partner's row, is drawn but not draggable.
function dp1_gantt_html($job){
  if (!dp1_can_drag($job)) return '';
  $job = dp1_ensure_ids($job);
  $tasks = []; $miles = []; $dates = [];
  foreach (array_values((array)($job['schedule'] ?? [])) as $i => $it){
    if (!is_array($it)) continue;
    $ms = !empty($it['milestone']);
    $s = trim((string)($it['start'] ?? '')); $e = trim((string)($it['end'] ?? ''));
    $id = (string)($it['id'] ?? ''); $tr = !empty($it['trade']);
    if ($ms){
      $d = $s !== '' ? $s : $e; if ($d === '' || !strtotime($d)) continue;
      $ok = dp1_ymd($d) !== '' && preg_match('/^s-[a-f0-9]{8}$/', $id) && !$tr;
      $miles[] = ['i' => $i, 'id' => $ok ? $id : '', 'n' => mb_substr((string)($it['title'] ?? ''), 0, 120), 's' => $d, 'e' => $d, 'ms' => 1, 'tr' => $tr ? 1 : 0];
      $dates[] = $d;
    } else {
      if ($s === '' && $e === '') continue;
      if ($s === '') $s = $e; if ($e === '') $e = $s;
      if (!strtotime($s) || !strtotime($e)) continue;
      if (strtotime($e) < strtotime($s)) [$s, $e] = [$e, $s];
      $ok = dp1_ymd($s) !== '' && dp1_ymd($e) !== '' && preg_match('/^s-[a-f0-9]{8}$/', $id) && !$tr;
      $tasks[] = ['i' => $i, 'id' => $ok ? $id : '', 'n' => mb_substr((string)($it['title'] ?? ''), 0, 120), 's' => $s, 'e' => $e, 'ms' => 0, 'tr' => $tr ? 1 : 0];
      $dates[] = $s; $dates[] = $e;
    }
  }
  if (!$tasks && !$miles) return '';
  $dates[] = date('Y-m-d');
  $minT = min(array_map('strtotime', $dates)) - 4 * 86400;
  $maxT = max(array_map('strtotime', $dates)) + 4 * 86400;
  $span = max(1, $maxT - $minT);
  $all = array_values(array_filter(dp1_tasks($job), fn($t) => $t['id'] !== ''));
  $data = ['slug' => (string)$job['slug'], 'csrf' => csrf_token(), 'api' => dp1_url('dp1_api.php'), 'minT' => $minT, 'base' => date('Y-m-d', $minT + 43200), 'span' => $span, 'today' => date('Y-m-d'), 'tasks' => $tasks, 'miles' => $miles, 'all' => $all];
  return '<script type="application/json" data-dp1-gantt>' . json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) . '</script>'
       . dp1_assets()
       . '<p class="dp1-tip">You can drag a bar or a diamond to change its dates, drag a bar\'s right end to make it longer or shorter, or click it (or its name) for buttons. The rows below update too; Next deadline at the top catches up when you reload.</p>';
}

/* ------------------------------------------------------------------ the save (dp1_api.php act=set) */
// $changes: [['id' => 's-..', 'from' => [s, e], 'to' => [s, e]], ...]. All or nothing, under the job's lock.
// Returns [ok, message, tasks after (id => [s, e]), http code].
function dp1_apply($slug, array $changes, $why = 'move'){
  if (!$changes) return [false, 'Nothing to save.', [], 400];
  if (count($changes) > DP1_MAX_CHANGES) return [false, 'Too many steps at once. Use the Schedule form for this one.', [], 400];
  $clean = [];
  $today = time();
  foreach ($changes as $c){
    if (!is_array($c)) return [false, 'That change could not be read.', [], 400];
    $id = (string)($c['id'] ?? '');
    $from = array_values((array)($c['from'] ?? [])); $to = array_values((array)($c['to'] ?? []));
    if (!preg_match('/^s-[a-f0-9]{8}$/', $id) || isset($clean[$id])) return [false, 'That change could not be read.', [], 400];
    $fs = dp1_ymd($from[0] ?? ''); $fe = dp1_ymd($from[1] ?? ''); $ts = dp1_ymd($to[0] ?? ''); $te = dp1_ymd($to[1] ?? '');
    if ($fs === '' || $fe === '' || $ts === '' || $te === '') return [false, 'A date was not a real date.', [], 400];
    if ($te < $ts) return [false, 'A step cannot end before it starts.', [], 400];
    foreach ([$ts, $te] as $d){ $u = strtotime($d . ' 12:00:00'); if ($u < $today - 3 * 366 * 86400 || $u > $today + 5 * 366 * 86400) return [false, 'That date is too far away. Use the Schedule form for it.', [], 400]; }
    $clean[$id] = [$fs, $fe, $ts, $te];
  }
  $moves = array_filter($clean, fn($c) => $c[0] !== $c[2] || $c[1] !== $c[3]);
  $err = ''; $code = 200; $names = []; $after = [];
  $saved = job_update($slug, function(&$j) use ($clean, $moves, $why, &$err, &$code, &$names, &$after){
    $byId = [];
    foreach ((array)($j['schedule'] ?? []) as $i => $t) if (is_array($t) && preg_match('/^s-[a-f0-9]{8}$/', (string)($t['id'] ?? ''))) $byId[(string)$t['id']] = $i;
    foreach ($clean as $id => [$fs, $fe, $ts, $te]){
      if (!isset($byId[$id])){ $err = 'One of these steps is no longer on the schedule. Reload the page to see the latest.'; $code = 409; return false; }
      $t = $j['schedule'][$byId[$id]];
      if (!empty($t['trade'])){ $err = 'A trade partner\'s booking moves on the Trades tab (it changes their subcontract dates).'; $code = 400; return false; }
      [$s, $e, $ms] = dp1_task_dates($t);
      if ($s !== $fs || $e !== $fe){ $err = 'The schedule changed since this page opened. Reload the page to see the latest, then try again.'; $code = 409; return false; }
      if ($ms && $ts !== $te){ $err = 'A milestone is one day.'; $code = 400; return false; }
    }
    if (!$moves){ foreach ($clean as $id => [$fs, $fe]) $after[$id] = [$fs, $fe]; return false; }   // nothing changes: nothing written, no activity line
    foreach ($moves as $id => [$fs, $fe, $ts, $te]){
      $i = $byId[$id];
      $ms = !empty($j['schedule'][$i]['milestone']);
      $j['schedule'][$i]['start'] = $ts;
      $j['schedule'][$i]['end'] = $ms ? '' : $te;
      $names[] = [trim((string)($j['schedule'][$i]['title'] ?? 'A step')), $ts, $te, $ms];
      $after[$id] = [$ts, $ms ? $ts : $te];
    }
    if (function_exists('log_activity')){
      [$n0, $s0, $e0, $m0] = $names[0];
      $more = count($names) - 1;
      $txt = $why === 'undo' ? 'You put back the dates of ' . $n0 . ($more ? ' and ' . $more . ' more step' . ($more === 1 ? '' : 's') : '') . ' on the schedule.'
           : ($why === 'after' ? 'You moved ' . count($names) . ' later step' . (count($names) === 1 ? '' : 's') . ' on the schedule, starting with ' . $n0 . ' (now ' . dp1_range($s0, $e0, $m0) . ').'
           : 'You moved ' . $n0 . ' to ' . dp1_range($s0, $e0, $m0) . ($more ? ', and ' . $more . ' more step' . ($more === 1 ? '' : 's') : '') . ' on the schedule.');
      log_activity($j, 'schedule', $txt, 'You');
    }
    return true;
  });
  if (!$saved){
    if ($err === '' && !$names && $after) return [true, 'No change.', $after, 200];   // every change was to the dates it already had
    return [false, $err !== '' ? $err : 'Could not save the schedule. Try again.', [], $err !== '' ? $code : 500];
  }
  [$n0, $s0, $e0, $m0] = $names[0];
  $msg = $why === 'undo' ? 'Put back.' : (count($names) === 1 ? 'Saved. ' . $n0 . ': ' . dp1_range($s0, $e0, $m0) . '.' : 'Saved. ' . count($names) . ' steps moved.');
  return [true, $msg, $after, 200];
}

/* ------------------------------------------------------------------ Add to my calendar: subscribe */
// The token: an HMAC of the slug and the client key, keyed by a secret that never leaves the server (data/dp1/.cal-secret,
// made the first time it is needed). Without the secret nobody can work back from a calendar address to the client key.
function dp1_secret(){
  static $sec = null; if ($sec !== null) return $sec;
  $f = dp1_dir() . '/.cal-secret';
  $v = is_file($f) ? trim((string)@file_get_contents($f)) : '';
  if (!preg_match('/^[a-f0-9]{64}$/', $v)){
    if (!is_dir(dirname($f))) @mkdir(dirname($f), 0755, true);
    $h = @fopen($f, 'c+');
    if ($h && flock($h, LOCK_EX)){
      $v = trim((string)stream_get_contents($h));
      if (!preg_match('/^[a-f0-9]{64}$/', $v)){ $v = bin2hex(random_bytes(32)); ftruncate($h, 0); rewind($h); fwrite($h, $v); fflush($h); @chmod($f, 0600); }
      flock($h, LOCK_UN); fclose($h);
    } else $v = '';
  }
  return $sec = (preg_match('/^[a-f0-9]{64}$/', $v) ? $v : '');
}
function dp1_cal_token($job){
  $k = (string)($job['clientkey'] ?? ''); $slug = (string)($job['slug'] ?? '');
  if ($k === '' || $slug === '') return '';
  $sec = dp1_secret(); if ($sec === '') return '';
  return substr(hash_hmac('sha256', 'dp1-cal|' . $slug . '|' . $k, $sec), 0, 32);
}
// null = draw the old button (DP1 off, or a job with no client key)
function dp1_cal_button($job, $o){
  if (!dp1_on() || !is_array($job)) return null;
  $tok = dp1_cal_token($job); if ($tok === '') return null;
  $slug = (string)$job['slug'];
  $base = rtrim((string)(defined('PORTAL_BASE_URL') ? PORTAL_BASE_URL : ''), '/');
  $host = (string)(parse_url($base, PHP_URL_HOST) ?: ''); if ($host === '') return null;
  $port = parse_url($base, PHP_URL_PORT); $path = (string)(parse_url($base, PHP_URL_PATH) ?: '');
  $feed = $host . ($port ? ':' . $port : '') . $path . '/dp1_cal.php?j=' . rawurlencode($slug) . '&t=' . $tok;
  $webcal = 'webcal://' . $feed;
  $google = 'https://calendar.google.com/calendar/r?cid=' . rawurlencode($webcal);
  $file = 'cph_ics.php?j=' . rawurlencode($slug);
  $icon = function_exists('cph_icon') ? cph_icon('cal') : '';
  return '<span class="dp1-cal" data-dp1-cal>'
    . '<a class="cph-btn cph-ghost" href="' . dp1_e($file) . '" download data-dp1-calbtn aria-expanded="false">' . $icon . 'Add to my calendar</a>'
    . '<span class="dp1-calm" data-dp1-calm hidden>'
    . '<a href="' . dp1_e($webcal) . '"><b>iPhone, Mac or Outlook</b><small>Keeps itself up to date</small></a>'
    . '<a href="' . dp1_e($google) . '" target="_blank" rel="noopener"><b>Google Calendar</b><small>Keeps itself up to date (Google checks about once a day)</small></a>'
    . '<a href="' . dp1_e($file) . '" download><b>Download a file</b><small>A one-time copy. It does not update.</small></a>'
    . '</span></span>';
}
// The calendar itself (dp1_cal.php), the same events cph_ics.php gives: task names as the client's page names them.
function dp1_ics($job){
  $slug = (string)$job['slug'];
  $brand = function_exists('job_brand') ? (string)(job_brand($job)['name'] ?? 'Wallaby') : 'Wallaby';
  $names = [];
  if (function_exists('cph_brand_ok') && cph_brand_ok($job) && function_exists('cph_stops')){ [$stops] = cph_stops(cph_home($job), cph_tasks($job)); foreach ($stops as $s) if ($s['id'] !== '') $names[$s['id']] = $s['label']; }
  $host = (string)(parse_url(defined('PORTAL_BASE_URL') ? PORTAL_BASE_URL : '', PHP_URL_HOST) ?: 'portal.wallabyhomes.com');
  $esc = fn($s) => str_replace(["\\", ";", ",", "\r\n", "\n", "\r"], ["\\\\", "\\;", "\\,", "\\n", "\\n", ""], (string)$s);
  $fold = function($line){ $out = ''; $cur = ''; foreach (preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY) as $ch){ if (strlen($cur . $ch) > 74){ $out .= $cur . "\r\n "; $cur = ''; } $cur .= $ch; } return $out . $cur . "\r\n"; };
  $now = gmdate('Ymd\THis\Z');
  $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Wallaby//Client portal DP1//EN\r\nCALSCALE:GREGORIAN\r\nMETHOD:PUBLISH\r\n";
  $ics .= $fold('X-WR-CALNAME:' . $esc($brand . ': your project'));
  $ics .= "X-PUBLISHED-TTL:PT1H\r\nREFRESH-INTERVAL;VALUE=DURATION:PT1H\r\n";
  foreach (dp1_tasks($job) as $t){
    $end = (new DateTimeImmutable($t['e'] . ' 00:00:00', new DateTimeZone('America/Chicago')))->modify('+1 day')->format('Ymd');
    $name = $names[$t['id']] ?? $t['n'];
    $uid = $slug . '-' . ($t['id'] !== '' ? $t['id'] : 'row' . $t['i'] . '-' . substr(md5($t['n']), 0, 8)) . '@' . $host;
    $st = (string)($job['schedule'][$t['i']]['status'] ?? '');
    $ics .= "BEGIN:VEVENT\r\n" . $fold('UID:' . $uid) . 'DTSTAMP:' . $now . "\r\n"
      . 'DTSTART;VALUE=DATE:' . str_replace('-', '', $t['s']) . "\r\n" . 'DTEND;VALUE=DATE:' . $end . "\r\n"
      . $fold('SUMMARY:' . $esc($name . ' (' . $brand . ')'))
      . $fold('DESCRIPTION:' . $esc(($st === 'done' ? 'Done. ' : ($st === 'now' ? 'Happening now. ' : '')) . 'From your project page. Dates can move; this calendar follows them.'))
      . "TRANSP:TRANSPARENT\r\nEND:VEVENT\r\n";
  }
  return $ics . "END:VCALENDAR\r\n";
}

/* ------------------------------------------------------------------ Payments: Zelle settings */
function dp1_settings(){
  $f = dp1_dir() . '/settings.json';
  $str = function($v){ return is_string($v) ? $v : ''; };
  // No settings file yet: Winston's own Zelle details, switched on. Once he saves, what he saved wins (an emptied box
  // stays empty). A file that is there but unreadable or not one of ours (review 3, should-fix 1) switches Zelle OFF,
  // so a bad restore or hand edit can never put an old number back in front of clients.
  if (!is_file($f)) return ['zelle_to' => DP1_ZELLE_TO, 'zelle_name' => DP1_ZELLE_NAME, 'zelle_bank' => DP1_ZELLE_BANK, 'zelle_on' => true];
  $d = dp1_json_read($f); $saved = array_key_exists('zelle_to', $d) && is_string($d['zelle_to']);
  return ['zelle_to' => $saved ? $d['zelle_to'] : '',
          'zelle_name' => $str($d['zelle_name'] ?? '') !== '' ? $d['zelle_name'] : DP1_ZELLE_NAME,
          'zelle_bank' => $str($d['zelle_bank'] ?? ''),
          'zelle_on' => $saved && !empty($d['zelle_on'])];
}
// what the card says after "Pay by Zelle to": "FWF Construction LLC, Bank of America." (one full stop, even after "N.A.")
function dp1_zelle_who(array $s){
  $w = $s['zelle_name'] . ($s['zelle_bank'] !== '' ? ', ' . $s['zelle_bank'] : '');
  return str_ends_with($w, '.') ? $w : $w . '.';
}
// [ok, message]
function dp1_settings_save(array $in){
  $str = function($v){ return is_string($v) ? $v : ''; };
  $to = trim($str($in['zelle_to'] ?? '')); $name = trim((string)preg_replace('/\s+/', ' ', $str($in['zelle_name'] ?? '')));
  $bank = array_key_exists('zelle_bank', $in) ? trim((string)preg_replace('/\s+/', ' ', $str($in['zelle_bank']))) : dp1_settings()['zelle_bank'];
  $on = !empty($in['zelle_on']);
  if ($to !== ''){
    $digits = preg_replace('/\D/', '', $to);
    if (filter_var($to, FILTER_VALIDATE_EMAIL)) $to = strtolower($to);
    elseif (preg_match('/^[\d\s().+-]+$/', $to) && (strlen($digits) === 10 || (strlen($digits) === 11 && $digits[0] === '1'))){ $d = substr($digits, -10); $to = substr($d, 0, 3) . '-' . substr($d, 3, 3) . '-' . substr($d, 6); }
    else return [false, 'Type the email or the 10-digit phone number your Zelle is on.'];
  }
  if ($name === '') $name = DP1_ZELLE_NAME;
  if (mb_strlen($name) > 80) return [false, 'The name is too long (80 letters at most).'];
  if (mb_strlen($bank) > 60) return [false, 'The bank name is too long (60 letters at most).'];
  $ok = dp1_json_write(dp1_dir() . '/settings.json', ['zelle_to' => $to, 'zelle_name' => $name, 'zelle_bank' => $bank, 'zelle_on' => $on, 'updated' => date('M j, Y g:i A')]);
  return $ok ? [true, $to === '' ? 'Saved. The Zelle box stays off until you add your Zelle email or phone.' : ($on ? 'Saved. Clients see it on the Payments card when an invoice is open.' : 'Saved. The Zelle box is switched off.')] : [false, 'Could not save. Try again.'];
}
function dp1_setup_card($csrf){
  if (!dp1_on() || !function_exists('cph_can_settings') || !cph_can_settings()) return '';
  $s = dp1_settings();
  $msg = (string)($_GET['dp1'] ?? '');
  $note = $msg === 'saved' ? '<p class="dp1-ok" role="status">Saved.</p>' : ($msg === 'bad' ? '<p class="dp1-bad" role="alert">' . dp1_e((string)($_SESSION['dp1_err'] ?? 'That did not save. Check the boxes and try again.')) . '</p>' : '');
  return dp1_assets() . '<section class="cph-card cph-pad dp1-setup" id="dp1-zelle"><div class="cph-lbl">Payments card</div><h2>Paying by Zelle</h2>'
    . '<p class="dp1-sub">When a job has an open QuickBooks invoice, the client\'s Payments card shows it with these details, a Copy button and "I\'ve sent it". Leave the box empty to keep it off.</p>' . $note
    . '<form method="post" action="' . dp1_e(dp1_url('dp1_api.php')) . '" class="dp1-sform"><input type="hidden" name="act" value="zelle"><input type="hidden" name="csrf" value="' . dp1_e($csrf) . '">'
    . '<label>Your Zelle email or phone<input type="text" name="zelle_to" maxlength="120" value="' . dp1_e($s['zelle_to']) . '" placeholder="pay@wallabyhomes.com" autocomplete="off"></label>'
    . '<label>The name clients see in their bank app<input type="text" name="zelle_name" maxlength="80" value="' . dp1_e($s['zelle_name']) . '"></label>'
    . '<label>Your bank (optional)<input type="text" name="zelle_bank" maxlength="60" value="' . dp1_e($s['zelle_bank']) . '"></label>'
    . '<label class="dp1-chk"><input type="checkbox" name="zelle_on" value="1"' . ($s['zelle_on'] ? ' checked' : '') . '> Show the Zelle box on client pages</label>'
    . '<button type="submit" class="cph-btn">Save</button></form></section>';
}

/* ------------------------------------------------------------------ Payments: the open QuickBooks invoices */
// The job's invoices from the portal's own QuickBooks link, if they are fresh. [list of open invoices, why not]
function dp1_open_invoices($job){
  $slug = (string)($job['slug'] ?? '');
  if (!function_exists('qb_payments_load')) return [[], 'none'];
  $d = qb_payments_load($slug);
  if (!$d) return [[], 'none'];
  if (stripos((string)($d['source'] ?? ''), 'portal link') === false) return [[], 'old'];   // the August hand-made file: never shown to a client
  // only the customer picked in Costs right now: a file left from an earlier (wrong) pick must never reach this client
  $cur = function_exists('wc_load') ? trim((string)((wc_load($slug) ?: [])['settings']['qb_customer'] ?? '')) : '';
  if ($cur === '') return [[], 'none'];
  $norm = fn($x) => trim(preg_replace('/\s+/', ' ', strtolower((string)$x)));
  if ($norm($d['customer'] ?? '') !== $norm($cur)) return [[], 'other'];
  $upd = trim((string)($d['updated'] ?? ''));
  $u = $upd === '' ? false : (strtotime($upd) ?: strtotime((string)preg_replace('/\s+[A-Za-z]{2,5}$/', '', $upd)));
  if (!$u || $u < time() - DP1_FRESH_DAYS * 86400) return [[], 'stale'];
  $open = [];
  foreach ((array)$d['invoices'] as $inv){
    if (!is_array($inv) || (float)($inv['balance'] ?? 0) <= 0.004) continue;
    $open[] = $inv;
  }
  $key = fn($x) => (string)(($x['due'] ?? '') !== '' ? $x['due'] : ($x['date'] ?? ''));
  usort($open, fn($a, $b) => strcmp($key($a), $key($b)));
  return [$open, ''];
}
function dp1_money($v){ return '$' . number_format((float)$v, 2); }
function dp1_pay_url_ok($u){
  $u = (string)$u;
  if (strlen($u) > 600 || preg_match('/[\s\\\\@<>"\']/', $u)) return false;   // no backslash, user part, spaces or quotes: what a browser reads is what is checked
  if (!preg_match('~^https://([a-z0-9-]+(?:\.[a-z0-9-]+)*)(?::443)?(?:[/?#]|$)~i', $u, $m)) return false;
  $h = strtolower($m[1]);
  return $h === 'intuit.com' || str_ends_with($h, '.intuit.com') || $h === 'quickbooks.com' || str_ends_with($h, '.quickbooks.com');
}
// which invoice a button or a record is about: QuickBooks' own id when we have it (digits), else its number
function dp1_inv_key($inv){ $q = (string)($inv['qid'] ?? ''); return preg_match('/^\d{1,12}$/', $q) ? $q : 'doc:' . mb_substr(trim((string)($inv['doc'] ?? '')), 0, 30); }
function dp1_inv_name($inv){ $d = trim((string)($inv['doc'] ?? '')); if ($d !== '') return 'Invoice ' . $d; $t = dp1_ymd($inv['date'] ?? ''); return $t !== '' ? 'Invoice of ' . dp1_nice($t, 'M j') : 'Open invoice'; }
function dp1_label($s){
  $s = trim(preg_replace('/\s+/', ' ', (string)$s));
  $s = preg_replace('/\s*\([^)]*\)\s*/', ' ', $s); $s = trim(preg_replace('/\s+/', ' ', $s));   // "(Amendment No. 2, line a)" and the like
  $s = preg_split('/[:;]/', $s)[0];
  if (mb_strlen($s) > 60){ $s = mb_substr($s, 0, 60); $s = preg_replace('/\s+\S*$/', '', $s) . '...'; }
  return rtrim($s, ' .,');
}
// "I've sent it" for this invoice in the last 21 days: by QuickBooks id, or by its number (a press made before the
// first pull that stored the ids still counts after it)
function dp1_sent_for($job, array $inv){
  $key = dp1_inv_key($inv); $doc = trim((string)($inv['doc'] ?? '')); $hit = null;
  foreach ((array)($job['dp1_sent'] ?? []) as $r){
    if (!is_array($r) || (int)($r['ts'] ?? 0) <= time() - 21 * 86400) continue;
    $rk = (string)($r['inv'] ?? ''); $rd = trim((string)($r['doc'] ?? ''));
    if ($rk === $key || ($doc !== '' && $rd === $doc) || ($rk === 'doc:' . $doc && $doc !== '')) $hit = $r;
  }
  return $hit;
}
// Above "Next payment" on the Payments card. '' when there is nothing to add (and always for anyone but the client,
// the owner and the office: the client home is only drawn for those).
function dp1_money_html($vm, $o){
  if (!dp1_on()) return '';
  $job = $vm['job']; $edit = !empty($o['edit']);
  $owner = $edit || dp1_can_drag($job);
  [$open, $why] = dp1_open_invoices($job);
  $s = dp1_settings(); $zelle = $s['zelle_on'] && $s['zelle_to'] !== '';
  $k = (string)($o['k'] ?? '');
  $isClient = !$edit && $k !== '' && (string)($job['clientkey'] ?? '') !== '' && hash_equals((string)$job['clientkey'], $k);
  if ($isClient && function_exists('is_admin') && is_admin()) $isClient = false;   // any office login looking at the client's page ("Open as"): never press the client's button for them
  $h = '';
  if (!$open){
    if (!$edit) return '';
    $hint = $why === 'none' ? (function_exists('qb_connected') && qb_connected() ? 'Open QuickBooks invoices show here once this job has its QuickBooks customer picked (Costs, in the job menu).' : 'Open QuickBooks invoices show here once QuickBooks is connected (Setup, Job costs).')
          : ($why === 'old' ? 'Open QuickBooks invoices show here once this job has its QuickBooks customer picked (Costs, in the job menu).'
          : ($why === 'other' ? 'The QuickBooks invoices on file are for a different customer than the one picked in Costs, so none are shown. They update at the first QuickBooks refresh after that customer has an invoice.'
          : ($why === 'stale' ? (function_exists('qb_connected') && qb_connected() ? 'The QuickBooks invoices for this job are more than a week old, so they are not shown. They refresh while you use the portal.' : 'QuickBooks is not connected (Setup, Job costs), so the invoices cannot refresh and are not shown.')
          : 'No open QuickBooks invoice on this job right now.')));
    return '<p class="dp1-hint">' . dp1_e($hint) . '</p>';
  }
  $more = count($open) - 3; $open = array_slice($open, 0, 3);
  foreach ($open as $inv){
    $doc = trim((string)($inv['doc'] ?? '')); $key = dp1_inv_key($inv); $name = dp1_inv_name($inv);
    $amt = (float)($inv['balance'] ?? 0); $due = dp1_ymd($inv['due'] ?? '');
    $late = $due !== '' && $due < date('Y-m-d');
    $sent = dp1_sent_for($job, $inv);
    $url = (string)($inv['pay_url'] ?? ''); $qbOk = dp1_pay_url_ok($url);
    $bankFirst = $qbOk && !$sent && round($amt, 2) > DP1_BANK_FIRST;   // big invoice with a QuickBooks pay link: bank first, Zelle second
    $qbIcon = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 4h6v6M20 4l-9 9M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5"/></svg>';
    $h .= '<div class="dp1-inv">';
    $h .= '<div class="dp1-invt"><span>' . dp1_e($name) . '</span>' . ((string)($inv['label'] ?? '') !== '' ? '<small>' . dp1_e(dp1_label($inv['label'])) . '</small>' : '') . '</div>';
    $h .= '<div class="dp1-inva"><b>' . dp1_e(dp1_money($amt)) . '</b>' . ($due !== '' ? '<span' . ($late ? ' class="dp1-late"' : '') . '>' . ($late ? 'Was due ' : 'Due ') . dp1_e(dp1_nice($due)) . '</span>' : '') . '</div>';
    if ($sent){
      $when = date('D, M j', (int)$sent['ts']);
      $h .= '<p class="dp1-sent">' . ($isClient ? 'You told us you sent this on ' . dp1_e($when) . '. We\'ll confirm when it lands.' : dp1_e(trim((string)($sent['name'] ?? 'The client'))) . ' says it was sent on ' . dp1_e($when . ', ' . date('g:i a', (int)$sent['ts'])) . '.') . '</p>';
    } else {
      if ($bankFirst) $h .= '<a class="cph-btn dp1-qbfirst" href="' . dp1_e($url) . '" target="_blank" rel="noopener">Pay by bank in QuickBooks' . $qbIcon . '<span class="dp1-sr"> (opens in a new tab)</span></a>';
      if ($zelle){
        $h .= '<div class="dp1-zel"><div><small>' . ($bankFirst ? 'Or pay by Zelle to' : 'Pay by Zelle to') . '</small><b data-dp1-copytext>' . dp1_e($s['zelle_to']) . '</b><small>' . dp1_e(dp1_zelle_who($s)) . ($doc !== '' ? ' Put "Invoice ' . dp1_e($doc) . '" in the memo.' : '') . '</small></div>'
            . '<button type="button" class="cph-btn cph-ghost cph-sm" data-dp1-copy aria-label="Copy the Zelle ' . (filter_var($s['zelle_to'], FILTER_VALIDATE_EMAIL) ? 'email' : 'number') . '">Copy</button></div>';
        if ($isClient){
          $h .= '<form method="post" action="' . dp1_e(dp1_url('dp1_api.php')) . '" class="dp1-sentf"><input type="hidden" name="act" value="sent"><input type="hidden" name="j" value="' . dp1_e($job['slug']) . '"><input type="hidden" name="k" value="' . dp1_e($k) . '"><input type="hidden" name="inv" value="' . dp1_e($key) . '">'
              . '<button type="submit" class="cph-btn cph-sm' . ($bankFirst ? ' cph-ghost' : '') . '">I\'ve sent it</button></form>';
        } elseif ($owner) $h .= '<p class="dp1-hint">The client sees an "I\'ve sent it" button here. Pressing it emails the office and puts a to-do in To hand out.</p>';
      }
    }
    if ($qbOk && !$bankFirst) $h .= '<a class="dp1-qb" href="' . dp1_e($url) . '" target="_blank" rel="noopener">' . ($zelle ? 'Or pay by bank in QuickBooks' : 'Pay by bank in QuickBooks') . $qbIcon . '<span class="dp1-sr"> (opens in a new tab)</span></a>';
    elseif (!$qbOk && $edit) $h .= '<p class="dp1-hint">No QuickBooks pay link on ' . dp1_e(lcfirst($name)) . ': QuickBooks only makes one when bank transfer is switched on for that invoice and the customer has an email in QuickBooks.</p>';
    $h .= '</div>';
  }
  if ($more > 0) $h .= '<p class="dp1-more">Plus ' . $more . ' more open invoice' . ($more === 1 ? '' : 's') . '.</p>';
  if ($edit && !$zelle) $h .= '<p class="dp1-hint">Add your Zelle details in Setup, Client portal, to show the Zelle box.</p>';
  return '<div class="dp1-pay">' . $h . '</div>';
}

// A job with an open QuickBooks invoice but no contract or payment schedule in the portal yet: the Payments card shows
// the invoice lines alone (else the client would see nothing). '' when there is nothing to show.
function dp1_money_card($vm, $o){
  if (!dp1_on()) return '';
  [$open] = dp1_open_invoices($vm['job']); if (!$open) return '';
  $title = function_exists('cph_ed') ? cph_ed('t:money', $vm['ch']['titles']['money'] ?? 'Payments', !empty($o['edit'])) : dp1_e($vm['ch']['titles']['money'] ?? 'Payments');
  return '<div class="cph-card cph-pad cph-money"><h3>' . $title . '</h3>' . dp1_money_html($vm, $o) . '</div>';
}

/* ------------------------------------------------------------------ QuickBooks: the invoice id, and the customer pay link (a read) */
function dp1_qid($x){ return dp1_on() ? ['qid' => (string)($x['Id'] ?? '')] : []; }
// Called by qb_pull_invoices for each job's list. The link found last time is carried forward by the invoice's id
// (from the job's payments.json); QuickBooks is only asked about an open invoice whose link is missing or 3 days old,
// one GET each (include=invoiceLink), at most 10 per pull and for at most 8 seconds, so a pull Winston waits for (Costs,
// Pull now) stays quick. A failed read keeps the link the last pull found. Nothing is written to QuickBooks.
function dp1_qb_links(array $list, $slug = ''){
  if (!dp1_on() || !function_exists('qb_get')) return $list;
  static $budget = 10; static $t0 = null; static $memo = [];
  if ($t0 === null) $t0 = microtime(true);
  $prev = [];
  if ($slug !== '' && preg_match('/^[A-Za-z0-9._-]+$/', (string)$slug)){ $old = dp1_json_read(DATA_DIR . '/' . $slug . '/payments.json'); foreach ((array)($old['invoices'] ?? []) as $x) if (is_array($x) && (string)($x['qid'] ?? '') !== '') $prev[(string)$x['qid']] = $x; }
  foreach ($list as $i => $inv){
    $qid = (string)($inv['qid'] ?? '');
    if ($qid === '' || !preg_match('/^\d{1,12}$/', $qid) || (float)($inv['balance'] ?? 0) <= 0.004) continue;
    $p = $prev[$qid] ?? null;
    if ($p && array_key_exists('pay_url', $p)){ $list[$i]['pay_url'] = dp1_pay_url_ok($p['pay_url']) ? (string)$p['pay_url'] : ''; $list[$i]['link_checked'] = (string)($p['link_checked'] ?? ''); }
    $age = ($p && !empty($p['link_checked'])) ? time() - (int)strtotime((string)$p['link_checked']) : PHP_INT_MAX;
    $fresh = dp1_pay_url_ok($p['pay_url'] ?? '') ? $age < 3 * 86400 : $age < 6 * 3600;   // a link: ask again after 3 days; none yet (online pay off): after 6 hours
    if ($fresh) continue;
    if (!array_key_exists($qid, $memo)){
      if ($budget <= 0 || microtime(true) - $t0 > 8) continue;
      $budget--;
      [$ok, $j] = qb_get('/invoice/' . $qid, ['include' => 'invoiceLink']);
      $memo[$qid] = $ok ? (string)($j['Invoice']['InvoiceLink'] ?? '') : null;
    }
    if ($memo[$qid] !== null){ $list[$i]['pay_url'] = dp1_pay_url_ok($memo[$qid]) ? $memo[$qid] : ''; $list[$i]['link_checked'] = date('Y-m-d H:i'); }
  }
  return $list;
}
// After an owner or office page has gone to the browser: refresh the invoices if the last try is 20 minutes old.
// Only under PHP-FPM (fastcgi_finish_request), so nobody ever waits for QuickBooks. Takes the same lock as the full
// pull (qb_pull), so the two never run at once.
function dp1_freshen_after(){
  try {
    if (!dp1_on() || !function_exists('fastcgi_finish_request') || http_response_code() !== 200) return;
    if (session_status() !== PHP_SESSION_ACTIVE || empty($_SESSION['wp_admin'])) return;
    $u = function_exists('current_user') ? current_user() : null;
    if (!$u || !in_array((string)($u['role'] ?? ''), ['owner', 'staff'], true)) return;
    if (!function_exists('qb_connected') || !function_exists('qb_pull_invoices') || !qb_connected()) return;
    $sf = dp1_dir() . '/state.json'; $st = dp1_json_read($sf);
    if ((int)($st['qb_try'] ?? 0) > time() - DP1_QB_EVERY) return;
    fastcgi_finish_request();
    session_write_close();
    ignore_user_abort(true); @set_time_limit(90);
    $lf = DATA_DIR . '/costs/.qb-pull.lock'; if (!is_dir(dirname($lf))) @mkdir(dirname($lf), 0755, true);
    $h = @fopen($lf, 'c'); if (!$h || !flock($h, LOCK_EX | LOCK_NB)) return;
    $st = dp1_json_read($sf);
    if ((int)($st['qb_try'] ?? 0) > time() - DP1_QB_EVERY){ flock($h, LOCK_UN); fclose($h); return; }
    $st['qb_try'] = time(); dp1_json_write($sf, $st);
    $keep = $GLOBALS['WT_ACTOR'] ?? null;
    $GLOBALS['WT_ACTOR'] = ['id' => (string)($u['id'] ?? 'owner'), 'name' => 'Portal', 'first' => 'Portal', 'role' => 'owner'];   // every job, and no session lookups (the session is closed)
    try { [$n, $err] = qb_pull_invoices(); } finally { if ($keep === null) unset($GLOBALS['WT_ACTOR']); else $GLOBALS['WT_ACTOR'] = $keep; }
    $st['qb_done'] = time(); $st['qb_jobs'] = (int)$n; $st['qb_err'] = (string)$err; dp1_json_write($sf, $st);
    flock($h, LOCK_UN); fclose($h);
  } catch (Throwable $e){ /* never in the way of a page */ }
}
// qb_refresh_if_needed (qb_lib.php) calls this when the access token has run out: one refresh at a time across every
// PHP worker (a lock file next to the tokens), the tokens read again under the lock (another worker may just have done
// it), and written through a temp file of its own. null = DP1 is off: qb_lib.php refreshes as before.
function dp1_qb_refresh(){
  if (!dp1_on() || !function_exists('qb_tokens_file') || !function_exists('qb_token_call')) return null;
  $tf = qb_tokens_file(); $lf = dirname($tf) . '/qb-tokens.lock';
  $h = @fopen($lf, 'c'); if (!$h) return null;
  flock($h, LOCK_EX);
  try {
    $t = qb_tokens(); if (!$t){ return [false, 'Not connected.']; }
    if ((int)$t['expires'] > time() + 30) return [true, ''];
    [$j, $err] = qb_token_call(['grant_type' => 'refresh_token', 'refresh_token' => $t['refresh_token']]);
    if (!$j) return [false, $err];
    $t['access_token'] = $j['access_token']; if (!empty($j['refresh_token'])) $t['refresh_token'] = $j['refresh_token'];
    $t['expires'] = time() + (int)($j['expires_in'] ?? 3600) - 60; $t['refresh_expires'] = time() + (int)($j['x_refresh_token_expires_in'] ?? 8726400);
    $tmp = $tf . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, json_encode($t, JSON_PRETTY_PRINT)) === false){ @unlink($tmp); return [false, 'Could not save the QuickBooks sign-in.']; }
    @chmod($tmp, 0600);
    if (!@rename($tmp, $tf)){ @unlink($tmp); return [false, 'Could not save the QuickBooks sign-in.']; }
    @chmod($tf, 0600);
    return [true, ''];
  } finally { flock($h, LOCK_UN); fclose($h); }
}
if (PHP_SAPI !== 'cli' && dp1_on() && function_exists('fastcgi_finish_request') && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET'
    && in_array(basename((string)($_SERVER['SCRIPT_NAME'] ?? '')), ['admin.php', 'today.php'], true)) register_shutdown_function('dp1_freshen_after');

} // !function_exists('dp1_on')
