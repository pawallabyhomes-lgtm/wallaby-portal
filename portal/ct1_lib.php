<?php
// ct1_lib.php - CT1 (3 Dec 2026): text alerts to clients, through the same Quo key as MS1.
// Winston, 3 Dec: "it would be a great idea if that alert system was also able to be sent out to the clients ... a new
// image for them to have a look at or something that they needed to approve ... it should give them the option to opt
// out." He picked Option C (the client picks how often: Right away, Once a day at 5 pm, or No texts) and a "Text now"
// box for urgent messages (canvas https://claude.ai/artifact/2H75tFiUow2UhQAbxiJX82).
//
//   What makes a text (each client on the job who has a mobile number, Client 1 and Client 2 each on their own):
//     - a message from the office (admin.php msg_reply)                    right away
//     - something to OK or sign: a document approval, an agreement to sign, a quote ready, a quote nudge   right away
//     - a pinned note the office chose to send, a payment recorded                       right away
//     - new photos and files in a section the client can see (seen by looking, so every way a file arrives counts)
//                                                                         10 quiet minutes after the last one
//     - a schedule date that moved, or a new dated task                    30 quiet minutes after the last change
//   The client's pace (on their page, card "Text alerts"): Right away (the default), Once a day (one text at 5 pm with
//   everything new), No texts. Nothing goes 8 pm to 8 am: it waits for 8 am. "Text now" on a message sends it at once
//   to everyone but a "No texts" client, at any hour.
//   Each job has an on/off switch (the job Overview, under the conversation). On for jobs made after CT1 is installed;
//   the jobs already there start OFF until the office switches them on, so nobody gets a surprise text.
//   The first text to a number says who it is from and how to stop (Reply STOP). STOP is Quo's: it blocks every text
//   from 629-231-1117 to that phone. When Quo refuses a number for that reason the job shows "Stopped by text".
//   One switch for all clients on the Messages page (owner). Off switch for the whole pack:
//   define('PORTAL_CT1_OFF', true) in config.php: every page is then byte for byte as before CT1.
//
// Kept in data/ct1.json (one file, under data/.ct1.lock). No job file is ever written by CT1.
// Sending: ct1_flush() at the end of the request that made an urgent or right-away event, the timer
// wallaby-portal-ct1.timer every 5 minutes (ct1_run.php), and, as a fallback, any portal page at most every 2 minutes
// when something is due.
if (PHP_SAPI !== 'cli' && basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === basename(__FILE__)){ http_response_code(404); exit('Not found.'); }   // a library, never a page

const CT1_VERSION = '1.0';
const CT1_QUIET_FROM = 20;      // 8 pm: nothing goes out from here...
const CT1_QUIET_TO = 8;         // ...until 8 am (Central, the portal's clock)
const CT1_DAY_HOUR = 17;        // "Once a day" goes at 5 pm
const CT1_FILES_WAIT = 600;     // new files: wait for 10 quiet minutes, so 20 photos make one text
const CT1_SCHED_WAIT = 1800;    // schedule: wait for 30 quiet minutes, so dragging bars around makes one text
const CT1_PER_HOUR = 60;        // no more texts than this in any hour to all clients together (urgent ones too)
const CT1_PERSON_GAP = 60;      // seconds between two texts to the same phone (urgent ones excepted)
const CT1_TRIES = 3;            // a text that fails this many times is dropped (and logged)
const CT1_RETRY = 600;          // and is tried again this long after a failure
const CT1_TICK = 120;           // the page fallback runs at most this often
const CT1_STALE = 900;          // a send claimed this long ago by a run that never wrote it down is claimed again
const CT1_PER_RUN = 25;         // texts one run sends at most (25 x 8 s worst case = well under the timer's 240 s)

