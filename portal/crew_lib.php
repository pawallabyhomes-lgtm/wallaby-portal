<?php
// crew_lib.php (pack v3.8, 2026-09-30) - the portal side of the Wallaby Crew phone app.
//
// Loaded by lib.php (one anchored line, after v3.5's costs and QuickBooks libraries), so the app endpoint
// (crew_api.php), the owner screens (crew.php), the Logins card and the Job details card all ask the same questions.
//
// What it keeps
//   data/crew/punches.json      every clock-in: who, which job, in, out, where the phone was, the exit photos
//   data/crew/tasks.json        every task: what, which job, the to-do it came from, how long it took, its photo
//   data/crew/weeks.json        "my week is right" confirmations from the app
//   data/crew/signin-rate.json  failed sign-ins, for the lockout
//   wallaby-secure/crew-tokens.json  the app's sign-in tokens, HASHED (sha256), 0600, outside the web root
//   job.site                    on each job: latitude, longitude, radius and a note for the crew (Job details)
//
// What it touches elsewhere, always through the portal's own functions
//   - Documents: task and exit photos file into the job's "Progress photos" folder (made if missing, Project team)
//   - To-dos (v3.4): finishing a task that came from a to-do ticks that to-do off
//   - Job costs (v3.5): a closed day lands in data/costs/<slug>.json: crew hours in the hours log at the labor rate,
//     the owner's own time as a cost at the owner rate on its own line ("Your time on site"), never mixed with crew labor
//   - Activity: one line per finished task and one per day on site, with the person's first name
//
// Rules this file keeps, whatever calls it
//   - a job slug is only used after valid_slug() says it is one and the job exists;
//   - every write the phone sends is idempotent on its id (session, task): the phone retries until it hears ok;
//   - a punch for a job the person is not on is kept (nobody loses hours) but flagged, and nothing of it reaches the job;
//   - a token is never logged, never put in a URL, and only its hash is stored;
//   - nothing here deletes a file, writes to QuickBooks or sends anything to a client.
//
// Switch off: define('PORTAL_CREW_OFF', true) in config.php. The app then gets 503 on every call (it keeps its queue and
// retries later), the rail items and screens go away, and this file is a set of unused functions.

if (defined('WK_LIB')) return;
define('WK_LIB', true);
const WK_VERSION = '3.8';

const WK_RADIUS_DEFAULT = 80;          // metres around the site pin (Winston, 2026-09-30); changeable per job
const WK_RADIUS_MIN = 30;
const WK_RADIUS_MAX = 2000;
const WK_TOKEN_DAYS = 90;
const WK_OWNER_RATE_DEFAULT = 150.0;   // Winston's own time on site, $ per hour (his supervision rate, 2026-09-30)
const WK_PHOTO_MAX_MB = 15;
const WK_SIGNIN_TRIES = 5;             // failed sign-ins before a lockout
const WK_LOCK_MIN = 15;                // minutes locked out
const WK_IP_TRIES = 25;                // failed sign-ins from one address, any login, in the same window
const WK_FOLDER = 'Progress photos';
const WK_EXIT_LABELS = ['Street view of the site', "Today's work area", 'Tools and materials locked up'];   // same order as the app's EXIT_PHOTOS
const WK_GEOAPIFY_KEY = 'da3f572f58d34dd59c8c3347dd1c3c6e';   // the form kit's key, locked to the Wallaby domains
const WK_APP_ROLES = ['crew', 'owner', 'staff'];   // who may sign in to the app (Sales, clients, team and inspectors may not)

function crew_enabled(){ return !(defined('PORTAL_CREW_OFF') && PORTAL_CREW_OFF); }
function wk_dir(){ return DATA_DIR . '/crew'; }
function wk_file($name){ return wk_dir() . '/' . $name . '.json'; }
function wk_secure_dir(){ return defined('WK_SECURE_DIR') ? WK_SECURE_DIR : (__DIR__ . '/../../wallaby-secure'); }
function wk_tokens_file(){ return wk_secure_dir() . '/crew-tokens.json'; }

// ---------------------------------------------------------------- small helpers
function wk_clean($s, $max = 200){ $s = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string)$s)); return mb_substr($s, 0, $max); }
function wk_id_ok($s){ return is_string($s) && preg_match('/^[A-Za-z0-9_-]{4,64}$/', $s); }
function wk_esc($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function wk_first($name){ $n = trim((string)$name); if ($n === '') return 'Someone'; return preg_split('/\s+/', $n)[0]; }
function wk_initials($name){ $p = preg_split('/\s+/', trim((string)$name)); $i = ''; foreach ($p as $w) if ($w !== '') $i .= mb_strtoupper(mb_substr($w, 0, 1)); return mb_substr($i, 0, 2) ?: '?'; }
function wk_phone($s){ $d = preg_replace('/\D+/', '', (string)$s); if (strlen($d) === 11 && $d[0] === '1') $d = substr($d, 1); return strlen($d) === 10 ? $d : ''; }
function wk_phone_fmt($d){ $d = wk_phone($d); return $d === '' ? '' : '(' . substr($d, 0, 3) . ') ' . substr($d, 3, 3) . '-' . substr($d, 6); }
/** A time from the phone (ms since 1970) as seconds, or 0 when it is missing or not believable. */
function wk_ts($ms){
  if (!is_numeric($ms)) return 0;
  $t = (int)floor(((float)$ms) / 1000);
  if ($t < time() - 62 * 86400 || $t > time() + 600) return 0;   // older than two months or in the future: refuse
  return $t;
}
function wk_dur($sec){ $sec = max(0, (int)round($sec)); $h = intdiv($sec, 3600); $m = intdiv($sec % 3600, 60); return $h . 'h ' . str_pad((string)$m, 2, '0', STR_PAD_LEFT) . 'm'; }
function wk_hours($sec){ return round(max(0, $sec) / 3600, 2); }
function wk_clock($t){ return date('g:i a', (int)$t); }
function wk_day_start($t = null){ return strtotime('today', $t ?? time()); }
function wk_week_start($t = null){ $t = $t ?? time(); $d = strtotime('today', $t); $w = (int)date('N', $d); return strtotime('-' . ($w - 1) . ' days', $d); }   // Monday 00:00
function wk_dist($lat1, $lng1, $lat2, $lng2){
  $r = 6371000; $p1 = deg2rad($lat1); $p2 = deg2rad($lat2); $dp = deg2rad($lat2 - $lat1); $dl = deg2rad($lng2 - $lng1);
  $a = sin($dp / 2) ** 2 + cos($p1) * cos($p2) * sin($dl / 2) ** 2;
  return (int)round(2 * $r * atan2(sqrt($a), sqrt(1 - $a)));
}
function wk_coords($c){
  if (!is_array($c)) return null;
  $lat = $c['latitude'] ?? $c['lat'] ?? null; $lng = $c['longitude'] ?? $c['lng'] ?? null;
  if (!is_numeric($lat) || !is_numeric($lng)) return null;
  $lat = (float)$lat; $lng = (float)$lng;
  if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 || ($lat == 0.0 && $lng == 0.0)) return null;
  $acc = is_numeric($c['accuracy'] ?? null) ? (int)round((float)$c['accuracy']) : null;
  return ['lat' => round($lat, 6), 'lng' => round($lng, 6), 'acc' => $acc];
}

// ---------------------------------------------------------------- files (locked, atomic)
function wk_ensure_dir(){
  $d = wk_dir();
  if (!is_dir($d)) @mkdir($d, 0755, true);
  if (!is_file($d . '/.htaccess')) @file_put_contents($d . '/.htaccess', "Require all denied\n");
}
function wk_read($path, $default){
  if (!is_file($path)) return $default;
  $j = json_decode((string)@file_get_contents($path), true);
  return is_array($j) ? $j : $default;
}
function wk_write($path, $data, $mode = 0644){
  $dir = dirname($path);
  if (!is_dir($dir)) @mkdir($dir, 0755, true);
  $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  if ($json === false) return false;
  $tmp = $path . '.' . bin2hex(random_bytes(3)) . '.tmp';
  if (@file_put_contents($tmp, $json, LOCK_EX) === false){ @unlink($tmp); return false; }
  @chmod($tmp, $mode);
  if (!@rename($tmp, $path)){ @unlink($tmp); return false; }
  @chmod($path, $mode);
  return true;
}
/** Read-modify-write under an exclusive lock. $fn gets the data and returns the new data, or false to leave it. */
function wk_mutate($path, callable $fn, $default = [], $mode = 0644){
  if (strpos($path, wk_dir()) === 0) wk_ensure_dir();
  $dir = dirname($path); if (!is_dir($dir)) @mkdir($dir, 0755, true);
  $lock = @fopen($path . '.lock', 'c');
  if (!$lock) return false;
  @chmod($path . '.lock', 0600);
  flock($lock, LOCK_EX);
  try {
    $cur = wk_read($path, $default);
    $new = $fn($cur);
    $ok = true;
    if ($new !== false) $ok = wk_write($path, $new, $mode);
    return $ok;
  } finally { flock($lock, LOCK_UN); fclose($lock); }
}
function wk_punches(){ $d = wk_read(wk_file('punches'), []); return is_array($d['sessions'] ?? null) ? $d['sessions'] : []; }
function wk_tasks(){ $d = wk_read(wk_file('tasks'), []); return is_array($d['tasks'] ?? null) ? $d['tasks'] : []; }
function wk_weeks(){ return wk_read(wk_file('weeks'), []); }
function wk_mutate_punches(callable $fn){ return wk_mutate(wk_file('punches'), function($d) use ($fn){ $s = is_array($d['sessions'] ?? null) ? $d['sessions'] : []; $r = $fn($s); if ($r === false) return false; return ['sessions' => $r, 'v' => WK_VERSION, 'updated' => time()]; }, []); }
function wk_mutate_tasks(callable $fn){ return wk_mutate(wk_file('tasks'), function($d) use ($fn){ $s = is_array($d['tasks'] ?? null) ? $d['tasks'] : []; $r = $fn($s); if ($r === false) return false; return ['tasks' => $r, 'v' => WK_VERSION, 'updated' => time()]; }, []); }

