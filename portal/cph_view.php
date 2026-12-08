<?php
// cph_view.php - pack CP2a (3 Nov 2026): draws The Journey (the client home) for job.php and for the Client page tab.
// Read by cph_lib.php only when a page draws. The same markup is the client's page and Winston's preview, so "Done
// editing" shows exactly what the client sees. Every word on it is escaped; nothing here writes anything.

if (!function_exists('cph_home_html')) {

define('CPH_PAIRS', ['video' => 'week', 'ready' => 'library', 'files' => 'money']);   // side by side when next to each other

function cph_icon($n){
  $p = [
    'phone' => '<path d="M5 4h4l2 5-3 2a11 11 0 0 0 5 5l2-3 5 2v4a2 2 0 0 1-2 2A17 17 0 0 1 3 6a2 2 0 0 1 2-2"/>',
    'up' => '<path d="M12 16V4M6 10l6-6 6 6M4 20h16"/>',
    'play' => '<path d="M8 5v14l11-7z" fill="currentColor" stroke="none"/>',
    'cal' => '<rect x="4" y="5" width="16" height="15" rx="2"/><path d="M4 10h16M9 3v4M15 3v4"/>',
    'pen' => '<path d="M4 20h4L19 9l-4-4L4 16z"/><path d="M13 7l4 4"/>',
    'photo' => '<rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="9" cy="10" r="1.6"/><path d="m4 18 5-5 4 4 3-3 4 4"/>',
    'doc' => '<path d="M6 3h9l4 4v14H6zM14 3v5h5M9 13h7M9 17h5"/>',
    'dl' => '<path d="M12 4v12M6 10l6 6 6-6M4 20h16"/>',
  ];
  return '<svg class="cph-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($p[$n] ?? '') . '</svg>';
}
function cph_mark($brand, $size = 30){
  return $brand === 'pools'
    ? '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 30 30" aria-hidden="true"><path d="M3 18c4-4 8 4 12 0s8 4 12 0" fill="none" stroke="#2c6437" stroke-width="2"/><path d="M3 24c4-4 8 4 12 0s8 4 12 0" fill="none" stroke="#b08850" stroke-width="2"/></svg>'
    : '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 30 30" aria-hidden="true"><path d="M4 22 L15 6 L26 22" fill="none" stroke="#2c6437" stroke-width="2"/><path d="M9 22 V15 M21 22 V15" stroke="#b08850" stroke-width="2"/></svg>';
}
function cph_asset_v(){ return max((int)@filemtime(__DIR__ . '/cph.css'), (int)@filemtime(__DIR__ . '/cph.js'), 1); }
// an editable label: dashed underline and click to change, on Winston's preview only
function cph_ed($field, $text, $edit, $tag = 'span', $cls = ''){
  if (!$edit) return $cls !== '' ? '<' . $tag . ' class="' . $cls . '">' . cph_e($text) . '</' . $tag . '>' : cph_e($text);
  return '<' . $tag . ' class="cph-ed' . ($cls !== '' ? ' ' . $cls : '') . '" data-cph-ed="' . cph_e($field) . '" title="Click to change">' . cph_e($text) . '</' . $tag . '>';
}
function cph_thumb_saved($job, $file){ return is_file(DATA_DIR . '/' . $job['slug'] . '/thumbs/' . basename($file) . '.jpg'); }
// a PDF tile: the saved page-1 picture when CP1 has one, else the PDF shape (CP1 draws it on the client's page)
function cph_pdfbox($job, $row, $cls){
  $url = cph_file_url($job, $row['file']);
  $in = cph_thumb_saved($job, $row['file'])
    ? '<img class="cd-thumb" alt="" loading="lazy" src="cthumb.php?j=' . rawurlencode((string)$job['slug']) . '&amp;f=' . rawurlencode($row['file']) . '">'
    : '<span class="ph">PDF</span>';
  return '<span class="pdfthumb ' . $cls . '" data-pdf="' . cph_e($url) . '">' . $in . '</span>';
}
function cph_hero_img($vm){
  $job = $vm['job']; $ch = $vm['ch'];
  if ($ch['hero_file'] !== '' && ($p = cph_find($vm['photos'], $ch['hero_file']))) return [cph_file_url($job, $p['file']), $p['label'], true];
  if ($ch['hero_brand'] !== '' && is_file(cph_hero_dir() . '/' . $ch['hero_brand'])) return ['cph_img.php?f=' . rawurlencode($ch['hero_brand']), 'A finished ' . cph_brand_name($vm['brand']) . ' project', false];
  return [$vm['brand'] === 'pools' ? 'cph_pools.jpg' : 'cph_homes.jpg', $vm['brand'] === 'pools' ? 'A finished Wallaby plunge pool, the look of yours on swim day' : 'A Wallaby addition we finished, the standard we are building to', false];
}

// CP2a.2, CP2a.3: what the editor says the countdown counts to, and why, in plain words (cph_countdown has the rule)
function cph_cd_words($vm){
  $cd = $vm['cd']; $names = is_array($cd['names'] ?? null) ? $cd['names'] : [];
  $name = '';
  foreach ($vm['stops'] as $s) if ($s['id'] !== '' && $s['id'] === $cd['id']){ $name = $s['label']; break; }
  if ($name === '' || $cd['why'] === 'pick') foreach ($vm['tasks'] as $t) if ($t['id'] !== '' && $t['id'] === $cd['id']){ $name = $t['title']; break; }
  $undated = $cd['id'] !== '' && $cd['date'] === '' ? ', no date yet' : '';
  $none = $names ? 'no task is called ' . implode(' or ', $names) : '';
  switch ($cd['why']){
    case 'pick': return $name . $undated;
    case 'goal':
      $m = (string)($cd['matched'] ?? ''); $nn = cph_norm_name($name); $mm = cph_norm_name($m);
      if ($nn === $mm) return $name . $undated . ' (picked for you)';
      return $name . $undated . ' (picked for you: ' . (str_starts_with($nn, $mm . ' ') ? 'its name starts with ' . $m : 'the task called ' . $m) . ')';
    case 'latest_past': return function_exists('nx_cd_words') ? nx_cd_words($cd) : 'nothing yet';   // NX1
    case 'latest_done': return function_exists('nx_cd_words_done') ? nx_cd_words_done($cd) : $name;   // NX1
    case 'latest': return $name . ' (picked for you: ' . ($none !== '' ? $none . ', so ' : '') . (!empty($cd['trade']) ? 'the last date on the Schedule' : 'the last date on your own Schedule') . ')';
  }
  return 'nothing yet (' . ($none !== '' ? $none . ' and ' : '') . 'the Schedule has no dates)';
}

/* ------------------------------------------------------------------ the blocks. Each returns ['html' => .., 'empty' => bool] */
function cph_auto_line($vm){
  $label = cph_ucfirst($vm['ch']['cd_label']);
  $src = $vm['stops'] ?: array_map(fn($t) => $t + ['label' => $t['title']], $vm['tasks']);
  $now = array_values(array_filter($src, fn($s) => $s['status'] === 'now'));
  $next = null; foreach ($src as $s) if (in_array($s['status'], ['next', 'todo'], true)){ $next = $s; break; }
  $parts = [];
  if ($now) $parts[] = 'Happening now: ' . cph_e(implode(' and ', array_map(fn($s) => $s['label'], array_slice($now, 0, 2)))) . '.';
  elseif ($src && !$next) $parts[] = 'Every stop is done. Thank you for building with us.';
  if ($next && (!$now || $next['label'] !== $now[0]['label'])) $parts[] = 'Next up: ' . cph_e($next['label']) . '.';
  $parts[] = $vm['cd']['date'] !== '' ? cph_e($label) . ': <b>' . cph_e(cph_fmt($vm['cd']['date'], 'l, M j')) . '</b>.' : cph_e($label) . ': dates to come.';
  if (function_exists('nx_line_fix')) $parts = nx_line_fix($vm, $parts);   // NX1: a past last date is named by its own task
  if (function_exists('nx_hero_line') && ($nxl = nx_hero_line($vm['job'])) !== ''){ $parts = array_values(array_filter($parts, fn($p) => !str_starts_with($p, 'Next up: '))); array_unshift($parts, $nxl); }   // NX1: what waits on the client comes first
  return implode(' ', $parts);
}
function cph_b_hero($vm, $o){
  $edit = $o['edit']; $ch = $vm['ch']; $cd = $vm['cd'];
  [$src, $alt, $own] = cph_hero_img($vm);
  $h = '<div class="cph-hero"><div class="cph-hero-img"><img class="cph-kb" src="' . cph_e($src) . '" alt="' . cph_e($alt) . '" fetchpriority="high"></div>';
  if ($edit) $h .= '<button type="button" class="cph-btn cph-ghost cph-chg" data-cph-pick="hero">' . cph_icon('photo') . 'Change the photo</button>';
  $h .= '<div class="cph-hero-card cph-rise cph-r1">';
  $h .= '<div class="cph-lbl">' . cph_ed('t:hero', $ch['titles']['hero'], $edit) . ' &middot; Private Residence, Middle TN</div>';
  $d = $cd['days'];
  $lbl = cph_ed('cd', $ch['cd_label'], $edit);
  if (($cd['why'] ?? '') === 'latest_done' && (string)($cd['own'] ?? '') !== '') $lbl = cph_e($cd['own']);   // NX1: a done last date is ticked under its own name, never as swim day
  if ($d !== null && $d >= 0){
    $h .= '<div class="cph-count"><span class="cph-big" data-cph-n="' . (int)$d . '">' . (int)$d . '</span><span class="cph-dto">' . ($d === 1 ? 'day' : 'days') . ' to<br>' . $lbl . '</span></div>';
  } elseif ($d !== null){
    $h .= '<div class="cph-count cph-past"><span class="cph-dto"><span class="cph-tickmark" aria-hidden="true">&#10003;</span> ' . $lbl . '<br><small>' . cph_e(cph_fmt($cd['date'], 'l, M j')) . '</small></span></div>';
  } else {
    $h .= '<div class="cph-count cph-tbc"><span class="cph-dto">Dates to come<br><small>for ' . $lbl . '</small></span></div>';
  }
  if ($edit) $h .= '<div class="cph-edonly cph-cdpick"><button type="button" class="cph-link" data-cph-pick="countdown">' . cph_icon('cal') . 'Counts down to: ' . cph_e(cph_cd_words($vm)) . '</button></div>';
  $line = $ch['line'] !== '' ? nl2br(cph_e($ch['line'])) : cph_auto_line($vm);
  $h .= '<p class="cph-line">' . ($edit ? '<span class="cph-ed" data-cph-ed="line" data-cph-auto="' . ($ch['line'] === '' ? '1' : '0') . '" title="Click to write your own line. Leave it empty and the page writes it from the schedule.">' . $line . '</span>' : $line) . '</p>';
  $h .= '<div class="cph-acts">';
  if ($o['road']) $h .= '<a class="cph-btn" href="#cph-road" data-cph-jump="road">See the journey</a>';
  if ($o['ready_title'] !== '') $h .= '<a class="cph-btn cph-ghost" href="#' . ($edit ? 'cph-ready' : 'todos') . '" data-cph-jump="ready" data-cph-needs="ready"' . ($o['ready_empty'] ? ' hidden' : '') . '>' . cph_e($o['ready_title']) . '</a>';
  $h .= '</div></div></div>';
  return ['html' => $h, 'empty' => false];
}

function cph_road_summary($stops){
  $n = count($stops); $done = count(array_filter($stops, fn($s) => $s['status'] === 'done'));
  $now = null; foreach ($stops as $s) if ($s['status'] === 'now'){ $now = $s; break; }
  $next = null; foreach ($stops as $s) if (in_array($s['status'], ['next', 'todo'], true)){ $next = $s; break; }
  if ($done === $n) return 'Every stop done.';
  $a = $done ? cph_words($done) . ' stop' . ($done === 1 ? '' : 's') . ' done. ' : '';
  if ($now) return $a . $now['label'] . ' is under way.';
  if ($next) return $a . 'Next up: ' . $next['label'] . '.';
  return $a ?: 'Here is the road ahead.';
}
function cph_b_road($vm, $o){
  $stops = $vm['stops']; $n = count($stops); $edit = $o['edit']; $job = $vm['job'];
  if (!$n){
    if (!$edit) return ['html' => '', 'empty' => true];
    return ['html' => '<div class="cph-card cph-pad"><div class="cph-lbl">' . cph_ed('t:road', $vm['ch']['titles']['road'], true) . '</div><p class="cph-empty-note">No stops yet. The road shows once this job\'s Schedule has tasks. <button type="button" class="cph-link" data-cph-pick="stops">Choose which schedule tasks are stops</button></p></div>', 'empty' => true];
  }
  $done = count(array_filter($stops, fn($s) => $s['status'] === 'done'));
  $nowIdx = null; foreach ($stops as $i => $s) if ($s['status'] === 'now'){ $nowIdx = $i; break; }
  $lastDone = null; foreach ($stops as $i => $s) if ($s['status'] === 'done') $lastDone = $i;
  $p = $nowIdx ?? $lastDone;   // how far the green road reaches
  $x0 = 70; $x1 = 1030; $dx = $n > 1 ? ($x1 - $x0) / ($n - 1) : 0; $hh = $dx / 2;
  $pt = function($i) use ($n, $x0, $dx){ return [$n > 1 ? $x0 + $i * $dx : 550, $i % 2 === 0 ? 210 : 130]; };
  $path = function($upTo) use ($pt, $hh){
    [$ax, $ay] = $pt(0); $d = 'M' . round($ax, 1) . ' ' . $ay;
    for ($i = 1; $i <= $upTo; $i++){ [$x, $y] = $pt($i); [$px, $py] = $pt($i - 1);
      $d .= $i === 1 ? ' C' . round($px + $hh, 1) . ' ' . $py . ' ' . round($x - $hh, 1) . ' ' . $y . ' ' . round($x, 1) . ' ' . $y : ' S' . round($x - $hh, 1) . ' ' . $y . ' ' . round($x, 1) . ' ' . $y; }
    return $d;
  };
  $delay = fn($i) => round(0.35 + ($n > 1 ? $i * 2.4 / ($n - 1) : 0), 2);
  $tgt = $vm['cd']['id'];
  $aria = [];
  foreach ($stops as $s) $aria[] = $s['label'] . ($s['status'] === 'done' ? ', done' : ($s['status'] === 'now' ? ', happening now' : ''));
  $svg = '<svg class="cph-road-svg" viewBox="0 0 1100 300" role="img" aria-label="' . cph_e(implode('. ', $aria)) . '">';
  if ($n > 1) $svg .= '<path d="' . $path($n - 1) . '" fill="none" stroke="#d8cfbd" stroke-width="4" stroke-dasharray="2 12" stroke-linecap="round"/>';
  if ($p !== null && $p >= 1) $svg .= '<path class="cph-draw" pathLength="100" d="' . $path($p) . '" fill="none" stroke="#2c6437" stroke-width="5" stroke-linecap="round"/>';
  $labels = ''; $bubs = '';
  $bub = $n <= 7 ? 88 : 64;
  foreach ($stops as $i => $s){
    [$x, $y] = $pt($i); $x = round($x, 1); $st = cph_stop_status($s); $last = $i === $n - 1;
    $isT = $s['id'] !== '' && $s['id'] === $tgt;   // the countdown's goal (cph_countdown)
    $dl = 'style="animation-delay:' . $delay($i) . 's"';
    if ($st === 'done') $svg .= '<g class="cph-pop" ' . $dl . '><circle cx="' . $x . '" cy="' . $y . '" r="15" fill="#2c6437"/><path d="M' . ($x - 7) . ' ' . $y . 'l5 5 9-10" stroke="#fff" stroke-width="2.5" fill="none"/></g>';
    elseif ($st === 'now') $svg .= '<circle class="cph-halo" cx="' . $x . '" cy="' . $y . '" r="16" fill="#b08850"/><g class="cph-pop" ' . $dl . '><circle cx="' . $x . '" cy="' . $y . '" r="17" fill="#b08850"/><circle cx="' . $x . '" cy="' . $y . '" r="6" fill="#fbf9f4"/></g>';
    elseif ($isT){   // CP2a.2: the diamond marks the countdown's goal only, wherever it sits on the road (it was the last stop)
      $icon = $vm['brand'] === 'pools'
        ? '<path d="M' . ($x - 10) . ' ' . ($y + 2) . 'c4-4 7 4 10 0s7 4 10 0" stroke="#2c6437" stroke-width="2" fill="none"/>'
        : '<path d="M' . ($x - 9) . ' ' . ($y + 3) . ' L' . $x . ' ' . ($y - 6) . ' L' . ($x + 9) . ' ' . ($y + 3) . ' M' . ($x - 6.5) . ' ' . ($y + 1) . ' V' . ($y + 11) . ' H' . ($x + 6.5) . ' V' . ($y + 1) . '" stroke="#2c6437" stroke-width="2" fill="none" stroke-linejoin="round"/>';
      $svg .= '<g class="cph-pop cph-goal" data-cph-goal="' . $i . '" ' . $dl . '><path d="M' . $x . ' ' . ($y - 24) . ' l22 24 -22 24 -22 -24 z" fill="#fbf9f4" stroke="#b08850" stroke-width="2.5"/>' . $icon . '</g>';
    } else $svg .= '<g class="cph-pop" ' . $dl . '><circle cx="' . $x . '" cy="' . $y . '" r="13" fill="#fbf9f4" stroke="#b08850" stroke-width="2.5"/></g>';
    $lo = $y === 210;
    $when = cph_stop_when($s, $isT);
    $cls = 'cph-sl ' . ($lo ? 'cph-sl-lo' : 'cph-sl-hi') . ' cph-sl-' . $st . ($isT ? ' cph-sl-tgt' : '') . ($n > 1 && $i === 0 ? ' cph-sl-first' : '') . ($n > 1 && $last ? ' cph-sl-last' : '');
    $field = $s['id'] !== '' ? 'stop:' . $s['id'] : '';
    $nameHtml = ($edit && $field !== '') ? cph_ed($field, $s['label'], true, 'b') : '<b>' . cph_e($s['label']) . '</b>';
    $labels .= '<div class="' . $cls . '" style="left:' . round($x / 11, 3) . '%;--d:' . $delay($i) . 's">' . $nameHtml . ($when !== '' ? '<span>' . cph_e($when) . '</span>' : '') . '</div>';
    if ($s['photo'] !== '' && ($ph = cph_find($vm['photos'], $s['photo']))){
      $bubs .= '<img class="cph-bub cph-pop ' . ($lo ? 'cph-bub-lo' : 'cph-bub-hi') . '" ' . $dl . ' src="' . cph_e(cph_file_url($job, $ph['thumb'] !== '' ? $ph['thumb'] : $ph['file'])) . '" alt="' . cph_e($s['label']) . '" style="left:' . round($x / 11, 3) . '%;animation-delay:' . $delay($i) . 's" loading="lazy">';
    }
  }
  $svg .= '</svg>';
  $minW = max(600, min(1100, $n * 88));   // ten stops fit a laptop without scrolling; a phone scrolls sideways
  $h = '<div class="cph-card cph-road cph-rise cph-r2">';
  $h .= '<div class="cph-head"><div><div class="cph-lbl">' . cph_ed('t:road', $vm['ch']['titles']['road'], $edit) . '</div><h2>' . cph_e(cph_road_summary($stops)) . '</h2></div><span class="cph-tag cph-g">' . $done . ' of ' . $n . ' stops done</span></div>';
  $h .= '<div class="cph-scroll cph-road-scroll" data-cph-road><div class="cph-road-wrap" style="min-width:' . $minW . 'px;--bub:' . $bub . 'px;--lw:' . round(min(60, (($dx ?: 480) / 1100) * 180), 2) . '%;--gap:' . round((($dx ?: 480) / 1100) * 100, 2) . '%">' . $svg . $labels . $bubs . '</div></div>';   // --gap: one stop to the next (cph.css keeps the end labels inside it)
  if ($edit) $h .= '<p class="cph-edonly cph-hint">The stops come from this job\'s Schedule' . ($vm['how'] === 'chosen' ? ' (you picked them)' : ' (picked for you: ' . ($vm['how'] === 'names' ? 'the tasks that match the stop names' : ($vm['how'] === 'all' ? 'every task' : ($vm['how'] === 'spread' ? 'tasks spread from the first to the last' : 'the milestones'))) . ')') . '. Click a name to rename it for the client, or <button type="button" class="cph-link" data-cph-pick="stops">choose which schedule tasks are stops</button>.</p>';
  $h .= '</div>';
  return ['html' => $h, 'empty' => false];
}

function cph_b_video($vm, $o){
  $ch = $vm['ch']; $edit = $o['edit']; $job = $vm['job'];
  $v = $ch['video_file'] !== '' ? cph_find($vm['videos'], $ch['video_file']) : null;
  if (!$v){
    if (!$edit) return ['html' => '', 'empty' => true];
    $msg = $vm['videos'] ? 'No video picked. Pick one of this job\'s videos and it shows here, ready to play.' : 'This job has no video yet. Upload one to any folder the client can see, then pick it here.';
    return ['html' => '<div class="cph-card cph-pad cph-vempty"><div class="cph-lbl">' . cph_e(CPH_NAMES['video']) . '</div><p class="cph-empty-note">' . cph_e($msg) . '</p>' . ($vm['videos'] ? '<button type="button" class="cph-btn cph-ghost" data-cph-pick="video">' . cph_icon('play') . 'Pick a video</button>' : '') . '</div>', 'empty' => true];
  }
  $url = cph_file_url($job, $v['file']);
  $title = $ch['video_title'] !== '' ? $ch['video_title'] : $ch['titles']['video'];
  $cap = $ch['video_caption'];
  if ($cap === '' && strcasecmp($v['label'], $v['file']) !== 0 && !preg_match('/\.(mp4|mov)$/i', $v['label'])) $cap = $v['label'];
  $h = '<div class="cph-card cph-lift cph-vcard"><div class="cph-vwrap">';
  $h .= '<video preload="metadata" playsinline src="' . cph_e($url) . '#t=0.1"></video>';
  $h .= '<button type="button" class="cph-play" aria-label="Play the video">' . cph_icon('play') . '</button>';
  if ($v['date'] !== '' && ($ts = strtotime($v['date']))) $h .= '<span class="cph-tag cph-vtag">' . cph_e(date('M j', $ts)) . '</span>';
  if ($edit) $h .= '<button type="button" class="cph-btn cph-ghost cph-chg" data-cph-pick="video">Change the video</button>';
  $h .= '</div><div class="cph-vfoot"><div class="cph-vtext"><h3>' . cph_ed('vt', $title, $edit) . '</h3>';
  if ($cap !== '' || $edit) $h .= '<p>' . ($edit ? '<span class="cph-ed" data-cph-ed="vc" title="Click to change">' . ($cap !== '' ? cph_e($cap) : '<i class="cph-ph">Add a line about it</i>') . '</span>' : cph_e($cap)) . '</p>';
  $h .= '</div><a class="cph-btn" href="' . cph_e($url . '&dl=1') . '" download>' . cph_icon('dl') . 'Save a copy</a></div></div>';
  return ['html' => $h, 'empty' => false];
}

function cph_b_week($vm, $o){
  $job = $vm['job']; $edit = $o['edit'];
  $msg = null;
  foreach (array_reverse((array)($job['messages'] ?? [])) as $m) if (($m['from'] ?? 'client') === 'owner' && trim((string)($m['text'] ?? '')) !== ''){ $msg = $m; break; }
  $pics = array_slice($vm['photos'], 0, 3);
  if ($msg && !empty($msg['doc']['file'])){   // a photo sent with the update goes first
    $sent = cph_find($vm['photos'], basename((string)$msg['doc']['file']));
    if ($sent){ $pics = array_values(array_filter($vm['photos'], fn($p) => $p['file'] !== $sent['file'])); array_unshift($pics, $sent); $pics = array_slice($pics, 0, 3); }
  }
  $lbl = '<div class="cph-lbl">' . cph_ed('t:week', $vm['ch']['titles']['week'], $edit) . '</div>';
  if (!$msg && !$pics){
    if (!$edit) return ['html' => '', 'empty' => true];
    return ['html' => '<div class="cph-card cph-pad cph-week">' . $lbl . '<p class="cph-empty-note">This shows your newest update to the client (Updates in the job menu) with the newest photos. Nothing to show yet.</p></div>', 'empty' => true];
  }
  $h = '<div class="cph-card cph-pad cph-week">' . $lbl;
  if ($msg){
    $txt = cph_text($msg['text'], 3000);
    $lines = explode("\n", $txt);
    $title = '';
    if (count($lines) > 1 && mb_strlen(trim($lines[0])) <= 70){ $title = trim(array_shift($lines)); $txt = trim(implode("\n", $lines)); }
    $more = false;
    if (mb_strlen($txt) > 420){ $txt = rtrim(mb_substr($txt, 0, 400)) . '...'; $more = true; }
    if ($title !== '') $h .= '<h3>' . cph_e($title) . '</h3>';
    if ($txt !== '') $h .= '<p>' . nl2br(cph_e($txt)) . ($more ? ' <button type="button" class="cph-link" data-go="messages">Read it all</button>' : '') . '</p>';
  } else {
    $h .= '<h3>New photos from site</h3>' . ($pics[0]['date'] !== '' ? '<p>Added ' . cph_e(date('M j', $pics[0]['ts'] ?: time())) . '.</p>' : '');
  }
  if ($pics){
    $h .= '<div class="cph-pics">';
    foreach ($pics as $p){ $full = cph_file_url($job, $p['file']); $th = cph_file_url($job, $p['thumb'] !== '' ? $p['thumb'] : $p['file']);
      $h .= '<a href="' . cph_e($full) . '" target="_blank" rel="noopener"><img src="' . cph_e($th) . '" alt="' . cph_e($p['label']) . '" loading="lazy"></a>'; }
    $h .= '</div>';
  }
  if ($msg){
    $ts = strtotime((string)($msg['date'] ?? ''));
    $h .= '<div class="cph-by"><img class="cph-av" src="cph_founder.jpg" alt=""><span>Winston' . ($ts ? ' &middot; ' . cph_e(date('D, M j', $ts)) : '') . '</span><button type="button" class="cph-link cph-reply" data-go="messages">Reply &rsaquo;</button></div>';
  }
  return ['html' => $h . '</div>', 'empty' => false];
}

function cph_days_col($start, $ymd, $isEnd){
  $d = (int)round((cph_dt($ymd)->getTimestamp() - cph_dt($start)->getTimestamp()) / 86400);
  if ($d < 0) return $isEnd ? -1 : 0;
  $w = intdiv($d, 7); $dow = $d % 7;
  if ($dow >= 5){ if ($isEnd) $dow = 4; else { $w++; $dow = 0; } }
  return min(15, $w * 5 + $dow);
}
// The Monday the three weeks start on: this week's, or on a Saturday or Sunday the coming one (the week just gone is over).
function cph_week_start($today){
  $dow = (int)cph_dt($today)->format('N');
  return $dow >= 6 ? cph_dt($today)->modify('+' . (8 - $dow) . ' days')->format('Y-m-d') : cph_dt($today)->modify('-' . ($dow - 1) . ' days')->format('Y-m-d');
}
function cph_b_days($vm, $o){
  $edit = $o['edit']; $job = $vm['job'];
  $today = cph_ymd($o['today'] ?? '') ?: cph_today();
  $start = cph_week_start($today);
  $last = cph_dt($start)->modify('+18 days')->format('Y-m-d');   // the third Friday
  $stopLbl = []; foreach ($vm['stops'] as $s) if ($s['id'] !== '') $stopLbl[$s['id']] = $s['label'];
  $rows = [];
  foreach ($vm['tasks'] as $t){
    if ($t['start'] === '') continue;
    if ($t['end'] < $start || $t['start'] > $last) continue;
    $c0 = cph_days_col($start, max($t['start'], $start), false); $c1 = cph_days_col($start, min($t['end'], $last), true);
    if ($c0 > 14) continue;
    if ($c1 < $c0) $c1 = $c0;
    $rows[] = $t + ['c0' => $c0, 'c1' => min(14, $c1), 'name' => $stopLbl[$t['id']] ?? $t['title']];
  }
  usort($rows, fn($a, $b) => strcmp($a['start'], $b['start']) ?: ($a['i'] <=> $b['i']));
  $rows = array_slice($rows, 0, 8);
  $lbl = '<div class="cph-lbl">' . cph_ed('t:days', $vm['ch']['titles']['days'], $edit) . '</div>';
  if (!$rows){
    if (!$edit) return ['html' => '', 'empty' => true];
    return ['html' => '<div class="cph-card cph-pad">' . $lbl . '<p class="cph-empty-note">Shows the dated Schedule tasks in the next three weeks. Nothing is dated in that window yet.</p></div>', 'empty' => true];
  }
  $h = '<div class="cph-card cph-pad cph-days"><div class="cph-head"><div>' . $lbl . '<h2>The next three weeks</h2><div class="cph-sub">' . cph_e(cph_fmt($start, 'M j') . ' to ' . cph_fmt($last, 'M j')) . '</div></div>';
  $h .= '<div class="cph-acts"><span class="cph-hintx">Drag sideways</span>' . ((function_exists('dp1_cal_button') && ($dp1c = dp1_cal_button($job, $o)) !== null) ? $dp1c : '<a class="cph-btn cph-ghost" href="cph_ics.php?j=' . cph_e(rawurlencode((string)$job['slug'])) . '" download>' . cph_icon('cal') . 'Add to my calendar</a>') . '</div></div>';
  $h .= '<div class="cph-scroll cph-dscroll" data-cph-drag' . (function_exists('dp1_grid_attrs') ? dp1_grid_attrs($vm, $o, $start) : '') . '><div class="cph-grid">';
  $h .= '<div class="cph-drow cph-dhead"><span></span>';
  for ($c = 0; $c < 15; $c++){ $dt = cph_dt($start)->modify('+' . (intdiv($c, 5) * 7 + $c % 5) . ' days'); $h .= '<span' . ($dt->format('Y-m-d') === $today ? ' class="cph-dtoday"' : '') . '>' . cph_e(substr($dt->format('D'), 0, 1) . ' ' . $dt->format('j')) . '</span>'; }
  $h .= '</div>';
  $h .= '<div class="cph-trows" style="--t:' . round((cph_days_col($start, $today, false) + 0.5) / 15, 4) . '">' . ($today >= $start ? '<i class="cph-today" aria-hidden="true"></i>' : '');   // on a weekend the grid starts on the coming Monday, so there is no today line
  foreach ($rows as $k => $r){
    $isT = $r['id'] !== '' && $r['id'] === $vm['cd']['id'];
    $st = $r['status'];
    $bcls = $r['ms'] ? 'cph-dia' . ($isT ? ' cph-dia-t' : '') : 'cph-bar cph-bar-' . ($st === 'todo' ? 'later' : $st);
    $style = $r['ms'] ? 'left:calc(' . round(($r['c0'] + 0.5) / 15 * 100, 3) . '% - 8px)' : 'left:' . round($r['c0'] / 15 * 100, 3) . '%;width:' . round(($r['c1'] - $r['c0'] + 1) / 15 * 100, 3) . '%';
    $when = $r['ms'] ? cph_fmt($r['start'], 'D, M j') : cph_range_text($r['start'], $r['end']);
    $h .= '<div class="cph-drow"><span class="cph-dname' . ($isT ? ' cph-dname-t' : '') . '" title="' . cph_e($r['name'] . ($when !== '' ? ', ' . $when : '')) . '">' . cph_e($r['name']) . '</span><div class="cph-dtrack"><i class="cph-grow ' . $bcls . '"' . (function_exists('dp1_bar_attrs') ? dp1_bar_attrs($vm, $r) : '') . ' style="' . $style . ';animation-delay:' . round(0.1 + $k * 0.1, 2) . 's" title="' . cph_e($when) . '"></i></div></div>';
  }
  $h .= '</div></div></div></div>';
  return ['html' => $h, 'empty' => false];
}

function cph_todos($job){
  $mine = []; $done = []; $ours = [];
  if (!function_exists('todos_all') || (function_exists('todos_enabled') && !todos_enabled())) return [$mine, $done, $ours];
  $slug = (string)$job['slug'];
  foreach (todos_all() as $t){
    if ($t['job'] !== $slug || !$t['client_vis']) continue;
    if ($t['wait'] === 'client'){ if ($t['done']){ if ($t['done_ts'] >= time() - 14 * 86400) $done[] = $t; } else $mine[] = $t; }
    elseif (!$t['done']) $ours[] = $t;
  }
  $byDue = fn($a, $b) => strcmp($a['due'] !== '' ? $a['due'] : '9999', $b['due'] !== '' ? $b['due'] : '9999');
  usort($mine, $byDue); usort($ours, $byDue);
  return [$mine, $done, $ours];
}
function cph_b_ready($vm, $o){
  $job = $vm['job']; $edit = $o['edit'];
  [$mine, $done, $ours] = cph_todos($job);
  $title = function_exists('wt_client_title') ? 'wt_client_title' : fn($t) => (string)$t['title'];
  $n = count($mine);
  $h = '<div class="cph-card cph-pad cph-ready"><div class="cph-lbl">' . cph_ed('t:ready', $vm['ch']['titles']['ready'], $edit) . '</div>';
  $h .= '<h3 data-cph-count="' . $n . '">' . ($n ? cph_words($n) . ' thing' . ($n === 1 ? '' : 's') . ' for you' : (($done || $ours) ? 'Nothing waiting on you right now' : 'Nothing for you yet')) . '</h3>';
  $k = (string)($o['k'] ?? '');
  $can = !$edit && $k !== '' && (string)($job['clientkey'] ?? '') !== '' && hash_equals((string)$job['clientkey'], $k);
  $form = function($t, $act, $on) use ($job, $k, $title){
    return '<form method="post" action="client_todo.php" class="cph-tickf"><input type="hidden" name="j" value="' . cph_e($job['slug']) . '"><input type="hidden" name="k" value="' . cph_e($k) . '"><input type="hidden" name="id" value="' . cph_e($t['id']) . '"><input type="hidden" name="act" value="' . $act . '">'
      . '<button type="submit" class="cph-checkb" aria-pressed="' . ($on ? 'true' : 'false') . '" aria-label="' . cph_e(($on ? 'Not done yet: ' : 'Done: ') . $title($t)) . '"><span class="cph-check' . ($on ? ' on' : '') . '"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 12.5l4 4 8-9"/></svg></span></button></form>';
  };
  $box = function($on){ return '<span class="cph-check' . ($on ? ' on' : '') . '" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M6 12.5l4 4 8-9"/></svg></span>'; };
  foreach ($mine as $t){
    $d = $t['due'] !== '' ? cph_days_until(cph_ymd($t['due'])) : null;
    $when = $t['due'] !== '' && cph_ymd($t['due']) !== '' ? (($d !== null && $d < 0) ? 'We were hoping for this by ' : 'By ') . cph_fmt(cph_ymd($t['due']), 'D, M j') . '.' : '';
    $h .= '<div class="cph-tick">' . ($can ? $form($t, 'done', false) : $box(false)) . '<span class="cph-tt"><b>' . cph_e($title($t)) . '</b>' . ($when !== '' ? '<small' . (($d !== null && $d < 0) ? ' class="cph-late"' : '') . '>' . cph_e($when) . '</small>' : '') . '</span></div>';
  }
  foreach ($done as $t) $h .= '<div class="cph-tick cph-done">' . ($can ? $form($t, 'undone', true) : $box(true)) . '<span class="cph-tt"><b>' . cph_e($title($t)) . '</b><small>Done ' . cph_e(date('M j', $t['done_ts'] ?: time())) . '. Thank you.</small></span></div>';
  $h .= '<div class="cph-extra" data-cph-todo hidden></div>';
  if ($ours){
    $h .= '<div class="cph-lbl cph-ours">What we are working on</div>';
    foreach (array_slice($ours, 0, 6) as $t) $h .= '<div class="cph-tick cph-our"><span class="cph-check cph-dash" aria-hidden="true"></span><span class="cph-tt"><b>' . cph_e($title($t)) . '</b>' . ($t['due'] !== '' && cph_ymd($t['due']) !== '' ? '<small>Planned for ' . cph_e(cph_fmt(cph_ymd($t['due']), 'M j')) . '</small>' : '') . '</span></div>';
  }
  $empty = !$mine && !$done && !$ours;
  if ($empty && $edit) $h .= '<p class="cph-empty-note">Your to-dos marked for the client show here (To-dos in the job menu, "waiting on the client"). A contract to sign and new photos join this list on the client\'s page.</p>';
  return ['html' => $h . '</div>', 'empty' => $empty, 'soft' => true];   // soft: the client's page may still fill it (signatures, new photos)
}

function cph_libdocs($vm){
  $out = [];
  foreach ($vm['docs'] as $d) if ($d['ext'] === 'pdf' && preg_match('/\b(brochures?|guides?|library)\b/i', $d['folder'])) $out[] = $d;
  return $out;
}
function cph_b_library($vm, $o){
  $edit = $o['edit']; $job = $vm['job'];
  $docs = array_slice(cph_libdocs($vm), 0, 6);
  $lbl = '<div class="cph-lbl">' . cph_ed('t:library', $vm['ch']['titles']['library'], $edit) . '</div>';
  if (!$docs){
    if (!$edit) return ['html' => '', 'empty' => true];
    return ['html' => '<div class="cph-libwrap">' . $lbl . '<p class="cph-empty-note">Brochures and guides you send from the Library land in this job\'s Brochures folder and show here as covers. None yet.</p></div>', 'empty' => true];
  }
  $h = '<div class="cph-libwrap">' . $lbl . '<div class="cph-covers">';
  foreach ($docs as $d) $h .= '<a class="cph-cover cph-lift" href="' . cph_e(cph_file_url($job, $d['file'])) . '" target="_blank" rel="noopener">' . cph_pdfbox($job, $d, 'cph-cv') . '<b>' . cph_e($d['label']) . '</b></a>';
  return ['html' => $h . '</div></div>', 'empty' => false];
}

function cph_b_files($vm, $o){
  $edit = $o['edit']; $job = $vm['job'];
  $lib = array_map(fn($d) => $d['file'], cph_libdocs($vm));
  $docs = array_slice(array_values(array_filter($vm['docs'], fn($d) => !in_array($d['file'], $lib, true))), 0, 4);
  $canAdd = (bool)cph_sections($job);
  if (!$docs && !$canAdd) return ['html' => $edit ? '<div class="cph-card cph-pad"><h3>' . cph_ed('t:files', $vm['ch']['titles']['files'], true) . '</h3><p class="cph-empty-note">No folders the client can see yet.</p></div>' : '', 'empty' => true];
  $h = '<div class="cph-card cph-pad cph-files"><div class="cph-head"><h3>' . cph_ed('t:files', $vm['ch']['titles']['files'], $edit) . '</h3>' . ($canAdd ? '<button type="button" class="cph-btn" data-cph-add>' . cph_icon('up') . 'Add files</button>' : '') . '</div>';
  foreach ($docs as $d){
    $url = cph_file_url($job, $d['file']);
    $tile = $d['ext'] === 'pdf' ? cph_pdfbox($job, $d, 'cph-ft') : '<span class="cph-ft cph-fi">' . cph_icon('doc') . '</span>';
    $meta = $d['folder'] . ($d['ts'] ? ' · ' . date('M j', $d['ts']) : '');
    $h .= '<a class="cph-frow" href="' . cph_e($url) . '"' . ($d['ext'] === 'pdf' ? ' target="_blank" rel="noopener"' : ' download') . '>' . $tile . '<span class="cph-fx"><b>' . cph_e($d['label']) . '</b><small>' . cph_e($meta) . '</small></span></a>';
  }
  if (!$docs) $h .= '<p class="cph-empty-note">Nothing here yet. Send us photos, your selections or any paperwork and we will file them.</p>';
  if ($canAdd) $h .= '<button type="button" class="cph-zone" data-cph-add>Drop photos or files here. We file them for you.</button>';
  if ($docs) $h .= '<button type="button" class="cph-link cph-more" data-go="docs">All documents &rsaquo;</button>';
  return ['html' => $h . '</div>', 'empty' => false];
}

function cph_b_money($vm, $o){
  $job = $vm['job']; $edit = $o['edit'];
  if ((!function_exists('money_has') || !money_has($job)) && function_exists('nx_money_card') && ($nxm = nx_money_card($vm, $o)) !== null) return $nxm;   // NX1: an agreement waits, so Payments says where the schedule is
  if ((!function_exists('money_has') || !money_has($job)) && function_exists('dp1_money_card') && ($dp1m = dp1_money_card($vm, $o)) !== '') return ['html' => $dp1m, 'empty' => false];   // DP1: an open QuickBooks invoice on a job with no payment schedule here yet
  if (!function_exists('money_has') || !money_has($job)){
    if (!$edit) return ['html' => '', 'empty' => true];
    return ['html' => '<div class="cph-card cph-pad"><h3>' . cph_ed('t:money', $vm['ch']['titles']['money'], true) . '</h3><p class="cph-empty-note">Shows once the job has a contract or a payment (Payments in the job menu).</p></div>', 'empty' => true];
  }
  $tt = money_totals($job);
  $pct = $tt['total'] > 0 ? max(0, min(100, round($tt['paid'] / $tt['total'] * 100))) : 0;
  $next = null; foreach ((array)($job['money']['payments'] ?? []) as $p) if (($p['status'] ?? 'due') !== 'paid'){ $next = $p; break; }
  $h = '<div class="cph-card cph-pad cph-money"><h3>' . cph_ed('t:money', $vm['ch']['titles']['money'], $edit) . '</h3>';
  $h .= '<div class="cph-meter" role="img" aria-label="' . $pct . ' percent paid"><i class="cph-grow" style="width:' . $pct . '%;animation-delay:.2s"></i></div>';
  $h .= '<div class="cph-mline"><span>Paid so far</span><b>' . cph_e(money_fmt($tt['paid'])) . '</b></div>';
  $h .= '<div class="cph-mline cph-muted"><span>' . ($tt['co'] != 0.0 ? 'Project total' : 'Contract') . '</span><span>' . cph_e(money_fmt($tt['total'])) . '</span></div>';
  if (function_exists('dp1_money_html')) $h .= dp1_money_html($vm, $o);   // DP1: the open QuickBooks invoice, Zelle, I've sent it, pay by bank in QuickBooks
  if ($next){ $due = trim((string)($next['due'] ?? ''));
    $h .= '<div class="cph-mnote">Next payment: ' . cph_e((string)($next['label'] ?? 'Payment')) . ', ' . cph_e(money_fmt((float)($next['amount'] ?? 0))) . ($due !== '' ? ' (' . cph_e($due) . ')' : '') . '.</div>'; }
  elseif ($tt['balance'] <= 0.004) $h .= '<div class="cph-mnote">All paid. Thank you.</div>';
  else $h .= '<div class="cph-mnote">Balance remaining: ' . cph_e(money_fmt($tt['balance'])) . '.</div>';
  $h .= '<button type="button" class="cph-link cph-more" data-go="payments">Open payments &rsaquo;</button>';
  return ['html' => $h . '</div>', 'empty' => false];
}

function cph_b_note($vm, $o){
  $job = $vm['job']; $edit = $o['edit'];
  $n = is_array($job['client_note'] ?? null) ? $job['client_note'] : [];
  $t = trim((string)($n['text'] ?? ''));
  $lbl = '<div class="cph-lbl">' . cph_ed('t:note', $vm['ch']['titles']['note'], $edit) . '</div>';
  if ($t === ''){
    if (!$edit) return ['html' => '', 'empty' => true];
    return ['html' => '<div class="cph-card cph-pad cph-note">' . $lbl . '<p class="cph-empty-note">No pinned note. Write one under Pinned note below and it shows here.</p></div>', 'empty' => true];
  }
  $meta = trim(implode(', ', array_filter([trim((string)($n['by'] ?? '')), trim((string)($n['date'] ?? ''))])));
  return ['html' => '<div class="cph-card cph-pad cph-note">' . $lbl . '<p>' . nl2br(cph_e($t)) . '</p>' . ($meta !== '' ? '<small>' . cph_e($meta) . '</small>' : '') . '</div>', 'empty' => false];
}

/* ------------------------------------------------------------------ the whole home */
// $opt: mode 'client' (job.php) or 'preview' (the Client page tab: it carries the editing handles, shown only while editing)
//       k: the client's key (the tick-off forms need it)
function cph_home_html($job, $opt = []){
  $edit = ($opt['mode'] ?? 'client') === 'preview';
  $vm = cph_vm($job);
  $ch = $vm['ch'];
  $order = cph_order($job);
  $hidden = $ch['hidden'];
  $o = ['edit' => $edit, 'k' => (string)($opt['k'] ?? ''), 'road' => false, 'ready_title' => '', 'ready_empty' => true];
  // the blocks the hero's buttons point at
  $o['road'] = !in_array('road', $hidden, true) && count($vm['stops']) > 0;
  if (!function_exists('nx_actions') && is_file(__DIR__ . '/nx_lib.php')) require_once __DIR__ . '/nx_lib.php';
  $ready = in_array('ready', $hidden, true) ? null : (function_exists('nx_b_ready') ? nx_b_ready($vm, $o) : cph_b_ready($vm, $o));   // NX1: the client's open to-dos are in Your next steps
  if ($ready && !(function_exists('nx_off') && !nx_off() && $ready['empty'])){ $o['ready_title'] = $ch['titles']['ready']; $o['ready_empty'] = $ready['empty']; }   // NX1: no Get ready button that would scroll to nothing
  $blocks = [];
  foreach ($order as $k){
    $fn = 'cph_b_' . $k;
    $r = $k === 'ready' && $ready ? $ready : $fn($vm, $o);
    $blocks[$k] = $r + ['off' => in_array($k, $hidden, true)];
  }
  $out = '<div class="cph cph-' . $vm['brand'] . ($edit ? ' cph-preview' : '') . '" data-cph-home data-cph-v="' . CPH_V . '" data-cph-slug="' . cph_e($job['slug']) . '">';
  $out .= '<link rel="stylesheet" href="cph.css?v=' . cph_asset_v() . '">';
  if (function_exists('dp1_assets')) $out .= dp1_assets();   // DP1: the bars that drag, the calendar menu, Copy
  if (function_exists('nx_card_html')) $out .= nx_card_html($job, $edit ? 'preview' : 'client', (string)($opt['k'] ?? ''));   // NX1: Your next steps, first on the page (Option A, 4 Nov)
  if (!$edit) $out .= '<i class="cd-ovc" style="display:none" aria-hidden="true"></i>';   // CP1 leaves its Add files card off this home: Documents below has the button
  $out .= '<div class="cph-top">' . cph_mark($vm['brand']) . '<span class="cph-brand">' . cph_e(cph_brand_name($vm['brand'])) . '</span><a class="cph-btn cph-ghost cph-call" href="tel:' . CPH_TEL . '">' . cph_icon('phone') . 'Call Winston</a></div>';
  if (!$ready) $out .= '<div class="cph-card cph-pad cph-solo" data-cph-solo hidden><div class="cph-lbl">Needs you</div><div class="cph-extra" data-cph-todo hidden></div></div>';
  // what shows, in order; a block with nothing in it is left out on the client's page, kept (and marked) on the preview
  $seq = [];
  foreach ($order as $k){
    $b = $blocks[$k];
    if (!$edit && ($b['off'] || ($b['empty'] && empty($b['soft'])))) continue;
    $seq[] = $k;
  }
  $wrap = function($k, $b) use ($edit){
    $cls = 'cph-b cph-b-' . $k . ($b['off'] ? ' cph-off' : '') . ($b['empty'] ? ' cph-empty' : '');
    $id = $k === 'ready' ? ($edit ? 'cph-ready' : 'todos') : 'cph-' . $k;
    $s = '<section class="' . $cls . '" id="' . $id . '" data-cph-block="' . $k . '"' . (!$edit && $b['empty'] ? ' hidden' : '') . '>';
    if ($edit){
      $nm = CPH_NAMES[$k];
      $s .= '<div class="cph-ebar"><button type="button" class="cph-grip" data-cph-grip aria-label="Move ' . cph_e($nm) . ' (drag, or use the arrow keys)">&#8942;&#8942;</button><b>' . cph_e($nm) . '</b>'
          . ($b['empty'] && !$b['off'] ? '<span class="cph-tag">Nothing to show yet, so the client does not see it</span>' : '')
          . '<span class="cph-ebar-r">' . ($b['off'] ? 'Hidden' : 'Showing') . '<button type="button" class="cph-sw' . ($b['off'] ? '' : ' on') . '" role="switch" aria-checked="' . ($b['off'] ? 'false' : 'true') . '" aria-label="Show ' . cph_e($nm) . ' to the client" data-cph-sw><i></i></button></span></div>';
    }
    return $s . $b['html'] . '</section>';
  };
  $n = count($seq);
  for ($i = 0; $i < $n; $i++){
    $k = $seq[$i]; $b = $blocks[$k];
    $nx = $seq[$i + 1] ?? null;
    if ($nx && (CPH_PAIRS[$k] ?? null) === $nx && !$b['off'] && !$blocks[$nx]['off'] && !$b['empty'] && !$blocks[$nx]['empty']){
      $out .= '<div class="cph-two cph-two-' . $k . '">' . $wrap($k, $b) . $wrap($nx, $blocks[$nx]) . '</div>';
      $i++; continue;
    }
    $out .= $wrap($k, $b);
  }
  if (function_exists('ct1_client_card')) $out .= ct1_client_card($job, $edit ? 'preview' : 'client', (string)($opt['k'] ?? ''));   // CT1: Text alerts, how often
  if ($edit) $out .= '<script type="application/json" data-cph-data>' . json_encode(cph_edit_data($vm), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) . '</script>';
  return $out . '</div>';
}
// what the pickers on the preview list: the client's photos and videos, the schedule
function cph_edit_data($vm){
  $job = $vm['job'];
  $stopIds = []; foreach ($vm['stops'] as $s) if ($s['id'] !== '') $stopIds[$s['id']] = $s;
  $tasks = [];
  foreach ($vm['tasks'] as $t){
    $tasks[] = ['id' => $t['id'], 'title' => $t['title'], 'ms' => $t['ms'], 'status' => $t['status'], 'date' => $t['date'],
      'when' => $t['ms'] ? cph_fmt($t['date'], 'D, M j') : cph_range_text($t['start'], $t['end']),
      'stop' => isset($stopIds[$t['id']]), 'label' => isset($stopIds[$t['id']]) ? $stopIds[$t['id']]['label'] : $t['title'], 'photo' => isset($stopIds[$t['id']]) ? $stopIds[$t['id']]['photo'] : ''];
  }
  return [
    'v' => CPH_V, 'brand' => $vm['brand'], 'client' => (function_exists('mc1_viewer_first') ? mc1_viewer_first($job, trim(explode(' ', trim((string)($job['client'] ?? '')))[0] ?? '')) : trim(explode(' ', trim((string)($job['client'] ?? '')))[0] ?? '')),   // MC1: greet the person signed in
    'photos' => array_map(fn($p) => ['file' => $p['file'], 'label' => $p['label'], 'url' => cph_file_url($job, $p['thumb'] !== '' ? $p['thumb'] : $p['file']), 'folder' => $p['folder']], $vm['photos']),
    'videos' => array_map(fn($v) => ['file' => $v['file'], 'label' => $v['label'], 'date' => $v['date'], 'folder' => $v['folder']], $vm['videos']),
    'tasks' => $tasks, 'how' => $vm['how'], 'max' => CPH_MAX_STOPS,
    'hero' => $vm['ch']['hero_file'], 'video' => $vm['ch']['video_file'], 'cd' => $vm['ch']['cd_task'], 'cd_id' => $vm['cd']['id'],
    'goal' => (string)($vm['cd']['goal'] ?? ''), 'cd_names' => array_values((array)($vm['cd']['names'] ?? [])), 'today' => cph_today(),   // CP2a.2, CP2a.3: the picker's words (the names Picked for you looks for), and it leaves out days already gone (Chicago)
    'names' => CPH_NAMES,
  ];
}

/* ------------------------------------------------------------------ job.php: the client's page */
function cph_client_page_print($job, $b, $CLB){
  $k = (string)($_REQUEST['k'] ?? '');
  echo cph_home_html($job, ['mode' => 'client', 'k' => $k]);
  // then the job's other blocks in their order: the Schedule, Proposal, the folders, Payments, Team and Messages each
  // become their own screen in the side menu, as before. The pinned note and the old to-do box are on the home now.
  // They keep the order the job had before CP2a (moving Documents or Payments on the home does not move them here).
  // CP2a.2: the schedule block's body goes in one box. job.php gives each heading exactly one element after it, and on a
  // job with trade partners TR1.4 prints three (its "Next on site" card, the chart, its legend), so the chart and legend
  // came loose and the client had no Schedule screen. In one box, the heading takes all of it and the side menu's
  // Schedule screen shows the card, the full chart (who does each task, the notes, Next deadline) and the legend.
  foreach (cph_old_order_of($job) as $key){
    if ($key === 'note' || $key === 'todos') continue;
    $h = (string)($CLB[$key] ?? '');
    if ($key === 'schedule' && preg_match('#^(\s*<div class="shead"[^>]*>.*?</div>)(.*)$#s', $h, $m) && trim($m[2]) !== '') $h = $m[1] . '<div class="cph-sched">' . $m[2] . '</div>';
    echo $h;
  }
  echo '<script src="cph.js?v=' . cph_asset_v() . '" defer></script>';
  return true;
}

/* ------------------------------------------------------------------ admin.php: the Client page tab (Way A) */
function cph_admin_tab_print($job, $csrf){
  $can = cph_can_edit($job);
  $first = trim(explode(' ', trim((string)($job['client'] ?? '')))[0] ?? '');
  $who = $first !== '' ? $first : 'the client';
  $url = (defined('PORTAL_BASE_URL') ? PORTAL_BASE_URL : '') . '/' . rawurlencode((string)$job['slug']) . '?k=' . rawurlencode((string)($job['clientkey'] ?? ''));
  $cn = is_array($job['client_note'] ?? null) ? $job['client_note'] : [];
  echo '<link rel="stylesheet" href="cph.css?v=' . cph_asset_v() . '">';
  echo '<div class="cph-admin" data-cph-editor data-cph-slug="' . cph_e($job['slug']) . '" data-cph-csrf="' . cph_e($csrf) . '" data-cph-can="' . ($can ? '1' : '0') . '" data-cph-who="' . cph_e($who) . '">';
  echo '<div class="cph-ahead"><div><h1>Client page</h1><p>What ' . cph_e($who) . ' sees. Anything with a dashed line under it, you can click and change.</p></div><div class="cph-aacts">';
  echo '<a class="cph-btn cph-ghost" href="' . cph_e($url) . '" target="_blank" rel="noopener">Open as ' . cph_e($who) . '</a>';
  echo $can ? '<button type="button" class="cph-btn" data-cph-toggle aria-pressed="false">Edit this page</button>'
            : '<button type="button" class="cph-btn" disabled title="Only Winston and the office can change a client\'s page.">Edit this page</button>';
  echo '</div></div>';
  if (!$can) echo '<p class="cph-anote">Only Winston and the office can change a client\'s page. This is what ' . cph_e($who) . ' sees.</p>';
  echo '<div class="cph-banner" data-cph-banner hidden>' . cph_icon('pen') . '<span><b>Editing.</b> Changes save as you go. ' . cph_e(cph_ucfirst($who)) . ' sees them the next time ' . ($first !== '' ? 'they open' : 'they open') . ' the page.</span></div>';
  echo '<div class="cph-toast" data-cph-toast role="status" aria-live="polite" hidden></div>';
  if (!function_exists('nx_actions') && is_file(__DIR__ . '/nx_lib.php')) require_once __DIR__ . '/nx_lib.php'; if (function_exists('nx_admin_box')) echo nx_admin_box($job, $csrf);   // NX1: heads-up and this job's reminder emails
  echo '<div class="cph-frame" data-cph-frame>' . cph_home_html($job, ['mode' => 'preview']) . '</div>';
  echo '</div>';
  // the pinned note keeps its own form and its "email the client" box (admin.php's cl_note does the saving, as before)
  echo '<h2 style="margin-top:28px">Pinned note</h2><div class="card"><form method="post">'
     . '<input type="hidden" name="act" value="cl_note"><input type="hidden" name="csrf" value="' . cph_e($csrf) . '"><input type="hidden" name="job" value="' . cph_e($job['slug']) . '">'
     . '<label>A short message on the client\'s page (leave empty to remove it)</label>'
     . '<textarea name="text" rows="3" maxlength="1200" placeholder="e.g. Shell arrives Tuesday morning. Please keep the driveway clear from 7am.">' . cph_e($cn['text'] ?? '') . '</textarea>'
     . (!empty($cn['text']) ? '<p class="muted" style="margin:6px 0 0">Currently signed "' . cph_e($cn['by'] ?? '') . '", ' . cph_e($cn['date'] ?? '') . '.</p>' : '')
     . '<div class="row" style="align-items:center;gap:14px;margin-top:10px"><button class="small cph-save">Save note</button>'
     . '<label style="display:inline-flex;align-items:center;gap:7px;margin:0;font-size:14px;color:var(--ink);text-transform:none;letter-spacing:0"><input type="checkbox" name="notify" value="1" style="width:auto"> Email the client that there is a new note</label></div>'
     . (function_exists('mc1_picker_html') ? mc1_picker_html($job, 'note') : '')   // MC1
     . '</form></div>';
  echo '<script src="cph.js?v=' . cph_asset_v() . '" defer></script>';
}

/* ------------------------------------------------------------------ Setup > Client portal (Way C): one brand's card */
function cph_brand_hero_url($brand, $s){
  if ($s['hero_file'] !== '' && is_file(cph_hero_dir() . '/' . $s['hero_file'])) return 'cph_img.php?f=' . rawurlencode($s['hero_file']);
  return $brand === 'pools' ? 'cph_pools.jpg' : 'cph_homes.jpg';
}
function cph_brand_card($brand){
  $s = cph_settings($brand);
  $name = cph_brand_name($brand);
  $short = $brand === 'pools' ? 'Pools' : 'Homes';
  $ed = fn($f, $t, $tag = 'span') => '<' . $tag . ' class="cph-ed" data-cph-bed="' . cph_e($f) . '" title="Click to change">' . cph_e($t) . '</' . $tag . '>';
  $h = '<section class="cph-card cph-pad cph-bcard" data-cph-brand="' . $brand . '">';
  $h .= '<div class="cph-bhead">' . cph_mark($brand, 28) . '<h2>' . cph_e($name) . '</h2><span class="cph-tag cph-g">Every new ' . $short . ' job starts here</span></div>';
  // the big photo
  $h .= '<div class="cph-bsec"><div class="cph-lbl">Big photo</div><div class="cph-bhero"><img src="' . cph_e(cph_brand_hero_url($brand, $s)) . '" alt="The ' . cph_e($short) . ' default photo"><div>'
      . '<label class="cph-btn cph-ghost cph-upl">' . cph_icon('up') . 'Upload a new photo<input type="file" accept="image/jpeg,image/png,image/webp" data-cph-bhero></label>'
      . ($s['hero_file'] !== '' ? '<button type="button" class="cph-link" data-cph-bhero-reset>Use the photo Wallaby shipped</button>' : '<small>The photo Wallaby shipped with this page.</small>')
      . '<small>A job shows this until you pick one of its own photos. Photos only; we resize it for you.</small></div></div></div>';
  // the words on the photo
  $h .= '<div class="cph-bsec"><div class="cph-lbl">Above the countdown</div><div class="cph-bline">' . $ed('t:hero', $s['section_titles']['hero']) . ' &middot; Private Residence, Middle TN</div></div>';
  $h .= '<div class="cph-bsec"><div class="cph-lbl">Countdown says</div><div class="cph-bcd">18 days to ' . $ed('cd', $s['countdown_label']) . cph_icon('pen') . '</div></div>';
  // stops
  $h .= '<div class="cph-bsec"><div class="cph-lbl">Stops on the road</div><div class="cph-chips" data-cph-bstops>';
  foreach ($s['stop_names'] as $i => $nm) $h .= '<span class="cph-chip" data-cph-i="' . $i . '"><button type="button" class="cph-cgrip" data-cph-cgrip aria-label="Move ' . cph_e($nm) . '">&#8942;&#8942;</button><span class="cph-ed" data-cph-bstop="' . $i . '" title="Click to rename">' . cph_e($nm) . '</span><button type="button" class="cph-x" data-cph-bstop-x="' . $i . '" aria-label="Remove ' . cph_e($nm) . '">&times;</button></span>';
  if (count($s['stop_names']) < 12) $h .= '<button type="button" class="cph-add" data-cph-bstop-add>+ Stop</button>';
  $h .= '</div><small class="cph-bhint">A new job uses these as its stops when its Schedule has tasks with these names (or names that start with them). If not, its milestones are the stops. You can rename or pick stops on any job.</small></div>';
  // sections
  $order = cph_layout_home($s['layout']);
  $h .= '<div class="cph-bsec"><div class="cph-lbl">Sections, in order</div><div class="cph-blist" data-cph-blist>';
  foreach ($order as $k){
    $off = in_array($k, $s['hidden'], true);
    $h .= '<div class="cph-brow' . ($off ? ' cph-off' : '') . '" data-cph-k="' . $k . '"><button type="button" class="cph-grip" data-cph-bgrip aria-label="Move ' . cph_e(CPH_NAMES[$k]) . ' (drag, or use the arrow keys)">&#8942;&#8942;</button>'
        . '<span class="cph-bname"><span class="cph-ed" data-cph-bed="t:' . $k . '" title="Click to change">' . cph_e($s['section_titles'][$k]) . '</span><small>' . cph_e(CPH_NAMES[$k]) . '</small></span>'
        . '<span class="cph-ebar-r">' . ($off ? 'Hidden' : 'Showing') . '<button type="button" class="cph-sw' . ($off ? '' : ' on') . '" role="switch" aria-checked="' . ($off ? 'false' : 'true') . '" aria-label="Show ' . cph_e(CPH_NAMES[$k]) . ' on new jobs" data-cph-bsw><i></i></button></span></div>';
  }
  $h .= '</div></div>';
  return $h . '</section>';
}

} // function_exists
