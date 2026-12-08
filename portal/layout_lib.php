<?php
// layout_lib.php - the client page as a list of blocks the owner can reorder.
// v1, 2026-09-07. Used by job.php (render order) and admin.php (the Client page tab).
//
// The order and the pinned note live on the job: $job['client_layout'] = ['note','schedule',...]
// and $job['client_note'] = ['text'=>..., 'by'=>..., 'date'=>...]. Blocks the job does not
// have (no quote, no payments) are simply empty and skipped at render time.

const CLIENT_BLOCKS = [
  'note'     => ['Pinned note',          'A short message from you at the top of the page: what happens next, what you need from them.'],
  'todos'    => ['What we need from you', 'The to-dos you have marked for the client to see: things to pick, sign, pay or send. Shows nothing until you mark one.'],   // v3.4
  'schedule' => ['Where we are',         'The schedule and key dates.'],
  'quote'    => ['Proposal',             'The published quote, with the client\'s choices and signature.'],
  'files'    => ['Documents & photos',   'Every section the client can see, in the order set under Documents.'],
  'money'    => ['Payments',             'Project total, what is paid and what is due.'],
  'team'     => ['Project team',         'Names and numbers of the people on the job.'],
  'messages' => ['Messages',             'The two-way message box.'],
  // CP2a (3 Nov 2026): the client home, "The Journey" (cph_lib.php, cph_view.php). On a Pools or Homes job these draw the
  // client's Overview in the job's own order (copied from Setup > Client portal when the job got its copy), and
  // job['client_home']['hidden'] switches any of them off. They come after the old blocks here so a Roofing job, which
  // keeps the page it had, keeps its order too. 'plans' and 'share' are kept for CP2b and CP2c and show nothing yet.
  'hero'     => ['Big photo and countdown', 'The job photo (or the brand photo), the days to the big day, what is happening and two buttons.'],
  'road'     => ['The road of stops',    'The stops from the Schedule, done, now and next, with photo bubbles.'],
  'video'    => ['Video',                'One video you pick from the job\'s files. Off when none is picked.'],
  'week'     => ['This week on site',    'Your newest update to the client, with the newest photos.'],
  'days'     => ['Day by day',           'The next three weeks of dated Schedule tasks, with Add to my calendar.'],
  'ready'    => ['Get ready list',       'The to-dos you marked for the client, to tick off. A contract to sign and new photos join it.'],
  'library'  => ['Library',              'Brochures and guides in the job\'s Brochures folder, shown as covers.'],
  'plans'    => ['Plans board',          'Kept for CP2b (pins and categories). Shows nothing yet.'],
  'share'    => ['Share my project',     'Kept for CP2c (the share page). Shows nothing yet.'],
];

// Saved order first (unknown keys dropped), then anything new at the end, so a
// block added in a later version still shows up without anyone touching the job.
function client_layout_order($job){
  $saved = is_array($job['client_layout'] ?? null) ? $job['client_layout'] : [];
  $out = [];
  foreach ($saved as $k) if (isset(CLIENT_BLOCKS[$k]) && !in_array($k, $out, true)) $out[] = $k;
  foreach (array_keys(CLIENT_BLOCKS) as $k) if (!in_array($k, $out, true)) $out[] = $k;
  return $out;
}

function client_layout_move($job, $key, $dir){
  $o = client_layout_order($job);
  $i = array_search($key, $o, true);
  if ($i === false) return $o;
  $j = $dir === 'up' ? $i - 1 : $i + 1;
  if ($j < 0 || $j >= count($o)) return $o;
  [$o[$i], $o[$j]] = [$o[$j], $o[$i]];
  return $o;
}

// Sanitise an order posted from the arrange screen (a JSON list of keys).
function client_layout_from_post($raw){
  $list = json_decode((string)$raw, true);
  if (!is_array($list)) $list = [];
  $out = [];
  foreach ($list as $k) if (is_string($k) && isset(CLIENT_BLOCKS[$k]) && !in_array($k, $out, true)) $out[] = $k;
  foreach (array_keys(CLIENT_BLOCKS) as $k) if (!in_array($k, $out, true)) $out[] = $k;
  return $out;
}

function client_note_html($job){
  $n = $job['client_note'] ?? null;
  $t = trim((string)($n['text'] ?? ''));
  if ($t === '') return '';
  $when = trim((string)($n['date'] ?? ''));
  $by = trim((string)($n['by'] ?? ''));
  $h = '<div class="pinned"><div class="pinned-k">A note from ' . ($by !== '' ? esc($by) : 'us') . ($when !== '' ? ' &middot; ' . esc($when) : '') . '</div>';
  $h .= '<div class="pinned-t">' . nl2br(esc($t)) . '</div></div>';
  return $h;
}

function client_note_css(){
  return '.pinned{background:#fff;border:1px solid var(--line);border-left:4px solid var(--bronze);border-radius:12px;padding:14px 16px;margin:0 0 16px}'
       . '.pinned-k{font-size:11px;letter-spacing:.8px;text-transform:uppercase;color:var(--muted);margin-bottom:4px}'
       . '.pinned-t{font-size:15.5px;line-height:1.6;color:var(--ink)}';
}