// ---------------------------------------------------------------- settings (the owner rate lives with Job costs)
function wk_owner_rate(){
  $s = function_exists('wc_settings') ? wc_settings() : wk_read(wk_file('settings'), []);
  $r = (float)($s['owner_rate'] ?? 0);
  return $r > 0 ? round($r, 2) : WK_OWNER_RATE_DEFAULT;
}
function wk_owner_rate_save($rate){
  $rate = round((float)str_replace([',', '$', ' '], '', (string)$rate), 2);
  if ($rate <= 0 || $rate > 2000) return 'Give an hourly rate between $1 and $2,000.';
  if (function_exists('wc_settings_save')) wc_settings_save(['owner_rate' => $rate]);
  else wk_mutate(wk_file('settings'), function($s) use ($rate){ $s['owner_rate'] = $rate; return $s; });
  return '';
}

// ---------------------------------------------------------------- people
/** The login record behind a phone number or an email. Active or not: the caller decides. */
function wk_user_by_login($login){
  $login = trim((string)$login);
  if ($login === '' || !function_exists('users_all')) return null;
  if (strpos($login, '@') !== false){
    $e = strtolower($login);
    foreach (users_all() as $u) if (strtolower(trim((string)($u['email'] ?? ''))) === $e) return $u;
    return null;
  }
  $p = wk_phone($login);
  if ($p === '') return null;
  $hit = null;
  foreach (users_all() as $u){
    if (wk_phone($u['phone'] ?? '') !== $p) continue;
    if (!empty($u['active'])) return $u;   // an active login wins over a switched-off one with the same number
    $hit = $hit ?? $u;
  }
  return $hit;
}
function wk_person(array $u){
  $name = trim((string)($u['name'] ?? '')) ?: 'Crew';
  $role = in_array($u['role'] ?? '', ['owner', 'staff'], true) ? (string)$u['role'] : 'crew';
  return ['id' => (string)($u['id'] ?? ''), 'name' => $name, 'first' => wk_first($name), 'initials' => wk_initials($name), 'role' => $role];
}
/** Is this person on the job's team? Owner and staff: every job. Crew: listed on the job's team or crew by email or phone. */
function wk_on_job(array $u, array $job){
  $role = (string)($u['role'] ?? '');
  if ($role === 'owner' || $role === 'staff') return true;
  $email = strtolower(trim((string)($u['email'] ?? '')));
  $phone = wk_phone($u['phone'] ?? '');
  $uid = (string)($u['id'] ?? '');
  foreach ((array)($job['team'] ?? []) as $tm){
    if (!is_array($tm)) continue;
    if (function_exists('acc_card_page') && acc_card_page($tm) !== 'team') continue;   // CORE3: the rulebook: an inspector's card, or one whose role was deleted, is not on the crew
    if ($uid !== '' && (string)($tm['uid'] ?? '') === $uid) return true;
    if ($email !== '' && strtolower(trim((string)($tm['email'] ?? ''))) === $email) return true;
    if ($phone !== '' && wk_phone($tm['phone'] ?? '') === $phone) return true;
  }
  foreach ((array)($job['crew'] ?? []) as $cm){
    $ce = is_array($cm) ? ($cm['email'] ?? '') : $cm; $cp = is_array($cm) ? ($cm['phone'] ?? '') : '';
    if ($email !== '' && strtolower(trim((string)$ce)) === $email) return true;
    if ($phone !== '' && wk_phone($cp) === $phone) return true;
  }
  return false;
}
function wk_job_in_progress(array $job){ return empty($job['archived']) && ($job['stage'] ?? '') !== 'quote' && empty($job['notnow']); }
function wk_job_name($slug){
  static $c = [];
  if (isset($c[$slug])) return $c[$slug];
  $j = (function_exists('valid_slug') && valid_slug($slug) && function_exists('load_job')) ? load_job($slug) : null;
  return $c[$slug] = $j ? (string)($j['name'] ?? $slug) : ((function_exists('valid_slug') && valid_slug($slug)) ? $slug : 'A job the portal does not have');
}
function wk_site(array $job){
  $s = $job['site'] ?? null;
  if (!is_array($s) || !is_numeric($s['lat'] ?? null) || !is_numeric($s['lng'] ?? null)) return null;
  $r = (int)($s['radius'] ?? WK_RADIUS_DEFAULT); if ($r < WK_RADIUS_MIN) $r = WK_RADIUS_DEFAULT;
  return ['lat' => (float)$s['lat'], 'lng' => (float)$s['lng'], 'radius' => min(WK_RADIUS_MAX, $r), 'area' => (string)($s['area'] ?? ''), 'note' => (string)($s['note'] ?? ''), 'address' => (string)($s['address'] ?? ''), 'src' => (string)($s['src'] ?? '')];
}

// ---------------------------------------------------------------- tokens
function wk_pw_mark(array $u){ return substr(hash('sha256', 'wk|' . (string)($u['hash'] ?? '')), 0, 16); }   // changes when the password does
function wk_tokens(){ return wk_read(wk_tokens_file(), []); }
function wk_token_issue(array $u){
  $plain = bin2hex(random_bytes(32));
  $h = hash('sha256', $plain);
  $row = ['uid' => (string)$u['id'], 'created' => time(), 'expires' => time() + WK_TOKEN_DAYS * 86400, 'last' => time(),
          'pw' => wk_pw_mark($u), 'ua' => mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 120)];
  $ok = wk_mutate(wk_tokens_file(), function($t) use ($h, $row){
    $now = time();
    foreach ($t as $k => $r) if ((int)($r['expires'] ?? 0) < $now) unset($t[$k]);   // tidy expired ones on the way
    $t[$h] = $row; return $t;
  }, [], 0600);
  return $ok ? $plain : '';
}
/** The login a bearer token belongs to, or null. A switched-off login, a changed password or a role that may not use
    the app all make the token useless, and it is removed the moment it is seen. */
function wk_token_user($plain){
  $plain = (string)$plain;
  if (!preg_match('/^[a-f0-9]{64}$/', $plain)) return null;
  $h = hash('sha256', $plain);
  $t = wk_tokens(); $row = $t[$h] ?? null;
  if (!$row) return null;
  $u = function_exists('user_by_id') ? user_by_id((string)($row['uid'] ?? '')) : null;
  $bad = !$u || empty($u['active']) || !in_array($u['role'] ?? '', WK_APP_ROLES, true) || (int)($row['expires'] ?? 0) < time()
      || !hash_equals((string)($row['pw'] ?? ''), wk_pw_mark($u));
  if ($bad){ wk_mutate(wk_tokens_file(), function($t) use ($h){ if (!isset($t[$h])) return false; unset($t[$h]); return $t; }, [], 0600); return null; }
  if (time() - (int)($row['last'] ?? 0) > 600) wk_mutate(wk_tokens_file(), function($t) use ($h){ if (!isset($t[$h])) return false; $t[$h]['last'] = time(); return $t; }, [], 0600);
  return $u;
}
function wk_token_revoke($plain){
  $h = hash('sha256', (string)$plain);
  return wk_mutate(wk_tokens_file(), function($t) use ($h){ if (!isset($t[$h])) return false; unset($t[$h]); return $t; }, [], 0600);
}
function wk_tokens_revoke_user($uid){
  $n = 0;
  wk_mutate(wk_tokens_file(), function($t) use ($uid, &$n){ foreach ($t as $k => $r) if ((string)($r['uid'] ?? '') === (string)$uid){ unset($t[$k]); $n++; } return $n ? $t : false; }, [], 0600);
  return $n;
}
function wk_token_count($uid){ $n = 0; foreach (wk_tokens() as $r) if ((string)($r['uid'] ?? '') === (string)$uid && (int)($r['expires'] ?? 0) >= time()) $n++; return $n; }

// ---------------------------------------------------------------- sign-in lockout
/** The phone's address. The site sits behind Cloudflare, so REMOTE_ADDR is Cloudflare's and would lump every phone together. */
function wk_client_ip(){
  foreach (['HTTP_CF_CONNECTING_IP', 'REMOTE_ADDR'] as $k){ $ip = (string)($_SERVER[$k] ?? ''); if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) return $ip; }
  return '0';
}
function wk_login_key($login){ $l = trim(strtolower((string)$login)); $p = wk_phone($l); return 'l:' . substr(hash('sha256', $p !== '' ? $p : $l), 0, 24); }
/** Seconds left on a lockout for this login or this address, 0 when they may try. */
function wk_locked($login){
  $d = wk_read(wk_file('signin-rate'), []); $cut = time() - WK_LOCK_MIN * 60;
  foreach ([wk_login_key($login) => WK_SIGNIN_TRIES, 'i:' . wk_client_ip() => WK_IP_TRIES] as $k => $max){
    $hits = array_values(array_filter((array)($d[$k] ?? []), fn($t) => (int)$t > $cut));
    if (count($hits) >= $max){ sort($hits); return max(1, (int)$hits[count($hits) - $max] + WK_LOCK_MIN * 60 - time()); }
  }
  return 0;
}
function wk_signin_failed($login){
  $keys = [wk_login_key($login), 'i:' . wk_client_ip()];
  wk_mutate(wk_file('signin-rate'), function($d) use ($keys){
    $cut = time() - WK_LOCK_MIN * 60;
    foreach ($d as $k => $arr){ $keep = array_values(array_filter((array)$arr, fn($t) => (int)$t > $cut)); if ($keep) $d[$k] = $keep; else unset($d[$k]); }
    foreach ($keys as $k) $d[$k][] = time();
    return $d;
  }, [], 0600);
}
function wk_signin_cleared($login){ $k = wk_login_key($login); wk_mutate(wk_file('signin-rate'), function($d) use ($k){ if (!isset($d[$k])) return false; unset($d[$k]); return $d; }, [], 0600); }