function ct1_on(){ return !(defined('PORTAL_CT1_OFF') && PORTAL_CT1_OFF) && function_exists('ms1_on') && ms1_on() && function_exists('ms1_send') && function_exists('ms1_e164'); }   // rides on MS1: off with it
function ct1_h($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

// ---------------------------------------------------------------- the store (data/ct1.json)
function ct1_file(){ return DATA_DIR . '/ct1.json'; }
function ct1_due_file(){ return DATA_DIR . '/.ct1-due'; }
function ct1_blank(){ return ['v' => 1, 'on' => true, 'init' => 0, 'scan' => 0, 'jobs' => [], 'hi' => [], 'log' => []]; }
function ct1_read(){
  $j = is_file(ct1_file()) ? json_decode((string)@file_get_contents(ct1_file()), true) : null;
  $s = ct1_blank();
  if (is_array($j)) foreach ($s as $k => $v) if (isset($j[$k]) && gettype($j[$k]) === gettype($v)) $s[$k] = $j[$k];
  return $s;
}
// The jobs already in the portal when CT1 first runs start with texts OFF (Winston switches each one on).
function ct1_init(array &$s){
  if (!empty($s['init'])) return false;
  $s['init'] = time();
  foreach ((array)jobs_index() as $slug) if (is_string($slug) && !isset($s['jobs'][$slug])) $s['jobs'][$slug] = ['on' => false, 'why' => 'existing'];
  return true;
}
// Reads, lets $fn change the store, writes; all under one lock. $fn returns false to write nothing.
// Returns what $fn returned, or null when the store could not be locked or written (then nothing may be sent on the
// strength of it: a send that is not written down would go again on every run).
function ct1_edit(callable $fn){
  $lock = @fopen(DATA_DIR . '/.ct1.lock', 'c'); if (!$lock) return null;
  flock($lock, LOCK_EX);
  try {
    $s = ct1_read(); $init = ct1_init($s);
    $r = $fn($s);
    if ($r !== false || $init){
      $s['log'] = array_slice(array_values((array)$s['log']), -300);
      foreach ($s['jobs'] as $sl => $c){   // no empty lists left behind (they would read back as lists, not as sets of settings)
        if (!is_array($c)){ unset($s['jobs'][$sl]); continue; }
        unset($s['jobs'][$sl]['p']);   // the read-only view of the choices is never stored (they live in byph)
        foreach ((array)($c['byph'] ?? []) as $ph => $pc) if (!is_array($pc) || !$pc) unset($s['jobs'][$sl]['byph'][$ph]);
        if (isset($s['jobs'][$sl]['byph']) && !$s['jobs'][$sl]['byph']) unset($s['jobs'][$sl]['byph']);
        if (isset($s['jobs'][$sl]['q']) && !$s['jobs'][$sl]['q']) unset($s['jobs'][$sl]['q']);
      }
      if (!portal_write_json(ct1_file(), $s)) $r = null;
      else @file_put_contents(ct1_due_file(), (string)ct1_next_due($s), LOCK_EX);
    }
  } finally { flock($lock, LOCK_UN); fclose($lock); }
  return $r;
}
// The store, read-only (made once, the first time anything reads it)
function ct1_state(){
  $s = ct1_read();
  if (empty($s['init'])){ ct1_edit(function(&$s){ return true; }); $s = ct1_read(); }
  return $s;
}
// What one job is set to. A job the store has never heard of was made after CT1 came in: on.
// A client's choice (pace, Stopped) is kept by PHONE NUMBER (byph), never by Client 1 / Client 2: a new or swapped
// client starts afresh, and a number edited away and back (a typo fixed) gets its own choice back. With $job, 'p' is a
// read-only view of those choices by Client 1 / 2 for the numbers on the job now; it is never written back.
function ct1_job_cfg(array $s, $slug, $job = null){
  $c = $s['jobs'][(string)$slug] ?? null;
  $c = is_array($c) ? $c : ['on' => true];
  $c['on'] = !array_key_exists('on', $c) || !empty($c['on']);
  $c['q'] = is_array($c['q'] ?? null) ? $c['q'] : [];
  $by = is_array($c['byph'] ?? null) ? $c['byph'] : [];
  $c['p'] = [];
  if (is_array($job)) foreach (ct1_people($job) as $p) if ($p['phone'] !== '' && is_array($by[$p['phone']] ?? null)) $c['p'][(string)$p['n']] = $by[$p['phone']];
  return $c;
}
// change the stored choice for one phone on one job ($fn gets it by reference; [] when there is none)
function ct1_set_choice(array &$s, $slug, $phone, callable $fn){
  if ((string)$phone === '') return false;
  $pc = (array)($s['jobs'][$slug]['byph'][$phone] ?? []);
  $fn($pc);
  if (!is_array($s['jobs'][$slug] ?? null)) $s['jobs'][$slug] = ['on' => true];
  $s['jobs'][$slug]['byph'][$phone] = $pc;
  return true;
}
function ct1_job_on(array $s, $job){ return !empty($s['on']) && is_array($job) && empty($job['archived']) && ct1_job_cfg($s, $job['slug'] ?? '')['on']; }
function ct1_pace(array $cfg, $n){ $p = (string)($cfg['p'][(string)$n]['pace'] ?? 'now'); return in_array($p, ['now', 'day', 'off'], true) ? $p : 'now'; }
function ct1_pace_words($p){ return ['now' => 'Right away', 'day' => 'Once a day, at 5 pm', 'off' => 'No texts'][$p] ?? 'Right away'; }

// The clients of a job, each with the mobile number the text goes to ('' = none). Client 2 only with TC1. Two clients
// on one phone get one text: Client 2's number is left out when it is Client 1's.
function ct1_people($job){
  $out = [];
  if (function_exists('tc1_people')) foreach (tc1_people($job) as $p) $out[] = ['n' => (int)$p['n'], 'id' => (string)($p['id'] ?? ''), 'name' => (string)$p['name'], 'first' => (string)$p['first'], 'raw' => (string)$p['phone']];   // MC1: the id too
  else { $nm = trim((string)($job['client'] ?? '')); $out[] = ['n' => 1, 'name' => $nm, 'first' => (string)(preg_split('/\s+/', $nm)[0] ?? ''), 'raw' => trim((string)($job['client_phone'] ?? ''))]; }
  $seen = [];
  foreach ($out as &$p){ $p['phone'] = ms1_e164($p['raw']); if ($p['phone'] !== '' && isset($seen[$p['phone']])){ $p['same'] = $seen[$p['phone']]; $p['phone'] = ''; } elseif ($p['phone'] !== '') $seen[$p['phone']] = $p['n']; }
  unset($p);
  return $out;
}

// ---------------------------------------------------------------- time
function ct1_quiet($t){ $h = (int)date('G', $t); return $h >= CT1_QUIET_FROM || $h < CT1_QUIET_TO; }
// the first 5 pm at or after $t
function ct1_day_at($t){ $d = strtotime(date('Y-m-d', $t) . ' ' . CT1_DAY_HOUR . ':00:00'); return $d >= $t ? $d : strtotime('+1 day', $d); }
// when this waiting item may go to someone on this pace (0 = never)
// (Once a day: the 5 pm after it came in, whatever its quiet wait, so 5 pm stays one text. A failed send: not before
// its retry time, urgent too.)
function ct1_item_due(array $it, $pace){
  if ($pace === 'off') return 0;
  $next = (int)($it['next'] ?? 0);
  if (!empty($it['u'])) return max((int)$it['t'], $next);
  if ($pace === 'day') return max(ct1_day_at((int)$it['t']), $next);
  return max((int)($it['due'] ?? 0), $next);
}
function ct1_is_due(array $it, $pace, $now){
  $d = ct1_item_due($it, $pace); if (!$d || $d > $now) return false;
  return !empty($it['u']) || !ct1_quiet($now);
}
// the soonest moment anything is due (for the page fallback); far off when nothing waits
function ct1_next_due(array $s){
  $min = PHP_INT_MAX;
  if (!empty($s['on'])) foreach ((array)$s['jobs'] as $c){
    if (!is_array($c) || empty($c['q']) || (array_key_exists('on', $c) && empty($c['on']))) continue;
    foreach ((array)$c['q'] as $n => $items){
      $pace = ct1_pace($c, $n);
      foreach ((array)$items as $it){ if (!is_array($it)) continue; $d = ct1_item_due($it, $pace); if ($d) $min = min($min, $d); }
    }
  }
  return $min === PHP_INT_MAX ? 0 : $min;
}

// ---------------------------------------------------------------- events
// Puts an event in each client's waiting list. $o: wait (seconds), u (urgent), mi (message number)
function ct1_add($job, $kind, array $d = [], array $o = []){
  try {
    if (!ct1_on() || !is_array($job) || empty($job['slug'])) return 0;
    $slug = (string)$job['slug']; $people = ct1_people($job); $now = time(); $added = 0; $soon = false;
    // a short link for the text, made here in the office's own request as the Updates and Share tabs make it (links.json
    // only; the job file is not written). The 5-minute run never makes one: without it a text carries the long link.
    if (PHP_SAPI !== 'cli' && function_exists('ensure_job_links') && !ct1_has_code($slug) && array_filter(array_column($people, 'phone'))){ try { ensure_job_links($job); } catch (\Throwable $e){ } }
    ct1_edit(function(&$s) use ($job, $slug, $people, $kind, $d, $o, $now, &$added, &$soon){
      if (!ct1_job_on($s, $job)) return false;
      $c = ct1_job_cfg($s, $slug, $job);
      foreach ($people as $p){
        if ($p['phone'] === '') continue;
        if (function_exists('mc1_text_ok') && !mc1_text_ok($job, $p)) continue;   // MC1: ticked, or gets messages
        $n = (string)$p['n']; $pc = $c['p'][$n] ?? [];
        if (ct1_pace($c, $n) === 'off' || !empty($pc['stopped'])) continue;
        $it = ['id' => bin2hex(random_bytes(4)), 't' => $now, 'k' => (string)$kind, 'd' => $d, 'due' => $now + max(0, (int)($o['wait'] ?? 0))];
        if (!empty($o['u'])) $it['u'] = 1;
        if (isset($o['mi'])) $it['mi'] = (int)$o['mi'];
        $c['q'][$n][] = $it; $added++;
        if (ct1_is_due($it, ct1_pace($c, $n), $now)) $soon = true;
      }
      if (!$added) return false;
      $s['jobs'][$slug] = ct1_job_store($s, $slug, $c);
      return true;
    });
    if ($soon && PHP_SAPI !== 'cli') ct1_flush_later();
    return $added;
  } catch (\Throwable $e){ return 0; }
}
// what goes back into the store for a job: its settings and waiting lists, never the defaults made up for reading
function ct1_job_store(array $s, $slug, array $c){
  $old = is_array($s['jobs'][$slug] ?? null) ? $s['jobs'][$slug] : [];
  $old['on'] = !empty($c['on']);   // (the choices, byph, are changed only through ct1_set_choice)
  $q = []; foreach ((array)$c['q'] as $n => $items){ $items = array_values(array_filter((array)$items, 'is_array')); if ($items) $q[(string)$n] = $items; }
  if ($q) $old['q'] = $q; else unset($old['q']);
  return $old;
}
// Runs $fn at the very end of the request, after every other shutdown job (MS1's text to Winston first)
function ct1_last(callable $fn){ register_shutdown_function(function() use ($fn){ register_shutdown_function($fn); }); }
// After this page has answered: one flush, however many events the page made
function ct1_flush_later(){
  static $queued = false; if ($queued) return; $queued = true;
  ct1_last(function(){
    try {
      if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
      if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
      @ignore_user_abort(true);
      ct1_flush();
    } catch (\Throwable $e){ }
  });
}
function ct1_preview($text, $max){
  $t = trim(preg_replace('/\s+/u', ' ', (string)$text));
  return mb_strlen($t) > $max ? rtrim(mb_substr($t, 0, $max - 3)) . '...' : $t;
}
function ct1_me(){ $f = function_exists('user_first_name') ? trim((string)user_first_name()) : ''; return ($f === '' || $f === 'Owner') ? 'Winston' : $f; }

// admin.php msg_reply, right after the client was emailed. $urgent = the "Text now" box.
function ct1_office_wrote($job, $text, $urgent = false){
  if (!ct1_on() || !is_array($job)) return;
  ct1_add($job, 'msg', ['from' => ct1_me(), 'text' => ct1_preview($text, 90)], ['u' => (bool)$urgent, 'mi' => count((array)($job['messages'] ?? []))]);
}
// cx_sign.php cx4_release_notify: an agreement was released for the client to sign
function ct1_contract_released($job, $cid, $ver){
  if (!ct1_on() || !is_array($job)) return;
  $title = '';
  try { if (function_exists('cx4_find_item') && function_exists('cx4_title') && ($hit = cx4_find_item($job, $cid, $ver))) $title = (string)cx4_title($job['sections'][$hit[0]]['items'][$hit[1]]); } catch (\Throwable $e){ }
  ct1_add($job, 'sign', ['title' => ct1_preview($title !== '' ? $title : 'agreement', 48)]);
}
// lib.php portal_notify_client: the emails to the client that also make a text. A message from the office is left to
// ct1_office_wrote (it knows the Text now box); any email not listed here makes no text.
function ct1_email_event($job, $subject, $plainText, $o){
  try { ct1_email_event_do($job, $subject, $plainText, $o); } catch (\Throwable $e){ }   // never in the way of the email
}
function ct1_email_event_do($job, $subject, $plainText, $o){
  if (!ct1_on() || !is_array($job)) return;
  $s = (string)$subject; $rows = is_array($o['rows'] ?? null) ? $o['rows'] : [];
  if (preg_match('/^Checking in on your quote/', $s)) ct1_add($job, 'nudge');
  elseif (preg_match('/^Your approval is requested/', $s)) ct1_add($job, 'approve', ['label' => ct1_preview((string)($rows['Document'] ?? ''), 40)]);
  elseif (preg_match('/^Please sign: (.+)$/u', $s, $m)) ct1_add($job, 'sign', ['title' => ct1_preview($m[1], 48)]);
  elseif (preg_match('/^Your (roof )?quote is ready/', $s, $m)) ct1_add($job, 'quote', ['roof' => !empty($m[1])]);
  elseif (preg_match('/^A note from /', $s)) ct1_add($job, 'note', ['from' => ct1_me(), 'text' => ct1_preview($plainText, 70)]);
  elseif (preg_match('/^Payment received/', $s)) ct1_add($job, 'pay', ['amount' => ct1_preview((string)($rows['Amount'] ?? ''), 20)]);
}

// ---------------------------------------------------------------- looking for new photos, files and schedule dates
// What the client can see now: every file in a section open to them (not a contract, not one a client put there).
function ct1_seen_files($job){
  $out = []; $clients = [];
  foreach (ct1_people($job) as $p) if ($p['name'] !== '') $clients[mb_strtolower($p['name'])] = 1;
  $clients['client'] = 1;
  foreach ((array)($job['sections'] ?? []) as $sec){
    if (!is_array($sec)) continue;
    $vis = function_exists('wmsg_client_visible') ? wmsg_client_visible($sec) : (in_array((string)($sec['vis'] ?? 'all'), ['all', 'client', 'team'], true) && ($sec['shown'] ?? 'show') !== 'hide');
    if (!$vis) continue;
    foreach ((array)($sec['items'] ?? []) as $it){
      if (!is_array($it) || (string)($it['file'] ?? '') === '' || !empty($it['contract']) || !empty($it['quote_signed']) || !empty($it['cx'])) continue;   // agreements, their exhibits and a signed quote come with their own text (or are the client's own doing)
      if (isset($clients[mb_strtolower(trim((string)($it['by'] ?? '')))])) continue;
      $out[substr(sha1((string)$it['file']), 0, 12)] = (string)($it['type'] ?? 'pdf');
    }
  }
  return $out;
}
// The schedule as the client sees it: each task's dates
function ct1_seen_sched($job){
  $out = []; $seen = [];
  foreach (array_values((array)($job['schedule'] ?? [])) as $i => $r){
    if (!is_array($r)) continue;
    if (!empty($r['quiet'])) continue;   // API1: a row Claude added makes no text until Winston saves it himself
    // a task with no id yet (the portal gives one the first time a page needs it) is known by its title and which one of
    // that title it is, so deleting another task does not move it
    $id = (string)($r['id'] ?? ''); if ($id === ''){ $tk = mb_strtolower(trim((string)($r['title'] ?? ''))); $seen[$tk] = ($seen[$tk] ?? 0) + 1; $id = 't:' . $tk . ':' . $seen[$tk]; }
    $start = trim((string)($r['start'] ?? '')); $end = !empty($r['milestone']) ? '' : trim((string)($r['end'] ?? '')); $when = trim((string)($r['when'] ?? ''));
    if ($start === '' && $end === '' && $when === '') continue;   // an undated task is not a date the client counts on
    $out[$id] = ['d' => $start . '|' . $end . '|' . $when, 't' => ct1_preview((string)($r['title'] ?? ''), 32), 'w' => ct1_when_text($start, $end, $when), 'k' => mb_strtolower(trim((string)($r['title'] ?? '')))];
  }
  return $out;
}
function ct1_when_text($start, $end, $when){
  $f = function($d){ $t = strtotime((string)$d); return $t ? date('D, M j', $t) : ''; };
  $a = $f($start); $b = $f($end);
  if ($a !== '' && $b !== '' && $b !== $a) return $a . ' to ' . $b;
  if ($a !== '') return $a;
  return ct1_preview($when, 24);
}
// Every job switched on: compares what the client can see with the last look and makes the events. The first look at
// a job (or after it is switched back on) only takes note: nothing that was already there makes a text.
function ct1_scan($now = null){
  if (!ct1_on()) return;
  $lk = @fopen(DATA_DIR . '/.ct1-scan.lock', 'c'); if (!$lk) return;
  if (!flock($lk, LOCK_EX | LOCK_NB)){ fclose($lk); return; }   // another look is running (the timer and a page at once): it does the job
  try { ct1_scan_now($now === null ? time() : (int)$now); } finally { flock($lk, LOCK_UN); fclose($lk); }
}
function ct1_scan_now($now){
  $s = ct1_state(); if (empty($s['on'])) return;
  // no look for 6 hours (the timer stopped and nobody opened the portal, or CT1 was off): this look only takes note,
  // so a pile of old changes does not become texts now
  $fresh = empty($s['scan']) || $now - (int)$s['scan'] > 6 * 3600;
  $looks = []; clearstatcache();
  foreach ((array)jobs_index() as $slug){
    if (!is_string($slug) || !ct1_job_cfg($s, $slug)['on']) continue;
    $f = DATA_DIR . '/' . $slug . '/job.json'; $mt = (int)@filemtime($f);
    $snap = $s['jobs'][$slug]['snap'] ?? null;
    // the job has not changed since the last look (a change in the same second as that look is looked at again)
    if (is_array($snap) && (int)($snap['mt'] ?? -1) === $mt && $mt < (int)($snap['at'] ?? 0) - 1) continue;
    $at = time(); $job = load_job($slug); if (!$job) continue;
    if (!empty($job['archived'])){ if (empty($snap['arch']) || (int)($snap['mt'] ?? -1) !== $mt) $looks[$slug] = ['arch' => 1, 'mt' => $mt, 'at' => $at]; continue; }   // archived: keep only a marker (so it is not read again until it changes, and taking it out of the archive starts afresh)
    $looks[$slug] = ['job' => $job, 'mt' => $mt, 'at' => $at, 'files' => ct1_seen_files($job), 'sched' => ct1_seen_sched($job)];
  }
  ct1_edit(function(&$s) use ($looks, $now, $fresh){
    $s['scan'] = $now;
    foreach ($looks as $slug => $L){
      if (!empty($L['arch'])){ $j0 = is_array($s['jobs'][$slug] ?? null) ? $s['jobs'][$slug] : ['on' => true]; unset($j0['q']); $j0['snap'] = ['arch' => 1, 'mt' => $L['mt'], 'at' => $L['at']]; $s['jobs'][$slug] = $j0; continue; }
      $c = ct1_job_cfg($s, $slug, $L['job']); if (!$c['on']) continue;
      $snap = $s['jobs'][$slug]['snap'] ?? null;
      $new = ['mt' => $L['mt'], 'at' => $L['at'], 'files' => array_keys($L['files']), 'sched' => array_map(fn($r) => $r['d'], $L['sched'])];
      if (is_array($snap) && empty($snap['arch']) && !$fresh){   // (just out of the archive: take note only)
        $had = array_flip((array)($snap['files'] ?? [])); $cnt = ['img' => 0, 'video' => 0, 'file' => 0];
        foreach ($L['files'] as $k => $type) if (!isset($had[$k])) $cnt[$type === 'img' ? 'img' : ($type === 'video' ? 'video' : 'file')]++;
        if (array_sum($cnt)) ct1_merge($c, $L['job'], 'files', $cnt, $now + CT1_FILES_WAIT, $now);
        $was = (array)($snap['sched'] ?? []); $moved = [];
        $oldByTitle = []; foreach ($was as $k => $d) if (str_starts_with((string)$k, 't:') && preg_match('/^t:(.*):\d+$/s', (string)$k, $m)) $oldByTitle[$m[1]][] = $d;
        foreach ($L['sched'] as $id => $r){
          if (isset($was[$id])){ if ($was[$id] !== $r['d']) $moved[] = ['t' => $r['t'], 'w' => $r['w'], 'add' => 0]; continue; }
          if (in_array($r['d'], $oldByTitle[$r['k']] ?? [], true)) continue;   // the same task, now with its id: nothing moved
          $moved[] = ['t' => $r['t'], 'w' => $r['w'], 'add' => 1];
        }
        if ($moved) ct1_merge($c, $L['job'], 'sched', ['moved' => $moved], $now + CT1_SCHED_WAIT, $now);
      }
      $s['jobs'][$slug] = ct1_job_store($s, $slug, $c);
      $s['jobs'][$slug]['snap'] = $new;
    }
    return true;
  });
}
// adds to the one waiting item of this kind (and pushes its moment back), or makes it
function ct1_merge(array &$c, $job, $kind, array $d, $due, $now){
  foreach (ct1_people($job) as $p){
    if ($p['phone'] === '') continue;
    if (function_exists('mc1_text_ok') && !mc1_text_ok($job, $p)) continue;   // MC1: only clients who get messages
    $n = (string)$p['n'];
    if (ct1_pace($c, $n) === 'off' || !empty($c['p'][$n]['stopped'])) continue;
    $hit = false;
    foreach ((array)($c['q'][$n] ?? []) as $i => $it){
      if (!is_array($it) || ($it['k'] ?? '') !== $kind || !empty($it['c'])) continue;
      if ($kind === 'files') foreach (['img', 'video', 'file'] as $t) $c['q'][$n][$i]['d'][$t] = (int)($it['d'][$t] ?? 0) + (int)($d[$t] ?? 0);
      else { $byT = []; foreach (array_merge((array)($it['d']['moved'] ?? []), $d['moved']) as $m) $byT[$m['t']] = $m; $c['q'][$n][$i]['d']['moved'] = array_slice(array_values($byT), -12); }
      $c['q'][$n][$i]['due'] = $due; $hit = true; break;
    }
    if (!$hit) $c['q'][$n][] = ['id' => bin2hex(random_bytes(4)), 't' => $now, 'k' => $kind, 'd' => $d, 'due' => $due];
  }
}

// ---------------------------------------------------------------- the words
function ct1_gsm($s){   // the plain characters a text is cheapest in (one curly quote or accented letter makes a text cost up to three times more)
  $s = strtr((string)$s, ["\u{2018}" => "'", "\u{2019}" => "'", "\u{201C}" => '"', "\u{201D}" => '"', "\u{2013}" => '-', "\u{2014}" => '-', "\u{2026}" => '...', "\u{00A0}" => ' ']);
  return strtr($s, ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ç' => 'c', 'ê' => 'e', 'ë' => 'e', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'û' => 'u', 'Á' => 'A', 'Â' => 'A', 'Ã' => 'A', 'Ê' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ô' => 'O', 'Õ' => 'O', 'Ú' => 'U', 'À' => 'A', 'È' => 'E', 'Ì' => 'I', 'Ò' => 'O', 'Ù' => 'U', 'Ë' => 'E', 'Ï' => 'I', 'Î' => 'I', 'Û' => 'U', 'Œ' => 'OE', 'œ' => 'oe', 'Ÿ' => 'Y', 'ÿ' => 'y']);   // letters GSM lacks (é, è, ñ, ü and the like are in GSM and stay)
}
function ct1_files_words(array $d, $inList = false){
  $p = [];
  foreach (['img' => ['photo', 'photos'], 'video' => ['video', 'videos'], 'file' => ['file', 'files']] as $k => $w){ $n = (int)($d[$k] ?? 0); if ($n) $p[] = $n . ' new ' . $w[$n === 1 ? 0 : 1]; }
  if ($inList) return implode(', ', $p);   // inside a longer list: commas only
  if (count($p) > 1){ $last = array_pop($p); return implode(', ', $p) . ' and ' . $last; }   // "12 new photos, 1 new video and 2 new files"
  return implode('', $p);
}
// one phrase per kind, for a text that carries several things; the kinds merged first
function ct1_parts(array $items){
  $by = [];
  foreach ($items as $it) $by[$it['k']][] = $it;
  $out = [];
  foreach (['msg', 'sign', 'approve', 'quote', 'nudge', 'note', 'pay', 'files', 'sched'] as $k){
    if (empty($by[$k])) continue; $L = $by[$k]; $d = $L[0]['d'] ?? [];
    switch ($k){
      case 'msg': $out[$k] = count($L) === 1 ? 'a message from ' . ($d['from'] ?? 'us') : count($L) . ' messages from us'; break;
      case 'sign': $out[$k] = count($L) === 1 ? 'your ' . ($d['title'] ?? 'agreement') . ' to sign' : count($L) . ' agreements to sign'; break;
      case 'approve': $out[$k] = count($L) === 1 && ($d['label'] ?? '') !== '' ? $d['label'] . ' to OK' : (count($L) === 1 ? 'a document to OK' : count($L) . ' documents to OK'); break;
      case 'quote': $out[$k] = 'your ' . (!empty($d['roof']) ? 'roof ' : '') . 'quote'; break;
      case 'nudge': if (empty($by['quote'])) $out[$k] = 'a reminder about your quote'; break;
      case 'note': $out[$k] = 'a note from ' . ($d['from'] ?? 'us'); break;
      case 'pay': $out[$k] = count($L) === 1 && ($d['amount'] ?? '') !== '' ? 'your payment of ' . $d['amount'] . ' received' : 'your payments received'; break;
      case 'files': $t = ['img' => 0, 'video' => 0, 'file' => 0]; foreach ($L as $it) foreach ($t as $x => $v) $t[$x] += (int)($it['d'][$x] ?? 0); $w = ct1_files_words($t, count($by) > 1); if ($w !== '') $out[$k] = $w; break;
      case 'sched': $m = []; foreach ($L as $it) foreach ((array)($it['d']['moved'] ?? []) as $x) $m[$x['t']] = $x;
        $out[$k] = count($m) === 1 ? (reset($m)['add'] ? reset($m)['t'] . ' on the schedule for ' . reset($m)['w'] : reset($m)['t'] . ' now ' . reset($m)['w']) : count($m) . ' schedule changes'; break;
    }
  }
  return $out;
}
// The whole text. $first: the person's first name; $welcome: first text to this number; $digest: the 5 pm one
function ct1_compose($job, $first, array $items, $welcome, $digest, $link){
  $brand = (string)(job_brand($job)['name'] ?? 'Wallaby');
  $hi = $welcome ? 'Hi' . ($first !== '' ? ' ' . $first : '') . ", it's Winston. We'll text you when there's news on your project page. You can change how often there. Reply STOP to stop. " : '';
  if ($welcome) foreach ($items as $i => $it) if (in_array($it['k'] ?? '', ['msg', 'note'], true) && isset($it['d']['text'])) $items[$i]['d']['text'] = ct1_preview($it['d']['text'], ($it['k'] === 'note' ? 48 : 64));   // first text: a shorter quote, so it stays two segments
  $parts = ct1_parts($items);
  $kinds = array_values(array_unique(array_column($items, 'k')));
  if ($kinds === ['quote', 'nudge'] || $kinds === ['nudge', 'quote']) $kinds = ['quote'];
  $body = '';
  if (count($kinds) === 1){
    $k = $kinds[0]; $one = count($items) === 1; $d = $items[0]['d'] ?? [];
    switch ($k){
      case 'msg': $body = $one ? 'New message from ' . ($d['from'] ?? 'us') . ': "' . ($d['text'] ?? '') . '" Reply here:' : count($items) . ' new messages from us. Reply here:'; break;
      case 'note': $body = $one ? 'New note from ' . ($d['from'] ?? 'us') . ' on your project page: "' . ($d['text'] ?? '') . '" See it:' : 'New notes from us on your project page. See them:'; break;
      case 'sign': $body = $one ? 'Your ' . ($d['title'] ?? 'agreement') . ' is ready to sign. Sign here:' : count($items) . ' agreements are ready to sign. Sign here:'; break;
      case 'approve': $body = $one ? 'Please look over and OK ' . ((($d['label'] ?? '') !== '') ? $d['label'] : 'a document') . ':' : count($items) . ' documents need your OK:'; break;
      case 'quote': $body = 'Your ' . (!empty($d['roof']) ? 'roof ' : '') . 'quote is ready. See it here:'; break;
      case 'nudge': $body = 'Just checking in. Your quote is waiting on your project page:'; break;
      case 'pay': $body = $one ? 'We got your payment' . ((($d['amount'] ?? '') !== '') ? ' of ' . $d['amount'] : '') . '. Thank you! See it here:' : 'We got your payments. Thank you! See them here:'; break;
      case 'files': $w = (string)($parts['files'] ?? 'new files'); $body = ucfirst($w) . ' on your project page. See ' . (preg_match('/^1 new \w+$/', $w) ? 'it' : 'them') . ':'; break;
      case 'sched': $body = 'Schedule update: ' . ($parts['sched'] ?? 'dates changed') . '. See it:'; break;
    }
  }
  if ($body === '') $body = ($digest ? 'Today on your project: ' : 'New on your project page: ') . implode(', ', $parts) . '. See it all:';
  return ct1_gsm($brand . ': ' . $hi . $body . ' ' . $link);
}
function ct1_has_code($slug){ if (!function_exists('links_all')) return false; foreach ((array)links_all() as $t) if (is_array($t) && ($t['slug'] ?? '') === $slug && ($t['aud'] ?? '') === 'client' && empty($t['member'])) return true; return false; }
// The client's own short link (the one their emails carry), else the long one
function ct1_link($job){
  $slug = (string)($job['slug'] ?? '');
  if (function_exists('links_all') && function_exists('short_url')){
    foreach ((array)links_all() as $code => $t) if (is_array($t) && ($t['slug'] ?? '') === $slug && ($t['aud'] ?? '') === 'client' && empty($t['member'])) return short_url($code);
  }   // no short link yet: the long one (links.json is never written from here)
  return rtrim((string)PORTAL_BASE_URL, '/') . '/' . $slug . '?k=' . rawurlencode((string)($job['clientkey'] ?? ''));
}
// A refusal that means the phone said STOP (Quo's wording is not documented: any of these words)
function ct1_is_stop($why){ return (bool)(preg_match('/\bopt(?:ed)?[\s-]?out\b|unsubscri/i', (string)$why) || preg_match('/\bSTOP\b/', (string)$why)); }

