<?php
// sv_lib.php - Pack SV1 (2026-10-07): site visits booked from a bid request.
//
// Winston, 7 Oct: "I had a person bidding out right now and they gave a time ... I can't see who it is. It would be
// great to get a notification that somebody filled this out, by email for the time being. It needs to integrate with
// my iCalendar so the times blocked out for meeting people on site show on my calendar. It should also appear on my
// Today things to do, so I know somebody has booked."
//
// What this file does, and nothing else:
//   1. Watches the bid requests for site-visit bookings (new, moved, cancelled). It does not change a single bid file:
//      it only READS them, through sv_requests() at the bottom (the one place that knows how bids are stored).
//   2. The moment a sub books (moves, cancels), the owner logins get an email with the visit as a calendar invite.
//   3. Puts it on Today: "<Company> booked a site visit: Thu Oct 8 at 2 pm" (today) and "Site visit 2 pm: meet
//      <Company>" (on the day). These are ordinary to-dos (todos_lib.php), so the morning email lists them too.
//   4. A private calendar feed (sv_cal.php?k=<key>) for Apple Calendar / Google Calendar: every booked visit, plus the
//      times still held open for visits. Subscribe once, it keeps itself up to date.
//
// When it runs: lib.php loads todos_lib.php on every portal page, and todos_lib.php loads this file. It registers one
// shutdown function that compares the bid files' size and time with the last run (a few stat() calls) and only does
// work when a bid file changed. So the sub's own "Book this time" request is the one that sends the email, after the
// sub's page has gone out. Today, the bid pages and the feed also call sv_sync() directly.
//
// Its own records: data/sitevisits.json (under the data/ deny rule, inside the nightly records backup).
// The feed key: wallaby-secure/sitevisit-cal-key.php (outside every website). A wrong key gets a 404.
// Switch off: define('PORTAL_SITEVISITS_OFF', true) in config.php. Nothing is sent, the feed answers 404.

if (defined('SV_LIB')) return;
define('SV_LIB', true);
const SV_VERSION = '1.0';
const SV_TZ = 'America/Chicago';
const SV_DEFAULT_MINUTES = 30;   // a booking with no end time is shown as half an hour

