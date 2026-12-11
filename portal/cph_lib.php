<?php
// cph_lib.php - pack CP2a (3 Nov 2026): the client home, "The Journey", for Wallaby Pools and Wallaby Homes.
//
// What it does
//   - The client's Overview on job.php becomes The Journey: a big photo with a countdown, the winding road of stops,
//     a video, this week on site, day by day for three weeks (with Add to my calendar), the client's Get ready list,
//     the library of guides, documents and payments. The brand (job['brand']) picks the skin and the wording.
//   - Every block is a key in layout_lib.php's CLIENT_BLOCKS, so the order lives in job['client_layout'] as before,
//     and job['client_home']['hidden'] says which blocks are switched off.
//   - Winston edits one job right on the page (admin.php, the Client page tab, "Edit this page": Way A) and sets the
//     brand defaults once in Setup > Client portal (cph_setup.php: Way C).
//   - A job COPIES its brand's defaults once (stamped): when it is made, when the installer runs, or the first time it
//     is opened if it was made some other way. After that the job is its own. A later change to a brand default never
//     changes a job that already has its copy (Winston, 3 Nov).
//   - Schedule tasks get a stable 'id' the first time one is needed, so stops and the countdown survive reordering.
//     Nothing is ever reordered here.
//   - Every write here goes through the job's own lock and never touches 'updated' or 'updated_ts', so the Jobs list
//     order does not move when this page is edited.
//
// CP2b (the plans board) and CP2c (the share page and starter guides) are not built. Their block keys ('plans',
// 'share') are reserved in the layout, and the settings and the job copy already carry their shape (cats,
// client_cats, heading, guides, share), so those packs only add code.
//
// Loaded from lib.php. Every function is guarded, so a second include is harmless.