// ---------------------------------------------------------------- sending
// Sends whatever is due. Three steps so no lock is held while Quo answers: claim (locked), send, write down (locked).
// Returns how many texts went.
function ct1_flush($now = null){
  if (!ct1_on()) return 0;
  [$ready] = ct1_ready();
  $now = $now === null ? time() : (int)$now; $plan = [];
  $claim = bin2hex(random_bytes(4));
  $saved = ct1_edit(function(&$s) use ($now, $claim, $ready, &$plan){
    $hour = 0; $lastTo = [];
    foreach ((array)$s['log'] as $r){ if (!is_array($r) || empty($r['tried']) || (int)($r['t'] ?? 0) > $now) continue; if ((int)($r['t'] ?? 0) > $now - 3600) $hour++; $lastTo[(string)($r['to'] ?? '')] = max((int)($lastTo[(string)($r['to'] ?? '')] ?? 0), (int)($r['t'] ?? 0)); }
    $changed = false;
    foreach ((array)$s['jobs'] as $slug => $raw){
      if (!is_array($raw) || empty($raw['q'])) continue;
      $job = load_job((string)$slug);
      $c = ct1_job_cfg($s, $slug, $job ?: null);
      if (empty($s['on']) || !$c['on'] || !$job || !empty($job['archived'])){ $c['q'] = []; $s['jobs'][$slug] = ct1_job_store($s, $slug, $c); $changed = true; continue; }   // switched off: what waited goes
      $people = []; foreach (ct1_people($job) as $p) $people[(string)$p['n']] = $p;
      foreach ($c['q'] as $n => $items){
        $p = $people[(string)$n] ?? null; $pace = ct1_pace($c, $n);
        if (!$p || $p['phone'] === '' || $pace === 'off' || !empty($c['p'][$n]['stopped'])){ $c['q'][$n] = []; $changed = true; continue; }   // nobody to text: drop
        $due = []; $urgent = false;
        foreach ($items as $i => $it){
          if (!is_array($it)) continue;
          if (!empty($it['c']) && (int)($it['ct'] ?? 0) > $now - CT1_STALE) continue;   // being sent by another run
          $age = $now - (int)($it['t'] ?? 0); if ($age > 36 * 3600 || (!empty($it['u']) && $age > 6 * 3600)) continue;   // old news: dropped below
          if (ct1_is_due($it, $pace, $now)){ $due[$i] = $it; if (!empty($it['u'])) $urgent = true; }
        }
        if (!$due || !$ready) continue;   // without a key: waits (and is dropped after a day, below)
        if (!$urgent && (int)($lastTo[$p['phone']] ?? 0) > $now - CT1_PERSON_GAP) continue;
        if ($hour >= CT1_PER_HOUR || count($plan) >= CT1_PER_RUN) continue;
        foreach ($due as $i => $it){ $c['q'][$n][$i]['c'] = $claim; $c['q'][$n][$i]['ct'] = $now; }
        $welcome = empty($s['hi'][$p['phone']]);   // the first text this number has ever had from the portal
        $digest = $pace === 'day' && !$urgent && (int)date('G', $now) >= CT1_DAY_HOUR;
        $plan[] = ['slug' => (string)$slug, 'n' => (string)$n, 'to' => $p['phone'], 'ids' => array_column($due, 'id'), 'kinds' => array_values(array_unique(array_column($due, 'k'))),
          'mi' => array_values(array_filter(array_map(fn($x) => (int)($x['mi'] ?? 0), $due))), 'u' => $urgent ? 1 : 0,
          'text' => ct1_compose($job, $p['first'], array_values($due), $welcome, $digest, ct1_link($job))];
        $hour++; $lastTo[$p['phone']] = $now; $changed = true;
      }
      // old news goes: anything waiting over a day without a key, anything over 36 hours (CT1 or MS1 was off for days),
      // an urgent one over 6 hours (once a day still fits inside 36 hours)
      foreach ($c['q'] as $n => $items) foreach ($items as $i => $it){
        if (!is_array($it) || !empty($it['c'])) continue;
        $age = $now - (int)$it['t'];
        if ((!$ready && $age > 86400) || $age > 36 * 3600 || (!empty($it['u']) && $age > 6 * 3600)){ unset($c['q'][$n][$i]); $changed = true; }
      }
      $s['jobs'][$slug] = ct1_job_store($s, $slug, $c);
    }
    return $changed ? true : false;
  });
  if ($saved !== true) return 0;   // the claims are not written down: send nothing (it would go again on every run)
  $sent = 0;
  foreach ($plan as $P){
    // still ours? (a run that took very long could have been overtaken) and say so again, just before the call
    $mine = ct1_edit(function(&$s) use ($P, $claim){
      $hit = 0;
      foreach ((array)($s['jobs'][$P['slug']]['q'][$P['n']] ?? []) as $i => $it) if (is_array($it) && ($it['c'] ?? '') === $claim && in_array($it['id'] ?? '', $P['ids'], true)){ $s['jobs'][$P['slug']]['q'][$P['n']][$i]['ct'] = time(); $hit++; }
      return $hit === count($P['ids']) ? true : false;
    });
    if ($mine !== true) continue;
    [$ok, $said] = ms1_send($P['to'], $P['text']);
    if ($ok) $sent++;
    ct1_edit(function(&$s) use ($P, $ok, $said, $claim, $now){
      $slug = $P['slug']; $n = $P['n']; $c = ct1_job_cfg($s, $slug);
      $stop = !$ok && ct1_is_stop($said);
      foreach ((array)($c['q'][$n] ?? []) as $i => $it){
        if (!is_array($it) || ($it['c'] ?? '') !== $claim || !in_array($it['id'] ?? '', $P['ids'], true)) continue;
        if ($ok || $stop){ unset($c['q'][$n][$i]); continue; }
        $tries = (int)($it['tries'] ?? 0) + 1;
        unset($it['c'], $it['ct']);
        if ($tries >= CT1_TRIES){ unset($c['q'][$n][$i]); continue; }
        $it['tries'] = $tries; $it['next'] = $now + CT1_RETRY; $c['q'][$n][$i] = $it;
      }
      if ($ok) $s['hi'][$P['to']] = $now;
      if ($stop) $c['q'][$n] = [];
      $s['jobs'][$slug] = ct1_job_store($s, $slug, $c);
      if ($stop) ct1_set_choice($s, $slug, $P['to'], function(&$pc) use ($now){ $pc['stopped'] = $now; });
      if (function_exists('mc1_text_record')) mc1_text_record($slug, (array)$P['mi'], (string)$P['to'], $ok);   // MC1.2: kept per message, past this 300-row log (MC1 jobs only)
      $s['log'][] = ['t' => $now, 'slug' => $slug, 'n' => (int)$n, 'to' => $P['to'], 'tried' => 1, 'ok' => $ok ? 1 : 0, 'why' => $ok ? 'sent' : mb_substr((string)$said, 0, 160),
        'k' => $P['kinds'], 'mi' => $P['mi'], 'u' => $P['u'], 'len' => mb_strlen($P['text'])];
      return true;
    });
  }
  return $sent;
}
// MS1's "ready", minus its own on/off switch (that switch is for Winston's texts, not the clients')
function ct1_ready(){
  if (function_exists('ms1_key') && ms1_key() === '') return [false, 'No Quo API key has been added yet (Messages page, Text alerts).'];
  if (!function_exists('curl_init')) return [false, 'This server cannot make the call to Quo (no curl).'];
  return [true, ''];
}
// The timer's run (ct1_run.php), and the page fallback's
function ct1_run($now = null){
  if (!ct1_on()) return 0;
  ct1_scan($now);
  return ct1_flush($now);
}
// Page fallback: at most every 2 minutes, and only when something is due or the timer has not looked for 15 minutes
function ct1_tick(){
  try {
    if (!ct1_on() || PHP_SAPI === 'cli' || !is_dir(DATA_DIR)) return;
    $st = DATA_DIR . '/.ct1-tick'; $now = time();
    if ($now - (int)@filemtime($st) < CT1_TICK) return;
    @touch($st);   // looked: the next look is at least 2 minutes off, whatever this one finds
    $due = (int)@file_get_contents(ct1_due_file());
    $scan = is_file(ct1_file()) ? (int)(ct1_read()['scan'] ?? 0) : 0;
    if (!(($due && $due <= $now) || $now - $scan > 900)) return;
    ct1_last(function(){
      try {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
        @ignore_user_abort(true);
        ct1_run();
      } catch (\Throwable $e){ }
    });
  } catch (\Throwable $e){ }
}