function sv_enabled(){ return !(defined('PORTAL_SITEVISITS_OFF') && PORTAL_SITEVISITS_OFF) && defined('DATA_DIR'); }
function sv_state_file(){ return DATA_DIR . '/sitevisits.json'; }
function sv_secure_dir(){
  $d = dirname(dirname(__DIR__)) . '/wallaby-secure';   // portal -> public_html -> /home/wallabyh
  return is_dir($d) ? $d : (defined('SV_SECURE_DIR') ? SV_SECURE_DIR : $d);
}
function sv_key_file(){ return sv_secure_dir() . '/sitevisit-cal-key.php'; }
function sv_tz(){ static $z = null; return $z ?? ($z = new DateTimeZone(SV_TZ)); }
function sv_base(){ return defined('PORTAL_BASE_URL') ? rtrim((string)PORTAL_BASE_URL, '/') : 'https://wallabyhomes.com/portal'; }
function sv_h($s){ return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

// ---------------------------------------------------------------- times
// every time inside this file is 'Y-m-d H:i' Nashville time
function sv_dt($s){
  $s = trim((string)$s); if ($s === '') return null;
  try {
    if (ctype_digit($s)) { $d = new DateTime('@' . $s); $d->setTimezone(sv_tz()); return $d; }
    $d = new DateTime($s, sv_tz());
    return $d;
  } catch (Throwable $e){ return null; }
}
function sv_norm_time($s){ $d = sv_dt($s); return $d ? $d->format('Y-m-d H:i') : ''; }
function sv_end_of(array $b){
  if (!empty($b['end'])) return $b['end'];
  $d = sv_dt($b['start'] ?? ''); if (!$d) return '';
  $d->modify('+' . SV_DEFAULT_MINUTES . ' minutes'); return $d->format('Y-m-d H:i');
}
// "Thu Oct 8 at 2 pm", "Thu Oct 8 at 2:30 pm"; $long: "Thursday, October 8 at 2 pm"
function sv_when($start, $long = false){
  $d = sv_dt($start); if (!$d) return '';
  $t = $d->format('i') === '00' ? $d->format('g a') : $d->format('g:i a');
  return $d->format($long ? 'l, F j' : 'D M j') . ' at ' . $t;
}
function sv_clock($start){ $d = sv_dt($start); if (!$d) return ''; return $d->format('i') === '00' ? $d->format('g a') : $d->format('g:i a'); }
function sv_range($start, $end){
  $a = sv_dt($start); $b = sv_dt($end); if (!$a) return '';
  $s = sv_when($start, true);
  return $b ? $s . ' to ' . sv_clock($end) : $s;
}
function sv_ymd($start){ $d = sv_dt($start); return $d ? $d->format('Y-m-d') : ''; }
function sv_is_past($start, $graceMin = 0){ $d = sv_dt($start); return $d ? ($d->getTimestamp() + $graceMin * 60) < time() : false; }

// ---------------------------------------------------------------- state
function sv_state_read(){
  $f = sv_state_file();
  $j = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
  if (!is_array($j)) $j = [];
  $j += ['v' => SV_VERSION, 'sig' => '', 'seeded' => 0, 'seen' => [], 'other' => [], 'log' => []];
  if (!is_array($j['seen'])) $j['seen'] = [];
  if (!is_array($j['other'])) $j['other'] = [];
  return $j;
}
function sv_state_write(array $s){
  $s['log'] = array_slice((array)$s['log'], -200);
  $f = sv_state_file();
  if (function_exists('portal_write_json')) return portal_write_json($f, $s);
  $tmp = $f . '.tmp' . getmypid();
  if (file_put_contents($tmp, json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX) === false) return false;
  return rename($tmp, $f);
}
function sv_log_line(array &$s, $text){ $s['log'][] = ['ts' => time(), 't' => (string)$text]; }

// ---------------------------------------------------------------- who hears about it
// every active Owner login with an email address (config can name others: SV_NOTIFY_EMAILS = 'a@x.com,b@y.com')
function sv_recipients(){
  $out = [];
  if (defined('SV_NOTIFY_EMAILS') && SV_NOTIFY_EMAILS !== ''){
    foreach (preg_split('/[\s,;]+/', (string)SV_NOTIFY_EMAILS) as $e) if (filter_var($e, FILTER_VALIDATE_EMAIL)) $out[strtolower($e)] = $e;
    return array_values($out);
  }
  if (function_exists('users_all')){
    foreach ((array)users_all() as $u){
      if (empty($u['active']) || ($u['role'] ?? '') !== 'owner') continue;
      $e = trim((string)($u['email'] ?? ''));
      if (filter_var($e, FILTER_VALIDATE_EMAIL)) $out[strtolower($e)] = $e;
    }
  }
  return array_values($out);
}
// the Owner login the to-dos are given to (so the to-do does not send its own "a to-do for you" email)
function sv_owner(){
  if (function_exists('users_all')){
    foreach ((array)users_all() as $u){
      if (!empty($u['active']) && ($u['role'] ?? '') === 'owner') return ['id' => (string)$u['id'], 'name' => (string)($u['name'] ?? 'Winston')];
    }
  }
  return ['id' => 'owner', 'name' => 'Winston'];
}

// ---------------------------------------------------------------- the feed key
// Kept as a PHP exit line followed by the key, and read as text (not include), so PHP's code cache can never hand back
// an old key and a web request for the file shows nothing.
function sv_cal_key($make = false){
  $f = sv_key_file();
  if (is_file($f) && preg_match('/([a-f0-9]{32})/', (string)@file_get_contents($f), $m)) return $m[1];
  if (!$make) return '';
  $k = bin2hex(random_bytes(16));
  $dir = dirname($f); if (!is_dir($dir)) @mkdir($dir, 0700, true);
  if (file_put_contents($f, "<?php exit; ?>\n" . $k . "\n", LOCK_EX) === false) return '';
  @chmod($f, 0600);
  return $k;
}
function sv_cal_rotate(){ $f = sv_key_file(); if (is_file($f)) @unlink($f); clearstatcache(true, $f); return sv_cal_key(true); }
function sv_key_ok($k){ $real = sv_cal_key(); return $real !== '' && is_string($k) && hash_equals($real, $k); }
function sv_feed_url($scheme = 'webcal'){
  $k = sv_cal_key(); if ($k === '') return '';
  $u = sv_base() . '/sv_cal.php?k=' . $k;
  return $scheme === 'webcal' ? preg_replace('#^https?://#', 'webcal://', $u) : $u;
}
// when a calendar last fetched the feed: its own small file, so a feed fetch never rewrites the watcher's records
function sv_feed_file(){ return DATA_DIR . '/sitevisits-feed.json'; }
function sv_feed_info(){ $j = is_file(sv_feed_file()) ? json_decode((string)@file_get_contents(sv_feed_file()), true) : null; return is_array($j) ? $j + ['last' => 0, 'n' => 0, 'ua' => ''] : ['last' => 0, 'n' => 0, 'ua' => '']; }
// has a calendar fetched the feed in the last 3 days? Then the emails stop attaching an invite (no doubles).
function sv_feed_live($unused = null){ return (time() - (int)sv_feed_info()['last']) < 3 * 86400; }
function sv_feed_seen(){
  $i = sv_feed_info();
  $i['last'] = time(); $i['n'] = (int)$i['n'] + 1;
  $i['ua'] = substr(preg_replace('/[^\w .\/()-]/', '', (string)($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 80);
  @file_put_contents(sv_feed_file(), json_encode($i), LOCK_EX);
}

// ---------------------------------------------------------------- the watcher
// Runs at the end of pages that already have the bid code loaded (bid.php, where a sub books, and bids.php). The Site
// visits page, the feed and the bid request panel call sv_sync() themselves. The installer's own web checks are skipped.
function sv_shutdown(){
  if (!defined('DATA_DIR') || !function_exists('load_bid') || isset($_GET['sv1check'])) return;
  try {
    if (!sv_enabled()){ sv_mark_off(); return; }
    sv_sync(false, true);
  } catch (Throwable $e){ /* never break a page */ }
}
if (PHP_SAPI !== 'cli' || getenv('SV_CLI_SHUTDOWN')) register_shutdown_function('sv_shutdown');
// switched off in config.php: remember it, so switching back on notes what happened meanwhile without emailing it
function sv_mark_off(){
  $f = sv_state_file(); if (!is_file($f)) return;
  $s = sv_state_read(); if (!empty($s['off'])) return;
  $s['off'] = time(); sv_state_write($s);
}

// $force: run even when no bid file changed. $atShutdown: the page has been built, free the browser before any email.
// Order of work: plan every change, SAVE the records, then send and add to-dos, then save the to-do ids. A crash or a
// failed send can lose one email; it can never send the same news twice.
function sv_sync($force = false, $atShutdown = false){
  if (!sv_enabled() || !function_exists('sv_requests')) return ['ran' => false];
  $sig = sv_source_sig();
  $s = sv_state_read();
  if (!$force && $sig === $s['sig'] && $s['seeded'] && empty($s['off'])) return ['ran' => false];
  $lock = @fopen(DATA_DIR . '/.sv.lock', 'c');
  if (!$lock) return ['ran' => false];
  if (!flock($lock, LOCK_EX | LOCK_NB)){ fclose($lock); return ['ran' => false]; }
  $done = ['ran' => true, 'new' => 0, 'moved' => 0, 'cancelled' => 0, 'other' => 0, 'mailed' => 0];
  try {
    $s = sv_state_read();   // fresh, under the lock
    if (!$force && $sig === $s['sig'] && $s['seeded'] && empty($s['off'])) return ['ran' => false];
    $reqs = sv_requests();
    if (!is_array($reqs)) return ['ran' => false, 'why' => 'a bid file was being written; try again next time'];
    $byId = []; foreach ($reqs as $r) $byId[$r['id']] = $r;
    $quietAll = !$s['seeded'] || !empty($s['off']);   // first run, or back from switched off: note what is there, tell nobody
    $now = []; $nowOther = [];
    foreach ($reqs as $r){
      if ($r['status'] !== 'open') continue;   // a closed or awarded request holds no visits
      foreach ($r['bookings'] as $b){ $b['end'] = sv_end_of($b); $now[$b['key']] = ['b' => $b, 'r' => $r]; }
      foreach ((array)($r['other_time'] ?? []) as $o) $nowOther[$o['key']] = ['o' => $o, 'r' => $r];
    }
    // ---- 1. plan
    $plan = [];
    foreach ($now as $key => $x){
      $b = $x['b']; $old = $s['seen'][$key] ?? null;
      if (!$old || !empty($old['gone'])){
        $back = $old && !empty($old['gone_closed']) && $old['start'] === $b['start'];   // the request was reopened, same booking
        $plan[] = ['kind' => ($quietAll || $back || sv_is_past($b['start'])) ? 'known' : 'new', 'key' => $key, 'b' => $b, 'r' => $x['r'], 'old' => $old];
      } elseif ($old['start'] !== $b['start']){
        $plan[] = ['kind' => $quietAll ? 'known_moved' : 'moved', 'key' => $key, 'b' => $b, 'r' => $x['r'], 'old' => $old];
      }
    }
    $newOther = []; foreach ($nowOther as $k => $y) if (!isset($s['other'][$k]) || !empty($s['other'][$k]['closed'])) $newOther[$y['r']['id'] . '|' . $y['o']['pid']] = 1;
    foreach ($s['seen'] as $key => $old){
      if (isset($now[$key]) || !empty($old['gone'])) continue;
      $r = $byId[$old['req'] ?? ''] ?? null;
      $closed = !$r || $r['status'] !== 'open';
      $why = $closed ? 'closed' : (isset($newOther[$key]) ? 'other' : 'cancel');
      $quiet = $quietAll || $closed || $why === 'other' || sv_is_past($old['start'], 60);
      $plan[] = ['kind' => $quiet ? 'gone_quiet' : 'gone', 'key' => $key, 'b' => $old, 'r' => $r ?: sv_req_stub($old), 'old' => $old, 'why' => $why];
    }
    foreach ($nowOther as $k => $y){
      if (!isset($s['other'][$k])) $plan[] = ['kind' => $quietAll ? 'other_quiet' : 'other', 'key' => $k, 'b' => $y['o'], 'r' => $y['r'], 'old' => null];
      elseif (!empty($s['other'][$k]['closed'])) $plan[] = ['kind' => 'other_back', 'key' => $k, 'b' => $y['o'], 'r' => $y['r'], 'old' => $s['other'][$k]];   // request reopened
    }
    foreach ($s['other'] as $k => $rec){
      if (isset($nowOther[$k]) || !empty($rec['closed'])) continue;
      $rq = $byId[$rec['req'] ?? ''] ?? null;
      $plan[] = ['kind' => ($rq && $rq['status'] !== 'open') ? 'other_closed' : 'other_done', 'key' => $k, 'b' => $rec, 'r' => $rq, 'old' => $rec];
    }
    // ---- 2. record it first
    foreach ($plan as $p){
      $k = $p['key']; $old = $p['old'];
      switch ($p['kind']){
        case 'new': case 'known':
          $s['seen'][$k] = sv_rec($p['b'], $p['r']) + ['seq' => (int)($old['seq'] ?? 0) + ($old ? 1 : 0), 'todo_new' => (string)($old['todo_new'] ?? ''), 'todo_day' => ''];
          break;
        case 'moved': case 'known_moved':
          $s['seen'][$k] = sv_rec($p['b'], $p['r']);
          $s['seen'][$k]['first_ts'] = $old['first_ts'] ?? time();
          $s['seen'][$k]['seq'] = (int)($old['seq'] ?? 0) + 1;
          $s['seen'][$k]['todo_new'] = (string)($old['todo_new'] ?? ''); $s['seen'][$k]['todo_day'] = (string)($old['todo_day'] ?? '');
          break;
        case 'gone': case 'gone_quiet':
          $s['seen'][$k]['gone'] = time(); $s['seen'][$k]['gone_closed'] = $p['why'] === 'closed' ? 1 : 0;
          $s['seen'][$k]['seq'] = (int)($old['seq'] ?? 0) + 1;
          break;
        case 'other': case 'other_quiet':
          $s['other'][$k] = ['key' => $k, 'req' => $p['r']['id'], 'company' => $p['b']['company'], 'first_ts' => time(), 'todo' => '', 'quiet' => $p['kind'] === 'other_quiet' ? 1 : 0];
          break;
        case 'other_back':
          $s['other'][$k]['closed'] = 0;
          break;
        case 'other_closed':
          $s['other'][$k]['closed'] = 1;
          break;
        case 'other_done':
          unset($s['other'][$k]);
          break;
      }
    }
    $s['seeded'] = $s['seeded'] ?: time();
    unset($s['off']);
    $s['sig'] = $sig;
    // forget visits that ended over 120 days ago and are no longer on an open request
    foreach ($s['seen'] as $k => $o) if (!isset($now[$k]) && sv_is_past($o['start'] ?? '', 120 * 1440)) unset($s['seen'][$k]);
    foreach ($s['other'] as $k => $o) if (!empty($o['closed']) && time() - (int)($o['first_ts'] ?? 0) > 120 * 86400) unset($s['other'][$k]);
    if (!sv_state_write($s)) return ['ran' => false, 'why' => 'could not save data/sitevisits.json, so nothing was sent'];
    // ---- 3. tell people
    $loud = false; foreach ($plan as $p) if (in_array($p['kind'], ['new', 'moved', 'gone', 'other'], true)) $loud = true;
    if ($loud && $atShutdown) sv_release_browser();
    $ids = [];   // key => [field => to-do id]
    foreach ($plan as $p){
      $k = $p['key']; $b = $p['b']; $r = $p['r']; $old = $p['old'];
      $rec = $s['seen'][$k] ?? [];
      switch ($p['kind']){
        case 'known':
          if (!sv_is_past($b['start'])) $ids[$k]['todo_day'] = sv_todo_day($b, $r);
          if (!empty($old['todo_new'])) sv_todo_close($old['todo_new'], 'Booked again.');
          break;
        case 'new':
          if (!empty($old['todo_new'])) sv_todo_close($old['todo_new'], 'Booked again: ' . sv_when($b['start']) . '.');
          $ids[$k]['todo_new'] = sv_todo_heads($b, $r, 'new');
          $ids[$k]['todo_day'] = sv_todo_day($b, $r);
          if (sv_mail($b + ['seq' => $rec['seq'] ?? 0], $r, 'new', null)) $done['mailed']++;
          $done['new']++;
          sv_log_line($s, $b['company'] . ' booked ' . sv_when($b['start']) . ' (' . $r['title'] . ')');
          break;
        case 'moved':
          if (!empty($old['todo_new'])) sv_todo_close($old['todo_new'], 'They moved it to ' . sv_when($b['start']) . '.');
          $ids[$k]['todo_new'] = sv_todo_heads($b, $r, 'moved', $old['start']);
          $ids[$k]['todo_day'] = sv_todo_day($b, $r, (string)($old['todo_day'] ?? ''), $old['start']);
          if (sv_mail($b + ['seq' => $rec['seq'] ?? 1], $r, 'moved', $old)) $done['mailed']++;
          $done['moved']++;
          sv_log_line($s, $b['company'] . ' moved ' . sv_when($old['start']) . ' to ' . sv_when($b['start']));
          break;
        case 'known_moved':
          $ids[$k]['todo_day'] = sv_todo_day($b, $r, (string)($old['todo_day'] ?? ''), $old['start']);
          break;
        case 'gone':
          if (!empty($old['todo_day'])) sv_todo_close($old['todo_day'], 'Cancelled: ' . $b['company'] . ' is no longer booked for this time.');
          if (!empty($old['todo_new'])) sv_todo_close($old['todo_new'], 'They cancelled it.');
          $ids[$k]['todo_new'] = sv_todo_heads($b, $r, 'gone');
          if (sv_mail($b + ['seq' => $rec['seq'] ?? 1], $r, 'gone', null)) $done['mailed']++;
          $done['cancelled']++;
          sv_log_line($s, $b['company'] . ' cancelled ' . sv_when($b['start']));
          break;
        case 'gone_quiet':
          $note = $p['why'] === 'closed' ? 'Bid request closed, so this visit is off.' : ($p['why'] === 'other' ? 'They need another time. See the call to-do.' : 'No longer booked.');
          if (!empty($old['todo_day'])) sv_todo_close($old['todo_day'], $note);
          if (!empty($old['todo_new']) && $p['why'] !== 'cancel') sv_todo_close($old['todo_new'], $note);
          break;
        case 'other':
          $ids[$k]['todo'] = sv_todo_call($b, $r);
          if (sv_mail($b + ['start' => '', 'end' => ''], $r, 'other', null)) $done['mailed']++;
          $done['other']++;
          sv_log_line($s, $b['company'] . ' needs another time for a site visit (' . $r['title'] . ')');
          break;
        case 'other_back':
          $ids[$k]['todo'] = sv_todo_call($b, $r);
          break;
        case 'other_closed':
          if (!empty($old['todo'])) sv_todo_close($old['todo'], 'Bid request closed, so no visit is needed.');
          break;
        case 'other_done':
          if (!empty($old['todo'])) sv_todo_close($old['todo'], 'Sorted: ' . $old['company'] . ' picked a time, or no longer needs a visit.');
          break;
      }
    }
    // ---- 4. remember the to-do ids (and the log), on top of what was saved in step 2
    if ($ids || $loud){
      foreach ($ids as $k => $f) foreach ($f as $field => $id){
        if ($field === 'todo'){ if (isset($s['other'][$k])) $s['other'][$k]['todo'] = (string)$id; }
        elseif (isset($s['seen'][$k])) $s['seen'][$k][$field] = (string)$id;
      }
      sv_state_write($s);
    }
  } finally {
    flock($lock, LOCK_UN); fclose($lock);
  }
  return $done;
}
// what we remember about a booking
function sv_rec(array $b, array $r){
  return ['key' => $b['key'], 'req' => $r['id'], 'pid' => $b['pid'], 'company' => $b['company'], 'person' => $b['person'], 'phone' => $b['phone'],
    'email' => $b['email'], 'start' => $b['start'], 'end' => $b['end'], 'job' => $r['job'], 'title' => $r['title'], 'first_ts' => time(), 'seq' => 0,
    'todo_new' => '', 'todo_day' => ''];
}
function sv_req_stub(array $o){ return ['id' => $o['req'] ?? '', 'title' => $o['title'] ?? 'Bid request', 'short' => sv_short_title($o['title'] ?? ''), 'job' => $o['job'] ?? '', 'job_name' => '', 'addr' => '', 'area' => '', 'trade' => '', 'due' => '', 'status' => 'closed', 'href' => sv_base() . '/bids.php', 'slots' => [], 'bookings' => [], 'other_time' => []]; }
// let the sub's browser go before talking to the mail server
function sv_release_browser(){
  static $done = false; if ($done) return; $done = true;
  if (session_status() === PHP_SESSION_ACTIVE) @session_write_close();
  if (function_exists('litespeed_finish_request')) @litespeed_finish_request();
  elseif (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
  @ignore_user_abort(true);
}

// ---------------------------------------------------------------- Today (ordinary to-dos)
// run a to-do call as "Portal", on behalf of the owner (so it does not email the owner a second "to-do for you")
function sv_as_portal(callable $fn){
  if (!function_exists('todo_add')) return null;
  $keep = $GLOBALS['WT_ACTOR'] ?? null;
  $o = sv_owner();
  $GLOBALS['WT_ACTOR'] = ['id' => $o['id'], 'name' => 'Portal', 'first' => 'Portal', 'role' => 'owner'];
  try { return $fn($o); }
  catch (Throwable $e){ return null; }
  finally { if ($keep === null) unset($GLOBALS['WT_ACTOR']); else $GLOBALS['WT_ACTOR'] = $keep; }
}
// the job a to-do goes on: the request's job, or none (a business to-do) if that job is no longer in the portal
function sv_todo_job($slug){ return ($slug !== '' && function_exists('wt_job_summary') && !empty(wt_job_summary($slug)['exists'])) ? $slug : ''; }
function sv_today(){ return (new DateTime('now', sv_tz()))->format('Y-m-d'); }
function sv_contact_line(array $b){
  return trim(implode(' · ', array_filter([$b['person'] ?? '', $b['phone'] ?? '', $b['email'] ?? ''])));
}
// "Mid Tenn renovation pros LLC booked a site visit: Thu Oct 8 at 2 pm", due today
function sv_todo_heads(array $b, array $r, $kind, $oldStart = ''){
  if ($kind === 'new' && sv_ymd($b['start']) === sv_today()) return '';   // same day: the day's own to-do says it
  $title = $kind === 'moved' ? $b['company'] . ' moved their site visit to ' . sv_when($b['start'])
         : ($kind === 'gone' ? $b['company'] . ' cancelled their site visit (' . sv_when($b['start']) . ')'
         : $b['company'] . ' booked a site visit: ' . sv_when($b['start']));
  $note = ($r['short'] !== '' ? $r['short'] . '. ' : '') . ($kind === 'moved' && $oldStart !== '' ? 'Was ' . sv_when($oldStart) . '. ' : '')
        . ($kind === 'gone' ? 'That time is open again for the other subs. ' : 'It is on your calendar. ')
        . sv_contact_line($b);
  return sv_as_portal(function($o) use ($title, $note, $r){
    [$t] = todo_add(['title' => $title, 'job' => sv_todo_job($r['job']), 'due' => sv_today(), 'who' => $o['id'], 'note' => $note, 'src_kind' => 'bid', 'src_label' => 'Site visit']);
    return $t ? $t['id'] : '';
  }) ?? '';
}
// "Site visit 2 pm: meet Mid Tenn renovation pros LLC (driveway extension)", due on the day. Moves with the booking,
// keeping any note Winston wrote on it (the move goes in as a note of its own).
function sv_todo_day(array $b, array $r, $existing = '', $oldStart = ''){
  $title = 'Site visit ' . sv_clock($b['start']) . ': meet ' . $b['company'] . ($r['short'] !== '' ? ' (' . $r['short'] . ')' : '');
  $note = trim(($r['addr'] !== '' ? $r['addr'] . '. ' : '') . sv_contact_line($b));
  $due = sv_ymd($b['start']);
  return sv_as_portal(function($o) use ($title, $note, $r, $due, $existing, $oldStart){
    if ($existing !== '' && function_exists('todo_get') && ($t = todo_get($existing)) && empty($t['done'])){
      [$u] = todo_update($existing, ['title' => $title, 'due' => $due]);
      if ($u){ if ($oldStart !== '' && function_exists('todo_note_add')) todo_note_add($existing, 'Moved from ' . sv_when($oldStart) . '.'); return $u['id']; }
    }
    [$t] = todo_add(['title' => $title, 'job' => sv_todo_job($r['job']), 'due' => $due, 'who' => $o['id'], 'note' => $note, 'src_kind' => 'bid', 'src_label' => 'Site visit']);
    return $t ? $t['id'] : '';
  }) ?? '';
}
// "Call Mid Tenn renovation pros LLC: none of the site visit times work (driveway extension)", due today
function sv_todo_call(array $o, array $r){
  $title = 'Call ' . $o['company'] . ': none of the site visit times work' . ($r['short'] !== '' ? ' (' . $r['short'] . ')' : '');
  $note = 'They want to see the site before pricing. Agree a time, then add it to the bid request. ' . sv_contact_line($o);
  return sv_as_portal(function($ow) use ($title, $note, $r){
    [$t] = todo_add(['title' => $title, 'job' => sv_todo_job($r['job']), 'due' => sv_today(), 'who' => $ow['id'], 'note' => $note, 'src_kind' => 'bid', 'src_label' => 'Site visit']);
    return $t ? $t['id'] : '';
  }) ?? '';
}
function sv_todo_close($id, $note){
  if ($id === '') return;
  sv_as_portal(function() use ($id, $note){
    $t = function_exists('todo_get') ? todo_get($id) : null;
    if (!$t || !empty($t['done'])) return null;
    if (function_exists('todo_note_add')) todo_note_add($id, $note);
    todo_set_done($id, true);
    return null;
  });
}

// ---------------------------------------------------------------- the email
function sv_mail(array $b, array $r, $kind, ?array $old){
  $to = sv_recipients(); if (!$to) return false;
  $when = sv_range($b['start'], $b['end']);
  if ($kind === 'other') return sv_mail_other($b, $r, $to);
  $subject = $kind === 'moved' ? 'Site visit moved: ' . $b['company'] . ', now ' . sv_when($b['start'])
           : ($kind === 'gone' ? 'Site visit cancelled: ' . $b['company'] . ', ' . sv_when($b['start'])
           : 'Site visit booked: ' . $b['company'] . ', ' . sv_when($b['start']));
  $lead = $kind === 'moved' ? $b['company'] . ' moved their site visit for ' . $r['title'] . '.'
        : ($kind === 'gone' ? $b['company'] . ' cancelled their site visit for ' . $r['title'] . '. That time is open again for the other subs.'
        : $b['company'] . ' booked a site visit for ' . $r['title'] . '.');
  $rows = [];
  $rows['When'] = $when . ($kind === 'moved' && $old ? ' (was ' . sv_when($old['start']) . ')' : '');
  if ($r['addr'] !== '') $rows['Where'] = $r['addr'];
  $rows['Who'] = $b['company'] . ($b['person'] !== '' ? ', ' . $b['person'] : '');
  if ($b['phone'] !== '') $rows['Phone'] = $b['phone'];
  if ($b['email'] !== '') $rows['Email'] = $b['email'];
  if ($r['due'] !== ''){ $d = sv_dt($r['due']); if ($d) $rows['Prices due'] = $d->format('D M j'); }
  $counts = sv_req_counts($r);
  if ($counts !== '') $rows['Visits so far'] = $counts;
  $feedOn = sv_feed_live();
  $attach = $feedOn ? '' : sv_ics_one($b, $r, $kind === 'gone' ? 'CANCEL' : 'PUBLISH', (int)($b['seq'] ?? 0));
  $foot = $kind === 'gone' ? ($feedOn ? 'It comes off your Wallaby site visits calendar by itself.' : 'If you added it to your calendar, open the attached invite to take it off.')
        : ($feedOn ? 'It is already on your Wallaby site visits calendar.' : 'Tap the invite attached to put it on your calendar. To have every site visit show up by itself, subscribe once: open Site visits in the portal and press "Add to my calendar".');
  $todayNote = $kind === 'gone' ? 'Your Today list has a line about it, and the visit day to-do is ticked off.' : 'It is on your Today list, and on the day as "Site visit ' . sv_clock($b['start']) . '".';
  $cta = [$r['href'], 'Open the bid request'];
  $plain = $lead . "\n\n";
  foreach ($rows as $k => $v) $plain .= $k . ': ' . $v . "\n";
  $plain .= "\n" . $todayNote . "\n" . ($foot !== '' ? $foot . "\n" : '') . "\nOpen the bid request: " . $cta[0] . "\nAll site visits: " . sv_base() . "/sitevisits.php\n";
  $html = sv_mail_html($lead, $rows, $b, $todayNote, $foot, $cta);
  $ok = false;
  foreach ($to as $addr) $ok = sv_send($addr, $subject, $plain, $html, $attach, 'site-visit.ics') || $ok;
  return $ok;
}
function sv_mail_other(array $o, array $r, array $to){
  $subject = 'Call ' . $o['company'] . ': none of your site visit times work';
  $lead = $o['company'] . ' wants to see the site for ' . $r['title'] . ', but none of your times work for them.';
  $rows = ['Who' => $o['company'] . ($o['person'] !== '' ? ', ' . $o['person'] : '')];
  if ($o['phone'] !== '') $rows['Phone'] = $o['phone'];
  if ($o['email'] !== '') $rows['Email'] = $o['email'];
  if ($r['due'] !== ''){ $d = sv_dt($r['due']); if ($d) $rows['Prices due'] = $d->format('D M j'); }
  $todayNote = 'It is on your Today list as a call to make. Agree a time with them, then add it to the bid request so it shows on your calendar.';
  $cta = [$r['href'], 'Open the bid request'];
  $plain = $lead . "\n\n"; foreach ($rows as $k => $v) $plain .= $k . ': ' . $v . "\n";
  $plain .= "\n" . $todayNote . "\n\nOpen the bid request: " . $cta[0] . "\n";
  $html = sv_mail_html($lead, $rows, $o, $todayNote, '', $cta);
  $ok = false; foreach ($to as $addr) $ok = sv_send($addr, $subject, $plain, $html) || $ok;
  return $ok;
}
// bid.php has its own short booking email (added 7 Oct). While this pack is on, this one replaces it (calendar invite,
// Today), so bid.php asks here first and stays quiet. Switch this pack off and bid.php's own email comes back.
function sv_owns_visit_mail(){ return sv_enabled() && count(sv_recipients()) > 0; }
function sv_req_counts(array $r){
  $n = count($r['bookings']); $slots = count($r['slots']);
  if (!$slots) return $n ? $n . ' booked' : '';
  $cap = 0; foreach ($r['slots'] as $sl) $cap += max(1, (int)($sl['cap'] ?? 1));
  return $n . ' of ' . $cap . ' booked';
}
function sv_mail_html($lead, array $rows, array $b, $todayNote, $foot, array $cta){
  $tr = '';
  foreach ($rows as $k => $v){
    $vv = sv_h($v);
    if ($k === 'Phone') $vv = '<a href="tel:' . sv_h(preg_replace('/[^0-9+]/', '', $v)) . '" style="color:#2c6437;text-decoration:none">' . sv_h($v) . '</a>';
    if ($k === 'Email') $vv = '<a href="mailto:' . sv_h($v) . '" style="color:#2c6437;text-decoration:none">' . sv_h($v) . '</a>';
    $tr .= '<tr><td style="padding:6px 16px 6px 0;color:#6b6f64;white-space:nowrap;vertical-align:top;font:14px/1.5 Arial,sans-serif">' . sv_h($k) . '</td><td style="padding:6px 0;color:#23271f;font:600 15px/1.5 Arial,sans-serif">' . $vv . '</td></tr>';
  }
  return '<!doctype html><html><body style="margin:0;background:#f6f2ea;padding:24px 0"><center>'
    . '<table role="presentation" width="560" cellpadding="0" cellspacing="0" style="max-width:560px;width:100%;background:#fbf9f4;border:1px solid #e0d8c8;border-radius:12px">'
    . '<tr><td style="padding:22px 26px 6px"><div style="font:600 12px/1 Arial,sans-serif;letter-spacing:.12em;text-transform:uppercase;color:#b08850">WallabyPortal · Site visits</div>'
    . '<div style="font:600 24px/1.25 Georgia,serif;color:#23271f;margin-top:10px">' . sv_h($lead) . '</div></td></tr>'
    . '<tr><td style="padding:10px 26px"><table role="presentation" cellpadding="0" cellspacing="0" width="100%">' . $tr . '</table></td></tr>'
    . '<tr><td style="padding:4px 26px 0;font:14px/1.6 Arial,sans-serif;color:#23271f">' . sv_h($todayNote) . ($foot !== '' ? '<br>' . sv_h($foot) : '') . '</td></tr>'
    . '<tr><td style="padding:18px 26px 24px"><a href="' . sv_h($cta[0]) . '" style="display:inline-block;background:#2c6437;color:#ffffff;text-decoration:none;font:600 15px/1 Arial,sans-serif;padding:14px 24px;border-radius:12px">' . sv_h($cta[1]) . '</a>'
    . ' &nbsp; <a href="' . sv_h(sv_base() . '/sitevisits.php') . '" style="font:600 14px/1 Arial,sans-serif;color:#2c6437;text-decoration:none">All site visits</a></td></tr>'
    . '</table><div style="font:12px/1.6 Arial,sans-serif;color:#6b6f64;margin-top:10px">Sent by the portal when a sub books, moves or cancels a site visit.</div></center></body></html>';
}
// one message: text + html (+ a calendar invite). Goes out through the portal's own Google Workspace sender when it is set up.
function sv_send($to, $subject, $plain, $html, $ics = '', $icsName = 'site-visit.ics'){
  if (defined('SV_MAIL_CAPTURE') && is_callable(SV_MAIL_CAPTURE)){ return (bool)call_user_func(SV_MAIL_CAPTURE, compact('to', 'subject', 'plain', 'html', 'ics')); }
  $smtpOn = defined('PORTAL_SMTP_HOST') && PORTAL_SMTP_HOST !== '' && defined('PORTAL_SMTP_PASS') && PORTAL_SMTP_PASS !== '';
  $from = $smtpOn ? ((defined('PORTAL_SMTP_FROM') && PORTAL_SMTP_FROM !== '') ? PORTAL_SMTP_FROM : (defined('PORTAL_SMTP_USER') ? PORTAL_SMTP_USER : 'office@wallabyhomes.com')) : 'office@wallabyhomes.com';
  $bAlt = 'alt-' . bin2hex(random_bytes(8)); $bMix = 'mix-' . bin2hex(random_bytes(8));
  $alt = "--$bAlt\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($plain))
       . "--$bAlt\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html))
       . "--$bAlt--\r\n";
  if ($ics !== ''){
    $body = "--$bMix\r\nContent-Type: multipart/alternative; boundary=\"$bAlt\"\r\n\r\n" . $alt
      . "--$bMix\r\nContent-Type: text/calendar; charset=UTF-8; method=PUBLISH; name=\"$icsName\"\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"$icsName\"\r\n\r\n"
      . chunk_split(base64_encode($ics)) . "--$bMix--\r\n";
    $ctype = 'multipart/mixed; boundary="' . $bMix . '"';
  } else { $body = $alt; $ctype = 'multipart/alternative; boundary="' . $bAlt . '"'; }
  $subj = preg_match('/[^\x20-\x7E]/', $subject) ? '=?UTF-8?B?' . base64_encode($subject) . '?=' : $subject;
  $headers = "From: WallabyPortal <" . $from . ">\r\n"
    . "MIME-Version: 1.0\r\n"
    . "Content-Type: " . $ctype . "\r\n"
    . "Message-ID: <" . bin2hex(random_bytes(12)) . "@wallabyhomes.com>\r\n"
    . "Date: " . date('r') . "\r\n"
    . "X-Mailer: WallabyPortal\r\n"
    . "Auto-Submitted: auto-generated";
  if ($smtpOn && function_exists('portal_smtp_send')){
    $r = portal_smtp_send($to, $subj, $body, $headers, $from);
    if ($r !== null) return (bool)$r;
  }
  return @mail($to, $subj, $body, $headers, '-f ' . $from);
}

// ---------------------------------------------------------------- calendar (iCalendar, RFC 5545)
function sv_ics_esc($s){ return str_replace(["\\", ";", ",", "\r\n", "\n", "\r"], ["\\\\", "\\;", "\\,", "\\n", "\\n", ""], (string)$s); }
function sv_ics_fold($line){
  $out = ''; $cur = '';
  foreach (preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY) as $ch){
    if (strlen($cur) + strlen($ch) > 74){ $out .= $cur . "\r\n "; $cur = ''; }
    $cur .= $ch;
  }
  return $out . $cur . "\r\n";
}
function sv_ics_utc($local){ $d = sv_dt($local); if (!$d) return ''; $d->setTimezone(new DateTimeZone('UTC')); return $d->format('Ymd\THis\Z'); }
function sv_ics_wrap(array $events, $method = '', $name = 'Wallaby site visits'){
  $L = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Wallaby Homes//Job Portal Site Visits ' . SV_VERSION . '//EN', 'CALSCALE:GREGORIAN'];
  if ($method !== '') $L[] = 'METHOD:' . $method;
  if ($name !== ''){
    $L[] = 'X-WR-CALNAME:' . sv_ics_esc($name);
    $L[] = 'X-WR-CALDESC:' . sv_ics_esc('Site visits booked by subs on Wallaby bid requests, and the times held open for them.');
    $L[] = 'X-WR-TIMEZONE:' . SV_TZ;
    $L[] = 'REFRESH-INTERVAL;VALUE=DURATION:PT15M';
    $L[] = 'X-PUBLISHED-TTL:PT15M';
    $L[] = 'X-APPLE-CALENDAR-COLOR:#2C6437';
  }
  $out = '';
  foreach ($L as $l) $out .= sv_ics_fold($l);
  foreach ($events as $e) $out .= $e;
  return $out . "END:VCALENDAR\r\n";
}
function sv_ics_event(array $e){
  $L = ['BEGIN:VEVENT', 'UID:' . $e['uid'], 'DTSTAMP:' . gmdate('Ymd\THis\Z'), 'DTSTART:' . sv_ics_utc($e['start']), 'DTEND:' . sv_ics_utc($e['end']),
    'SUMMARY:' . sv_ics_esc($e['summary'])];
  if (!empty($e['location'])) $L[] = 'LOCATION:' . sv_ics_esc($e['location']);
  if (!empty($e['desc'])) $L[] = 'DESCRIPTION:' . sv_ics_esc($e['desc']);
  if (!empty($e['url'])) $L[] = 'URL:' . $e['url'];
  $L[] = 'STATUS:' . ($e['status'] ?? 'CONFIRMED');
  $L[] = 'TRANSP:OPAQUE';
  if (!empty($e['seq'])) $L[] = 'SEQUENCE:' . (int)$e['seq'];
  if (!empty($e['alarm'])){ $L[] = 'BEGIN:VALARM'; $L[] = 'ACTION:DISPLAY'; $L[] = 'DESCRIPTION:' . sv_ics_esc($e['summary']); $L[] = 'TRIGGER:-PT' . (int)$e['alarm'] . 'M'; $L[] = 'END:VALARM'; }
  $L[] = 'END:VEVENT';
  $out = ''; foreach ($L as $l) $out .= sv_ics_fold($l); return $out;
}
function sv_uid($key){ return 'sv-' . substr(hash('sha256', 'wallaby-sv|' . $key), 0, 24) . '@wallabyhomes.com'; }
function sv_booking_event(array $b, array $r){
  $desc = $b['company'] . ($b['person'] !== '' ? ' (' . $b['person'] . ')' : '') . "\n"
        . ($b['phone'] !== '' ? 'Phone: ' . $b['phone'] . "\n" : '') . ($b['email'] !== '' ? 'Email: ' . $b['email'] . "\n" : '')
        . 'Bid request: ' . $r['title'] . "\n" . ($r['due'] !== '' && ($d = sv_dt($r['due'])) ? 'Prices due ' . $d->format('D M j') . "\n" : '')
        . "\n" . $r['href'];
  return ['uid' => sv_uid($b['key']), 'start' => $b['start'], 'end' => sv_end_of($b), 'summary' => 'Site visit: ' . $b['company'] . ($r['short'] !== '' ? ' · ' . $r['short'] : ''),
    'location' => $r['addr'], 'desc' => $desc, 'url' => $r['href'], 'alarm' => 60];
}
function sv_ics_one(array $b, array $r, $method = 'PUBLISH', $seq = 0){
  $e = sv_booking_event($b, $r) + ['seq' => (int)$seq];
  if ($method === 'CANCEL'){ $e['status'] = 'CANCELLED'; $e['alarm'] = 0; $e['summary'] = 'Cancelled: ' . $e['summary']; }
  return sv_ics_wrap([sv_ics_event($e)], $method, '');
}
// the whole feed: booked visits (last 30 days on), and held times nobody has taken yet
function sv_ics_feed(){
  $ev = [];
  foreach (sv_requests() ?? [] as $r){
    if ($r['status'] !== 'open') continue;   // closed or awarded: its visits are off
    foreach ($r['bookings'] as $b){
      if (sv_is_past($b['start'], 30 * 1440)) continue;
      $ev[] = sv_ics_event(sv_booking_event($b, $r));
    }
    foreach ($r['slots'] as $sl){
      $left = max(1, (int)($sl['cap'] ?? 1)) - (int)($sl['taken'] ?? 0);
      if ($left <= 0 || sv_is_past($sl['start'])) continue;
      $ev[] = sv_ics_event(['uid' => sv_uid('slot|' . $r['id'] . '|' . $sl['id']), 'start' => $sl['start'], 'end' => $sl['end'] !== '' ? $sl['end'] : sv_end_of($sl),
        'summary' => 'Held for site visits · ' . ($r['short'] !== '' ? $r['short'] : $r['title']) . ((int)($sl['taken'] ?? 0) ? ' (' . (int)$sl['taken'] . ' booked)' : ' (open)'),
        'location' => $r['addr'], 'desc' => "No sub has booked this time yet. It is offered to the subs on this bid request.\n\n" . $r['href'], 'url' => $r['href'], 'status' => 'TENTATIVE']);
    }
  }
  return sv_ics_wrap($ev);
}

// ---------------------------------------------------------------- for the screens
// every booking and open time, soonest first: [['b'=>booking|null, 'slot'=>slot|null, 'r'=>request], ...]
function sv_agenda($days = 60){
  $rows = [];
  foreach (sv_requests() ?? [] as $r){
    if ($r['status'] !== 'open') continue;
    foreach ($r['bookings'] as $b){ if (sv_is_past($b['start'], 1440)) continue; $b['end'] = sv_end_of($b); $rows[] = ['when' => $b['start'], 'b' => $b, 'slot' => null, 'r' => $r]; }
    foreach ($r['slots'] as $sl){
      $left = max(1, (int)($sl['cap'] ?? 1)) - (int)($sl['taken'] ?? 0);
      if ($left > 0 && !sv_is_past($sl['start'])) $rows[] = ['when' => $sl['start'], 'b' => null, 'slot' => $sl + ['left' => $left], 'r' => $r];
    }
  }
  usort($rows, fn($a, $b) => strcmp($a['when'], $b['when']) ?: (($a['b'] ? 0 : 1) <=> ($b['b'] ? 0 : 1)));
  return $rows;
}
// one request's bookings by partner id, for the bid request page: pid => booking
function sv_bookings_by_partner($reqId){
  foreach (sv_requests() ?? [] as $r) if ($r['id'] === (string)$reqId && $r['status'] === 'open'){
    $out = []; foreach ($r['bookings'] as $b) $out[$b['pid']] = $b + ['end' => sv_end_of($b)]; return $out;
  }
  return [];
}

// ---------------------------------------------------------------- where the bookings come from
// sv_src.php is the only file that knows how the bid requests store their site-visit times and bookings. It defines
//   sv_source_sig()  a short string that changes whenever a bid file changes (size + time of each)
//   sv_requests()    every bid request as [id, title, short, job, job_name, addr, area, trade, due, status, href,
//                    slots => [[id, start, end, cap, taken]], bookings => [[key, pid, company, person, phone, email, slot, start, end, ts]]]
//                    times 'Y-m-d H:i' Nashville; status open | draft | closed | awarded | cancelled
if (is_file(__DIR__ . '/sv_src.php')) require_once __DIR__ . '/sv_src.php';