/** Phone or email + password. Returns [$user, $error, $httpCode]. Vague on purpose: never says which half was wrong. */
function wk_signin($login, $plain){
  $bad = 'That phone number or email and password do not match.';
  $login = trim((string)$login); $plain = (string)$plain;
  if ($login === '' || $plain === '') return [null, 'Type your phone number or email, and your password.', 400];
  // The office sign-in's own lockout (users_lib v1.4: 5 misses per login or per address, 15 minutes) when it is there,
  // so the app is not a second door with its own five tries. A phone number counts as its own login.
  $key = (strpos($login, '@') === false && wk_phone($login) !== '') ? 'phone:' . wk_phone($login) : $login;
  $office = function_exists('user_lockout_check') && function_exists('user_lockout_note');
  $locked = $office ? (user_lockout_check($key) !== '') : (wk_locked($login) > 0);
  if ($locked) return [null, 'Too many tries. Wait 15 minutes, or ask Winston to reset your password.', 429];
  $miss = function() use ($office, $key, $login){ if ($office) user_lockout_note($key, false); else wk_signin_failed($login); };
  $u = wk_user_by_login($login);
  if (!$u){ password_hash($plain, PASSWORD_BCRYPT); $miss(); return [null, $bad, 401]; }   // same work as a real check
  if (empty($u['hash']) || !password_verify($plain, (string)$u['hash'])){ $miss(); return [null, $bad, 401]; }
  if (empty($u['active'])) return [null, 'That login has been turned off. Ask Winston to turn it back on.', 403];
  if (!in_array($u['role'] ?? '', WK_APP_ROLES, true)) return [null, 'This login cannot use the crew app.', 403];
  if (!empty($u['must_change']) && !empty($u['temp_expires']) && time() > (int)$u['temp_expires']) return [null, 'That temporary password has run out. Ask Winston for a new one.', 403];
  if ($office) user_lockout_note($key, true); else wk_signin_cleared($login);
  if (function_exists('user_update')) user_update((string)$u['id'], function($f){ $f['app_last'] = time(); return $f; });
  return [$u, '', 200];
}

// ---------------------------------------------------------------- the jobs a person sees in the app
function wk_due_label($ymd){
  if ($ymd === '' || !strtotime($ymd)) return 'Any time';
  $d = (int)round((strtotime(date('Y-m-d', strtotime($ymd))) - strtotime('today')) / 86400);
  if ($d < 0) return 'Overdue';
  if ($d === 0) return 'Today';
  if ($d === 1) return 'Tomorrow';
  return 'Due ' . date('D M j', strtotime($ymd));
}
/** The job's open to-dos a person on site can do: not assigned to someone else, not waiting on the client or a sub,
    not the client's own list. Soonest first. */
function wk_job_todos($slug, array $u){
  static $all = null;
  if (!function_exists('todos_all') || (function_exists('todos_enabled') && !todos_enabled())) return [];
  if ($all === null) $all = todos_all(true);
  $uid = (string)($u['id'] ?? ''); $out = [];
  foreach ($all as $t){
    if ($t['job'] !== $slug || $t['done'] || $t['wait'] !== '' || $t['client_vis']) continue;
    if ($t['who'] !== '' && $t['who'] !== $uid) continue;
    $out[] = $t;
  }
  usort($out, function($a, $b){ $x = $a['due'] === '' ? '9999' : $a['due']; $y = $b['due'] === '' ? '9999' : $b['due']; return strcmp($x, $y) ?: strcmp($a['title'], $b['title']); });
  return array_map(fn($t) => ['id' => $t['id'], 'title' => $t['title'], 'due' => wk_due_label($t['due'])], array_slice($out, 0, 15));
}
function wk_jobs_for(array $u){
  if (!function_exists('jobs_index')) return [];
  $out = [];
  foreach ((array)jobs_index() as $slug){
    $slug = is_array($slug) ? (string)($slug['slug'] ?? '') : (string)$slug;
    if (!valid_slug($slug)) continue;
    $j = load_job($slug); if (!$j || !wk_job_in_progress($j)) continue;
    $site = wk_site($j); if (!$site) continue;
    if (!wk_on_job($u, $j)) continue;
    $out[] = ['slug' => $slug, 'name' => (string)($j['name'] ?? $slug), 'area' => $site['area'], 'latitude' => $site['lat'], 'longitude' => $site['lng'],
              'radius' => $site['radius'], 'note' => $site['note'], 'todos' => wk_job_todos($slug, $u)];
  }
  usort($out, fn($a, $b) => strcasecmp($a['name'], $b['name']));
  return $out;
}

// ---------------------------------------------------------------- writing to a job (the portal's own locked write)
function wk_job_write($slug, callable $fn){
  if (!valid_slug($slug)) return null;
  if (function_exists('job_update')) return job_update($slug, function(&$j) use ($fn){ return $fn($j); });
  $j = load_job($slug); if (!$j) return null;
  if ($fn($j) === false) return null;
  return save_job($j) ? $j : null;
}
function wk_log(array &$job, $who, $text){ if (function_exists('log_activity')) log_activity($job, 'note', $text, $who); }   // 'note' shows as Team with the crew icon

// ---------------------------------------------------------------- photos
/** Check one uploaded photo. Returns [ext, error]. JPEG or HEIC only, by what the bytes are, not by the name. */
function wk_photo_check(array $f){
  if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) return ['', 'The photo did not arrive.'];
  if ((int)($f['size'] ?? 0) <= 0) return ['', 'The photo was empty.'];
  if ((int)$f['size'] > WK_PHOTO_MAX_MB * 1048576) return ['', 'The photo is over ' . WK_PHOTO_MAX_MB . ' MB.'];
  $tmp = (string)($f['tmp_name'] ?? '');
  if ($tmp === '' || !is_file($tmp)) return ['', 'The photo did not arrive.'];
  $head = (string)@file_get_contents($tmp, false, null, 0, 16);
  if (strncmp($head, "\xFF\xD8\xFF", 3) === 0) return ['jpg', ''];
  if (strlen($head) >= 12 && substr($head, 4, 4) === 'ftyp' && in_array(substr($head, 8, 4), ['heic', 'heix', 'hevc', 'hevx', 'mif1', 'msf1', 'heim', 'heis'], true)) return ['heic', ''];
  return ['', 'Only JPEG or HEIC photos can be sent.'];
}
/** The job's "Progress photos" folder, made when the job has none (Project team: the crew and the office see it, the
    client does not until Winston changes that). Returns its index. */
function wk_folder_index(array &$job){
  foreach ((array)($job['sections'] ?? []) as $i => $s) if (is_array($s) && strcasecmp(trim((string)($s['name'] ?? '')), WK_FOLDER) === 0) return $i;
  $job['sections'] = (array)($job['sections'] ?? []);
  $job['sections'][] = ['id' => bin2hex(random_bytes(4)), 'name' => WK_FOLDER, 'vis' => 'team', 'items' => []];
  return count($job['sections']) - 1;
}
/** Files a set of checked photos into Progress photos. $shots: [[tmp, ext, label, ref], ...]. Idempotent on ref.
    Returns the filed items (file, thumb, sec) by ref. */