// ---------------------------------------------------------------- the client's card (their page, and the preview)
// $mode 'client' | 'preview'; $k the client key on the client's page
function ct1_client_card($job, $mode, $k){
  if (!ct1_on() || !is_array($job)) return '';
  $s = ct1_state(); $slug = (string)($job['slug'] ?? ''); $c = ct1_job_cfg($s, $slug, $job); $pv = $mode === 'preview';
  $css = '<link rel="stylesheet" href="ct1.css?v=' . (int)(@filemtime(__DIR__ . '/ct1.css') ?: 1) . '">';
  if (!ct1_job_on($s, $job)) return $pv ? $css . '<section class="ct1-card ct1-pv" id="ct1"><h2>Text alerts</h2><p class="ct1-note">Texts are off for this job, so the client does not see this card. Switch them on from the job Overview, under the conversation.</p></section>' : '';
  $people = ct1_people($job);
  if (!$pv){
    $me = function_exists('tc1_viewer') ? tc1_viewer($job) : null;
    if ($me) $people = array_values(array_filter($people, fn($p) => $p['n'] === (int)$me['n']));
    elseif (function_exists('tc1_has2') && tc1_has2($job)){
      $u = function_exists('current_user') ? current_user() : null;
      if ($u && !in_array((string)($u['role'] ?? ''), ['owner', 'staff', 'sales'], true) && empty($u['passcode'])) $people = [];   // someone else's login on this page: nothing to set
    }
  }
  $people = array_values(array_filter($people, fn($p) => empty($p['same'])));
  if (!$pv && function_exists('mc1_text_off')) $people = array_values(array_filter($people, fn($p) => !mc1_text_off($job, $p)));   // MC1.1: a client set not to get messages has nothing to choose here
  if (!$people) return '';
  $saved = isset($_GET['texts']) ? (string)$_GET['texts'] : '';
  $many = count($people) > 1;
  $h = '<section class="ct1-card' . ($pv ? ' ct1-pv' : '') . '" id="ct1" aria-labelledby="ct1-h">' . '<h2 id="ct1-h">Text alerts</h2>';
  if ($saved === '1') $h .= '<p class="ct1-ok" role="status">Saved.</p>';
  elseif ($saved === '0') $h .= '<p class="ct1-bad" role="alert">That did not save. Please try again, or call Winston.</p>';
  foreach ($people as $p){
    $n = (string)$p['n']; $pace = ct1_pace($c, $n); $pc = $c['p'][$n] ?? [];
    $who = $many ? '<h3>' . ct1_h($p['name'] !== '' ? $p['name'] : 'Client ' . $n) . '</h3>' : '';
    if ($pv && function_exists('mc1_text_off') && mc1_text_off($job, $p)){ $h .= '<div class="ct1-person">' . $who . '<p class="ct1-note">' . ct1_h(($p['name'] !== '' ? $p['name'] : 'This client') . ' is set not to get messages on Job details, so no email or text goes unless you tick them on a message.') . '</p></div>'; continue; }   // MC1.1
    if ($p['phone'] === ''){ $h .= '<div class="ct1-person">' . $who . '<p class="ct1-note">There is no mobile number for ' . ($many || $pv ? 'this client' : 'you') . ' on this project, so no texts go. ' . ($pv ? 'Add it on Job details.' : 'Call Winston to add one.') . '</p></div>'; continue; }
    if (!empty($pc['stopped'])){ $h .= '<div class="ct1-person">' . $who . '<p class="ct1-note">Texts to ' . ct1_h(ms1_nice($p['phone'])) . ' are paused: our texts to ' . ($pv ? 'this phone' : 'you') . ' were refused, most likely after a STOP reply. To get them again, text START to ' . ct1_h(ms1_nice(ms1_from())) . ' and let Winston know.</p></div>'; continue; }
    $id = 'ct1-' . $n . '-' . substr(sha1($slug), 0, 6);
    $h .= '<form class="ct1-person" method="post" action="ct1.php">' . $who
      . '<input type="hidden" name="act" value="pace"><input type="hidden" name="csrf" value="' . ct1_h(csrf_token()) . '"><input type="hidden" name="j" value="' . ct1_h($slug) . '">'
      . '<input type="hidden" name="k" value="' . ct1_h($k) . '"><input type="hidden" name="n" value="' . ct1_h($n) . '"><input type="hidden" name="back" value="' . ($pv ? 'preview' : 'client') . '">'
      . '<fieldset><legend>How often should we text ' . ct1_h(ms1_nice($p['phone'])) . '?</legend>';
    foreach (['now' => ['Right away', 'A text each time something new shows up'], 'day' => ['Once a day', 'One text at 5 pm with everything new that day'], 'off' => ['No texts', 'Email only']] as $v => $w){
      $h .= '<label class="ct1-opt' . ($pace === $v ? ' ct1-sel' : '') . '"><input type="radio" name="pace" value="' . $v . '"' . ($pace === $v ? ' checked' : '') . '><span><b>' . $w[0] . '</b><small>' . $w[1] . '</small></span></label>';
    }
    $h .= '</fieldset><div class="ct1-row"><button type="submit" class="ct1-btn">Save</button></div></form>';
  }
  $h .= '<p class="ct1-foot">Emails keep coming either way. We don\'t text between 8 pm and 8 am unless it\'s urgent.</p></section>';
  return $css . $h;
}

