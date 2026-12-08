<?php
// cph_api.php - pack CP2a (3 Nov 2026): the saves behind "Edit this page" (one job's client home, Way A) and
// Setup > Client portal (each brand's defaults, Way C). POST only, the office session's own token, the same site.
//   One job:     the owner and office staff (never sales, the team, a client or the crew). Written under the job's lock
//                and never marked updated, so the Jobs list order does not move.
//   Brand sets:  the owner only (portal_settings). A change here reaches jobs made from now on, never a job that
//                already has its copy.
// Answers JSON: {ok, msg, html}. html is the part of the page drawn again, so the screen shows exactly what was saved.
require_once __DIR__ . '/lib.php';
if (!function_exists('cph_brand_ok') && is_file(__DIR__ . '/cph_lib.php')) require_once __DIR__ . '/cph_lib.php';
if (is_file(__DIR__ . '/layout_lib.php')) require_once __DIR__ . '/layout_lib.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$out = function($code, array $a){ http_response_code($code); echo json_encode($a, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; };
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST'){ header('Allow: POST'); $out(405, ['ok' => false, 'msg' => 'Not allowed.']); }
if (!function_exists('cph_brand_ok') || !cph_view_load()) $out(500, ['ok' => false, 'msg' => 'The client page code is missing. Tell Claude.']);
portal_session();
if (!is_admin()) $out(403, ['ok' => false, 'msg' => 'Sign in to the office first.']);
if (!empty($_SESSION['wp_mustpw'])) $out(403, ['ok' => false, 'msg' => 'Set your new password first.']);
// the same site only
$host = strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
$from = (string)($_SERVER['HTTP_ORIGIN'] ?? '') !== '' ? (string)$_SERVER['HTTP_ORIGIN'] : (string)($_SERVER['HTTP_REFERER'] ?? '');
if ($from !== '' && strtolower((string)parse_url($from, PHP_URL_HOST)) !== $host) $out(403, ['ok' => false, 'msg' => 'Not allowed.']);
$tok = (string)($_SESSION['wp_csrf'] ?? '');
if ($tok === '' || !hash_equals($tok, (string)($_POST['csrf'] ?? ''))) $out(403, ['ok' => false, 'msg' => 'This page is out of date. Reload it and try again.']);

$act = (string)($_POST['act'] ?? '');
$list = function($k){ $v = json_decode((string)($_POST[$k] ?? ''), true); return is_array($v) ? $v : []; };

/* ------------------------------------------------------------------ brand defaults (Setup > Client portal) */
if (str_starts_with($act, 'b_')){
  if (!cph_can_settings()) $out(403, ['ok' => false, 'msg' => 'Only the owner can change the portal settings.']);
  $brand = (string)($_POST['brand'] ?? '');
  if (!in_array($brand, CPH_BRANDS, true)) $out(400, ['ok' => false, 'msg' => 'Pick Wallaby Pools or Wallaby Homes.']);
  $err = ''; $msg = 'Saved. Jobs you open from now on start with this.';
  if ($act === 'b_hero'){
    [$file, $err] = cph_hero_store($_FILES['photo'] ?? null, $brand);
    if ($err !== '') $out(400, ['ok' => false, 'msg' => $err, 'html' => cph_brand_card($brand)]);
    $fn = function(&$s) use ($file){ $s['hero_file'] = $file; return true; };
    $msg = 'Photo saved. Jobs you open from now on start with it.';
  } elseif ($act === 'b_hero_reset'){
    $fn = function(&$s){ $s['hero_file'] = ''; return true; };
    $msg = 'Back to the photo Wallaby shipped, for jobs you open from now on.';
  } elseif ($act === 'b_label'){
    $field = (string)($_POST['field'] ?? ''); $v = (string)($_POST['value'] ?? '');
    if ($field === 'cd'){ $v = cph_clip($v, 40); if ($v === '') $err = 'The countdown needs a few words, like "swim day".'; $fn = function(&$s) use ($v){ $s['countdown_label'] = $v; return true; }; }
    elseif (preg_match('/^t:([a-z]+)$/', $field, $m) && in_array($m[1], CPH_HOME, true)){ $k = $m[1]; $v = cph_clip($v, 60); if ($v === '') $err = 'A title cannot be empty.'; $fn = function(&$s) use ($k, $v){ $s['section_titles'][$k] = $v; return true; }; }
    else $err = 'That cannot be changed here.';
  } elseif ($act === 'b_stops'){
    $names = [];
    foreach ($list('names') as $n){ $n = cph_short($n); if ($n !== '') $names[] = $n; }   // 30 characters at most
    if (count($names) > 12) $err = 'Twelve stops at most. Ten read best.';
    $fn = function(&$s) use ($names){ $s['stop_names'] = $names; return true; };
    $msg = 'Stops saved. Jobs you open from now on start with them.';
  } elseif ($act === 'b_layout'){
    $order = array_values(array_filter($list('order'), fn($k) => in_array($k, CPH_HOME, true)));
    $hidden = array_values(array_intersect(CPH_HOME, $list('hidden')));
    $fn = function(&$s) use ($order, $hidden){ $s['layout'] = cph_layout_set_home($s['layout'], $order); $s['hidden'] = $hidden; return true; };
  } else $err = 'Unknown request.';
  if ($err !== '') $out(400, ['ok' => false, 'msg' => $err, 'html' => cph_brand_card($brand)]);
  [$ok] = cph_settings_update($brand, $fn);
  if (!$ok) $out(500, ['ok' => false, 'msg' => 'Could not save the setting. Try again.', 'html' => cph_brand_card($brand)]);
  $out(200, ['ok' => true, 'msg' => $msg, 'html' => cph_brand_card($brand)]);
}