function wk_file_photos($slug, array $shots){
  $filed = [];
  wk_job_write($slug, function(&$job) use ($shots, &$filed){
    $si = wk_folder_index($job);
    $sec = $job['sections'][$si];
    $dir = function_exists('sec_files_dir') ? sec_files_dir($job['slug'], $sec) : (DATA_DIR . '/' . $job['slug'] . '/files');
    if (!is_dir($dir)) @mkdir($dir, (function_exists('sec_is_internal') && sec_is_internal($sec)) ? 0700 : 0755, true);
    $have = []; foreach ((array)($sec['items'] ?? []) as $it) if (!empty($it['crew_ref'])) $have[$it['crew_ref']] = $it;
    $changed = false;
    foreach ($shots as [$tmp, $ext, $label, $ref]){
      if (isset($have[$ref])){ $filed[$ref] = ['file' => $have[$ref]['file'], 'thumb' => $have[$ref]['thumb'] ?? '', 'sec' => (string)($sec['id'] ?? '')]; continue; }
      $want = preg_replace('/[^a-z0-9]+/', '-', strtolower(date('Y-m-d') . '-' . $label));
      $fn = function_exists('stored_filename') ? stored_filename($dir, substr(trim($want, '-'), 0, 60) . '.' . $ext) : (bin2hex(random_bytes(6)) . '.' . $ext);
      $ok = is_uploaded_file($tmp) ? @move_uploaded_file($tmp, "$dir/$fn") : @copy($tmp, "$dir/$fn");
      if (!$ok) continue;
      @chmod("$dir/$fn", 0644);
      $item = ['file' => $fn, 'label' => $label, 'rev' => '', 'date' => date('M j, Y'), 'size' => (int)@filesize("$dir/$fn"),
               'type' => function_exists('item_kind') ? item_kind($ext) : ($ext === 'jpg' ? 'img' : 'file'), 'crew_ref' => $ref];
      $th = function_exists('make_thumb') ? make_thumb($dir, $fn) : null;
      if ($th) $item['thumb'] = $th;
      $job['sections'][$si]['items'][] = $item;
      $filed[$ref] = ['file' => $fn, 'thumb' => $th ?: '', 'sec' => (string)($sec['id'] ?? '')];
      $changed = true;
    }
    return $changed ? true : false;
  });
  return $filed;
}
/** A photo that could not go to its job (the person is not on it): kept under data/crew/held so nothing is lost. */
function wk_hold_photo($tmp, $ext, $ref){
  wk_ensure_dir(); $d = wk_dir() . '/held'; if (!is_dir($d)) @mkdir($d, 0755, true);
  $fn = preg_replace('/[^A-Za-z0-9_-]+/', '-', $ref) . '.' . $ext;
  $ok = is_uploaded_file($tmp) ? @move_uploaded_file($tmp, "$d/$fn") : @copy($tmp, "$d/$fn");
  return $ok ? $fn : '';
}
/** The address the owner's screens use for a filed photo (internal folders go through ifile.php). */
function wk_photo_url($slug, $photo, $thumb = false){
  if (!is_array($photo) || empty($photo['file'])) return '';
  $job = load_job($slug); $sec = null; $item = null;
  if ($job) foreach ((array)($job['sections'] ?? []) as $s) if ((string)($s['id'] ?? '') === (string)($photo['sec'] ?? '')){ $sec = $s; break; }
  // PH2: the photo's preview as the job has it now (Rotate gives it a new name), found by the photo's own file name
  if ($sec) foreach ((array)($sec['items'] ?? []) as $it) if ((string)($it['file'] ?? '') === (string)$photo['file']){ $item = $it; break; }
  $th = $item !== null ? (string)($item['thumb'] ?? '') : (string)($photo['thumb'] ?? '');
  $f = $thumb && $th !== '' ? $th : $photo['file'];
  if ($sec && function_exists('sec_file_url')) return sec_file_url($slug, $sec, $f) . (!$thumb && $item !== null && function_exists('photo_v') ? photo_v($item) : '');
  return 'data/' . rawurlencode($slug) . '/files/' . rawurlencode($f);
}

// ---------------------------------------------------------------- to-dos
/** Tick a to-do off from the app. Keeps the v3.4 rules (repeating to-dos make their next copy) without writing
    v3.4's own "Ticked off" line: the task's Activity line says it better ("Tomas finished it, 1h 12m"). */
function wk_todo_done($id, $slug, $byName){
  if (!function_exists('wt_mutate') || !function_exists('wt_file') || !function_exists('wt_norm')) return null;
  $hit = null;
  wt_mutate(wt_file(), function($list) use ($id, $slug, $byName, &$hit){
    foreach ($list as $i => $t){
      if (($t['id'] ?? '') !== $id) continue;
      $t = wt_norm($t);
      if ($t['job'] !== $slug || $t['done']) return false;
      $t['done'] = true; $t['done_ts'] = time(); $t['done_by'] = $byName; $t['updated_ts'] = time(); $t['top'] = false;
      $list[$i] = $t; $hit = $t;
      if ($t['repeat'] !== '' && $t['due'] !== ''){
        $n = $t; $n['id'] = function_exists('wt_id') ? wt_id('t') : ('t_' . bin2hex(random_bytes(5)));
        $n['done'] = false; $n['done_ts'] = 0; $n['done_by'] = ''; $n['created_ts'] = time(); $n['updated_ts'] = time();
        $step = $t['repeat'] === 'weekly' ? ' +7 days' : ' +1 month';
        $n['due'] = date('Y-m-d', strtotime($t['due'] . $step));
        while (strtotime($n['due']) < strtotime('today')) $n['due'] = date('Y-m-d', strtotime($n['due'] . $step));
        $list[] = $n;
      }
      return $list;
    }
    return false;
  });
  return $hit;
}

// ---------------------------------------------------------------- job costs
/** Put one closed day into the job's costs: crew and staff in the hours log (at the job's labor rate), the owner as a
    cost on his own line at the owner rate. Updates in place when the day is fixed later. Idempotent on the session. */
function wk_cost_session(array $s){
  if (!function_exists('wc_mutate_job') || (function_exists('costs_enabled') && !costs_enabled())) return false;
  if (empty($s['out']) || empty($s['in']) || !empty($s['offteam'])) return false;
  $slug = (string)$s['job']; $job = load_job($slug); if (!$job) return false;
  $sec = max(0, (int)$s['out'] - (int)$s['in']); $h = wk_hours($sec);
  $date = date('Y-m-d', (int)$s['in']);
  $span = wk_clock($s['in']) . ' to ' . wk_clock($s['out']);
  $sid = (string)$s['id'];
  if (($s['role'] ?? '') === 'owner'){
    $rate = (float)($s['rate'] ?? 0) ?: wk_owner_rate();
    $amt = round($h * $rate, 2);
    return wc_mutate_job($slug, function($d) use ($job, $sid, $date, $span, $h, $rate, $amt, $s){
      if (!$d['lines'] && function_exists('wc_seed_lines')) [$d] = wc_seed_lines($job, $d);
      $line = null; foreach ($d['lines'] as $l) if (($l['src_id'] ?? '') === 'owner_time'){ $line = $l; break; }
      if (!$line){ $line = ['id' => function_exists('wc_id') ? wc_id('l') : ('l_' . bin2hex(random_bytes(5))), 'label' => 'Your time on site', 'cat' => 'mgmt', 'planned' => 0, 'src' => 'plain', 'src_id' => 'owner_time', 'src_label' => 'Your hours from the Crew app, at your owner rate', 'note' => '']; $d['lines'][] = $line; }
      $entry = ['id' => 'm_crew_' . $sid, 'date' => $date, 'line' => $line['id'], 'amount' => $amt, 'vendor' => wk_first($s['name'] ?? 'Winston') . ' on site',
                'note' => $span . ', ' . rtrim(rtrim(number_format($h, 2), '0'), '.') . ' h at $' . rtrim(rtrim(number_format($rate, 2), '0'), '.') . '/h', 'who' => 'Crew app', 'ts' => time(), 'crew_session' => $sid];
      $found = false; foreach ($d['manual'] as $i => $m) if (($m['id'] ?? '') === $entry['id']){ $entry['line'] = $m['line']; $d['manual'][$i] = $entry; $found = true; }
      if (!$found) $d['manual'][] = $entry;
      return $d;
    });
  }
  return wc_mutate_job($slug, function($d) use ($job, $sid, $date, $span, $h, $s){
    if (!$d['lines'] && function_exists('wc_seed_lines')) [$d] = wc_seed_lines($job, $d);
    if (function_exists('wc_line_by_cat') && !wc_line_by_cat($d, 'labor')) $d['lines'][] = ['id' => function_exists('wc_id') ? wc_id('l') : ('l_' . bin2hex(random_bytes(5))), 'label' => 'Crew labor', 'cat' => 'labor', 'planned' => 0, 'src' => 'plain', 'src_id' => 'labor', 'src_label' => 'Hours logged on the job', 'note' => ''];
    $entry = ['id' => 'h_crew_' . $sid, 'date' => $date, 'who' => wk_first($s['name'] ?? 'Crew'), 'hours' => $h, 'rate' => 0, 'note' => 'Crew app: ' . $span, 'by' => 'Crew app', 'ts' => time(), 'crew_session' => $sid];
    $found = false; foreach ($d['hours'] as $i => $x) if (($x['id'] ?? '') === $entry['id']){ $d['hours'][$i] = $entry; $found = true; }
    if (!$found) $d['hours'][] = $entry;
    return $d;
  });
}

// ---------------------------------------------------------------- the app's writes
function wk_ok(array $extra = []){ return [200, ['ok' => true] + $extra]; }
function wk_err($code, $msg){ return [$code, ['ok' => false, 'error' => $msg]]; }
/** Can this person write to this job? [job|null, offteam(bool)]. An unknown or forbidden job is still recorded. */
function wk_job_for(array $u, $slug){
  if (!is_string($slug) || !valid_slug($slug)) return [null, true];
  $j = load_job($slug);
  if (!$j) return [null, true];
  if (function_exists('acc_job_archived') && acc_job_archived($j)) return [$j, true];   // ARC1: an archived job is locked. The hours still count; photos are held and nothing is written to the job
  return [$j, !wk_on_job($u, $j)];
}