// ---------------------------------------------------------------- the office: under the conversation on the Overview
function ct1_office_box($job){
  if (!ct1_on() || !is_array($job)) return '';
  $s = ct1_state(); $slug = (string)($job['slug'] ?? ''); $c = ct1_job_cfg($s, $slug, $job); $on = $c['on'];
  [$ready, $why] = ct1_ready();
  $h = '<link rel="stylesheet" href="ct1.css?v=' . (int)(@filemtime(__DIR__ . '/ct1.css') ?: 1) . '"><div class="ct1-ob" id="ct1">'
    . '<form method="post" action="ct1.php" class="ct1-obh"><input type="hidden" name="act" value="job"><input type="hidden" name="csrf" value="' . ct1_h(csrf_token()) . '">'
    . '<input type="hidden" name="j" value="' . ct1_h($slug) . '"><input type="hidden" name="on" value="' . ($on ? '0' : '1') . '">'
    . '<strong>Texts to the client</strong><button type="submit" class="ct1-sw' . ($on ? ' on' : '') . '" role="switch" aria-checked="' . ($on ? 'true' : 'false') . '" aria-label="Text the clients about this job"><span></span></button><span class="ct1-state">' . ($on ? 'On' : 'Off') . '</span></form>';
  if (isset($_GET['ct1']) && $_GET['ct1'] === '0') $h .= '<p class="ct1-warn" role="alert">That did not save (the server could not write data/ct1.json). Tell Web Developer.</p>';
  if (empty($s['on'])) $h .= '<p class="ct1-warn">Texts to clients are switched off for every job (Messages page, Texts to clients).</p>';
  elseif (!$ready && $on) $h .= '<p class="ct1-warn">' . ct1_h($why) . '</p>';
  if (!empty($job['archived']) && $on) $h .= '<p class="ct1-warn">This job is archived, so no texts go.</p>';
  if ($on){
    $h .= '<ul class="ct1-people">';
    foreach (ct1_people($job) as $p){
      $n = (string)$p['n']; $pc = $c['p'][$n] ?? []; $nm = $p['name'] !== '' ? $p['name'] : 'Client ' . $n;
      if (!empty($p['same'])){ $h .= '<li><span class="ct1-dot off"></span><span class="ct1-txt">' . ct1_h($nm) . ' · same phone as ' . ct1_h(($p['same'] === 1 ? 'Client 1' : 'Client 2')) . ', one text for both</span></li>'; continue; }
      if ($p['phone'] === ''){ $h .= '<li><span class="ct1-dot off"></span><span class="ct1-txt">' . ct1_h($nm) . ' · no mobile number on <a href="admin.php?job=' . rawurlencode($slug) . '&amp;tab=setup">Job details</a></span></li>'; continue; }
      if (function_exists('mc1_text_off') && mc1_text_off($job, $p)){ $h .= '<li><span class="ct1-dot off"></span><span class="ct1-txt">' . ct1_h($nm) . ' · ' . ct1_h(ms1_nice($p['phone'])) . ' · No email or texts unless you tick them (<a href="admin.php?job=' . rawurlencode($slug) . '&amp;tab=setup">Job details</a>)</span></li>'; continue; }   // MC1.1: one switch for email and text
      if (!empty($pc['stopped'])){
        $h .= '<li><span class="ct1-dot bad"></span><span class="ct1-txt">' . ct1_h($nm) . ' · ' . ct1_h(ms1_nice($p['phone'])) . ' · <b>Stopped by text</b> (Quo refused it on ' . ct1_h(date('M j', (int)$pc['stopped'])) . ', most likely a STOP reply)'
          . ' <form method="post" action="ct1.php" class="ct1-inline"><input type="hidden" name="act" value="retry"><input type="hidden" name="csrf" value="' . ct1_h(csrf_token()) . '"><input type="hidden" name="j" value="' . ct1_h($slug) . '"><input type="hidden" name="n" value="' . ct1_h($n) . '"><button type="submit" class="ct1-link">They texted START: try again</button></form></span></li>';
        continue;
      }
      $pace = ct1_pace($c, $n); $wait = count((array)($c['q'][$n] ?? []));
      $h .= '<li><span class="ct1-dot' . ($pace === 'off' ? ' off' : '') . '"></span><span class="ct1-txt">' . ct1_h($nm) . ' · ' . ct1_h(ms1_nice($p['phone'])) . ' · ' . ct1_h(ct1_pace_words($pace)) . (isset($pc['by']) && $pc['by'] === 'client' ? ' (their choice)' : '')
        . ($wait ? ' · ' . $wait . ' update' . ($wait === 1 ? '' : 's') . ' waiting' : '') . '</span></li>';
    }
    $h .= '</ul>';
    $last = null; foreach (array_reverse((array)$s['log']) as $r) if (is_array($r) && ($r['slug'] ?? '') === $slug){ $last = $r; break; }
    if ($last) $h .= '<p class="ct1-last">Last text: ' . ct1_h(function_exists('ms1_when') ? ms1_when(date('M j, Y g:i A', (int)$last['t'])) : date('M j g:i a', (int)$last['t'])) . ' · ' . (!empty($last['ok']) ? 'sent' : '<b class="ct1-bad">not sent: ' . ct1_h($last['why'] ?? '') . '</b>') . '</p>';
    $h .= '<p class="ct1-help">They change how often on their page: Right away, Once a day at 5 pm, or No texts.</p>';
  } else {
    $h .= '<p class="ct1-help">Switch on to text the clients when you write, when something needs their OK, and when new photos or schedule dates go up.</p>';
  }
  return $h . '</div>';
}
// the "Text now" box under the reply (only when this job texts its clients)
function ct1_now_box($job){
  if (!ct1_on() || !is_array($job)) return '';
  $s = ct1_state(); if (!ct1_job_on($s, $job)) return '';
  $any = false; foreach (ct1_people($job) as $p) if ($p['phone'] !== '') $any = true;
  if (!$any) return '';
  $id = 'ct1-now-' . substr(sha1((string)$job['slug']), 0, 6);
  return '<label class="ct1-now" for="' . $id . '" title="Goes right away to every client who gets texts, even once-a-day ones, at any hour"><input type="checkbox" id="' . $id . '" name="ct1_now" value="1"> Urgent: text it now</label>';
}
// after "Emailed, opened ..." on a message you sent: what happened to its text
function ct1_msg_meta($job, $i){
  if (!ct1_on() || !is_array($job)) return '';
  static $S = null; if ($S === null) $S = ct1_read();   // read once per page, however many messages
  $s = $S; $slug = (string)($job['slug'] ?? ''); $mi = (int)$i + 1;
  foreach (array_reverse((array)$s['log']) as $r) if (is_array($r) && ($r['slug'] ?? '') === $slug && in_array($mi, (array)($r['mi'] ?? []), true) && !empty($r['ok'])) return ' · Texted';
  $c = ct1_job_cfg($s, $slug, $job); $pace = '';
  foreach ((array)($c['q'] ?? []) as $n => $items) foreach ((array)$items as $it) if (is_array($it) && (int)($it['mi'] ?? 0) === $mi) $pace = (ct1_pace($c, $n) === 'day' && empty($it['u'])) ? 'Text goes at 5 pm' : 'Text waiting';
  return $pace !== '' ? ' · ' . $pace : '';
}