if (!function_exists('cph_brand_ok')) {

define('CPH_V', 'CP2a');
define('CPH_TEL', '6292311117');                 // the Call Winston button (Winston, 3 Nov)
define('CPH_PHONE', '629-231-1117');
define('CPH_BRANDS', ['pools', 'homes']);       // roofing and anything else keep the page they have
// the blocks on the client home, in their default order (the editor lists these)
define('CPH_HOME', ['hero', 'road', 'video', 'week', 'days', 'ready', 'library', 'files', 'money', 'note']);
define('CPH_RESERVED', ['plans', 'share']);     // CP2b and CP2c
define('CPH_OLD', ['note', 'todos', 'schedule', 'quote', 'files', 'money', 'team', 'messages']);   // the blocks before CP2a, in their old order
define('CPH_LAYOUT', ['hero', 'road', 'video', 'week', 'days', 'ready', 'library', 'plans', 'files', 'money', 'share', 'note', 'todos', 'schedule', 'quote', 'team', 'messages']);
define('CPH_NAMES', [
  'hero' => 'Big photo and countdown', 'road' => 'The road of stops', 'video' => 'Video', 'week' => 'This week on site',
  'days' => 'Day by day', 'ready' => 'Get ready list', 'library' => 'Library', 'files' => 'Documents', 'money' => 'Payments',
  'note' => 'Pinned note',
]);
define('CPH_MAX_STOPS', 10);

/* ------------------------------------------------------------------ small helpers */
function cph_e($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function cph_clip($s, $max){
  $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)$s);
  $s = trim(preg_replace('/\s+/u', ' ', (string)$s));
  return function_exists('mb_substr') ? mb_substr($s, 0, $max) : substr($s, 0, $max);
}
function cph_text($s, $max){   // like cph_clip, but keeps line breaks (the hero line, captions)
  $s = str_replace(["\r\n", "\r"], "\n", (string)$s);
  $s = preg_replace('/[\x00-\x09\x0B-\x1F\x7F]+/u', ' ', $s);
  $s = trim(preg_replace("/\n{3,}/", "\n\n", $s));
  return function_exists('mb_substr') ? mb_substr($s, 0, $max) : substr($s, 0, $max);
}
// A stop name: at most $max characters (30 on the road), cut where a reader would: at a colon, a comma or a dash
// ("Crane day: the pool is set in place" -> "Crane day"), else after a whole word. Never an ellipsis. CP2a.2: only a
// colon followed by a space counts, so a time stays whole ("Pickup 10:30 crane on site and ..." -> "Pickup 10:30 crane
// on site"), and a bracket only with a space before it.
function cph_short($s, $max = 30){
  $s = cph_clip($s, 400);
  $len = fn($x) => function_exists('mb_strlen') ? mb_strlen($x) : strlen($x);
  $sub = fn($x, $n) => function_exists('mb_substr') ? mb_substr($x, 0, $n) : substr($x, 0, $n);
  if ($len($s) <= $max) return $s;
  if (preg_match('/^(.{3,}?)\s*(?::\s|;|,|\s\(|\s-\s|\s\x{2013}\s)/u', $s, $m) && $len(trim($m[1])) <= $max) return rtrim(trim($m[1]), ' .,;:-');
  $cut = $sub($s, $max + 1);
  $sp = strrpos($cut, ' ');
  $out = ($sp !== false && $sp >= 3) ? substr($cut, 0, $sp) : $sub($s, $max);
  $out = preg_replace('/(\s+(and|or|the|of|to|a|an|for|with|in|on|at|&))+$/iu', '', rtrim($out, ' .,;:-/&'));
  return rtrim($out, ' .,;:-/&');
}
function cph_words($n){ $w = ['None', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten']; return $w[$n] ?? (string)$n; }
function cph_ucfirst($s){ $s = (string)$s; return $s === '' ? '' : (function_exists('mb_strtoupper') ? mb_strtoupper(mb_substr($s, 0, 1)) . mb_substr($s, 1) : ucfirst($s)); }
function cph_brand_key($job){ $b = (string)($job['brand'] ?? 'homes'); return in_array($b, CPH_BRANDS, true) ? $b : 'homes'; }
function cph_brand_ok($job){
  if (defined('CPH_OFF') && CPH_OFF) return false;
  return is_array($job) && in_array((string)($job['brand'] ?? 'homes'), CPH_BRANDS, true);
}
function cph_brand_name($brand){
  if (defined('PORTAL_BRANDS') && isset(PORTAL_BRANDS[$brand]['name'])) return (string)PORTAL_BRANDS[$brand]['name'];
  return $brand === 'pools' ? 'Wallaby Pools' : 'Wallaby Homes';
}
// The portal's own clock is America/Chicago (lib.php); these say so themselves, whatever the server clock is.
function cph_tz(){ static $tz = null; if (!$tz) $tz = new DateTimeZone('America/Chicago'); return $tz; }
function cph_today(){ return (new DateTimeImmutable('now', cph_tz()))->format('Y-m-d'); }
function cph_ymd($s){ $s = trim((string)$s); return (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && checkdate((int)substr($s, 5, 2), (int)substr($s, 8, 2), (int)substr($s, 0, 4))) ? $s : ''; }
function cph_dt($ymd){ return new DateTimeImmutable($ymd . ' 00:00:00', cph_tz()); }
function cph_fmt($ymd, $f){ return $ymd === '' ? '' : cph_dt($ymd)->format($f); }
function cph_days_until($ymd){
  if ($ymd === '') return null;
  return (int)round((cph_dt($ymd)->getTimestamp() - cph_dt(cph_today())->getTimestamp()) / 86400);
}
function cph_range_text($a, $b){   // "Aug 12", "Nov 2 to 6", "Nov 30 to Dec 4"
  if ($a === '' && $b === '') return '';
  if ($a === '' || $b === '' || $a === $b) return cph_fmt($a ?: $b, 'M j');
  if (substr($a, 0, 7) === substr($b, 0, 7)) return cph_fmt($a, 'M j') . ' to ' . cph_fmt($b, 'j');
  return cph_fmt($a, 'M j') . ' to ' . cph_fmt($b, 'M j');
}

/* ------------------------------------------------------------------ who may do what */
// Editing one job's client page: the owner and office staff (all_jobs). Never sales, the team, a client or the crew.
function cph_can_edit($job = null){
  if (!function_exists('is_admin') || !is_admin() || !function_exists('current_user')) return false;
  $u = current_user(); if (!$u) return false;
  if (!in_array((string)($u['role'] ?? ''), ['owner', 'staff'], true)) return false;
  if (!function_exists('user_can') || !user_can('all_jobs', $u)) return false;
  if ($job && function_exists('user_can_open_job') && !user_can_open_job($job, $u)) return false;
  return true;
}
// The brand defaults (Setup > Client portal): the owner only, like every other portal-wide setting.
function cph_can_settings(){ return function_exists('is_admin') && is_admin() && function_exists('user_can') && user_can('portal_settings'); }

/* ------------------------------------------------------------------ brand defaults (Setup > Client portal) */
function cph_defaults($brand){
  $p = $brand === 'pools';
  return [
    'countdown_label' => $p ? 'swim day' : 'your keys',
    'stop_names' => $p ? ['Design', 'Permit', 'Dig day', 'Crane day', 'Plumbing and electric', 'Decking and coping', 'Swim day']
                       : ['Design', 'Permits', 'Demo and framing', 'Pipes, wires, walls', 'Cabinets and tile', 'Porch and paint', 'Your keys'],
    'section_titles' => [
      'hero' => $p ? 'Your pool' : 'Your home',
      'road' => $p ? "Your pool's journey" : "Your home's journey",
      'video' => $p ? 'Your pool on video' : 'Your home on video',
      'week' => 'This week on site',
      'days' => 'Day by day',
      'ready' => $p ? 'Get ready for swim day' : 'Your next choices',
      'library' => $p ? 'Your pool library' : 'Your home library',
      'files' => 'Documents',
      'money' => 'Payments',
      'note' => 'A note from us',
    ],
    'layout' => CPH_LAYOUT,
    'hidden' => [],
    'hero_file' => '',   // '' = the photo this pack ships (cph_pools.jpg / cph_homes.jpg)
    // CP2b (plans board) and CP2c (starter guides) read these; CP2a only keeps the shape ready
    'cats' => $p ? [['id' => 'c-pool', 'label' => 'The pool'], ['id' => 'c-around', 'label' => 'Around it']]
                 : [['id' => 'c-kitchen', 'label' => 'Kitchen'], ['id' => 'c-bath', 'label' => 'Bath'], ['id' => 'c-outside', 'label' => 'Outside']],
    'client_cats' => true,
    'heading' => 'Pin what you love. We will tell you what it takes.',
    'guides' => [],
  ];
}
function cph_settings_path(){ return DATA_DIR . '/client_home.json'; }
function cph_hero_dir(){ return DATA_DIR . '/client_home'; }
function cph_hero_name_ok($f){ return (bool)preg_match('/^hero-(pools|homes)-[a-f0-9]{10}\.jpg$/', (string)$f); }

function cph_layout_norm($list){
  $all = CPH_LAYOUT;
  if (defined('CLIENT_BLOCKS')) foreach (array_keys(CLIENT_BLOCKS) as $k) if (!in_array($k, $all, true)) $all[] = $k;
  $out = [];
  foreach ((is_array($list) ? $list : []) as $k) if (is_string($k) && in_array($k, $all, true) && !in_array($k, $out, true)) $out[] = $k;
  foreach ($all as $k) if (!in_array($k, $out, true)) $out[] = $k;
  return $out;
}
// the home blocks in the order the layout has them
function cph_layout_home($layout){ return array_values(array_filter(cph_layout_norm($layout), fn($k) => in_array($k, CPH_HOME, true))); }
// put the home blocks in a new order, each into a slot a home block had, leaving every other block where it is
function cph_layout_set_home($layout, $homeOrder){
  $layout = cph_layout_norm($layout);
  $order = [];
  foreach ((array)$homeOrder as $k) if (in_array($k, CPH_HOME, true) && !in_array($k, $order, true)) $order[] = $k;
  foreach (cph_layout_home($layout) as $k) if (!in_array($k, $order, true)) $order[] = $k;
  $i = 0;
  foreach ($layout as $pos => $k) if (in_array($k, CPH_HOME, true)) $layout[$pos] = $order[$i++];
  return $layout;
}
// The layout a job gets when it is stamped: the brand's. A job whose old blocks were put in an order of its own keeps that
// order among the old blocks (each goes into a slot an old block has in the brand layout).
function cph_layout_stamp($brandLayout, $saved){
  $out = cph_layout_norm($brandLayout);
  $saved = is_array($saved) ? array_values(array_filter($saved, fn($k) => in_array($k, CPH_OLD, true))) : [];
  $saved = array_values(array_unique($saved));
  if (!$saved) return $out;
  foreach (CPH_OLD as $k) if (!in_array($k, $saved, true)) $saved[] = $k;
  if ($saved === CPH_OLD) return $out;   // the old default order is not a choice Winston made
  $i = 0;
  foreach ($out as $pos => $k) if (in_array($k, CPH_OLD, true)) $out[$pos] = $saved[$i++];
  return $out;
}

function cph_norm_brand($brand, $raw){
  $d = cph_defaults($brand);
  $r = is_array($raw) ? $raw : [];
  $s = $d;
  $lbl = cph_clip($r['countdown_label'] ?? '', 40); if ($lbl !== '') $s['countdown_label'] = $lbl;
  if (isset($r['stop_names']) && is_array($r['stop_names'])){
    $names = [];
    foreach ($r['stop_names'] as $n){ $n = cph_short($n); if ($n !== '' && count($names) < 12) $names[] = $n; }
    $s['stop_names'] = $names;
  }
  foreach (CPH_HOME as $k){ $t = cph_clip($r['section_titles'][$k] ?? '', 60); if ($t !== '') $s['section_titles'][$k] = $t; }
  if (isset($r['layout'])) $s['layout'] = cph_layout_norm($r['layout']);
  if (isset($r['hidden']) && is_array($r['hidden'])) $s['hidden'] = array_values(array_intersect(CPH_HOME, $r['hidden']));
  $s['hero_file'] = cph_hero_name_ok($r['hero_file'] ?? '') ? (string)$r['hero_file'] : '';
  if (isset($r['cats']) && is_array($r['cats'])){   // CP2b fills these in; kept as given, tidied
    $cats = [];
    foreach ($r['cats'] as $c){ $id = preg_replace('/[^a-z0-9-]/', '', strtolower((string)($c['id'] ?? ''))); $l = cph_clip($c['label'] ?? '', 40); if ($id !== '' && $l !== '') $cats[] = ['id' => $id, 'label' => $l]; }
    $s['cats'] = $cats;
  }
  if (array_key_exists('client_cats', $r)) $s['client_cats'] = !empty($r['client_cats']);
  $h = cph_clip($r['heading'] ?? '', 120); if ($h !== '') $s['heading'] = $h;
  if (isset($r['guides']) && is_array($r['guides'])) $s['guides'] = array_values(array_filter(array_map('strval', $r['guides']), fn($g) => preg_match('/^[A-Za-z0-9_-]{1,40}$/', $g)));
  return $s;
}
function cph_settings_all(){
  $f = cph_settings_path();
  $raw = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
  $out = [];
  foreach (CPH_BRANDS as $b) $out[$b] = cph_norm_brand($b, is_array($raw) ? ($raw[$b] ?? null) : null);
  return $out;
}
function cph_settings($brand){ $all = cph_settings_all(); return $all[in_array($brand, CPH_BRANDS, true) ? $brand : 'homes']; }
// Change one brand's defaults under a lock. $fn gets the settings by reference; return false to leave them alone.
function cph_settings_update($brand, callable $fn){
  if (!in_array($brand, CPH_BRANDS, true)) return [false, null];
  if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0755, true);
  $lock = @fopen(DATA_DIR . '/client_home.lock', 'c');
  if (!$lock) return [false, null];
  flock($lock, LOCK_EX);
  $all = cph_settings_all();
  $cur = $all[$brand];
  $ok = false;
  if ($fn($cur) !== false){
    $all[$brand] = cph_norm_brand($brand, $cur);
    $all['_v'] = CPH_V; $all['_saved'] = time();
    $ok = function_exists('portal_write_json') ? (bool)portal_write_json(cph_settings_path(), $all) : false;
  }
  flock($lock, LOCK_UN); fclose($lock);
  return [$ok, cph_settings($brand)];
}

// A brand's default photo, uploaded on Setup > Client portal. Photos only; GD reads it and writes a fresh JPEG (nothing of
// the upload is kept but its pixels), at most 1600 px wide and 300 KB. Old ones are kept: jobs that copied one still use it.
function cph_hero_store($f, $brand){
  if (!in_array($brand, CPH_BRANDS, true)) return ['', 'Pick Wallaby Pools or Wallaby Homes.'];
  if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return ['', 'No photo arrived. Try again.'];
  if (($f['error'] ?? 0) !== UPLOAD_ERR_OK) return ['', 'The photo did not come through (it may be too big for the server). Try a smaller one.'];
  $tmp = (string)($f['tmp_name'] ?? '');
  if ($tmp === '' || !is_uploaded_file($tmp) || (int)@filesize($tmp) <= 0) return ['', 'No photo arrived. Try again.'];
  if ((int)filesize($tmp) > 15 * 1048576) return ['', 'That photo is over 15 MB. Pick a smaller one.'];
  if (!function_exists('imagecreatefromstring')) return ['', 'This server cannot read photos (GD is missing). Tell Claude.'];
  $info = @getimagesize($tmp);
  if (!$info || !in_array((int)($info[2] ?? 0), [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) return ['', 'That is not a photo. Pick a JPG, PNG or WebP picture.'];
  [$w, $h] = $info;
  if ($w < 400 || $h < 250) return ['', 'That photo is too small for the top of the page. Pick one at least 1200 px wide.'];
  if ($w * $h > 40000000) return ['', 'That photo is too big to work with. Pick one under 40 megapixels.'];
  $src = @imagecreatefromstring((string)file_get_contents($tmp));
  if (!$src) return ['', 'That photo could not be read. Try saving it as a JPG first.'];
  if ((int)$info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')){   // phones save sideways and say so in the file
    $ex = @exif_read_data($tmp); $or = (int)($ex['Orientation'] ?? 1);
    $rot = [3 => 180, 6 => -90, 8 => 90][$or] ?? 0;
    if ($rot){ $r = imagerotate($src, $rot, 0); if ($r){ imagedestroy($src); $src = $r; } }
  }
  $w = imagesx($src); $h = imagesy($src);
  $nw = min(1600, $w); $nh = (int)round($h * $nw / $w);
  $dst = imagecreatetruecolor($nw, $nh);
  imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
  imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
  imagedestroy($src);
  $dir = cph_hero_dir();
  if (!is_dir($dir) && !@mkdir($dir, 0755, true)) { imagedestroy($dst); return ['', 'Could not save the photo on the server. Tell Claude.']; }
  $name = 'hero-' . $brand . '-' . bin2hex(random_bytes(5)) . '.jpg';
  $ok = false;
  foreach ([82, 72, 62, 52] as $q){
    ob_start(); imagejpeg($dst, null, $q); $bytes = (string)ob_get_clean();
    if (strlen($bytes) <= 300 * 1024 || $q === 52){ $ok = @file_put_contents($dir . '/' . $name, $bytes) !== false; break; }
  }
  imagedestroy($dst);
  if (!$ok) return ['', 'Could not save the photo on the server. Tell Claude.'];
  @chmod($dir . '/' . $name, 0644);
  return [$name, ''];
}

/* ------------------------------------------------------------------ the job's own copy (the stamp) */
function cph_stamped($job){ return !empty($job['client_home']['copied_from_brand_at']); }
// The job's old blocks (the 8 before CP2a) in the order the job had them: its own saved order first, the rest as the
// portal listed them. Kept in the job's copy, so the blocks under the home keep their order whatever the home does.
function cph_old_order($saved){
  $out = [];
  foreach ((is_array($saved) ? $saved : []) as $k) if (is_string($k) && in_array($k, CPH_OLD, true) && !in_array($k, $out, true)) $out[] = $k;
  foreach (CPH_OLD as $k) if (!in_array($k, $out, true)) $out[] = $k;
  return $out;
}
function cph_old_order_of($job){
  $o = $job['client_home']['old_order'] ?? null;
  return cph_old_order(is_array($o) ? $o : null);
}
function cph_stamp_data($job){
  $brand = cph_brand_key($job);
  $s = cph_settings($brand);
  $now = time();
  $home = [
    'v' => CPH_V, 'brand' => $brand, 'copied_from_brand_at' => $now,
    'section_titles' => $s['section_titles'],
    'countdown' => ['task_id' => '', 'label' => $s['countdown_label']],   // '' = automatic: the task named like the last stop name or the countdown words (cph_countdown), worked out when shown
    'stop_names' => $s['stop_names'],
    'stops' => null,                                                        // null = automatic (see cph_stops)
    'hero' => ['file' => '', 'brand_file' => $s['hero_file']],
    'video' => ['file' => '', 'title' => '', 'caption' => ''],
    'hero_line' => '',
    'hidden' => $s['hidden'],
    'old_order' => cph_old_order($job['client_layout'] ?? null),   // the old blocks' order before CP2a (they keep it under the home)
    // CP2b and CP2c
    'plans' => ['heading' => $s['heading'], 'client_cats' => $s['client_cats'],
                'cats' => array_map(fn($c) => $c + ['by' => 'office', 'added' => $now], $s['cats']), 'pins' => []],
    'guides' => $s['guides'],
    'share' => ['on' => false],
  ];
  return [$home, cph_layout_stamp($s['layout'], $job['client_layout'] ?? null)];
}
// stamp a job in memory (only when it has no stamp yet); returns true when it changed
function cph_stamp(array &$job){
  if (!cph_brand_ok($job) || cph_stamped($job)) return false;
  [$home, $layout] = cph_stamp_data($job);
  $job['client_home'] = $home;
  $job['client_layout'] = $layout;
  return true;
}
// Schedule tasks get a stable id the first time one is needed. Order is never touched. Returns true when it changed.
function cph_ids(array &$job){
  if (!isset($job['schedule']) || !is_array($job['schedule'])) return false;
  $seen = []; $did = false;
  foreach ($job['schedule'] as $i => $t){
    if (!is_array($t)) continue;
    $id = (string)($t['id'] ?? '');
    if (!preg_match('/^s-[a-f0-9]{8}$/', $id) || isset($seen[$id])){
      do { $id = 's-' . bin2hex(random_bytes(4)); } while (isset($seen[$id]));
      $job['schedule'][$i]['id'] = $id; $did = true;
    }
    $seen[$id] = true;
  }
  return $did;
}
function cph_needs_ids($job){
  $seen = [];
  foreach ((array)($job['schedule'] ?? []) as $t){ $id = (string)($t['id'] ?? ''); if (!preg_match('/^s-[a-f0-9]{8}$/', $id) || isset($seen[$id])) return true; $seen[$id] = 1; }
  return false;
}
// Change one job under its lock (the same .lock job_update uses) WITHOUT marking it updated: the Jobs list sorts by
// 'updated_ts', and nothing here is news. $fn gets the fresh job by reference; return false to write nothing.
function cph_job_write($slug, callable $fn){
  if (!function_exists('valid_slug') || !valid_slug((string)$slug)) return null;
  $dir = DATA_DIR . '/' . $slug;
  if (!is_file($dir . '/job.json')) return null;
  $lock = @fopen($dir . '/.lock', 'c');
  if (!$lock) return null;
  flock($lock, LOCK_EX);
  $out = null;
  $job = load_job($slug);
  if ($job){
    $r = $fn($job);
    if ($r === false) $out = $job;
    elseif (portal_write_json($dir . '/job.json', $job)) $out = $job;
  }
  flock($lock, LOCK_UN); fclose($lock);
  return $out;
}
// A new job (admin.php, Odoo, a website lead): it copies its brand's defaults now.
function cph_new_job($new){
  if (!is_array($new) || !cph_brand_ok($new)) return $new;
  cph_stamp($new); cph_ids($new);
  return $new;
}
// Every time a job is opened (job.php for anyone, admin.php for the office): a job with no stamp yet (made by a path
// that does not stamp) gets one now, once, and tasks without an id get one. Returns the job as saved.
function cph_open($job){
  if (!is_array($job) || !cph_brand_ok($job)) return $job;
  if (cph_stamped($job) && !cph_needs_ids($job)) return $job;
  $fresh = cph_job_write((string)$job['slug'], function(&$j){ $a = cph_stamp($j); $b = cph_ids($j); return ($a || $b) ? true : false; });
  if ($fresh) return $fresh;
  cph_stamp($job); return $job;   // could not write: show it from an in-memory copy, never re-stamp a stamped job
}

/* ------------------------------------------------------------------ reading a job for the page */
// The job's own copy, tidied. Anything missing falls back to the wording this pack shipped, never to today's brand
// settings, so a later change in Setup can never reach a job that is already stamped.
function cph_home($job){
  $brand = cph_brand_key($job);
  $d = cph_defaults($brand);
  $c = is_array($job['client_home'] ?? null) ? $job['client_home'] : [];
  $titles = [];
  foreach (CPH_HOME as $k){ $t = cph_clip($c['section_titles'][$k] ?? '', 60); $titles[$k] = $t !== '' ? $t : $d['section_titles'][$k]; }
  $names = [];
  if (isset($c['stop_names']) && is_array($c['stop_names'])) foreach ($c['stop_names'] as $n){ $n = cph_short($n); if ($n !== '') $names[] = $n; }
  else $names = $d['stop_names'];
  $v = is_array($c['video'] ?? null) ? $c['video'] : [];
  return [
    'brand' => $brand, 'stamped' => !empty($c['copied_from_brand_at']),
    'titles' => $titles,
    'cd_label' => ($x = cph_clip($c['countdown']['label'] ?? '', 40)) !== '' ? $x : $d['countdown_label'],
    'cd_task' => (string)($c['countdown']['task_id'] ?? ''),
    'stop_names' => $names,
    'stops' => (isset($c['stops']) && is_array($c['stops'])) ? $c['stops'] : null,
    'hero_file' => basename((string)($c['hero']['file'] ?? '')),
    'hero_brand' => cph_hero_name_ok($c['hero']['brand_file'] ?? '') ? (string)$c['hero']['brand_file'] : '',
    'video_file' => basename((string)($v['file'] ?? '')), 'video_title' => cph_clip($v['title'] ?? '', 80), 'video_caption' => cph_text($v['caption'] ?? '', 240),
    'line' => cph_text($c['hero_line'] ?? '', 280),
    'hidden' => array_values(array_intersect(CPH_HOME, is_array($c['hidden'] ?? null) ? $c['hidden'] : [])),
  ];
}
function cph_order($job){
  $lay = function_exists('client_layout_order') ? client_layout_order($job) : cph_layout_norm($job['client_layout'] ?? null);
  return cph_layout_home($lay);
}
// the folders the client can see: never internal, never the inspector's, never one that is switched off
function cph_sections($job){
  $out = [];
  if (function_exists('acc_visible_folders')) return acc_visible_folders($job, 'client');   // CORE2: the rulebook says
  foreach ((array)($job['sections'] ?? []) as $sec){
    $vis = (string)($sec['vis'] ?? 'all');
    if (!in_array($vis, ['all', 'client', 'team'], true)) continue;
    if ((string)($sec['shown'] ?? 'show') === 'hide') continue;
    $out[] = $sec;
  }
  return $out;
}
function cph_item_ts($it){ $t = strtotime((string)($it['date'] ?? '')); return $t ?: 0; }
// every file the client can see, newest first: kind img | video | doc
function cph_files($job, $kind){
  $rows = []; $n = 0;
  foreach (cph_sections($job) as $sec){
    foreach ((array)($sec['items'] ?? []) as $it){
      $f = basename((string)($it['file'] ?? '')); if ($f === '') continue;
      $type = (string)($it['type'] ?? '');
      $k = $type === 'img' ? 'img' : ($type === 'video' ? 'video' : 'doc');
      if ($k !== $kind) continue;
      if ($k === 'doc' && !empty($it['contract']) && !empty($it['sig_req']) && empty($it['approval'])) continue;   // read and signed on the page, not downloaded
      $rows[] = ['file' => $f, 'thumb' => basename((string)($it['thumb'] ?? '')), 'label' => (string)(($it['label'] ?? '') !== '' ? $it['label'] : $f),
        'date' => (string)($it['date'] ?? ''), 'ts' => cph_item_ts($it), 'n' => $n++, 'folder' => (string)($sec['name'] ?? ''), 'sec' => (string)($sec['id'] ?? ''),
        'ext' => strtolower(pathinfo($f, PATHINFO_EXTENSION)), 'size' => (int)($it['size'] ?? 0)];
    }
  }
  usort($rows, fn($a, $b) => ($b['ts'] <=> $a['ts']) ?: ($b['n'] <=> $a['n']));
  return $rows;
}
function cph_file_url($job, $file){ return 'cfile.php?j=' . rawurlencode((string)$job['slug']) . '&f=' . rawurlencode((string)$file); }
function cph_find($rows, $file){ foreach ($rows as $r) if ($r['file'] === $file) return $r; return null; }

/* ------------------------------------------------------------------ the schedule: tasks, stops, countdown */
function cph_task_date($t){   // the one day a task stands for: a milestone's date, a task's first day
  $s = cph_ymd($t['start'] ?? ''); $e = cph_ymd($t['end'] ?? '');
  return $s !== '' ? $s : $e;
}
function cph_tasks($job){
  $out = [];
  foreach (array_values((array)($job['schedule'] ?? [])) as $i => $t){
    if (!is_array($t)) continue;
    $st = in_array($t['status'] ?? '', ['done', 'now', 'next', 'todo'], true) ? $t['status'] : 'next';
    $s = cph_ymd($t['start'] ?? ''); $e = cph_ymd($t['end'] ?? '');
    $ms = !empty($t['milestone']);
    if ($ms){ $s = $s !== '' ? $s : $e; $e = $s; }
    else { if ($s === '') $s = $e; if ($e === '') $e = $s; if ($s !== '' && $e < $s) [$s, $e] = [$e, $s]; }
    $out[] = ['i' => $i, 'id' => (string)($t['id'] ?? ''), 'title' => cph_clip($t['title'] ?? '', 120), 'status' => $st, 'ms' => $ms,
      'start' => $s, 'end' => $e, 'date' => $s, 'when' => cph_clip($t['when'] ?? '', 40),
      'trade' => !empty($t['trade'])];   // CP2a.2: a TR1.4 trade partner's row (it sits at the end of the list, whatever its date)
  }
  return $out;
}
function cph_norm_name($s){ return trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower((string)$s))); }
function cph_spread($list, $max){   // at most $max, evenly spread, first and last kept
  $n = count($list); if ($n <= $max) return array_values($list);
  $out = [];
  for ($k = 0; $k < $max; $k++) $out[] = $list[(int)round($k * ($n - 1) / ($max - 1))];
  return $out;
}
// The stops on the road. Chosen by Winston on this job (job['client_home']['stops']), or worked out:
//   1. the job's stop names (copied from the brand), each matched to a schedule task with that name (or a name that starts
//      with it, "Crane day: the pool is set in place"), when three or more match (a road needs three stops);
//   2. otherwise every task, when there are 8 or fewer;
//   3. otherwise the milestones, when there are three or more;
//   4. otherwise ten tasks spread evenly from the first to the last.
// The road runs in date order, whatever order the Schedule lists them in (TR1.4 adds a booked trade partner's row at the
// end of the list): dated stops by their first day; a stop with no date stays right after the stop listed before it,
// not counting trade partners' rows (CP2a.2: they sit at the end of the list whatever their date, so an undated task the
// office adds at the end comes after the office's own last dated task, not in the middle of the road).
// At most 10. Names at most 30 characters. Returns [stops, 'chosen'|'names'|'all'|'milestones'|'spread'|'none'].
function cph_date_order($list){
  $prev = ''; $keyed = [];
  foreach (array_values($list) as $k => $s){ if ($s['date'] !== '' && empty($s['trade'])) $prev = $s['date']; $keyed[] = [$s['date'] !== '' ? $s['date'] : $prev, $k, $s]; }
  usort($keyed, fn($a, $b) => strcmp($a[0], $b[0]) ?: ($a[1] <=> $b[1]));
  return array_column($keyed, 2);
}
function cph_stops($ch, $tasks, $photos = []){
  $byId = []; foreach ($tasks as $t) if ($t['id'] !== '') $byId[$t['id']] = $t;
  $pick = []; $how = 'none';
  if (is_array($ch['stops'])){
    $how = 'chosen';
    $want = [];
    foreach ($ch['stops'] as $s){ $id = (string)($s['task_id'] ?? ''); if (isset($byId[$id]) && !isset($want[$id])) $want[$id] = $s; }
    foreach ($tasks as $t) if ($t['id'] !== '' && isset($want[$t['id']])){
      $s = $want[$t['id']]; $lbl = cph_short($s['label'] ?? '');
      $pick[] = $t + ['label' => $lbl !== '' ? $lbl : cph_short($t['title']), 'photo' => basename((string)($s['photo'] ?? ''))];
    }
  } else {
    $used = []; $match = [];
    foreach ($ch['stop_names'] as $name){
      $nn = cph_norm_name($name); if ($nn === '') continue;
      foreach ($tasks as $t){
        if (isset($used[$t['i']])) continue;
        $tn = cph_norm_name($t['title']);
        if ($tn === $nn || str_starts_with($tn, $nn . ' ')){ $used[$t['i']] = true; $match[$t['i']] = $name; break; }
      }
    }
    if (count($match) >= 3){ $how = 'names'; foreach ($tasks as $t) if (isset($match[$t['i']])) $pick[] = $t + ['label' => cph_short($match[$t['i']]), 'photo' => '']; }
    elseif ($tasks && count($tasks) <= 8){ $how = 'all'; foreach ($tasks as $t) $pick[] = $t + ['label' => cph_short($t['title']), 'photo' => '']; }
    elseif ($tasks){
      $ms = array_values(array_filter($tasks, fn($t) => $t['ms']));
      $how = count($ms) >= 3 ? 'milestones' : 'spread';
      foreach ((count($ms) >= 3 ? $ms : $tasks) as $t) $pick[] = $t + ['label' => cph_short($t['title']), 'photo' => ''];
    }
  }
  $pick = cph_spread(cph_date_order($pick), CPH_MAX_STOPS);
  foreach ($pick as $k => $s){
    if ($s['label'] === '') $pick[$k]['label'] = 'Stop ' . ($k + 1);                                         // a task with no title
    if ($s['photo'] !== '' && !cph_find($photos, $s['photo'])) $pick[$k]['photo'] = '';                     // a photo the client can no longer see
  }
  return [$pick, $how];
}
// The countdown's goal (CP2a.2, CP2a.3). By date, never by where a task sits in the Schedule's list. Days in Chicago time.
// The hero's line ("Swim day: Friday, Nov 20"), the road's target and its diamond all use this same task.
//   1. the task Winston picked on this job (Way A) wins. If it has lost its date since, the page says "Dates to come".
//   2. otherwise the task named like the job's last stop name ("Swim day" for Pools, "Your keys" for Homes, or whatever
//      the brand's last stop was in Setup when the job got its copy), then like the countdown's own words (what the
//      client reads: "swim day", "your keys"). Matched the way stops are matched: the name, or a name that starts with
//      it; a stop's own name or its task's. A stop on the road first, then any task in the Schedule, so a goal task left
//      off the road still counts (CP2a.3). If that task has no date yet, the page says "Dates to come".
//   3. otherwise, with no task by those names, the office's own latest date in the Schedule (a trade partner's row, which
//      TR1.4 adds, is never the goal: CP2a.3; an early milestone is not either: CP2a.3);
//   4. otherwise the latest date in the Schedule (only trade partners' rows have dates).
// Returns days (null = Dates to come), date, id (the goal task, '' for none), auto (true unless 1), why
// ('pick'|'goal'|'latest'|'none'), goal (the last stop name), names (the names it looked for, as shown) and matched (the
// name that found the goal task, for 'goal').
function cph_countdown($ch, $tasks, $stops){
  $stopNames = is_array($ch['stop_names'] ?? null) ? array_values($ch['stop_names']) : [];
  $goal = $stopNames ? (string)$stopNames[count($stopNames) - 1] : '';
  $names = [];   // normalized => as shown
  foreach ([$goal, cph_ucfirst(cph_clip($ch['cd_label'] ?? '', 40))] as $nm){ $k = cph_norm_name($nm); if ($k !== '' && !isset($names[$k])) $names[$k] = $nm; }
  $out = function($t, $why, $matched = '') use ($goal, $names){
    $d = $t ? $t['date'] : '';
    return ['days' => $d !== '' ? cph_days_until($d) : null, 'date' => $d, 'id' => $t ? $t['id'] : '', 'auto' => $why !== 'pick', 'why' => $why,
      'goal' => $goal, 'names' => array_values($names), 'matched' => $matched, 'trade' => $t ? !empty($t['trade']) : false];
  };
  if ($ch['cd_task'] !== '') foreach ($tasks as $x) if ($x['id'] === $ch['cd_task']) return $out($x, 'pick');
  foreach ($names as $g => $shown){
    foreach ([$stops, $tasks] as $pool){
      $exact = null; $starts = null;   // the last such one; a name equal to it before one that only starts with it
      foreach ($pool as $x){
        $ns = [cph_norm_name($x['label'] ?? $x['title']), cph_norm_name($x['title'])];
        if (in_array($g, $ns, true)) $exact = $x;
        elseif (str_starts_with($ns[0], $g . ' ') || str_starts_with($ns[1], $g . ' ')) $starts = $x;
      }
      if ($exact || $starts) return $out($exact ?: $starts, 'goal', $shown);
    }
  }
  $t = null;
  foreach ($tasks as $x) if (empty($x['trade']) && $x['date'] !== '' && (!$t || $x['date'] >= $t['date'])) $t = $x;
  if ($t) return $out($t, 'latest');
  foreach ($tasks as $x) if ($x['date'] !== '' && (!$t || $x['date'] >= $t['date'])) $t = $x;
  if ($t) return $out($t, 'latest');
  return $out(null, 'none');
}
function cph_stop_status($s){ return $s['status'] === 'done' ? 'done' : ($s['status'] === 'now' ? 'now' : 'next'); }
function cph_stop_when($s, $isTarget){
  if ($isTarget && $s['date'] !== '') return cph_fmt($s['date'], 'D, M j');
  $r = $s['ms'] ? cph_fmt($s['date'], 'M j') : cph_range_text($s['start'], $s['end']);
  if ($r === '') $r = $s['when'];
  if ($s['status'] === 'now') return 'Now' . ($r !== '' ? ' · ' . $r : '');
  return $r;
}

/* ------------------------------------------------------------------ everything the page needs, worked out once */
function cph_vm($job){
  $ch = cph_home($job);
  $tasks = cph_tasks($job);
  // CP2a.2: a countdown task picked in Way A and since taken off the Schedule: the countdown is automatic again, and the
  // editor says so (it is not shown as picked)
  if ($ch['cd_task'] !== '' && !in_array($ch['cd_task'], array_column($tasks, 'id'), true)) $ch['cd_task'] = '';
  $photos = cph_files($job, 'img');
  [$stops, $how] = cph_stops($ch, $tasks, $photos);
  $cd = cph_countdown($ch, $tasks, $stops);
  if (!function_exists('nx_actions') && is_file(__DIR__ . '/nx_lib.php')) require_once __DIR__ . '/nx_lib.php'; if (function_exists('nx_cd_fix')) $cd = nx_cd_fix($cd, $tasks);   // NX1: a past "last date" is not swim day: Dates to come
  return ['job' => $job, 'ch' => $ch, 'tasks' => $tasks, 'stops' => $stops, 'how' => $how, 'cd' => $cd, 'photos' => $photos,
    'videos' => cph_files($job, 'video'), 'docs' => cph_files($job, 'doc'), 'brand' => $ch['brand']];
}

/* ------------------------------------------------------------------ the doors the patched files call */
// The drawing code (cph_view.php) is only read on the pages that draw: job.php, the Client page tab, Setup, the API.
function cph_view_load(){ if (!function_exists('cph_home_html') && is_file(__DIR__ . '/cph_view.php')) require_once __DIR__ . '/cph_view.php'; return function_exists('cph_home_html'); }
// job.php, client view: prints The Journey and then the job's other blocks in their order. Returns false (and prints
// nothing) for a job this pack does not draw, so job.php prints its blocks the old way.
function cph_client_page($job, $b, $CLB){
  if (!cph_brand_ok($job) || !cph_view_load()) return false;
  return cph_client_page_print($job, $b, is_array($CLB) ? $CLB : []);
}
// admin.php, the Client page tab. Returns false for a job this pack does not draw (the old tab shows instead).
function cph_admin_tab($job, $csrf){
  if (!cph_brand_ok($job) || !cph_view_load()) return false;
  cph_admin_tab_print($job, (string)$csrf);
  return true;
}

} // function_exists