function wk_clock_in(array $u, array $b){
  $sid = (string)($b['session'] ?? ''); if (!wk_id_ok($sid)) return wk_err(400, 'Which session?');
  $at = wk_ts($b['at'] ?? null); if (!$at) return wk_err(400, 'That clock-in time does not look right.');
  $slug = (string)($b['job'] ?? '');
  [$job, $off] = wk_job_for($u, $slug);
  $c = wk_coords($b['coords'] ?? null);
  $dist = null;
  if ($job && $c && ($site = wk_site($job))) $dist = wk_dist($c['lat'], $c['lng'], $site['lat'], $site['lng']);
  $p = wk_person($u); $new = false;
  wk_mutate_punches(function($s) use ($sid, $p, $slug, $job, $at, $c, $dist, $off, &$new){
    if (isset($s[$sid])) return false;   // already have it (a retry): nothing to do
    $site = $job ? wk_site($job) : null;
    $s[$sid] = ['id' => $sid, 'uid' => $p['id'], 'name' => $p['name'], 'role' => $p['role'], 'job' => $slug, 'job_name' => $job ? (string)($job['name'] ?? $slug) : 'A job the portal does not have',
                'in' => $at, 'out' => null, 'in_at' => $c, 'in_dist' => $dist, 'radius' => $site['radius'] ?? null, 'out_at' => null, 'out_dist' => null,
                'photos' => [], 'fixed_by' => '', 'offteam' => $off, 'rate' => $p['role'] === 'owner' ? wk_owner_rate() : null, 'created' => time(), 'updated' => time()];
    $new = true; return $s;
  });
  $s = wk_punches()[$sid] ?? null;
  if (!$s) return wk_err(500, 'Could not save. Try again.');
  if ($s['uid'] !== $p['id']) return wk_err(409, 'That session belongs to someone else.');
  return wk_ok();
}

function wk_task_start(array $u, array $b){
  $tid = (string)($b['task'] ?? ''); if (!wk_id_ok($tid)) return wk_err(400, 'Which task?');
  $at = wk_ts($b['at'] ?? null); if (!$at) return wk_err(400, 'That start time does not look right.');
  $title = wk_clean($b['title'] ?? '', 160); if ($title === '') return wk_err(400, 'The task needs a name.');
  $slug = (string)($b['job'] ?? ''); [$job, $off] = wk_job_for($u, $slug);
  $todo = is_string($b['todo'] ?? null) && wk_id_ok($b['todo']) ? $b['todo'] : null;
  $p = wk_person($u); $mine = true;
  wk_mutate_tasks(function($t) use ($tid, $p, $slug, $job, $off, $title, $todo, $at, &$mine){
    if (isset($t[$tid])){
      if ($t[$tid]['uid'] !== $p['id']){ $mine = false; return false; }
      if (in_array($at, $t[$tid]['starts'], true) || !empty($t[$tid]['done'])) return false;
      $t[$tid]['starts'][] = $at; sort($t[$tid]['starts']); $t[$tid]['updated'] = time(); return $t;
    }
    $t[$tid] = ['id' => $tid, 'uid' => $p['id'], 'name' => $p['name'], 'role' => $p['role'], 'job' => $slug, 'job_name' => $job ? (string)($job['name'] ?? $slug) : 'A job the portal does not have',
                'title' => $title, 'todo' => $todo, 'custom' => $todo === null, 'starts' => [$at], 'finished' => null, 'seconds' => null, 'note' => '', 'photo' => null,
                'done' => false, 'offteam' => $off, 'tpl_added' => false, 'created' => time(), 'updated' => time()];
    return $t;
  });
  return $mine ? wk_ok() : wk_err(409, 'That task belongs to someone else.');
}

function wk_task_finish(array $u, array $b, array $files){
  $tid = (string)($b['task'] ?? ''); if (!wk_id_ok($tid)) return wk_err(400, 'Which task?');
  $at = wk_ts($b['at'] ?? null); if (!$at) return wk_err(400, 'That finish time does not look right.');
  $p = wk_person($u);
  $t = wk_tasks()[$tid] ?? null;
  if ($t && $t['uid'] !== $p['id']) return wk_err(409, 'That task belongs to someone else.');
  if ($t && !empty($t['done'])) return wk_ok(['already' => true]);
  if (!$t){   // the start never reached us (it should have: the phone sends in order), so make it from what we have
    $st = wk_task_start($u, ['task' => $tid, 'job' => $b['job'] ?? '', 'title' => $b['title'] ?? 'Task', 'todo' => $b['todo'] ?? null, 'at' => ((float)($b['at'] ?? 0)) - 1000 * max(0, (float)($b['seconds'] ?? 0))]);
    if ($st[0] !== 200) return $st;
    $t = wk_tasks()[$tid] ?? null; if (!$t) return wk_err(500, 'Could not save. Try again.');
  }
  $f = $files['photo0'] ?? null;
  if (!$f) return wk_err(400, 'A finished task needs its photo.');
  [$ext, $perr] = wk_photo_check($f); if ($perr) return wk_err(400, $perr);
  $sec = is_numeric($b['seconds'] ?? null) ? (int)round((float)$b['seconds']) : ($at - (int)($t['starts'][0] ?? $at));
  $sec = max(0, min($sec, 24 * 3600));
  $note = wk_clean($b['note'] ?? '', 500);
  $slug = (string)$t['job'];
  $photo = null;
  if (empty($t['offteam'])){
    $label = date('M j', $at) . ', ' . wk_first($p['name']) . ': ' . $t['title'] . ' (' . wk_dur($sec) . ')';
    $filed = wk_file_photos($slug, [[(string)$f['tmp_name'], $ext, $label, 'task:' . $tid]]);
    $photo = $filed['task:' . $tid] ?? null;
    if (!$photo) return wk_err(500, 'Could not file the photo. Try again.');
  } else {
    $held = wk_hold_photo((string)$f['tmp_name'], $ext, 'task-' . $tid);
    $photo = $held !== '' ? ['held' => $held] : null;
  }
  $first = false;
  wk_mutate_tasks(function($all) use ($tid, $at, $sec, $note, $photo, &$first){
    if (!isset($all[$tid]) || !empty($all[$tid]['done'])) return false;
    $all[$tid]['done'] = true; $all[$tid]['finished'] = $at; $all[$tid]['seconds'] = $sec; $all[$tid]['note'] = $note; $all[$tid]['photo'] = $photo; $all[$tid]['updated'] = time();
    $first = true; return $all;
  });
  if ($first && empty($t['offteam'])){
    $ticked = $t['todo'] ? wk_todo_done($t['todo'], $slug, $p['name']) : null;
    wk_job_write($slug, function(&$job) use ($p, $t, $sec, $note, $ticked){
      $txt = $p['first'] . ' finished ' . $t['title'] . ', ' . wk_dur($sec) . ($note !== '' ? '. Note: ' . mb_substr($note, 0, 140) : '') . ($ticked ? ' (to-do ticked off)' : '');
      wk_log($job, $p['first'], $txt); return true;
    });
  }
  return wk_ok();
}

function wk_close_note(array $s){ return wk_first($s['name']) . ' was on site ' . wk_clock($s['in']) . ' to ' . wk_clock($s['out']) . ', ' . wk_dur($s['out'] - $s['in']); }

function wk_clock_out(array $u, array $b, array $files){
  $sid = (string)($b['session'] ?? ''); if (!wk_id_ok($sid)) return wk_err(400, 'Which session?');
  $at = wk_ts($b['at'] ?? null); if (!$at) return wk_err(400, 'That clock-out time does not look right.');
  $p = wk_person($u);
  $s = wk_punches()[$sid] ?? null;
  if ($s && $s['uid'] !== $p['id']) return wk_err(409, 'That session belongs to someone else.');
  if ($s && !empty($s['out']) && ($s['fixed_by'] ?? '') === '') return wk_ok(['already' => true]);
  if (!$s){   // the clock-in never reached us: keep the day anyway, flagged, so the hours are not lost
    $r = wk_clock_in($u, ['session' => $sid, 'job' => $b['job'] ?? '', 'at' => $b['at'] ?? null, 'coords' => null]);
    if ($r[0] !== 200) return $r;
    wk_mutate_punches(function($all) use ($sid){ if (!isset($all[$sid])) return false; $all[$sid]['in_missing'] = true; return $all; });
    $s = wk_punches()[$sid] ?? null; if (!$s) return wk_err(500, 'Could not save. Try again.');
  }
  if ($at < (int)$s['in']) $at = (int)$s['in'];
  // the exit photos first, so a retry after a failure finds them already filed and files nothing twice
  $shots = []; $errs = [];
  for ($i = 0; $i < 3; $i++){
    $f = $files['photo' . $i] ?? null; if (!$f) continue;
    [$ext, $perr] = wk_photo_check($f); if ($perr){ $errs[] = $perr; continue; }
    $shots[] = [(string)$f['tmp_name'], $ext, date('M j', $at) . ', ' . wk_first($p['name']) . ' leaving: ' . (WK_EXIT_LABELS[$i] ?? ('Photo ' . ($i + 1))), 'out:' . $sid . ':' . $i];
  }
  if ($errs && !$shots) return wk_err(400, $errs[0]);
  $photos = [];
  if ($shots){
    if (empty($s['offteam'])){ $filed = wk_file_photos((string)$s['job'], $shots); foreach ($filed as $ph) $photos[] = $ph; if (count($filed) < count($shots)) return wk_err(500, 'Could not file the photos. Try again.'); }
    else foreach ($shots as [$tmp, $ext, $label, $ref]){ $h = wk_hold_photo($tmp, $ext, str_replace(':', '-', $ref)); if ($h !== '') $photos[] = ['held' => $h]; }
  }
  $c = wk_coords($b['coords'] ?? null);
  $dist = null; $job = load_job((string)$s['job']);
  if ($job && $c && ($site = wk_site($job))) $dist = wk_dist($c['lat'], $c['lng'], $site['lat'], $site['lng']);
  $closed = null;
  wk_mutate_punches(function($all) use ($sid, $at, $c, $dist, $photos, &$closed){
    if (!isset($all[$sid])) return false;
    if (!empty($all[$sid]['out']) && ($all[$sid]['fixed_by'] ?? '') === '') return false;
    $all[$sid]['out'] = $at; $all[$sid]['out_at'] = $c; $all[$sid]['out_dist'] = $dist; $all[$sid]['photos'] = $photos; $all[$sid]['fixed_by'] = ''; $all[$sid]['updated'] = time();
    $closed = $all[$sid]; return $all;
  });
  if ($closed && empty($closed['offteam'])){
    wk_cost_session($closed);
    $n = count($photos);
    wk_job_write((string)$closed['job'], function(&$job) use ($closed, $n){ wk_log($job, wk_first($closed['name']), wk_close_note($closed) . ($n ? '. ' . $n . ' exit photo' . ($n > 1 ? 's' : '') . ' in ' . WK_FOLDER : '')); return true; });
  }
  return wk_ok();
}