/* ------------------------------------------------------------------ one job (the Client page tab) */
$slug = (string)($_POST['job'] ?? '');
$job = valid_slug($slug) ? load_job($slug) : null;
if (!$job) $out(404, ['ok' => false, 'msg' => 'That job was not found.']);
if (!cph_can_edit($job)) $out(403, ['ok' => false, 'msg' => 'Only Winston and the office can change a client\'s page.']);
if (!cph_brand_ok($job)) $out(400, ['ok' => false, 'msg' => 'This job\'s page is not The Journey (Pools and Homes jobs only).']);
$draw = function($j){ return cph_home_html($j, ['mode' => 'preview']); };
if ($act === 'render'){ $j = cph_open($job); $out(200, ['ok' => true, 'msg' => '', 'html' => $draw($j)]); }

$err = ''; $msg = 'Saved.';
$who = trim(explode(' ', trim((string)($job['client'] ?? '')))[0] ?? '');
$saved = cph_job_write($slug, function(&$j) use ($act, $list, &$err, &$msg){
  cph_stamp($j); cph_ids($j);   // a job with no copy yet gets it first; tasks without an id get one
  if (!isset($j['client_home']) || !is_array($j['client_home'])){ $err = 'This job\'s page is not The Journey.'; return false; }
  $ch = &$j['client_home'];
  $vm = cph_vm($j);
  $taskById = []; foreach ($vm['tasks'] as $t) if ($t['id'] !== '') $taskById[$t['id']] = $t;
  switch ($act){
    case 'label':
      $field = (string)($_POST['field'] ?? ''); $raw = (string)($_POST['value'] ?? '');
      if (preg_match('/^t:([a-z]+)$/', $field, $m) && in_array($m[1], CPH_HOME, true)){
        $v = cph_clip($raw, 60); if ($v === ''){ $err = 'A title cannot be empty. Type the words you want, or press Escape.'; return false; }
        $ch['section_titles'][$m[1]] = $v;
      } elseif ($field === 'cd'){
        $v = cph_clip($raw, 40); if ($v === ''){ $err = 'The countdown needs a few words, like "swim day".'; return false; }
        $ch['countdown']['label'] = $v;
      } elseif (preg_match('/^stop:(s-[a-f0-9]{8})$/', $field, $m)){
        $v = cph_short($raw); if ($v === ''){ $err = 'A stop needs a name.'; return false; }   // 30 characters at most, cut after a whole word
        if (!is_array($ch['stops'] ?? null)) $ch['stops'] = array_map(fn($s) => ['task_id' => $s['id'], 'label' => $s['label'], 'photo' => $s['photo']], array_values(array_filter($vm['stops'], fn($s) => $s['id'] !== '')));   // from now on this job's stops are its own list
        $hit = false;
        foreach ($ch['stops'] as $i => $s) if (($s['task_id'] ?? '') === $m[1]){ $ch['stops'][$i]['label'] = $v; $hit = true; }
        if (!$hit){ $err = 'That is not a stop on this job any more. Reload the page.'; return false; }
      } elseif ($field === 'line'){
        $ch['hero_line'] = cph_text($raw, 280);
        $msg = $ch['hero_line'] === '' ? 'Saved. The page writes this line from the schedule again.' : 'Saved.';
      } elseif ($field === 'vt'){ $ch['video']['title'] = cph_clip($raw, 80); }
      elseif ($field === 'vc'){ $ch['video']['caption'] = cph_text($raw, 240); }
      else { $err = 'That cannot be changed here.'; return false; }
      return true;
    case 'countdown':
      $id = (string)($_POST['task'] ?? '');
      if ($id !== '' && (!isset($taskById[$id]) || $taskById[$id]['date'] === '')){ $err = 'That task has no date, so it cannot be the countdown. Give it a date under Schedule first.'; return false; }
      $ch['countdown']['task_id'] = $id;
      $gl = (string)(((array)($vm['cd']['names'] ?? []))[0] ?? '');   // CP2a.3: picked for you = the task called like the job's last stop name or the countdown words (cph_countdown)
      $msg = $id === '' ? 'Saved. The countdown is picked for you again: ' . ($gl !== '' ? 'the ' . $gl . ' task.' : 'the last date on your own Schedule.') : 'Saved. The countdown counts to ' . $taskById[$id]['title'] . '. Change its words if they should match.';
      return true;
    case 'stops':
      if (!empty($_POST['reset'])){ $ch['stops'] = null; $msg = 'Saved. The stops are picked for you again.'; return true; }
      $out = []; $seen = [];
      foreach ($list('stops') as $s){
        $id = (string)($s['task_id'] ?? '');
        if (!isset($taskById[$id]) || isset($seen[$id])) continue;
        $seen[$id] = 1;
        $lbl = cph_short($s['label'] ?? ''); if ($lbl === '') $lbl = cph_short($taskById[$id]['title']);
        $ph = basename((string)($s['photo'] ?? '')); if ($ph !== '' && !cph_find($vm['photos'], $ph)) $ph = '';
        $out[] = ['task_id' => $id, 'label' => $lbl, 'photo' => $ph];
      }
      if (count($out) > CPH_MAX_STOPS){ $err = 'Ten stops at most. Untick a few and save again.'; return false; }
      $ch['stops'] = $out;
      $msg = $out ? 'Saved. ' . count($out) . ' stop' . (count($out) === 1 ? '' : 's') . ' on the road.' : 'Saved. No stops, so the road is off the page until you pick some.';
      return true;
    case 'hero':
      $f = basename((string)($_POST['file'] ?? ''));
      if ($f !== '' && !cph_find($vm['photos'], $f)){ $err = 'That photo is not in a folder the client can see.'; return false; }
      $ch['hero']['file'] = $f;
      $msg = $f === '' ? 'Saved. The page shows the brand photo.' : 'Saved. New photo at the top of the page.';
      return true;
    case 'video':
      $f = basename((string)($_POST['file'] ?? ''));
      if ($f !== '' && !cph_find($vm['videos'], $f)){ $err = 'That video is not in a folder the client can see.'; return false; }
      $ch['video']['file'] = $f;
      $msg = $f === '' ? 'Saved. No video on the page.' : 'Saved. The video is on the page.';
      return true;
    case 'layout':
      $order = array_values(array_filter($list('order'), fn($k) => is_string($k) && in_array($k, CPH_HOME, true)));
      $j['client_layout'] = cph_layout_set_home(function_exists('client_layout_order') ? client_layout_order($j) : ($j['client_layout'] ?? []), $order);
      $ch['hidden'] = array_values(array_intersect(CPH_HOME, $list('hidden')));
      return true;
  }
  $err = 'Unknown request.'; return false;
});
if ($err !== '') $out(400, ['ok' => false, 'msg' => $err, 'html' => $draw($saved ?: cph_open($job))]);
if (!$saved) $out(500, ['ok' => false, 'msg' => 'Could not save. Try again.']);
$out(200, ['ok' => true, 'msg' => $msg, 'html' => $draw($saved)]);