// ---------------------------------------------------------------- the Messages page (owner)
function ct1_messages_section($isOwner){
  if (!$isOwner || !ct1_on()) return '';
  $s = ct1_state(); [$ready, $why] = ct1_ready();
  $nOn = 0; foreach ((array)jobs_index() as $slug) if (is_string($slug) && ct1_job_cfg($s, $slug)['on']) $nOn++;
  $note = isset($_GET['ct1']) ? ($_GET['ct1'] === '0' ? 'That did not save (the server could not write data/ct1.json). Tell Web Developer.' : 'Saved.') : '';
  $h = '<details class="ms1-alert" id="ct1-set"' . ($note !== '' || !$ready ? ' open' : '') . '><summary><strong>Texts to clients</strong> <span class="' . (!empty($s['on']) && $ready ? 'ms1-okline' : 'ms1-warn') . '">'
    . (empty($s['on']) ? 'Off for every job.' : ($ready ? 'On. ' . $nOn . ' job' . ($nOn === 1 ? '' : 's') . ' text their clients.' : 'Not sending yet. ' . ct1_h($why))) . '</span></summary>';
  if ($note !== '') $h .= '<p class="ms1-flash" role="status">' . ct1_h($note) . '</p>';
  $h .= '<form method="post" action="ct1.php" class="ms1-set"><input type="hidden" name="csrf" value="' . ct1_h(csrf_token()) . '"><input type="hidden" name="act" value="master">'
    . '<label class="ms1-check"><input type="checkbox" name="on" value="1"' . (!empty($s['on']) ? ' checked' : '') . '> Text clients about their jobs</label>'
    . '<p class="ms1-help">Each job also has its own switch, on the job Overview under the conversation. Texts come from ' . ct1_h(ms1_nice(ms1_from())) . ' with the same Quo key as above. Nothing goes 8 pm to 8 am; "Once a day" clients get theirs at 5 pm. Off here: nothing goes to any client, and what was waiting is dropped.</p>'
    . '<div class="ms1-row"><button type="submit" class="ms1-send">Save</button></div></form>';
  $log = array_slice(array_reverse(array_filter((array)$s['log'], 'is_array')), 0, 8);
  if ($log){
    $h .= '<div class="ms1-log"><h3>Last texts to clients</h3>';
    foreach ($log as $r){
      $j = load_job((string)($r['slug'] ?? '')); $nm = $j ? (string)($j['name'] ?? $r['slug']) : (string)($r['slug'] ?? '');
      $h .= '<div><span>' . ct1_h(function_exists('ms1_when') ? ms1_when(date('M j, Y g:i A', (int)($r['t'] ?? 0))) : '') . '</span><span>' . ct1_h($nm) . ' · Client ' . (int)($r['n'] ?? 1) . '</span><span class="' . (!empty($r['ok']) ? '' : 'ms1-warn') . '">' . (!empty($r['ok']) ? 'Sent' : 'Not sent: ' . ct1_h($r['why'] ?? '')) . '</span></div>';
    }
    $h .= '</div>';
  }
  return $h . '</details>';
}

if (PHP_SAPI !== 'cli' && ct1_on()) ct1_tick();