function wk_fix_out(array $u, array $b){
  $sid = (string)($b['session'] ?? ''); if (!wk_id_ok($sid)) return wk_err(400, 'Which session?');
  $at = wk_ts($b['at'] ?? null); if (!$at) return wk_err(400, 'That time does not look right.');
  $src = in_array($b['source'] ?? '', ['crew', 'suggested', 'camera'], true) ? (string)$b['source'] : 'crew';
  $p = wk_person($u);
  $s = wk_punches()[$sid] ?? null;
  if (!$s) return wk_ok(['unknown' => true]);   // nothing to fix here; let the phone move on
  if ($s['uid'] !== $p['id']) return wk_err(409, 'That session belongs to someone else.');
  if (!empty($s['out']) && ($s['fixed_by'] ?? '') === '') return wk_ok(['already' => true]);   // a real clock-out stands
  if ($at <= (int)$s['in'] || $at - (int)$s['in'] > 20 * 3600) return wk_err(400, 'That leaving time does not fit the day. Check it and try again.');
  $closed = null;
  wk_mutate_punches(function($all) use ($sid, $at, $src, &$closed){
    if (!isset($all[$sid])) return false;
    if ((int)($all[$sid]['out'] ?? 0) === $at && ($all[$sid]['fixed_by'] ?? '') === $src) return false;
    $all[$sid]['out'] = $at; $all[$sid]['fixed_by'] = $src; $all[$sid]['fixed_at'] = time(); $all[$sid]['updated'] = time();
    $closed = $all[$sid]; return $all;
  });
  if ($closed && empty($closed['offteam'])){
    wk_cost_session($closed);
    wk_job_write((string)$closed['job'], function(&$job) use ($closed){ wk_log($job, wk_first($closed['name']), wk_first($closed['name']) . ' fixed a missed clock-out on ' . date('D M j', (int)$closed['in']) . ': ' . wk_clock($closed['in']) . ' to ' . wk_clock($closed['out']) . ', ' . wk_dur($closed['out'] - $closed['in'])); return true; });
  }
  return wk_ok();
}

function wk_week_confirm(array $u, array $b){
  $w = wk_ts($b['week'] ?? null); $at = wk_ts($b['at'] ?? null);
  if (!$w || !$at) return wk_err(400, 'Which week?');
  $key = date('Y-m-d', wk_week_start($w)); $uid = (string)$u['id'];
  wk_mutate(wk_file('weeks'), function($d) use ($uid, $key, $at){ if (isset($d[$uid][$key])) return false; $d[$uid][$key] = $at; return $d; });
  return wk_ok();
}

function wk_set_password(array $u, array $b, $oldToken){
  if (!function_exists('user_set_own_password')) return wk_err(500, 'The portal cannot change passwords here.');
  $e = user_set_own_password((string)$u['id'], (string)($b['password'] ?? ''));
  if ($e !== '') return wk_err(400, $e);
  wk_tokens_revoke_user((string)$u['id']);   // every other phone signed in as this person has to sign in again
  $fresh = user_by_id((string)$u['id']);
  $tok = $fresh ? wk_token_issue($fresh) : '';
  if ($tok === '') return wk_err(500, 'Password saved. Sign in again with it.');
  return wk_ok(['token' => $tok]);
}

// ---------------------------------------------------------------- the owner's screens: reading the day
function wk_session_seconds(array $s, $now = null){ $now = $now ?? time(); $end = $s['out'] ?: $now; return max(0, (int)$end - (int)$s['in']); }
function wk_open_missed(array $s){ return empty($s['out']) && (int)$s['in'] < wk_day_start(); }
/** Who is where today, and what needs a look. */
function wk_today(){
  $now = time(); $d0 = wk_day_start($now);
  $S = wk_punches(); $T = wk_tasks();
  $people = [];   // uid => row
  $check = [];
  foreach ($S as $s){
    $open = empty($s['out']);
    $today = (int)$s['in'] >= $d0 || (!$open && (int)$s['out'] >= $d0);
    if (!$today && !($open)) continue;
    if ($open && (int)$s['in'] < $d0){   // left open from an earlier day: a missed clock-out
      $check[] = ['kind' => 'missed', 'who' => $s['name'], 'text' => wk_first($s['name']) . ' did not clock out on ' . date('D M j', (int)$s['in']) . ' (in at ' . wk_clock($s['in']) . ', ' . wk_job_name($s['job']) . ').', 'tag' => 'No clock-out'];
      continue;
    }
    $uid = $s['uid'];
    $row = $people[$uid] ?? ['uid' => $uid, 'name' => $s['name'], 'role' => $s['role'], 'job' => '', 'job_name' => '', 'in' => 0, 'seconds' => 0, 'photos' => 0, 'status' => 'left', 'task' => '', 'flags' => []];
    $row['seconds'] += wk_session_seconds($s, $now);
    $row['photos'] += count((array)($s['photos'] ?? []));
    if (!$row['in'] || (int)$s['in'] < $row['in']) $row['in'] = (int)$s['in'];
    if ($open || !$row['job']){ $row['job'] = $s['job']; $row['job_name'] = (string)($s['job_name'] ?? wk_job_name($s['job'])); }
    if ($open) $row['status'] = 'on';
    if (!empty($s['offteam'])) $row['flags'][] = 'Not on this job\'s team';
    if (is_numeric($s['in_dist']) && $s['radius'] && (int)$s['in_dist'] > 2 * (int)$s['radius']){
      $row['flags'][] = 'Clocked in ' . wk_far((int)$s['in_dist']) . ' from the site';
      $check[] = ['kind' => 'far', 'who' => $s['name'], 'text' => wk_first($s['name']) . ' clocked in ' . wk_far((int)$s['in_dist']) . ' from ' . (string)($s['job_name'] ?? '') . ' at ' . wk_clock($s['in']) . '.', 'tag' => 'Far from site'];
    }
    if (!empty($s['in_missing'])) $row['flags'][] = 'Clock-in never arrived';
    $people[$uid] = $row;
  }
  foreach ($T as $t){
    if (!empty($t['done']) && (int)$t['finished'] >= $d0 && isset($people[$t['uid']])) $people[$t['uid']]['photos'] += empty($t['photo']) ? 0 : 1;
    if (empty($t['done']) && isset($people[$t['uid']]) && $people[$t['uid']]['status'] === 'on' && (int)max($t['starts']) >= $d0) $people[$t['uid']]['task'] = $t['title'];
  }
  foreach ($people as &$r){
    $r['flags'] = array_values(array_unique($r['flags']));
    if ($r['seconds'] > 11 * 3600){ $r['flags'][] = 'Over 11 hours'; $check[] = ['kind' => 'long', 'who' => $r['name'], 'text' => wk_first($r['name']) . ' has ' . wk_dur($r['seconds']) . ' on the clock today.', 'tag' => 'Long day']; }
  } unset($r);
  // the crew who could be on site but are not
  $roster = [];
  if (function_exists('users_all')) foreach (users_all() as $u) if (($u['role'] ?? '') === 'crew' && !empty($u['active']) && !empty($u['hash'])) $roster[(string)$u['id']] = (string)($u['name'] ?? 'Crew');
  foreach ($roster as $uid => $name) if (!isset($people[$uid])) $people[$uid] = ['uid' => $uid, 'name' => $name, 'role' => 'crew', 'job' => '', 'job_name' => '', 'in' => 0, 'seconds' => 0, 'photos' => 0, 'status' => 'off', 'task' => '', 'flags' => []];
  $order = ['on' => 0, 'left' => 1, 'off' => 2];
  uasort($people, fn($a, $b) => ($order[$a['status']] <=> $order[$b['status']]) ?: strcasecmp($a['name'], $b['name']));
  $on = count(array_filter($people, fn($r) => $r['status'] === 'on'));
  $total = count($people);
  // labor by job this week
  $w0 = wk_week_start($now); $byJob = [];
  foreach ($S as $s){ if ((int)$s['in'] < $w0 || !empty($s['offteam'])) continue; if (!empty($s['out']) || (int)$s['in'] >= $d0){ $byJob[$s['job']] = ($byJob[$s['job']] ?? 0) + wk_session_seconds($s, $now); } }   // as on the Costs pages: a day on a job the person is not on counts nowhere
  arsort($byJob);
  return ['people' => array_values($people), 'on' => $on, 'total' => $total, 'seconds' => array_sum(array_column($people, 'seconds')),
          'photos' => array_sum(array_column($people, 'photos')), 'check' => $check, 'by_job' => $byJob];
}
function wk_far($m){ return $m >= 1609 ? round($m / 1609, 1) . ' miles' : number_format($m) . ' m'; }

/** Every finished task in a week, with the ones that ran long and the ones the crew made up. */
function wk_task_norm($title){ return trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9 ]+/', ' ', strtolower((string)$title)))); }
function wk_task_week($weekStart, $jobFilter = ''){
  $w0 = (int)$weekStart; $w1 = strtotime('+7 days', $w0);
  $T = wk_tasks(); $rows = []; $hist = [];
  foreach ($T as $t){ if (empty($t['done']) || $t['seconds'] === null) continue; $hist[wk_task_norm($t['title'])][] = $t; }
  $tplTitles = [];
  if (function_exists('todo_templates_all')) foreach (todo_templates_all() as $tp) foreach ($tp['stages'] as $st) foreach ($st['steps'] as $sp) $tplTitles[wk_task_norm($sp['title'])] = true;
  $long = []; $new = [];
  foreach ($T as $t){
    if (empty($t['done']) || (int)$t['finished'] < $w0 || (int)$t['finished'] >= $w1) continue;
    if ($jobFilter !== '' && $t['job'] !== $jobFilter) continue;
    $k = wk_task_norm($t['title']);
    $past = array_filter($hist[$k] ?? [], fn($x) => $x['id'] !== $t['id'] && $x['job'] !== $t['job'] && (int)$x['finished'] < (int)$t['finished']);
    $avg = null; $over = 0;
    if (count($past) >= 2){ $avg = (int)round(array_sum(array_column($past, 'seconds')) / count($past)); if ($t['seconds'] > $avg * 1.3 && $t['seconds'] - $avg >= 900){ $over = $t['seconds'] - $avg; } }
    $r = $t + ['avg' => $avg, 'over' => $over, 'n_past' => count($past)];
    $rows[] = $r;
    if ($over) $long[] = $r;
    if (!empty($t['custom']) && empty($t['tpl_added']) && !isset($tplTitles[$k])) $new[$k] = $new[$k] ?? $r;
  }
  usort($rows, fn($a, $b) => (int)$b['finished'] <=> (int)$a['finished']);
  return ['rows' => $rows, 'long' => $long, 'new' => array_values($new)];
}
/** A week of hours per person, day by day. */
function wk_timesheet($weekStart){
  $w0 = (int)$weekStart; $w1 = strtotime('+7 days', $w0); $now = time();
  $out = []; $weeks = wk_weeks(); $key = date('Y-m-d', $w0);
  foreach (wk_punches() as $s){
    if ((int)$s['in'] < $w0 || (int)$s['in'] >= $w1) continue;
    $uid = $s['uid'];
    $out[$uid] = $out[$uid] ?? ['uid' => $uid, 'name' => $s['name'], 'role' => $s['role'], 'days' => array_fill(0, 7, 0), 'total' => 0, 'open' => 0, 'fixed' => 0, 'confirmed' => (int)($weeks[$uid][$key] ?? 0), 'sessions' => []];
    $di = max(0, min(6, (int)date('N', (int)$s['in']) - 1));   // Monday is 0; by the calendar, so a clock change never shifts a day
    if (empty($s['out'])){ if (wk_open_missed($s)) { $out[$uid]['open']++; continue; } }
    $sec = wk_session_seconds($s, $now);
    $out[$uid]['days'][$di] += $sec; $out[$uid]['total'] += $sec;
    if (($s['fixed_by'] ?? '') !== '') $out[$uid]['fixed']++;
    $out[$uid]['sessions'][] = $s;
  }
  uasort($out, fn($a, $b) => strcasecmp($a['name'], $b['name']));
  return array_values($out);
}
function wk_timesheet_csv($weekStart){
  $w0 = (int)$weekStart; $w1 = strtotime('+7 days', $w0);
  $rows = [['Person', 'Role', 'Job', 'Date', 'In', 'Out', 'Hours', 'Fixed by', 'Clock-in distance from site (m)']];
  $S = wk_punches(); usort($S, fn($a, $b) => strcasecmp($a['name'], $b['name']) ?: ((int)$a['in'] <=> (int)$b['in']));
  foreach ($S as $s){
    if ((int)$s['in'] < $w0 || (int)$s['in'] >= $w1) continue;
    $rows[] = [$s['name'], ucfirst($s['role']), (string)($s['job_name'] ?? $s['job']), date('Y-m-d', (int)$s['in']), wk_clock($s['in']), $s['out'] ? wk_clock($s['out']) : 'not clocked out',
               $s['out'] ? number_format(wk_hours((int)$s['out'] - (int)$s['in']), 2) : '', (string)($s['fixed_by'] ?? ''), is_numeric($s['in_dist'] ?? null) ? (string)$s['in_dist'] : ''];
  }
  $fh = fopen('php://temp', 'r+');
  foreach ($rows as $r){ foreach ($r as &$c){ $c = (string)$c; if ($c !== '' && strpbrk($c[0], '=+-@') !== false) $c = "'" . $c; } unset($c); fputcsv($fh, $r, ',', '"', ''); }
  rewind($fh); $csv = stream_get_contents($fh); fclose($fh);
  return $csv;
}
/** Add a task the crew made up to a to-do template, as a step in the chosen stage (made when missing). */
function wk_task_to_template($taskId, $tplId, $stageName){
  if (!function_exists('todo_template_get') || !function_exists('todo_template_save')) return 'To-do templates are not available.';
  $t = wk_tasks()[$taskId] ?? null; if (!$t) return 'That task is not there any more.';
  $tpl = todo_template_get((string)$tplId); if (!$tpl) return 'Pick a template.';
  $stageName = wk_clean($stageName, 80) ?: 'Crew tasks';
  $placed = false;
  foreach ($tpl['stages'] as &$st){ if (strcasecmp($st['name'], $stageName) === 0){ $st['steps'][] = ['title' => $t['title'], 'from' => 'start', 'days' => 0, 'who' => 'owner', 'client_vis' => false]; $placed = true; break; } } unset($st);
  if (!$placed) $tpl['stages'][] = ['name' => $stageName, 'steps' => [['title' => $t['title'], 'from' => 'start', 'days' => 0, 'who' => 'owner', 'client_vis' => false]]];
  [$saved, $err] = todo_template_save($tpl);
  if (!$saved) return $err ?: 'Could not save the template.';
  $k = wk_task_norm($t['title']);
  wk_mutate_tasks(function($all) use ($k){ $ch = false; foreach ($all as $id => $x) if (!empty($x['custom']) && wk_task_norm($x['title']) === $k){ $all[$id]['tpl_added'] = true; $ch = true; } return $ch ? $all : false; });
  return '';
}

// ---------------------------------------------------------------- who may see the owner screens
function crew_can_see(){
  if (!crew_enabled() || !function_exists('is_admin') || !is_admin()) return false;
  $u = function_exists('current_user') ? current_user() : null;
  if (!$u) return false;
  return !empty($u['passcode']) || ($u['role'] ?? '') === 'owner';
}

// ---------------------------------------------------------------- Job details: where the site is
/** Parse a pasted Google Maps pin or link: "36.1627, -86.7816", ".../@36.16,-86.78,17z", "?q=36.16,-86.78", "!3d36.16!4d-86.78". */
function wk_parse_pin($s){
  $s = trim((string)$s);
  if (preg_match('/!3d(-?\d{1,2}\.\d+)!4d(-?\d{1,3}\.\d+)/', $s, $m)) return [(float)$m[1], (float)$m[2]];
  if (preg_match('/@(-?\d{1,2}\.\d+),\s*(-?\d{1,3}\.\d+)/', $s, $m)) return [(float)$m[1], (float)$m[2]];
  if (preg_match('/[?&](?:q|ll|query|destination)=(-?\d{1,2}\.\d+)(?:,|%2C)\s*(-?\d{1,3}\.\d+)/i', $s, $m)) return [(float)$m[1], (float)$m[2]];
  if (preg_match('/^\(?\s*(-?\d{1,2}\.\d+)\s*[, ]\s*(-?\d{1,3}\.\d+)\s*\)?$/', $s, $m)) return [(float)$m[1], (float)$m[2]];
  return null;
}
/** Save (or clear) the job's site. $in: lat, lng, radius, note, address, area, src. Returns [site|null, error]. */
function wk_site_save($slug, array $in){
  if (!valid_slug((string)$slug) || !load_job($slug)) return [null, 'No such job.'];
  if (!empty($in['clear'])){
    wk_job_write($slug, function(&$j){ unset($j['site']); log_activity($j, 'note', 'Crew app site location cleared', ''); return true; });
    return [null, ''];
  }
  $lat = $in['lat'] ?? null; $lng = $in['lng'] ?? null;
  if ((!is_numeric($lat) || !is_numeric($lng)) && trim((string)($in['pin'] ?? '')) !== ''){ $p = wk_parse_pin($in['pin']); if ($p){ [$lat, $lng] = $p; $in['src'] = 'pin'; } }
  if (!is_numeric($lat) || !is_numeric($lng) || abs((float)$lat) > 90 || abs((float)$lng) > 180 || ((float)$lat == 0.0 && (float)$lng == 0.0)) return [null, 'That location could not be read. Use the job address, or paste a Google Maps pin like 36.1627, -86.7816.'];
  $r = (int)round((float)($in['radius'] ?? WK_RADIUS_DEFAULT));
  if ($r < WK_RADIUS_MIN || $r > WK_RADIUS_MAX) return [null, 'Keep the radius between ' . WK_RADIUS_MIN . ' and ' . number_format(WK_RADIUS_MAX) . ' metres.'];
  $site = ['lat' => round((float)$lat, 6), 'lng' => round((float)$lng, 6), 'radius' => $r, 'note' => wk_clean($in['note'] ?? '', 240),
           'address' => wk_clean($in['address'] ?? '', 160), 'area' => wk_clean($in['area'] ?? '', 60), 'src' => in_array($in['src'] ?? '', ['address', 'pin'], true) ? $in['src'] : 'pin',
           'set' => date('M j, Y'), 'by' => function_exists('user_first_name') ? (user_first_name() ?: 'Owner') : 'Owner'];
  $saved = wk_job_write($slug, function(&$j) use ($site){ $j['site'] = $site; log_activity($j, 'note', 'Crew app site set: ' . ($site['address'] !== '' ? $site['address'] . ', ' : '') . $site['radius'] . ' m around the pin', ''); return true; });
  return $saved ? [$site, ''] : [null, 'Could not save. Try again.'];
}

// ---------------------------------------------------------------- Logins: the crew card
/** Make a Crew login. Phone or email (or both); the phone number or the email is what they type in the app. */
function wk_crew_create($name, $phone, $email){
  if (!function_exists('users_all') || !function_exists('save_users') || !function_exists('users_lock_file')) return [null, null, 'The Logins screen is not available.'];
  $name = trim(mb_substr((string)$name, 0, 80)); $p = wk_phone($phone); $email = strtolower(trim((string)$email));
  if ($name === '') return [null, null, 'Give them a name.'];
  if (trim((string)$phone) !== '' && $p === '') return [null, null, 'That phone number does not look right. Use the 10 digits, like 615 555 0123.'];
  if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) return [null, null, 'That does not look like an email address.'];
  if ($p === '' && $email === '') return [null, null, 'Give a phone number or an email. That is what they sign in with.'];
  $temp = function_exists('user_temp_password') ? user_temp_password() : bin2hex(random_bytes(5));
  $u = ['id' => function_exists('user_new_id') ? user_new_id() : ('u_' . bin2hex(random_bytes(5))), 'name' => $name, 'email' => $email, 'phone' => $p, 'role' => 'crew',
        'hash' => password_hash($temp, PASSWORD_BCRYPT), 'must_change' => true, 'temp_expires' => time() + 7 * 86400, 'active' => true, 'created' => time(), 'last_login' => 0, 'app' => true];
  $err = '';
  $lock = @fopen(users_lock_file(), 'c'); if ($lock){ @chmod(users_lock_file(), 0600); flock($lock, LOCK_EX); }
  try {
    $list = users_all();
    foreach ($list as $x){
      if ($email !== '' && strtolower(trim((string)($x['email'] ?? ''))) === $email){ $err = 'Someone already uses that email address.'; break; }
      if ($p !== '' && wk_phone($x['phone'] ?? '') === $p && !empty($x['active'])){ $err = 'Someone already signs in with that phone number.'; break; }
    }
    if ($err === ''){ $list[] = $u; save_users($list); }
  } finally { if ($lock){ flock($lock, LOCK_UN); fclose($lock); } }
  return $err === '' ? [$u, $temp, ''] : [null, null, $err];
}
function wk_crew_set_phone($id, $phone){
  $p = wk_phone($phone); if (trim((string)$phone) !== '' && $p === '') return 'That phone number does not look right.';
  foreach (users_all() as $x) if ($p !== '' && ($x['id'] ?? '') !== $id && wk_phone($x['phone'] ?? '') === $p && !empty($x['active'])) return 'Someone already signs in with that phone number.';
  user_update($id, function($f) use ($p){ $f['phone'] = $p; return $f; });
  return '';
}
/** The crew card on the Logins screen (users.php). Owner only; users.php is already owner only. */
function wk_crew_card($csrf){
  if (!crew_enabled() || !function_exists('users_all')) return '';
  $flash = $_SESSION['wk_flash'] ?? ''; $err = $_SESSION['wk_err'] ?? ''; $temp = $_SESSION['wk_temp'] ?? null;
  unset($_SESSION['wk_flash'], $_SESSION['wk_err'], $_SESSION['wk_temp']);
  $crew = array_values(array_filter(users_all(), fn($u) => ($u['role'] ?? '') === 'crew'));
  usort($crew, fn($a, $b) => (empty($b['active']) <=> empty($a['active'])) ?: strcasecmp($a['name'] ?? '', $b['name'] ?? ''));
  $e = 'wk_esc'; $when = function($ts){ if (empty($ts)) return 'never'; $d = (int)((time() - $ts) / 86400); return $d === 0 ? 'today, ' . date('g:i a', $ts) : ($d === 1 ? 'yesterday' : ($d < 30 ? $d . ' days ago' : date('M j, Y', $ts))); };
  ob_start(); ?>
<section class="wk-crewcard" id="crew">
  <h2>Crew on the Wallaby Crew app</h2>
  <p class="intro">Crew sign in on the phone app with their <b>phone number or email</b> and a password. A Crew login works in the app
  only: it cannot open this office portal, prices, costs, Logins, or any job they are not on. You and the office use your own logins in the app too.</p>
  <?php if ($flash) echo '<div class="flash">' . $e($flash) . '</div>'; if ($err) echo '<div class="err">' . $e($err) . '</div>'; ?>
  <?php if (is_array($temp)){ ?>
  <div class="tempbox">
    <h3><?= !empty($temp['new']) ? 'Temporary password for ' : 'New temporary password for ' ?><?= $e($temp['name']) ?></h3>
    <div class="pw"><?= $e($temp['pw']) ?></div>
    <p style="font-size:14px;line-height:1.6"><b>Read this to them, or show them this screen. Do not email or text it.</b><br>
    In the Wallaby Crew app they type <b><?= $e($temp['login']) ?></b> and the password above. The app then asks them to choose their own password.</p>
    <p style="font-size:14px;color:var(--muted);line-height:1.6;margin-top:8px">This is the only time it is shown. It stops working after 7 days if they never use it; then press New password again.</p>
  </div>
  <?php } ?>
  <div class="card">
    <?php if (!$crew) echo '<p class="intro">No crew logins yet. Add the first one below.</p>'; ?>
    <?php foreach ($crew as $u){ $on = !empty($u['active']); $ph = wk_phone_fmt($u['phone'] ?? ''); $em = (string)($u['email'] ?? ''); $toks = $on ? wk_token_count($u['id']) : 0; ?>
    <div class="urow">
      <div class="uwho"><div class="n"><?= $e($u['name'] ?? 'Crew') ?> <span class="tag <?= $on ? 'crew' : 'off' ?>"><?= $on ? 'Crew' : 'Off' ?></span></div>
        <div class="e"><?= $e(trim($ph . ($ph !== '' && $em !== '' ? ' · ' : '') . $em) ?: 'No phone or email yet') ?></div>
        <div class="e">App: <?= empty($u['hash']) ? 'no password yet (press New password)' : (empty($u['app_last']) ? 'not signed in yet' : ('last signed in ' . $e($when($u['app_last'])) . ($toks ? ' · signed in on ' . $toks . ' phone' . ($toks > 1 ? 's' : '') : ''))) ?></div></div>
      <div class="uacts">
        <?php if ($on){ ?>
        <form method="post" action="crew.php" style="margin:0" onsubmit="return confirm('Make a new temporary password for <?= $e($u['name'] ?? '') ?>? They are signed out of the app straight away.')">
          <input type="hidden" name="act" value="crew_reset"><input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="id" value="<?= $e($u['id']) ?>">
          <button class="ghost small">New password</button></form>
        <form method="post" action="crew.php" style="margin:0" onsubmit="return confirm('Turn off the login for <?= $e($u['name'] ?? '') ?>? They are signed out of the app straight away.')">
          <input type="hidden" name="act" value="crew_off"><input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="id" value="<?= $e($u['id']) ?>">
          <button class="ghost small">Turn off</button></form>
        <details class="wk-edit"><summary class="ghost small">Change phone</summary>
          <form method="post" action="crew.php" class="wk-phoneform"><input type="hidden" name="act" value="crew_phone"><input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="id" value="<?= $e($u['id']) ?>">
          <input type="tel" name="phone" value="<?= $e($ph) ?>" placeholder="(615) 555-0123" inputmode="tel" aria-label="Phone number"><button class="ghost small">Save</button></form></details>
        <?php } else { ?>
        <form method="post" action="crew.php" style="margin:0"><input type="hidden" name="act" value="crew_on"><input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="id" value="<?= $e($u['id']) ?>"><button class="ghost small">Turn back on</button></form>
        <?php } ?>
      </div>
    </div>
    <?php } ?>
  </div>
  <h3 style="margin-top:6px">Add a crew member</h3>
  <div class="card">
    <form method="post" action="crew.php" class="wk-addcrew">
      <input type="hidden" name="act" value="crew_add"><input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
      <div class="wk-grid">
        <div class="wk-full"><label for="wk-n">Their name</label><input id="wk-n" type="text" name="name" maxlength="80" placeholder="Tomas Lopez" required></div>
        <div><label for="wk-p">Phone number</label><input id="wk-p" type="tel" name="phone" inputmode="tel" placeholder="(615) 555-0123"></div>
        <div><label for="wk-e">or email</label><input id="wk-e" type="email" name="email" placeholder="tomas@example.com"></div>
      </div>
      <p class="intro" style="margin-top:8px">Put them on each job's team (Team tab) with the same phone number or email, and set the site on Job details. The app shows them only those jobs.</p>
      <div style="margin-top:12px"><button class="wk-primary">Create the crew login</button></div>
    </form>
  </div>
</section>
<?php return ob_get_clean();
}
