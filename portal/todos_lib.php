<?php
// todos_lib.php (pack v3.4, 2026-09-24; v4.1 2026-10-05: the client's own to-do list; v4.2 2026-10-06: the client's wording; v4.3: holds up the permit) - to-dos, templates and suggestions for the WallabyPortal.
// Pack N1 (2026-10-07, Winston's Option 3): every to-do keeps its own notes (a list, newest last), to-dos can sit on a
// lead from the Leads screen as well as on a job, and one write box (Note / To-do) on the Overview and on a lead saves a
// note, ticks off what it was about and adds the next step in one go. A note is written once: it shows under its to-do
// and the same words go on the job's Activity or the lead's Notes and history. See the N1 block near the end.
//
// Loaded by lib.php on every page (one anchored line), so every screen, the digest, the client page
// and api.php can ask the same questions. It only ever touches three JSON files under data/ (which
// the web server refuses to serve) plus the job's own activity log:
//   data/todos.json             every to-do, open or done
//   data/todo_templates.json    the checklists (plunge pool, DADU, deck, roof, quote follow-up ...)
//   data/todo_suggestions.json  what Claude or the API proposed and nobody has accepted yet
//
// Rules this file keeps, whatever calls it:
//   - a job slug is only ever used after valid_slug() says it is one;
//   - nothing is deleted outright: a removed to-do goes to data/_trash/todos-trash.json;
//   - every write to a job's activity goes through job_update(), the portal's own locked write;
//   - the Jobs page follow-up (job.followup) is shown as a to-do but stays where it is, so the
//     Jobs page and the digest keep working exactly as before. Ticking it done clears it there.
//   - nothing here sends anything to a client, writes to QuickBooks or deletes a file.
// Switch off: define('PORTAL_TODOS_OFF', true) in config.php. The rail item and Today section then
// stay away and this file is only a set of unused functions.

if (defined('WT_LIB')) return;
define('WT_LIB', true);
const WT_VERSION = '3.4';

// the key days a template can count from. A step is "N days before/after" one of these.
const WT_ANCHORS = [
  'sign'     => 'Contract signed',
  'start'    => 'Site start',
  'permit'   => 'Permit issued',
  'crane'    => 'Crane day',
  'handover' => 'Handover',
  'send'     => 'Quote sent',
  'expire'   => 'Quote expires',
];
const WT_WAIT = ['client' => 'Waiting on the client', 'sub' => 'Waiting on a sub', 'inspector' => 'Waiting on the inspector', 'other' => 'Waiting on someone'];
const WT_REPEAT = ['' => 'Once', 'weekly' => 'Every week', 'monthly' => 'Every month'];
// v4.2: what the client reads on their page for a step of the built-in checklists, where our own words would read
// oddly to them ("Plans approved by the client"). Any to-do or template step can carry its own wording
// (client_title); these only fill in when it has none and the to-do came from that exact template step.
const WT_CLIENT_WORDS = [
  'tpl_plunge'     => ['Send the Installation agreement' => 'Your installation agreement', 'Crane in, set the pool' => 'Crane day: your pool goes in', 'Send the care guide and warranty' => 'Your care guide and warranty'],
  'tpl_fiberglass' => ['Set the shell and level' => 'Your pool shell goes in'],
  'tpl_dadu'       => ['Concept plans to the client' => 'Concept plans ready for you', 'Plans approved by the client' => 'Look over and approve the plans', 'Collect the construction deposit' => 'Construction deposit', 'Send the warranty and care guide' => 'Your warranty and care guide'],
  'tpl_roof'       => ['Tell the client what to move off the driveway' => 'What to move off the driveway before install day', 'Send the warranty' => 'Your roof warranty', 'Final walk-through and photos' => 'Final walk-through'],
];
function wt_client_default($tplId, $title){ return (string)(WT_CLIENT_WORDS[(string)$tplId][(string)$title] ?? ''); }
// v4.3: the steps of the built-in checklists that have to be done before the permit can be issued. A to-do or step can
// be marked or unmarked by hand (gate); these only apply when it has never been set and came from that exact step.
const WT_GATE_STEPS = [
  'tpl_plunge'     => ['Site survey and photos', 'Design and renders signed off', 'Permit drawings to Metro Codes'],
  'tpl_fiberglass' => ['Site survey and photos', 'Permit drawings to Metro Codes'],
  'tpl_dadu'       => ['Survey, setbacks and zoning check', 'Concept plans to the client', 'Plans approved by the client', 'Engineering and energy calcs', 'Submit to Metro Codes'],
];
function wt_gate_default($tplId, $title){ return in_array((string)$title, WT_GATE_STEPS[(string)$tplId] ?? [], true); }
function wt_gate_of(array $t, $tplId){ return (array_key_exists('gate', $t) && $t['gate'] !== null && $t['gate'] !== '') ? !empty($t['gate']) : wt_gate_default($tplId, $t['title'] ?? ''); }
// the words the client sees for a to-do: its own client wording, or the title
function wt_client_title(array $t){ return ($t['client_title'] ?? '') !== '' ? (string)$t['client_title'] : (string)($t['title'] ?? ''); }

function todos_enabled(){ return !(defined('PORTAL_TODOS_OFF') && PORTAL_TODOS_OFF); }
function wt_file(){ return DATA_DIR . '/todos.json'; }
function wt_tpl_file(){ return DATA_DIR . '/todo_templates.json'; }
function wt_sug_file(){ return DATA_DIR . '/todo_suggestions.json'; }
function wt_trash_file(){ return DATA_DIR . '/_trash/todos-trash.json'; }
function wt_key_file(){ return __DIR__ . '/../../wallaby-secure/portal-api-key.php'; }

// ---------------------------------------------------------------- small helpers
function wt_clean($s, $max){ $s = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string)$s)); return mb_substr($s, 0, $max); }
function wt_date($s){ $s = trim((string)$s); return preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && strtotime($s) ? date('Y-m-d', strtotime($s)) : ''; }
function wt_days($ymd){ $t = $ymd !== '' ? strtotime((string)$ymd) : false; return $t ? (int)round((strtotime(date('Y-m-d', $t)) - strtotime('today')) / 86400) : null; }
function wt_id($p){ return $p . '_' . bin2hex(random_bytes(5)); }
function wt_slug($s){ $s = (string)$s; return ($s !== '' && function_exists('valid_slug') && valid_slug($s)) ? $s : ''; }

function wt_read($path, $fresh = false){
  static $cache = [];
  if (!$fresh && isset($cache[$path])) return $cache[$path];
  $j = is_file($path) ? json_decode((string)file_get_contents($path), true) : [];
  $cache[$path] = is_array($j) ? array_values($j) : [];
  return $cache[$path];
}
function wt_write($path, array $list){
  if (!is_dir(dirname($path))) @mkdir(dirname($path), 0755, true);
  $ok = function_exists('portal_write_json') ? portal_write_json($path, array_values($list)) : (bool)file_put_contents($path, json_encode(array_values($list), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
  if ($ok) wt_read($path, true);
  return $ok;
}
// change a list under a lock: read fresh, let $fn change it, write. $fn returns the new list or false to abandon.
function wt_mutate($path, callable $fn){
  if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0755, true);
  $lock = @fopen(DATA_DIR . '/.wt-' . basename($path, '.json') . '.lock', 'c');
  if ($lock) flock($lock, LOCK_EX);
  $list = wt_read($path, true);
  $out = $fn($list);
  $ok = false;
  if (is_array($out)) $ok = wt_write($path, $out);
  if ($lock){ flock($lock, LOCK_UN); fclose($lock); }
  return $ok;
}

// who is driving this session: [id, name, first, role]
function wt_actor(){
  if (!empty($GLOBALS['WT_ACTOR']) && is_array($GLOBALS['WT_ACTOR'])) return $GLOBALS['WT_ACTOR'];   // api.php sets this: no session there
  $u = function_exists('current_user') ? current_user() : null;
  if (is_array($u) && !empty($u['id'])) return ['id' => (string)$u['id'], 'name' => (string)($u['name'] ?? 'Owner'), 'first' => trim(explode(' ', (string)($u['name'] ?? 'Owner'))[0]), 'role' => (string)($u['role'] ?? 'owner')];
  $n = function_exists('portal_actor_name') ? (string)portal_actor_name() : 'Winston';
  return ['id' => 'owner', 'name' => $n !== '' ? $n : 'Winston', 'first' => trim(explode(' ', $n !== '' ? $n : 'Winston')[0]), 'role' => 'owner'];
}
// the people a to-do can be given to: every active office login
function wt_people(){
  $out = [];
  if (function_exists('users_all')){
    foreach ((array)users_all() as $u){
      if (empty($u['active'])) continue;
      if (!in_array((string)($u['role'] ?? ''), ['owner', 'staff', 'sales'], true)) continue;
      $out[] = ['id' => (string)$u['id'], 'name' => (string)($u['name'] ?? ''), 'first' => trim(explode(' ', (string)($u['name'] ?? ''))[0]), 'email' => (string)($u['email'] ?? ''), 'role' => (string)($u['role'] ?? '')];
    }
  }
  if (!$out){ $a = wt_actor(); $out[] = ['id' => $a['id'], 'name' => $a['name'], 'first' => $a['first'], 'email' => '', 'role' => $a['role']]; }
  return $out;
}
function wt_person($id){ foreach (wt_people() as $p) if ($p['id'] === (string)$id) return $p; return null; }
function wt_can($cap){
  if (!empty($GLOBALS['WT_ACTOR'])) return ($GLOBALS['WT_ACTOR']['role'] ?? '') === 'owner';
  return function_exists('user_can') ? (bool)user_can($cap) : true;
}
// the jobs this login may see (a Sales login only sees its own)
function wt_slugs(){
  $idx = function_exists('jobs_index') ? jobs_index() : [];
  if (!empty($GLOBALS['WT_ACTOR'])) return (array)$idx;
  return function_exists('user_job_slugs') ? (array)user_job_slugs($idx) : (array)$idx;
}
function wt_job_summary($slug){
  static $c = [];
  if (isset($c[$slug])) return $c[$slug];
  $j = ($slug !== '' && function_exists('load_job')) ? load_job($slug) : null;
  if (!$j){ return $c[$slug] = ['slug' => $slug, 'name' => $slug === '' ? 'Business' : $slug, 'client' => '', 'stage' => '', 'brand' => '', 'archived' => false, 'exists' => false]; }
  $stage = '';
  foreach (($j['schedule'] ?? []) as $r) if (($r['status'] ?? '') === 'now'){ $stage = (string)($r['title'] ?? ''); break; }
  if ($stage === ''){
    $qs = (string)($j['quote']['status'] ?? '');
    if (!empty($j['notnow'])) $stage = 'Not now';
    elseif (($j['stage'] ?? '') === 'quote') $stage = $qs === 'published' ? 'Quote sent' : ($qs === 'draft' ? 'Quote in draft' : 'New lead');
    elseif (!empty($j['archived'])) $stage = 'Archived';
    else $stage = 'In progress';
  }
  return $c[$slug] = ['slug' => $slug, 'name' => (string)($j['name'] ?? $slug), 'client' => (string)($j['client'] ?? ''), 'stage' => $stage,
    'brand' => function_exists('job_brand') ? (string)(job_brand($j)['name'] ?? '') : '', 'archived' => !empty($j['archived']), 'exists' => true];
}
function wt_log($slug, $text, $type = 'todo'){   // N1: $type, so a note shows as a note in Activity
  if ($slug === '' || !function_exists('job_update') || !function_exists('log_activity')) return;
  $who = !empty($GLOBALS['WT_ACTOR']) ? (string)($GLOBALS['WT_ACTOR']['name'] ?? 'Claude') : '';
  job_update($slug, function(&$j) use ($text, $who, $type){ log_activity($j, $type, $text, $who); return true; });
}

// ---------------------------------------------------------------- N1: notes on a to-do
function wt_lead_id($s){ $s = (string)$s; return preg_match('/^(roof|lead)-\d{8}-[a-z0-9]{4}$/', $s) ? $s : ''; }
// every note on a to-do, oldest first. A to-do saved before N1 has one note box ('note'): that becomes its first note.
function wt_notes_norm(array $t){
  $out = [];
  foreach ((array)($t['notes'] ?? []) as $n){
    if (!is_array($n)) continue;
    $x = trim((string)($n['text'] ?? '')); if ($x === '') continue;
    $out[] = ['id' => (string)($n['id'] ?? ''), 'ts' => (int)($n['ts'] ?? 0), 'who' => (string)($n['who'] ?? ''), 'text' => $x];
  }
  if (!$out && !array_key_exists('notes', $t)){
    $old = trim((string)($t['note'] ?? ''));
    if ($old !== '') $out[] = ['id' => 'n_first', 'ts' => (int)(($t['updated_ts'] ?? 0) ?: ($t['created_ts'] ?? 0)), 'who' => (string)($t['created_by'] ?? ''), 'text' => $old];
  }
  return $out;
}
function wt_note_latest(array $t){ $n = wt_notes_norm($t); return $n ? (string)$n[count($n) - 1]['text'] : ''; }
function wt_short($s, $n){ $s = trim(preg_replace('/\s+/u', ' ', (string)$s)); return mb_strlen($s) > $n ? rtrim(mb_substr($s, 0, $n - 1)) . '…' : $s; }

// ---------------------------------------------------------------- to-dos
function wt_norm(array $t){
  return [
    'id'         => (string)($t['id'] ?? ''),
    'title'      => (string)($t['title'] ?? ''),
    'job'        => (string)($t['job'] ?? ''),
    'stage'      => (string)($t['stage'] ?? ''),
    'due'        => (string)($t['due'] ?? ''),
    'who'        => (string)($t['who'] ?? ''),
    'who_name'   => (string)($t['who_name'] ?? ''),
    'wait'       => (string)($t['wait'] ?? ''),
    'nudge'      => (string)($t['nudge'] ?? ''),
    'client_vis' => !empty($t['client_vis']),
    'client_title' => ($ct = (string)($t['client_title'] ?? '')) !== '' ? $ct : wt_client_default((string)($t['tpl'] ?? ''), (string)($t['title'] ?? '')),   // v4.2
    'gate'       => wt_gate_of($t, (string)($t['tpl'] ?? '')),   // v4.3: holds up the permit
    'note'       => wt_note_latest($t),   // N1: the newest note's words (what the single note box used to hold)
    'notes'      => wt_notes_norm($t),    // N1: every note, oldest first: [{id, ts, who, text}]
    'lead'       => wt_lead_id($t['lead'] ?? ''),        // N1: a to-do on a lead (Leads screen) rather than a job
    'from_lead'  => wt_lead_id($t['from_lead'] ?? ''),   // N1: the lead it came from, once that lead became a job
    'repeat'     => (string)($t['repeat'] ?? ''),
    'top'        => !empty($t['top']),
    'done'       => !empty($t['done']),
    'done_ts'    => (int)($t['done_ts'] ?? 0),
    'done_by'    => (string)($t['done_by'] ?? ''),
    'src'        => is_array($t['src'] ?? null) ? ['kind' => (string)($t['src']['kind'] ?? 'manual'), 'label' => (string)($t['src']['label'] ?? '')] : ['kind' => 'manual', 'label' => ''],
    'tpl'        => (string)($t['tpl'] ?? ''),
    'tpl_step'   => (string)($t['tpl_step'] ?? ''),
    'created_ts' => (int)($t['created_ts'] ?? 0),
    'created_by' => (string)($t['created_by'] ?? ''),
    'updated_ts' => (int)($t['updated_ts'] ?? 0),
  ] + (function_exists('ho1_norm') ? ho1_norm($t) : []);   // HO1: time, tags, To hand out, who gave it, sent back
}
function todos_all($fresh = false){ return array_map('wt_norm', wt_read(wt_file(), $fresh)); }
function todo_get($id){ foreach (todos_all() as $t) if ($t['id'] === (string)$id) return $t; return null; }

// take user input (form or API) and make a clean to-do. $in keys: title, job, stage, due, who, wait, client_vis, note, repeat, top, src_kind, src_label
function wt_from_input(array $in, ?array $base = null){
  $t = $base ?? wt_norm([]);
  if (array_key_exists('title', $in)) $t['title'] = wt_clean($in['title'], 200);
  if (array_key_exists('job', $in)) $t['job'] = wt_slug($in['job']);
  if (array_key_exists('stage', $in)) $t['stage'] = wt_clean($in['stage'], 60);
  if (array_key_exists('due', $in)) $t['due'] = wt_date($in['due']);
  if (array_key_exists('nudge', $in)) $t['nudge'] = wt_date($in['nudge']);
  if (array_key_exists('note', $in)){   // N1: the single note box (older screens, the API) edits the newest note, or starts the first
    $nt = wt_clean($in['note'], 4000); $ns = (array)($t['notes'] ?? []);
    if ($nt === ''){ if ($ns) array_pop($ns); }
    elseif ($ns){ $k = count($ns) - 1; if ($ns[$k]['text'] !== $nt) $ns[$k]['text'] = $nt; }
    else $ns[] = ['id' => wt_id('n'), 'ts' => time(), 'who' => wt_actor()['name'], 'text' => $nt];
    $t['notes'] = array_values($ns); $t['note'] = $ns ? (string)$ns[count($ns) - 1]['text'] : '';
  }
  if (array_key_exists('lead', $in)) $t['lead'] = wt_lead_id($in['lead']);   // N1
  if (array_key_exists('client_title', $in)) $t['client_title'] = wt_clean($in['client_title'], 200);   // v4.2: what the client reads
  if (array_key_exists('gate', $in)) $t['gate'] = in_array((string)$in['gate'], ['1', 'true', 'on', 'yes'], true);   // v4.3: holds up the permit
  if (array_key_exists('client_vis', $in)) $t['client_vis'] = in_array((string)$in['client_vis'], ['1', 'true', 'on', 'yes'], true);
  if (array_key_exists('top', $in)) $t['top'] = in_array((string)$in['top'], ['1', 'true', 'on', 'yes'], true);
  if (array_key_exists('repeat', $in)) $t['repeat'] = isset(WT_REPEAT[(string)$in['repeat']]) ? (string)$in['repeat'] : '';
  if (array_key_exists('wait', $in)){ $w = (string)$in['wait']; $t['wait'] = isset(WT_WAIT[$w]) ? $w : ''; if ($t['wait'] !== ''){ $t['who'] = ''; $t['who_name'] = ''; } }
  if (array_key_exists('who', $in)){
    $w = (string)$in['who'];
    if ($w === '' || $w === 'me'){ $a = wt_actor(); $w = $w === 'me' ? $a['id'] : ''; }
    $p = $w !== '' ? wt_person($w) : null;
    $t['who'] = $p ? $p['id'] : ''; $t['who_name'] = $p ? $p['name'] : '';
    if ($t['who'] !== '') $t['wait'] = '';
  }
  if (array_key_exists('src_kind', $in) || array_key_exists('src_label', $in)) $t['src'] = ['kind' => wt_clean($in['src_kind'] ?? $t['src']['kind'], 20), 'label' => wt_clean($in['src_label'] ?? $t['src']['label'], 120)];
  if (function_exists('ho1_from_input')) $t = ho1_from_input($in, $t);   // HO1: a time, tags, back to To hand out
  return $t;
}

function todo_add(array $in){
  $a = wt_actor();
  $t = wt_from_input($in);
  if ($t['title'] === '') return [null, 'Give the to-do a few words first.'];
  if ($t['job'] !== '') $t['lead'] = '';   // N1: a to-do sits on a job or on a lead, never both
  if ($t['lead'] !== '' && !wt_lead_can($t['lead'])) return [null, 'That lead is not in the portal, or not yours to see.'];
  if (!wt_can('all_jobs') && $t['job'] === '' && $t['lead'] === '') return [null, 'Pick a job for it.'];
  if ($t['job'] !== '' && !wt_job_summary($t['job'])['exists']) return [null, 'That job is not in the portal.'];
  $t['id'] = wt_id('t'); $t['done'] = false; $t['created_ts'] = time(); $t['created_by'] = $a['name']; $t['updated_ts'] = time();
  if (function_exists('ho1_on_add')) $t = ho1_on_add($t, $a, $in);   // HO1: what Claude adds, and what the office adds for the owner, waits in To hand out
  if ($t['src']['kind'] === '') $t['src']['kind'] = 'manual';
  $ok = wt_mutate(wt_file(), function($list) use ($t){ $list[] = $t; return $list; });
  if (!$ok) return [null, 'Could not save the to-do. Try again.'];
  $added = 'Added to-do: ' . $t['title'] . ($t['due'] !== '' ? ' (due ' . date('D M j', strtotime($t['due'])) . ')' : '') . ($t['who_name'] !== '' ? ' for ' . $t['who_name'] : '');
  if ($t['job'] !== '') wt_log($t['job'], $added);
  elseif ($t['lead'] !== '') wt_lead_log($t['lead'], 'todo', $added);   // N1
  wt_notify_assign($t, $a);
  return [$t, ''];
}

function todo_update($id, array $in){
  $id = (string)$id;
  if (str_starts_with($id, 'fu:')) return wt_followup_update(substr($id, 3), $in);
  $a = wt_actor(); $before = null; $after = null;
  $ok = wt_mutate(wt_file(), function($list) use ($id, $in, &$before, &$after){
    foreach ($list as $i => $t){
      if (($t['id'] ?? '') !== $id) continue;
      $before = wt_norm($t);
      $n = wt_from_input($in, $before);
      if ($n['title'] === '') $n['title'] = $before['title'];
      if (function_exists('ho1_on_update')) $n = ho1_on_update($before, $n);   // HO1: given to someone: out of To hand out, who gave it
      $n['updated_ts'] = time();
      $list[$i] = $n; $after = $n;
      return $list;
    }
    return false;
  });
  if (!$ok || !$after) return [null, 'That to-do is not there any more.'];
  if ($after['who'] !== $before['who'] && $after['who'] !== '') wt_notify_assign($after, $a);
  if ($after['job'] !== '' && $after['due'] !== $before['due'] && $after['due'] !== '') wt_log($after['job'], 'Moved to-do "' . $after['title'] . '" to ' . date('D M j', strtotime($after['due'])));
  elseif ($after['lead'] !== '' && $after['due'] !== $before['due'] && $after['due'] !== '') wt_lead_log($after['lead'], 'todo', 'Moved to-do "' . $after['title'] . '" to ' . date('D M j', strtotime($after['due'])));   // N1
  return [$after, ''];
}

function todo_set_done($id, $on){
  $id = (string)$id;
  if (str_starts_with($id, 'fu:')) return wt_followup_done(substr($id, 3), (bool)$on);
  $a = wt_actor(); $hit = null; $next = null;
  $ok = wt_mutate(wt_file(), function($list) use ($id, $on, $a, &$hit, &$next){
    foreach ($list as $i => $t){
      if (($t['id'] ?? '') !== $id) continue;
      $t = wt_norm($t);
      $t['done'] = (bool)$on; $t['done_ts'] = $on ? time() : 0; $t['done_by'] = $on ? $a['name'] : ''; $t['updated_ts'] = time();
      if ($on) $t['top'] = false;
      if ($on) $t['handout'] = false;   // HO1: a done one is not waiting to be handed out
      $list[$i] = $t; $hit = $t;
      // a repeating to-do makes its next copy when it is ticked off
      if ($on && $t['repeat'] !== '' && $t['due'] !== ''){
        $n = $t; $n['id'] = wt_id('t'); $n['done'] = false; $n['done_ts'] = 0; $n['done_by'] = ''; $n['created_ts'] = time(); $n['updated_ts'] = time();
        $n['due'] = date('Y-m-d', strtotime($t['due'] . ($t['repeat'] === 'weekly' ? ' +7 days' : ' +1 month')));
        while (strtotime($n['due']) < strtotime('today')) $n['due'] = date('Y-m-d', strtotime($n['due'] . ($t['repeat'] === 'weekly' ? ' +7 days' : ' +1 month')));
        if (function_exists('ho1_undo_next')){ $n['next_id'] = ''; $list[$i]['next_id'] = $n['id']; $hit = $list[$i]; }   // HO1: Undo can take this copy away again
        $list[] = $n; $next = $n;
      }
      if (!$on && function_exists('ho1_undo_next')){ $list = ho1_undo_next($list, $i); foreach ($list as $x) if (($x['id'] ?? '') === $id) $hit = wt_norm($x); }   // HO1: Undo of done: the untouched next copy goes
      return $list;
    }
    return false;
  });
  if (!$ok || !$hit) return [null, 'That to-do is not there any more.'];
  if ($hit['job'] !== '') wt_log($hit['job'], ($on ? 'Ticked off: ' : 'Reopened: ') . $hit['title']);
  elseif ($hit['lead'] !== '') wt_lead_log($hit['lead'], 'todo', ($on ? 'Ticked off: ' : 'Reopened: ') . $hit['title']);   // N1
  return [$hit, '', $next];
}

function todo_trash($id){
  $id = (string)$id; $hit = null;
  if (str_starts_with($id, 'fu:')) return wt_followup_done(substr($id, 3), true);
  $ok = wt_mutate(wt_file(), function($list) use ($id, &$hit){
    foreach ($list as $i => $t){ if (($t['id'] ?? '') === $id){ $hit = wt_norm($t); unset($list[$i]); return array_values($list); } }
    return false;
  });
  if (!$ok || !$hit) return [null, 'That to-do is not there any more.'];
  $hit['trashed_ts'] = time(); $hit['trashed_by'] = wt_actor()['name'];
  wt_mutate(wt_trash_file(), function($list) use ($hit){ $list[] = $hit; return array_slice($list, -500); });
  if ($hit['job'] !== '') wt_log($hit['job'], 'Removed to-do: ' . $hit['title']);
  elseif ($hit['lead'] !== '') wt_lead_log($hit['lead'], 'todo', 'Removed to-do: ' . $hit['title']);   // N1
  return [$hit, ''];
}
function todo_restore($id){
  $id = (string)$id; $hit = null;
  wt_mutate(wt_trash_file(), function($list) use ($id, &$hit){
    foreach ($list as $i => $t){ if (($t['id'] ?? '') === $id){ $hit = wt_norm($t); unset($list[$i]); return array_values($list); } }
    return false;
  });
  if (!$hit) return [null, 'Nothing to put back.'];
  wt_mutate(wt_file(), function($list) use ($hit){ $list[] = $hit; return $list; });
  if ($hit['job'] !== '') wt_log($hit['job'], 'Put back to-do: ' . $hit['title']);
  elseif ($hit['lead'] !== '') wt_lead_log($hit['lead'], 'todo', 'Put back to-do: ' . $hit['title']);   // N1
  return [$hit, ''];
}

// ---------------------------------------------------------------- the Jobs page follow-up, shown as a to-do
function wt_followup_todo($slug, array $j){
  $fu = is_array($j['followup'] ?? null) ? $j['followup'] : [];
  $date = wt_date($fu['date'] ?? ''); $note = trim((string)($fu['note'] ?? ''));
  if ($date === '' && $note === '') return null;
  $client = trim((string)($j['client'] ?? ''));
  // N1: the to-do gets a short name and the follow-up's words show as its note
  $first = trim(explode(' ', trim((string)preg_replace('/\s+(and|&)\s+.*/i', '', $client)))[0] ?? '');
  $t = wt_norm(['id' => 'fu:' . $slug, 'title' => 'Follow up' . ($first !== '' ? ' with ' . $first : ''), 'note' => $note, 'job' => $slug, 'due' => $date,
    'src' => ['kind' => 'followup', 'label' => 'Follow-up from the Jobs page' . (!empty($fu['set']) ? ', set ' . $fu['set'] : '')], 'created_ts' => strtotime((string)($fu['set'] ?? '')) ?: 0]);
  $t['follow'] = true;
  return $t;
}
function wt_followup_done($slug, $on){
  if (!$on || !function_exists('job_update')) return [null, 'A follow-up can only be ticked off.'];
  $done = null;
  job_update($slug, function(&$j) use (&$done){
    if (empty($j['followup'])) return false;
    $note = trim((string)($j['followup']['note'] ?? ''));
    unset($j['followup']);
    if (function_exists('log_activity')) log_activity($j, 'note', 'Follow-up done' . ($note !== '' ? ': ' . $note : ''), !empty($GLOBALS['WT_ACTOR']) ? (string)$GLOBALS['WT_ACTOR']['name'] : '');
    $done = true; return true;
  });
  if (!$done) return [null, 'That follow-up is already gone.'];
  $t = wt_norm(['id' => 'fu:' . $slug, 'title' => 'Follow-up', 'job' => $slug, 'done' => true]); $t['follow'] = true;
  return [$t, '', null];
}
function wt_followup_update($slug, array $in){
  if (!function_exists('job_update')) return [null, 'Not available.'];
  $out = null;
  job_update($slug, function(&$j) use ($in, &$out){
    if (empty($j['followup'])) return false;
    if (array_key_exists('due', $in)){ $d = wt_date($in['due']); if ($d !== '') $j['followup']['date'] = $d; }
    if (array_key_exists('title', $in)){ $n = wt_clean($in['title'], 140); if ($n !== '') $j['followup']['note'] = $n; }
    if (array_key_exists('note', $in)){ $n = wt_clean($in['note'], 140); if ($n !== '') $j['followup']['note'] = $n; }
    $out = $j; return true;
  });
  if (!$out) return [null, 'That follow-up is already gone.'];
  return [wt_followup_todo($slug, $out), ''];
}

// ---------------------------------------------------------------- listing
// every to-do this login may see, with the job's name on it. $opts: done (bool, include done), job (slug), days (only due within N days, undated included when $opts['undated'])
// what the screens show with a to-do: the job's name and stage, how many days to go, and (N1) the lead it sits on
function wt_decorate(array $t){
  $js = wt_job_summary((string)($t['job'] ?? ''));
  $t['job_name'] = $js['name']; $t['job_stage'] = $js['stage']; $t['job_client'] = $js['client']; $t['job_brand'] = $js['brand'];
  $t['days'] = wt_days($t['due'] ?? '');
  $t['follow'] = !empty($t['follow']);
  if (($t['job'] ?? '') === '' && ($t['lead'] ?? '') !== ''){   // N1: named after the lead, linked to it
    $ls = wt_lead_summary($t['lead']);
    $t['lead_name'] = wt_lead_name($t['lead']); $t['lead_href'] = 'leads.php?id=' . rawurlencode($t['lead']);
    $t['lead_site'] = $ls ? (string)(LEAD_SITES[$ls['site']]['short'] ?? '') : '';
    $t['job_name'] = 'Lead · ' . $t['lead_name']; $t['job_stage'] = $ls && function_exists('lead_stage_label') ? lead_stage_label((string)$ls['stage'], ['site' => $ls['site']]) : '';
  }
  return $t;
}
function todos_visible(array $opts = []){
  $slugs = wt_slugs(); $set = array_fill_keys($slugs, true);
  $canBiz = wt_can('all_jobs');
  $only = isset($opts['job']) ? wt_slug($opts['job']) : null;
  $onlyLead = isset($opts['lead']) ? wt_lead_id($opts['lead']) : null;   // N1
  $out = [];
  foreach (todos_all() as $t){
    if ($t['done'] && empty($opts['done'])) continue;
    if ($t['job'] !== ''){ if (!isset($set[$t['job']])) continue; }
    elseif ($t['lead'] !== ''){ if (!wt_lead_can($t['lead'])) continue; }   // N1: a lead's to-do, for whoever may see that lead
    elseif (!$canBiz) continue;
    if ($only !== null && $t['job'] !== $only) continue;
    if ($onlyLead !== null && $t['lead'] !== $onlyLead) continue;
    $out[] = $t;
  }
  if (empty($opts['nofollow']) && $onlyLead === null){
    foreach ($slugs as $s){
      if ($only !== null && $s !== $only) continue;
      $j = function_exists('load_job') ? load_job($s) : null;
      if (!$j || !empty($j['archived'])) continue;
      $f = wt_followup_todo($s, $j);
      if ($f) $out[] = $f;
    }
  }
  foreach ($out as &$t) $t = wt_decorate($t);
  unset($t);
  usort($out, function($a, $b){
    if ($a['done'] !== $b['done']) return $a['done'] ? 1 : -1;
    $ad = $a['due'] !== '' ? $a['due'] : '9999'; $bd = $b['due'] !== '' ? $b['due'] : '9999';
    if ($ad !== $bd) return strcmp($ad, $bd);
    return ($a['created_ts'] <=> $b['created_ts']);
  });
  return $out;
}
// the next thing to do on a job: the earliest open to-do that is not waiting on someone
function todos_next_for_job($slug){
  $slug = wt_slug($slug); if ($slug === '') return null;
  foreach (todos_visible(['job' => $slug]) as $t){
    if ($t['done'] || $t['wait'] !== '') continue;
    return ['id' => $t['id'], 't' => $t['title'], 'due' => $t['due'], 'days' => $t['days'], 'who' => $t['who_name'], 'follow' => $t['follow']];
  }
  return null;
}
function todos_open_count($slug){
  $n = 0; foreach (todos_visible(['job' => $slug]) as $t) if (!$t['done']) $n++; return $n;
}
// counts for a rail badge: how many are due today or late for this login (not waiting on others)
function todos_due_count(){
  $n = 0; foreach (todos_visible() as $t) if (!$t['done'] && $t['wait'] === '' && $t['days'] !== null && $t['days'] <= 0) $n++; return $n;
}

// the morning email: real to-dos only (follow-ups already have their own sections there)
function todos_digest_sections(){
  $late = []; $today = []; $wait = [];
  // the digest runs from cron with no login, and goes to the owner and staff, who see every job
  $keep = $GLOBALS['WT_ACTOR'] ?? null;
  $GLOBALS['WT_ACTOR'] = ['id' => 'digest', 'name' => 'Portal', 'first' => 'Portal', 'role' => 'owner'];
  $all = todos_visible(['nofollow' => true]);
  if ($keep === null) unset($GLOBALS['WT_ACTOR']); else $GLOBALS['WT_ACTOR'] = $keep;
  foreach ($all as $t){
    if ($t['done']) continue;
    $label = ($t['job'] !== '' || $t['lead'] !== '' ? $t['job_name'] . ': ' : '') . $t['title'] . ($t['who_name'] !== '' ? ' (' . $t['who_name'] . ')' : '');
    if ($t['wait'] !== ''){
      $nd = wt_days($t['nudge']);
      if ($nd !== null && $nd <= 0) $wait[] = $label . ' - ' . (WT_WAIT[$t['wait']] ?? 'waiting') . ', nudge due';
      continue;
    }
    if ($t['days'] === null) continue;
    if ($t['days'] < 0) $late[] = $label . ' - was due ' . date('D M j', strtotime($t['due']));
    elseif ($t['days'] === 0) $today[] = $label;
  }
  return [['To-dos late', $late], ['To do today', $today], ['Waiting on others, time to nudge', $wait]];
}

// ---------------------------------------------------------------- email the person a to-do was given to
function wt_notify_assign(array $t, ?array $actor = null){
  if ($t['who'] === '' || !function_exists('portal_notify')) return false;
  if (!empty($GLOBALS['HO1_QUIET'])) return false;   // HO1: Give Claude's picks sends one summary email per person instead
  $actor = $actor ?? wt_actor();
  if ($t['who'] === $actor['id']) return false;
  $p = wt_person($t['who']);
  if (!$p || $p['email'] === '' || !filter_var($p['email'], FILTER_VALIDATE_EMAIL)) return false;
  $js = wt_job_summary($t['job']);
  $base = defined('PORTAL_BASE_URL') ? rtrim(PORTAL_BASE_URL, '/') : '';
  $url = $t['job'] !== '' ? $base . '/admin.php?job=' . urlencode($t['job']) . '&tab=todos' : ($t['lead'] !== '' ? $base . '/leads.php?id=' . urlencode($t['lead']) : $base . '/today.php');
  $rows = ['To-do' => $t['title']];
  if ($t['job'] !== '') $rows['Job'] = $js['name'] . ($js['client'] !== '' ? ' (' . $js['client'] . ')' : '');
  elseif ($t['lead'] !== '') $rows['Lead'] = wt_lead_name($t['lead']);   // N1
  if ($t['due'] !== '') $rows['Due'] = date('l M j', strtotime($t['due']));
  if ($t['note'] !== '') $rows['Note'] = $t['note'];
  $rows['From'] = $actor['name'];
  $plain = $actor['name'] . " put a to-do on your list.\n\n" . $t['title'] . ($t['job'] !== '' ? "\nJob: " . $js['name'] : '') . ($t['due'] !== '' ? "\nDue: " . date('l M j', strtotime($t['due'])) : '') . "\n\nOpen it: " . $url;
  try {
    portal_notify('To-do for you: ' . $t['title'], $plain, ['to' => $p['email'], 'heading' => 'WallabyPortal', 'sub' => 'A to-do was put on your list', 'rows' => $rows, 'cta' => [$url, 'Open it']]);
  } catch (Throwable $e){ return false; }
  return true;
}

// ---------------------------------------------------------------- the client's page: "What we need from you"
// v4.1: the client's own to-do list. "Your to-do list" is what we are waiting on THEM for (wait = client), with an
// "I've done this" button that posts to client_todo.php. Our own client-visible steps show underneath as
// "What we're working on", so the client never sees our tasks listed as theirs. shell.js adds signatures and
// new photos to the same list on the client's Overview.
function todos_client_block_html(array $job){
  if (!todos_enabled()) return '';
  $slug = (string)($job['slug'] ?? ''); if ($slug === '') return '';
  $mine = []; $done = []; $ours = [];
  foreach (todos_all() as $t){
    if ($t['job'] !== $slug || !$t['client_vis']) continue;
    if ($t['wait'] === 'client'){ if ($t['done']){ if ($t['done_ts'] >= time() - 14 * 86400) $done[] = $t; } else $mine[] = $t; }
    elseif (!$t['done']) $ours[] = $t;
  }
  if (!$mine && !$done && !$ours) return '';
  $byDue = fn($a, $b) => strcmp($a['due'] !== '' ? $a['due'] : '9999', $b['due'] !== '' ? $b['due'] : '9999');
  usort($mine, $byDue); usort($ours, $byDue);
  $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
  $k = (string)($_GET['k'] ?? '');
  $can = $k !== '' && (string)($job['clientkey'] ?? '') !== '' && hash_equals((string)$job['clientkey'], $k);
  $h = '<style>'
     . 'html body .wt-cb{background:#fff;border:1px solid #e0d8c8;border-radius:20px;padding:18px 20px 8px;margin:0 0 16px;font-family:Jost,sans-serif;color:#23271f;box-sizing:border-box}'
     . 'html body .wt-cb-hd{display:flex;justify-content:space-between;align-items:baseline;gap:10px;flex-wrap:wrap}'
     . 'html body .wt-cb h2{margin:0;font-family:"Cormorant Garamond",serif;font-size:24px;font-weight:600;color:#1b2a22;text-transform:none;letter-spacing:0}'
     . 'html body .wt-cb h2 span,html body .wt-cb-hd small{font-family:Jost,sans-serif;font-size:15px;font-weight:400;color:#6b6f64}'
     . 'html body .wt-cb-note{margin:4px 0 8px;font-size:15px;color:#6b6f64;line-height:1.45}'
     . 'html body .wt-cb-k{margin:14px 0 2px;font-size:12px;letter-spacing:1.3px;text-transform:uppercase;color:#7a5a25;font-weight:500}'
     . 'html body .wt-cb-r{display:flex;gap:12px;align-items:center;flex-wrap:wrap;padding:12px 0;border-top:1px solid #ece4d6}'
     . 'html body .wt-cb-i{flex:none;width:24px;height:24px;border-radius:12px;border:2px solid #c9c0ad;box-sizing:border-box}'
     . 'html body .wt-cb-r.done .wt-cb-i{border:0;background:#e6efe6 url("data:image/svg+xml,%3Csvg xmlns=%27http://www.w3.org/2000/svg%27 viewBox=%270 0 24 24%27%3E%3Cpath d=%27M6 12.5l4 4 8-9%27 fill=%27none%27 stroke=%27%2324532e%27 stroke-width=%272.4%27 stroke-linecap=%27round%27 stroke-linejoin=%27round%27/%3E%3C/svg%3E") center/16px no-repeat}'
     . 'html body .wt-cb-r.ours .wt-cb-i{border-style:dashed}'
     . 'html body .wt-cb-t{flex:1 1 200px;min-width:0;display:flex;flex-direction:column;gap:2px}'
     . 'html body .wt-cb-t strong{font-weight:500;font-size:16px}'
     . 'html body .wt-cb-r.done .wt-cb-t strong{color:#6b6f64;font-weight:400}'
     . 'html body .wt-cb-t small{font-size:14px;color:#6b6f64;line-height:1.45}html body .wt-cb-t small.late{color:#9a4034}'
     . 'html body .wt-cb-f{margin:0}'
     . 'html body .wt-cb button.wt-cb-b,html body .wt-cb a.wt-cb-b{display:inline-flex;align-items:center;justify-content:center;min-height:44px;padding:0 16px;border-radius:12px;border:1px solid #e0d8c8;background:#fff;color:#23271f;font:500 15px Jost,sans-serif;cursor:pointer;text-decoration:none;box-shadow:none;text-transform:none;letter-spacing:0}'
     . 'html body .wt-cb button.wt-cb-b.p,html body .wt-cb a.wt-cb-b.p{background:#2c6437;border-color:#2c6437;color:#fff}'
     . 'html body .wt-cb button.wt-cb-b:focus-visible,html body .wt-cb a.wt-cb-b:focus-visible{outline:2px solid #1b2a22;outline-offset:2px}'
     . '@media (max-width:640px){html body .wt-cb{padding:16px 14px 6px}html body .wt-cb-f,html body .wt-cb-f .wt-cb-b,html body .wt-cb-r>.wt-cb-b{width:100%}html body .wt-cb-f{flex:1 1 100%}}'
     . '</style>';
  $h .= '<section class="wt-cb" id="todos" data-ytd aria-labelledby="wt-cb-h">';
  if ($mine || $done){
    $n = count($mine);
    $h .= '<div class="wt-cb-hd"><h2 id="wt-cb-h">Your to-do list' . ($n ? ' <span>&middot; ' . $n . '</span>' : '') . '</h2>' . ($done ? '<small>' . count($done) . ' done</small>' : '') . '</div>';
    $h .= '<p class="wt-cb-note">' . ($n ? 'A few things from you keep your project on time. Tick each one off when it&#8217;s done and we&#8217;ll see it straight away.' : 'Nothing waiting on you right now. Thank you.') . '</p>';
    $h .= '<div class="wt-cb-list" data-ytd-list>';
    foreach ($mine as $t){
      $d = $t['due'] !== '' ? wt_days($t['due']) : null;
      $when = $t['due'] !== '' ? (($d !== null && $d < 0) ? 'We were hoping for this by ' : 'By ') . date('l M j', strtotime($t['due'])) : '';
      // v4.2: the client reads the client wording, and never our internal note
      $h .= '<div class="wt-cb-r"><span class="wt-cb-i" aria-hidden="true"></span><div class="wt-cb-t"><strong>' . $e(wt_client_title($t)) . '</strong>'
          . ($when !== '' ? '<small' . (($d !== null && $d < 0) ? ' class="late"' : '') . '>' . $e($when) . '</small>' : '') . '</div>';
      if ($can) $h .= '<form method="post" action="client_todo.php" class="wt-cb-f"><input type="hidden" name="j" value="' . $e($slug) . '"><input type="hidden" name="k" value="' . $e($k) . '"><input type="hidden" name="id" value="' . $e($t['id']) . '"><input type="hidden" name="act" value="done"><button type="submit" class="wt-cb-b">I&#8217;ve done this</button></form>';
      $h .= '</div>';
    }
    foreach ($done as $t) $h .= '<div class="wt-cb-r done"><span class="wt-cb-i" aria-hidden="true"></span><div class="wt-cb-t"><strong>' . $e(wt_client_title($t)) . '</strong><small>Done, thank you</small></div></div>';
    $h .= '</div>';
  }
  if ($ours){
    $h .= ($mine || $done) ? '<div class="wt-cb-k">What we&#8217;re working on</div>' : '<div class="wt-cb-hd"><h2 id="wt-cb-h">What we&#8217;re working on</h2></div>';
    $h .= '<div class="wt-cb-list">';
    foreach (array_slice($ours, 0, 6) as $t){
      $w = $t['due'] !== '' ? 'Planned for ' . date('M j', strtotime($t['due'])) : '';
      $h .= '<div class="wt-cb-r ours"><span class="wt-cb-i" aria-hidden="true"></span><div class="wt-cb-t"><strong>' . $e(wt_client_title($t)) . '</strong>' . ($w !== '' ? '<small>' . $e($w) . '</small>' : '') . '</div></div>';
    }
    $h .= '</div>';
  }
  return $h . '</section>';
}

// ---------------------------------------------------------------- templates
function wt_tpl_norm(array $t){
  $stages = [];
  foreach ((array)($t['stages'] ?? []) as $s){
    $steps = [];
    foreach ((array)($s['steps'] ?? []) as $st){
      $from = (string)($st['from'] ?? 'start'); if (!isset(WT_ANCHORS[$from]) && $from !== 'none') $from = 'start';
      $who = (string)($st['who'] ?? 'owner'); if (!in_array($who, ['owner', 'staff', 'client', 'sub', 'inspector'], true)) $who = 'owner';
      $title = wt_clean($st['title'] ?? '', 200); $ct = wt_clean($st['client_title'] ?? '', 200);
      $steps[] = ['title' => $title, 'from' => $from, 'days' => (int)($st['days'] ?? 0), 'who' => $who, 'client_vis' => !empty($st['client_vis']),
        'client_title' => $ct !== '' ? $ct : wt_client_default((string)($t['id'] ?? ''), $title),   // v4.2
        'gate' => wt_gate_of(['gate' => $st['gate'] ?? null, 'title' => $title], (string)($t['id'] ?? ''))];   // v4.3
    }
    $stages[] = ['name' => wt_clean($s['name'] ?? 'Steps', 80), 'steps' => $steps];
  }
  return ['id' => (string)($t['id'] ?? ''), 'name' => wt_clean($t['name'] ?? '', 80), 'kind' => wt_clean($t['kind'] ?? 'other', 20), 'stages' => $stages,
    'uses' => (int)($t['uses'] ?? 0), 'created_ts' => (int)($t['created_ts'] ?? 0), 'updated_ts' => (int)($t['updated_ts'] ?? 0), 'from_job' => (string)($t['from_job'] ?? '')];
}
function todo_templates_all(){
  if (!is_file(wt_tpl_file())) wt_write(wt_tpl_file(), wt_tpl_seed());
  return array_map('wt_tpl_norm', wt_read(wt_tpl_file()));
}
function todo_template_get($id){ foreach (todo_templates_all() as $t) if ($t['id'] === (string)$id) return $t; return null; }
function todo_template_steps_count(array $t){ $n = 0; foreach ($t['stages'] as $s) $n += count($s['steps']); return $n; }
function todo_template_save(array $in){
  $t = wt_tpl_norm($in);
  if ($t['name'] === '') return [null, 'Give the template a name.'];
  if ($t['id'] === '') { $t['id'] = wt_id('tpl'); $t['created_ts'] = time(); }
  $t['updated_ts'] = time();
  $saved = null;
  wt_mutate(wt_tpl_file(), function($list) use ($t, &$saved){
    if (!$list) $list = wt_tpl_seed();
    foreach ($list as $i => $x){ if (($x['id'] ?? '') === $t['id']){ $t['uses'] = (int)($x['uses'] ?? 0); $t['created_ts'] = (int)($x['created_ts'] ?? $t['created_ts']); $list[$i] = $t; $saved = $t; return $list; } }
    $list[] = $t; $saved = $t; return $list;
  });
  return $saved ? [$saved, ''] : [null, 'Could not save the template.'];
}
function todo_template_trash($id){
  $hit = null;
  wt_mutate(wt_tpl_file(), function($list) use ($id, &$hit){
    foreach ($list as $i => $x){ if (($x['id'] ?? '') === (string)$id){ $hit = $x; unset($list[$i]); return array_values($list); } }
    return false;
  });
  if (!$hit) return [null, 'That template is not there.'];
  $hit['trashed_ts'] = time();
  wt_mutate(DATA_DIR . '/_trash/todo-templates-trash.json', function($list) use ($hit){ $list[] = $hit; return array_slice($list, -100); });
  return [$hit, ''];
}
// which key days a template needs, in the order they are first used
function todo_template_anchors(array $t){
  $a = [];
  foreach ($t['stages'] as $s) foreach ($s['steps'] as $st) if ($st['from'] !== 'none' && !in_array($st['from'], $a, true)) $a[] = $st['from'];
  return $a;
}
// guess key days from the job: the schedule rows and the quote
function todo_job_anchor_guess(array $job){
  $g = [];
  foreach (($job['schedule'] ?? []) as $r){
    $title = strtolower((string)($r['title'] ?? '')); $d = wt_date($r['start'] ?? '');
    if ($d === '') continue;
    if (!isset($g['crane']) && preg_match('/crane|pool set|set day|delivery/', $title)) $g['crane'] = $d;
    if (!isset($g['handover']) && preg_match('/handover|hand over|walk.?through|final/', $title)) $g['handover'] = $d;
    if (!isset($g['permit']) && preg_match('/permit/', $title)) $g['permit'] = $d;
    if (!isset($g['start']) && preg_match('/start|site prep|dig|excavat|demo|kick/', $title)) $g['start'] = $d;
  }
  if (!isset($g['start'])){ foreach (($job['schedule'] ?? []) as $r){ $d = wt_date($r['start'] ?? ''); if ($d !== ''){ $g['start'] = $d; break; } } }
  $q = $job['quote'] ?? [];
  if (!empty($q['published_ts']) || !empty($q['published'])) { $ts = strtotime((string)($q['published_ts'] ?? $q['published'])); if ($ts) $g['send'] = date('Y-m-d', $ts); }
  if (!empty($q['expires']) && strtotime((string)$q['expires'])) $g['expire'] = date('Y-m-d', strtotime((string)$q['expires']));
  if (!empty($job['won']['ts'])) $g['sign'] = wt_date($job['won']['ts']);
  return $g;
}
// load a template onto a job. $anchors: ['crane' => 'Y-m-d', ...]. Steps whose key day is unknown land undated.
function todo_template_apply($tplId, $slug, array $anchors, array $opts = []){
  $t = todo_template_get($tplId); $slug = wt_slug($slug);
  if (!$t) return [0, 'That template is not there.'];
  if ($slug === '' || !wt_job_summary($slug)['exists']) return [0, 'Pick a job for it.'];
  $people = wt_people(); $owner = null; $staff = null;
  foreach ($people as $p){ if ($p['role'] === 'owner' && !$owner) $owner = $p; if ($p['role'] === 'staff' && !$staff) $staff = $p; }
  $a = wt_actor(); $made = []; $n = 0;
  $clean = []; foreach ($anchors as $k => $v){ $d = wt_date($v); if (isset(WT_ANCHORS[$k]) && $d !== '') $clean[$k] = $d; }
  $ok = wt_mutate(wt_file(), function($list) use ($t, $slug, $clean, $owner, $staff, $a, &$made, &$n){
    foreach ($t['stages'] as $si => $s){
      foreach ($s['steps'] as $ki => $st){
        $due = '';
        if ($st['from'] !== 'none' && isset($clean[$st['from']])) $due = date('Y-m-d', strtotime($clean[$st['from']] . ' ' . ($st['days'] >= 0 ? '+' : '') . $st['days'] . ' days'));
        $who = ''; $whoName = ''; $wait = '';
        if ($st['who'] === 'owner' && $owner){ $who = $owner['id']; $whoName = $owner['name']; }
        elseif ($st['who'] === 'staff'){ $p = $staff ?: $owner; if ($p){ $who = $p['id']; $whoName = $p['name']; } }
        elseif (in_array($st['who'], ['client', 'sub', 'inspector'], true)) $wait = $st['who'];
        $lab = WT_ANCHORS[$st['from']] ?? '';
        $when = $st['from'] === 'none' ? 'no set day' : ($st['days'] === 0 ? 'on ' . strtolower($lab) : abs($st['days']) . ' day' . (abs($st['days']) === 1 ? '' : 's') . ($st['days'] < 0 ? ' before ' : ' after ') . strtolower($lab));
        $row = wt_norm(['id' => wt_id('t'), 'title' => $st['title'], 'job' => $slug, 'stage' => $s['name'], 'due' => $due, 'who' => $who, 'who_name' => $whoName, 'wait' => $wait,
          'client_vis' => $st['client_vis'], 'client_title' => (string)($st['client_title'] ?? ''), 'gate' => !empty($st['gate']), 'src' => ['kind' => 'template', 'label' => 'Template: ' . $t['name'] . ', ' . $when], 'tpl' => $t['id'], 'tpl_step' => $si . '.' . $ki,
          'created_ts' => time(), 'created_by' => $a['name'], 'updated_ts' => time()]);
        $list[] = $row; $made[] = $row; $n++;
      }
    }
    return $list;
  });
  if (!$ok) return [0, 'Could not save the to-dos.'];
  wt_mutate(wt_tpl_file(), function($list) use ($t){ foreach ($list as $i => $x) if (($x['id'] ?? '') === $t['id']) $list[$i]['uses'] = (int)($x['uses'] ?? 0) + 1; return $list; });
  if (function_exists('job_update')) job_update($slug, function(&$j) use ($t, $clean, $n){
    $j['todo_tpl'] = ['id' => $t['id'], 'name' => $t['name'], 'applied' => date('M j, Y'), 'applied_ts' => time(), 'anchors' => $clean, 'n' => $n];
    if (function_exists('log_activity')) log_activity($j, 'todo', 'Loaded the "' . $t['name'] . '" checklist: ' . $n . ' to-dos', !empty($GLOBALS['WT_ACTOR']) ? (string)$GLOBALS['WT_ACTOR']['name'] : '');
    return true;
  });
  return [$n, ''];
}
// make (or refresh) a template from a job's own to-dos: "make the Belmont list our plunge pool template"
function todo_template_from_job($slug, $name, $kind = 'other', $existingId = ''){
  $slug = wt_slug($slug); $job = $slug !== '' && function_exists('load_job') ? load_job($slug) : null;
  if (!$job) return [null, 'That job is not in the portal.'];
  $anch = is_array($job['todo_tpl']['anchors'] ?? null) ? $job['todo_tpl']['anchors'] : [];
  if (!$anch) $anch = todo_job_anchor_guess($job);
  $base = $anch['start'] ?? ($anch['sign'] ?? ($anch['crane'] ?? ''));
  $baseKey = isset($anch['start']) ? 'start' : (isset($anch['sign']) ? 'sign' : (isset($anch['crane']) ? 'crane' : 'none'));
  $stages = [];
  foreach (todos_all() as $t){
    if ($t['job'] !== $slug) continue;
    $sn = $t['stage'] !== '' ? $t['stage'] : 'Steps';
    $from = 'none'; $days = 0;
    if ($t['due'] !== ''){
      $best = null;
      foreach ($anch as $k => $d){ $diff = (int)round((strtotime($t['due']) - strtotime($d)) / 86400); if ($best === null || abs($diff) < abs($best[1])) $best = [$k, $diff]; }
      if ($best){ $from = $best[0]; $days = $best[1]; }
      elseif ($base !== ''){ $from = $baseKey; $days = (int)round((strtotime($t['due']) - strtotime($base)) / 86400); }
    }
    $who = $t['wait'] !== '' ? $t['wait'] : (($p = wt_person($t['who'])) ? ($p['role'] === 'owner' ? 'owner' : 'staff') : 'owner');
    $stages[$sn]['name'] = $sn;
    $stages[$sn]['steps'][] = ['title' => $t['title'], 'from' => $from, 'days' => $days, 'who' => $who, 'client_vis' => $t['client_vis'], 'client_title' => $t['client_title'], 'gate' => !empty($t['gate'])];
  }
  if (!$stages) return [null, 'That job has no to-dos to copy.'];
  return todo_template_save(['id' => $existingId, 'name' => $name !== '' ? $name : ('From ' . ($job['name'] ?? $slug)), 'kind' => $kind, 'stages' => array_values($stages), 'from_job' => $slug]);
}

function wt_tpl_seed(){
  $now = time();
  $S = fn($title, $from, $days, $who = 'owner', $vis = false) => ['title' => $title, 'from' => $from, 'days' => $days, 'who' => $who, 'client_vis' => $vis];
  return [
    ['id' => 'tpl_plunge', 'name' => 'Plunge pool install', 'kind' => 'pool', 'uses' => 0, 'created_ts' => $now, 'updated_ts' => $now, 'stages' => [
      ['name' => 'Survey and design', 'steps' => [$S('Site survey and photos', 'sign', 0), $S('Confirm crane access and where the truck parks', 'sign', 2), $S('Design and renders signed off', 'sign', 7, 'owner', true), $S('Send the Installation agreement', 'sign', 7, 'staff', true)]],
      ['name' => 'Permitting', 'steps' => [$S('Permit drawings to Metro Codes', 'sign', 10, 'staff'), $S('Permit issued', 'permit', 0, 'inspector'), $S('Order the Plungie shell', 'permit', 0)]],
      ['name' => 'Site prep', 'steps' => [$S('Collect the site prep payment', 'permit', 1, 'staff'), $S('Call 811 for the locate', 'crane', -10, 'staff'), $S('Pick your coping and tile', 'crane', -10, 'client', true), $S('Order the coping and tile', 'crane', -7), $S('Confirm the crane and street access', 'crane', -7), $S('Dig, base and plumbing rough-in', 'crane', -1)]],
      ['name' => 'Pool set', 'steps' => [$S('Crane in, set the pool', 'crane', 0, 'owner', true), $S('Plumbing and electrical hook-up', 'crane', 1), $S('Backfill and pre-plaster inspection', 'crane', 2, 'inspector')]],
      ['name' => 'Hardscape and handover', 'steps' => [$S('Coping and decking', 'crane', 5), $S('Fill, start-up and water test', 'crane', 8), $S('Handover walk-through', 'handover', 0, 'owner', true), $S('Send the care guide and warranty', 'handover', 1, 'staff', true), $S('Ask for a Google review', 'handover', 3, 'staff')]],
    ]],
    ['id' => 'tpl_fiberglass', 'name' => 'Fiberglass pool install', 'kind' => 'pool', 'uses' => 0, 'created_ts' => $now, 'updated_ts' => $now, 'stages' => [
      ['name' => 'Survey and design', 'steps' => [$S('Site survey and photos', 'sign', 0), $S('Confirm the shell model and color', 'sign', 3, 'client', true), $S('Order the shell', 'sign', 5)]],
      ['name' => 'Permitting', 'steps' => [$S('Permit drawings to Metro Codes', 'sign', 10, 'staff'), $S('Permit issued', 'permit', 0, 'inspector')]],
      ['name' => 'Site prep', 'steps' => [$S('Call 811 for the locate', 'crane', -10, 'staff'), $S('Confirm delivery day with the factory', 'crane', -7), $S('Dig and base', 'crane', -2)]],
      ['name' => 'Set and finish', 'steps' => [$S('Set the shell and level', 'crane', 0, 'owner', true), $S('Plumbing and backfill', 'crane', 1), $S('Coping and decking', 'crane', 5), $S('Fill, start-up and water test', 'crane', 8), $S('Handover walk-through', 'handover', 0, 'owner', true), $S('Ask for a Google review', 'handover', 3, 'staff')]],
    ]],
    ['id' => 'tpl_dadu', 'name' => 'DADU build', 'kind' => 'dadu', 'uses' => 0, 'created_ts' => $now, 'updated_ts' => $now, 'stages' => [
      ['name' => 'Design and consulting', 'steps' => [$S('Survey, setbacks and zoning check', 'sign', 0), $S('Concept plans to the client', 'sign', 14, 'owner', true), $S('Plans approved by the client', 'sign', 21, 'client', true), $S('Engineering and energy calcs', 'sign', 28)]],
      ['name' => 'Permitting', 'steps' => [$S('Submit to Metro Codes', 'sign', 35, 'staff'), $S('Permit issued', 'permit', 0, 'inspector'), $S('Collect the construction deposit', 'permit', 1, 'staff', true)]],
      ['name' => 'Foundation and framing', 'steps' => [$S('Call 811 and set the silt fence', 'start', -3, 'staff'), $S('Footings and slab', 'start', 0), $S('Footing inspection', 'start', 2, 'inspector'), $S('Framing', 'start', 7), $S('Framing inspection', 'start', 21, 'inspector')]],
      ['name' => 'Rough-ins and finish', 'steps' => [$S('Plumbing, electrical and HVAC rough-in', 'start', 22), $S('Rough-in inspections', 'start', 30, 'inspector'), $S('Pick fixtures, tile and paint colors', 'start', 25, 'client', true), $S('Drywall and paint', 'start', 40), $S('Finish work and fixtures', 'start', 55)]],
      ['name' => 'Handover', 'steps' => [$S('Final inspection and certificate of occupancy', 'handover', -5, 'inspector'), $S('Handover walk-through', 'handover', 0, 'owner', true), $S('Send the warranty and care guide', 'handover', 1, 'staff', true), $S('Ask for a Google review', 'handover', 3, 'staff')]],
    ]],
    ['id' => 'tpl_deck', 'name' => 'Deck build', 'kind' => 'deck', 'uses' => 0, 'created_ts' => $now, 'updated_ts' => $now, 'stages' => [
      ['name' => 'Before we start', 'steps' => [$S('Confirm the board and railing choice', 'start', -10, 'client', true), $S('Order lumber, hardware and railings', 'start', -7), $S('Call 811 for the locate', 'start', -5, 'staff'), $S('Permit issued', 'permit', 0, 'inspector')]],
      ['name' => 'Build', 'steps' => [$S('Footings dug and poured', 'start', 0), $S('Footing inspection', 'start', 1, 'inspector'), $S('Framing', 'start', 3), $S('Decking and railings', 'start', 6), $S('Stairs, skirting and clean-up', 'start', 8)]],
      ['name' => 'Handover', 'steps' => [$S('Final inspection', 'handover', -1, 'inspector'), $S('Handover walk-through', 'handover', 0, 'owner', true), $S('Ask for a Google review', 'handover', 3, 'staff')]],
    ]],
    ['id' => 'tpl_roof', 'name' => 'Roof replacement', 'kind' => 'roof', 'uses' => 0, 'created_ts' => $now, 'updated_ts' => $now, 'stages' => [
      ['name' => 'Before install', 'steps' => [$S('Pick the shingle color', 'start', -7, 'client', true), $S('Order shingles and materials', 'start', -5), $S('Confirm delivery and dumpster with the crew', 'start', -3, 'sub'), $S('Tell the client what to move off the driveway', 'start', -1, 'staff', true)]],
      ['name' => 'Install', 'steps' => [$S('Tear-off and dry-in', 'start', 0), $S('Shingles, flashing and vents', 'start', 1), $S('Clean-up and magnet sweep', 'start', 2)]],
      ['name' => 'After', 'steps' => [$S('Final walk-through and photos', 'handover', 0, 'owner', true), $S('Send the warranty', 'handover', 1, 'staff', true), $S('Ask for a Google review', 'handover', 3, 'staff')]],
    ]],
    ['id' => 'tpl_quote', 'name' => 'Quote follow-up', 'kind' => 'quote', 'uses' => 0, 'created_ts' => $now, 'updated_ts' => $now, 'stages' => [
      ['name' => 'After sending', 'steps' => [$S('Call about the quote', 'send', 3), $S('Email a short check-in', 'send', 7), $S('Last-chance call before the price expires', 'expire', -3)]],
    ]],
  ];
}

// ---------------------------------------------------------------- suggestions (from the API, the briefs, Plaud)
function todo_suggestions_all(){
  $out = [];
  foreach (wt_read(wt_sug_file()) as $s){
    $out[] = ['id' => (string)($s['id'] ?? ''), 'title' => (string)($s['title'] ?? ''), 'job' => (string)($s['job'] ?? ''), 'due' => (string)($s['due'] ?? ''), 'who' => (string)($s['who'] ?? ''),
      'why' => (string)($s['why'] ?? ''), 'quote' => (string)($s['quote'] ?? ''), 'src' => (string)($s['src'] ?? 'Claude'), 'when' => (string)($s['when'] ?? ''), 'flag' => !empty($s['flag']),
      'client_vis' => !empty($s['client_vis']), 'ts' => (int)($s['ts'] ?? 0), 'job_name' => wt_job_summary((string)($s['job'] ?? ''))['name'],
      'kind' => (string)($s['kind'] ?? 'todo'), 'row' => (string)($s['row'] ?? ''), 'line' => (string)($s['line'] ?? '')];   // v3.5: kind cost carries the purchase
  }
  return $out;
}
function todo_suggestions_visible(){
  $set = array_fill_keys(wt_slugs(), true); $biz = wt_can('all_jobs'); $out = [];
  $cost = function_exists('wc_can') ? wc_can() : false;   // v3.5: cost suggestions are the owner's only
  foreach (todo_suggestions_all() as $s){ if (($s['kind'] ?? '') === 'cost' && !$cost) continue; if ($s['job'] === '' ? $biz : isset($set[$s['job']])) $out[] = $s; }
  return $out;
}
function todo_suggest(array $in){
  $title = wt_clean($in['title'] ?? '', 200); if ($title === '') return [null, 'A suggestion needs a few words.'];
  $job = wt_slug($in['job'] ?? '');
  if ($job !== '' && !wt_job_summary($job)['exists']) return [null, 'That job is not in the portal.'];
  $s = ['id' => wt_id('s'), 'title' => $title, 'job' => $job, 'due' => wt_date($in['due'] ?? ''), 'who' => wt_clean($in['who'] ?? '', 40), 'why' => wt_clean($in['why'] ?? '', 300),
    'quote' => wt_clean($in['quote'] ?? '', 300), 'src' => wt_clean($in['src'] ?? 'Claude', 30), 'when' => wt_clean($in['when'] ?? '', 60), 'flag' => !empty($in['flag']), 'client_vis' => !empty($in['client_vis']), 'ts' => time()];
  // v3.5: a cost suggestion ("this purchase looks like job X"); accepting it counts the purchase, it never becomes a to-do
  if (($in['kind'] ?? '') === 'cost'){ $s['kind'] = 'cost'; $s['row'] = wt_clean($in['row'] ?? '', 40); $s['line'] = wt_clean($in['line'] ?? '', 40); if ($s['row'] === '' || $s['job'] === '') return [null, 'A cost suggestion needs the purchase and the job.']; }
  // the same words on the same job twice is one suggestion
  $dup = false;
  wt_mutate(wt_sug_file(), function($list) use ($s, &$dup){
    foreach ($list as $x) if (strcasecmp((string)($x['title'] ?? ''), $s['title']) === 0 && ($x['job'] ?? '') === $s['job']){ $dup = true; return false; }
    $list[] = $s; return array_slice($list, -200);
  });
  return $dup ? [null, 'That suggestion is already waiting.'] : [$s, ''];
}
function todo_suggestion_take($id){
  $hit = null;
  wt_mutate(wt_sug_file(), function($list) use ($id, &$hit){ foreach ($list as $i => $x){ if (($x['id'] ?? '') === (string)$id){ $hit = $x; unset($list[$i]); return array_values($list); } } return false; });
  return $hit;
}
function todo_suggestion_accept($id, array $over = []){
  $s = todo_suggestion_take($id); if (!$s) return [null, 'That suggestion is gone.'];
  if (($s['kind'] ?? '') === 'cost'){   // v3.5: count the purchase on the job; QuickBooks untouched
    if (!function_exists('wc_assign')) return [null, 'Costs are switched off.'];
    [$row, $err] = wc_assign((string)$s['row'], (string)$s['job'], (string)($s['line'] ?? ''));
    if (!$row) return [null, $err];
    return [['id' => 'cost:' . $row['key'], 'kind' => 'cost', 'title' => ($row['name'] ?: 'Purchase') . ' ' . wc_fmt2($row['amount']) . ' now counts on ' . wt_job_summary((string)$s['job'])['name'], 'job' => (string)$s['job'], 'job_name' => wt_job_summary((string)$s['job'])['name'], 'row' => $row['key'], 'done' => false, 'due' => '', 'days' => null, 'who' => '', 'wait' => '', 'top' => false], ''];
  }
  $who = (string)($s['who'] ?? '');
  $whoId = '';
  if ($who !== ''){ foreach (wt_people() as $p) if (strcasecmp($p['first'], $who) === 0 || strcasecmp($p['name'], $who) === 0 || $p['id'] === $who){ $whoId = $p['id']; break; } }
  $in = ['title' => $s['title'], 'job' => $s['job'], 'due' => $s['due'] !== '' ? $s['due'] : date('Y-m-d'), 'who' => $whoId, 'note' => trim((string)($s['quote'] ?? '')), 'client_vis' => !empty($s['client_vis']) ? '1' : '0',
    'src_kind' => 'suggested', 'src_label' => trim((string)$s['src'] . ($s['when'] !== '' ? ', ' . $s['when'] : ''))];
  foreach ($over as $k => $v) if (in_array($k, ['title', 'due', 'who', 'job', 'client_vis', 'note'], true)) $in[$k] = $v;
  return todo_add($in);
}
function todo_suggestion_dismiss($id){
  $s = todo_suggestion_take($id); if (!$s) return [null, 'That suggestion is gone.'];
  $s['dismissed_ts'] = time(); $s['dismissed_by'] = wt_actor()['name'];
  wt_mutate(DATA_DIR . '/_trash/todo-suggestions-dismissed.json', function($list) use ($s){ $list[] = $s; return array_slice($list, -300); });
  return [$s, ''];
}

// ---------------------------------------------------------------- the API key (read only here; the installer or Winston makes it)
function wt_api_key(){
  if (defined('PORTAL_API_KEY') && PORTAL_API_KEY !== '') return (string)PORTAL_API_KEY;
  $f = wt_key_file();
  if (is_file($f)){ $k = include $f; if (is_string($k) && $k !== '') return $k; if (defined('PORTAL_API_KEY')) return (string)PORTAL_API_KEY; }
  return '';
}

// ---------------------------------------------------------------- what the screens need, as one array (todos_inc.php puts it in window.WP_TODOS)
function todos_ui_config(?array $job = null, $page = ''){
  $a = wt_actor();
  $cfg = [
    'v' => WT_VERSION, 'page' => $page, 'today' => date('Y-m-d'), 'csrf' => function_exists('csrf_token') ? csrf_token() : '',
    'me' => ['id' => $a['id'], 'name' => $a['name'], 'first' => $a['first'], 'role' => $a['role']],
    'people' => array_map(fn($p) => ['id' => $p['id'], 'name' => $p['name'], 'first' => $p['first'], 'role' => $p['role']], wt_people()),
    'canBiz' => wt_can('all_jobs'), 'canTpl' => wt_can('all_jobs'),
    'wait' => WT_WAIT, 'repeat' => WT_REPEAT, 'anchors' => WT_ANCHORS,
    'endpoint' => 'todos.php',
  ];
  if ($job && !empty($job['slug'])){
    $slug = (string)$job['slug'];
    $cfg['job'] = ['slug' => $slug, 'name' => (string)($job['name'] ?? ''), 'client' => (string)($job['client'] ?? ''), 'stage' => wt_job_summary($slug)['stage'],
      'tpl' => is_array($job['todo_tpl'] ?? null) ? ['id' => (string)($job['todo_tpl']['id'] ?? ''), 'name' => (string)($job['todo_tpl']['name'] ?? ''), 'applied' => (string)($job['todo_tpl']['applied'] ?? '')] : null,
      'guess' => todo_job_anchor_guess($job),
      'sched' => array_values(array_map(fn($r) => ['title' => (string)($r['title'] ?? ''), 'status' => (string)($r['status'] ?? ''), 'start' => wt_date($r['start'] ?? '')], (array)($job['schedule'] ?? []))),
      'todos' => todos_visible(['job' => $slug, 'done' => true]),
      'next' => todos_next_for_job($slug),
    ];
    $cfg['templates'] = array_map(fn($t) => ['id' => $t['id'], 'name' => $t['name'], 'kind' => $t['kind'], 'n' => todo_template_steps_count($t), 'uses' => $t['uses'], 'anchors' => todo_template_anchors($t)], todo_templates_all());
  }
  return $cfg;
}

// ---------------------------------------------------------------- the box on Today (today.php calls this once, where the list sits)
// $signals: counts the page already worked out (sig, msgs, due, nDue) so the strip under the greeting can show them.
function todos_today_render(array $signals = []){
  if (!todos_enabled() || !empty($_GET['classic'])) return;
  echo '<script>window.WP_TODAY=' . json_encode($signals, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) . ';</script>';
  echo '<div id="wt-today" class="wt-calm"><noscript><p>The to-do list needs JavaScript switched on.</p></noscript></div>';
  echo '<div class="wt-sec" id="wt-also-h">Also today</div>';
}

// ================================================================ N1 (2026-10-07): notes on to-dos, to-dos on leads
// Read through lead_lib.php (only loaded when a to-do sits on a lead). Who may see a lead's to-dos is the same rule as
// the Leads screen: roofing leads by the roof_leads rules, website leads by the per-site switch on the Analytics screen.
function wt_lead_lib(){
  if (function_exists('lead_summary_all')) return true;
  $f = __DIR__ . '/lead_lib.php';
  if (is_file($f)) require_once $f;
  return function_exists('lead_summary_all');
}
function wt_lead_summary($id){
  $id = wt_lead_id($id); if ($id === '' || !wt_lead_lib()) return null;
  $rows = lead_summary_all();
  return isset($rows[$id]) && is_array($rows[$id]) ? $rows[$id] : null;
}
function wt_lead_can($id){
  $r = wt_lead_summary($id); if (!$r) return false;
  if (!empty($GLOBALS['WT_ACTOR'])) return ($GLOBALS['WT_ACTOR']['role'] ?? '') === 'owner';   // the API and the digest: owner only
  if (($r['site'] ?? 'roof') === 'roof') return function_exists('lead_can_see') && lead_can_see(['site' => 'roof', 'assigned_to' => (string)($r['asg'] ?? '')]);
  return function_exists('lead_site_allowed') && lead_site_allowed((string)$r['site']);
}
function wt_lead_name($id){
  $r = wt_lead_summary($id); if (!$r) return 'A lead';
  $n = trim((string)($r['name'] ?? '')); if ($n !== '') return $n;
  $e = trim((string)($r['email'] ?? '')); return $e !== '' ? $e : 'A lead';
}
// one line on the lead's own Notes and history. $type note|todo. A note means somebody is on it (it stops "waiting").
function wt_lead_log($id, $type, $text){
  if (!wt_lead_lib() || !function_exists('load_lead') || !function_exists('save_lead')) return false;
  $L = load_lead(wt_lead_id($id)); if (!$L) return false;
  $who = !empty($GLOBALS['WT_ACTOR']) ? (string)($GLOBALS['WT_ACTOR']['name'] ?? 'Claude') : '';
  lead_log($L, $type, $text, 'office', $who);
  if ($type === 'note' && function_exists('lead_is_site') && lead_is_site($L) && empty($L['replied'])) $L['replied'] = time();
  return save_lead($L);
}
// may this login change this to-do? (todos.php asks before every change)
function wt_todo_mine($t){
  if (!$t || !is_array($t)) return false;
  if ((string)($t['job'] ?? '') !== '') return in_array($t['job'], wt_slugs(), true);
  if ((string)($t['lead'] ?? '') !== '') return wt_lead_can($t['lead']);
  return wt_can('all_jobs');
}

// a note on a to-do. Written once: it shows under the to-do, and a short copy goes on the job's Activity (or the
// lead's Notes and history), tagged with the to-do. A Jobs page follow-up is turned into a real to-do first.
function todo_note_add($id, $text){
  $id = (string)$id; $text = wt_clean($text, 4000);
  if ($text === '') return [null, 'Write the note first.'];
  $replaced = '';
  if (str_starts_with($id, 'fu:')){
    [$p, $err] = wt_followup_promote(substr($id, 3));
    if (!$p) return [null, $err];
    $replaced = $id; $id = $p['id'];
  }
  $a = wt_actor(); $hit = null;
  $ok = wt_mutate(wt_file(), function($list) use ($id, $text, $a, &$hit){
    foreach ($list as $i => $t){
      if (($t['id'] ?? '') !== $id) continue;
      $t = wt_norm($t);
      $t['notes'][] = ['id' => wt_id('n'), 'ts' => time(), 'who' => $a['name'], 'text' => $text];
      $t['note'] = $text; $t['updated_ts'] = time();
      $list[$i] = $t; $hit = $t;
      return $list;
    }
    return false;
  });
  if (!$ok || !$hit) return [null, 'That to-do is not there any more.'];
  $line = 'Note on "' . $hit['title'] . '": ' . wt_short($text, 1000);
  if ($hit['job'] !== '') wt_log($hit['job'], $line, 'note');
  elseif ($hit['lead'] !== '') wt_lead_log($hit['lead'], 'note', $line);
  $hit['replaced'] = $replaced;
  return [$hit, ''];
}

// the Jobs page follow-up, made into a real to-do (when somebody writes a note on it). Its words become the first
// note and its date the due date; the job's follow-up is then cleared, so it is never on the list twice.
function wt_followup_promote($slug){
  $slug = wt_slug($slug);
  if ($slug === '' || !function_exists('load_job') || !function_exists('job_update')) return [null, 'That follow-up is gone.'];
  $j = load_job($slug); $f = $j ? wt_followup_todo($slug, $j) : null;
  if (!$f) return [null, 'That follow-up is gone.'];
  $fu = (array)($j['followup'] ?? []);
  [$t, $err] = todo_add(['title' => $f['title'], 'job' => $slug, 'due' => $f['due'], 'who' => 'me', 'note' => trim((string)($fu['note'] ?? '')),
    'src_kind' => 'followup', 'src_label' => 'Follow-up from the Jobs page' . (!empty($fu['set']) ? ', set ' . $fu['set'] : '')]);
  if (!$t) return [null, $err];
  job_update($slug, function(&$jj){ if (empty($jj['followup'])) return false; unset($jj['followup']); return true; });
  return [$t, ''];
}

// the one write box (Note / To-do switch) on the Overview and on a lead, in Note mode.
//   $in: job (slug) or lead (id); text; about (a to-do id, or '' for the job or lead in general);
//        next_title, next_due, next_who (the next step, optional); tick (1: tick off the to-do it is about, when a next step is added)
// Returns [['note' => to-do|null, 'ticked' => to-do|null, 'next' => to-do|null, 'general' => bool], error]
function todo_note_and_next(array $in){
  $job = wt_slug($in['job'] ?? ''); $lead = $job === '' ? wt_lead_id($in['lead'] ?? '') : '';
  if ($job === '' && $lead === '') return [null, 'Pick a job or a lead.'];
  if ($job !== '' && !in_array($job, wt_slugs(), true)) return [null, 'Not your job.'];
  if ($lead !== '' && !wt_lead_can($lead)) return [null, 'Not your lead.'];
  $text = wt_clean($in['text'] ?? '', 4000); $about = (string)($in['about'] ?? '');
  $nextTitle = wt_clean($in['next_title'] ?? '', 200);
  if ($text === '' && $nextTitle === '') return [null, 'Write the note first.'];
  if ($about !== ''){
    if (str_starts_with($about, 'fu:')) $cur = ($job !== '' && $about === 'fu:' . $job) ? ['job' => $job, 'lead' => ''] : null;
    else $cur = todo_get($about);
    if (!$cur || ($job !== '' ? (string)($cur['job'] ?? '') !== $job : (string)($cur['lead'] ?? '') !== $lead) || !empty($cur['done'])) return [null, 'That to-do is not open on this ' . ($job !== '' ? 'job' : 'lead') . ' any more. Reload the page.'];
  }
  $res = ['note' => null, 'ticked' => null, 'next' => null, 'general' => false];
  if ($text !== ''){
    if ($about !== ''){
      [$t, $err] = todo_note_add($about, $text);
      if (!$t) return [null, $err];
      $res['note'] = $t; $about = $t['id'];
    } else {
      if ($job !== '') wt_log($job, 'Note: ' . $text, 'note');
      else wt_lead_log($lead, 'note', $text);
      $res['general'] = true;
    }
  }
  if ($about !== '' && $nextTitle !== '' && !empty($in['tick'])){
    [$d] = todo_set_done($about, true) + [null];
    if ($d) $res['ticked'] = $d;
  }
  if ($nextTitle !== ''){
    $who = (string)($in['next_who'] ?? 'me');
    $add = ['title' => $nextTitle, 'job' => $job, 'lead' => $lead, 'due' => (string)($in['next_due'] ?? ''), 'src_kind' => 'manual', 'src_label' => 'Next step, added with a note'];
    if ($who === 'client'){ $add['wait'] = 'client'; $add['client_vis'] = $job !== '' ? '1' : '0'; }
    elseif ($who === 'other') $add['wait'] = 'other';
    else $add['who'] = $who !== '' ? $who : 'me';
    [$n, $err] = todo_add($add);
    if (!$n) return [null, $err];
    $res['next'] = $n;
  }
  return [$res, ''];
}

// the next step of every lead, for the Leads list, board and header: [lead id => the earliest open to-do]
function wt_lead_next_map(){
  $out = [];
  foreach (todos_all() as $t){
    if ($t['done'] || $t['lead'] === '' || $t['job'] !== '') continue;
    $cur = $out[$t['lead']] ?? null;
    $k = $t['due'] !== '' ? $t['due'] : '9999';
    $ck = $cur ? ($cur['due'] !== '' ? $cur['due'] : '9999') : '';
    if (!$cur || strcmp($k, $ck) < 0 || ($k === $ck && $t['created_ts'] < $cur['created_ts'])) $out[$t['lead']] = $t;
  }
  foreach ($out as &$t) $t['days'] = wt_days($t['due']);
  unset($t);
  return $out;
}
// a lead's to-dos, open first, then the ones ticked off in the last 2 days (so a slip can be undone)
function wt_lead_todos($id){
  $id = wt_lead_id($id); if ($id === '') return [];
  $out = [];
  foreach (todos_all() as $t){
    if ($t['lead'] !== $id || $t['job'] !== '') continue;
    if ($t['done'] && $t['done_ts'] < time() - 2 * 86400) continue;
    $t['days'] = wt_days($t['due']); $out[] = $t;
  }
  usort($out, function($a, $b){
    if ($a['done'] !== $b['done']) return $a['done'] ? 1 : -1;
    $ad = $a['due'] !== '' ? $a['due'] : '9999'; $bd = $b['due'] !== '' ? $b['due'] : '9999';
    return strcmp($ad, $bd) ?: ($a['created_ts'] <=> $b['created_ts']);
  });
  return $out;
}
// "Make it a pool job": the lead's to-dos (open and done, with their notes) move onto the new job
function wt_lead_todos_to_job($leadId, $slug){
  $leadId = wt_lead_id($leadId); $slug = wt_slug($slug);
  if ($leadId === '' || $slug === '') return 0;
  $n = 0;
  wt_mutate(wt_file(), function($list) use ($leadId, $slug, &$n){
    foreach ($list as $i => $t){
      if ((string)($t['lead'] ?? '') !== $leadId || (string)($t['job'] ?? '') !== '') continue;
      $t = wt_norm($t); $t['job'] = $slug; $t['from_lead'] = $leadId; $t['lead'] = ''; $t['updated_ts'] = time();
      $list[$i] = $t; $n++;
    }
    return $n ? $list : false;
  });
  if ($n) wt_log($slug, $n . ' to-do' . ($n === 1 ? '' : 's') . ' came across from the lead, with ' . ($n === 1 ? 'its' : 'their') . ' notes.');
  return $n;
}

// once, the first time the Leads screen opens after N1: each lead's own Follow-up date becomes a "Call back" to-do,
// and its separate Notes box joins its Notes and history, so nothing about a lead is hidden in the Edit form any more.
// data/n1-leads-moved.json remembers that it ran. Runs as the owner, so every lead is reached.
function wt_leads_migrate_once(){
  if (!defined('DATA_DIR') || !wt_lead_lib() || !function_exists('leads_index')) return null;
  $flag = DATA_DIR . '/n1-leads-moved.json';
  if (is_file($flag)) return null;
  $h = @fopen($flag, 'x'); if (!$h) return null;   // somebody else is already doing it
  fwrite($h, json_encode(['started' => time()])); fclose($h);
  $keep = $GLOBALS['WT_ACTOR'] ?? null;
  $GLOBALS['WT_ACTOR'] = ['id' => 'owner', 'name' => 'Portal', 'first' => 'Portal', 'role' => 'owner'];
  $calls = 0; $notes = 0;
  try {
    foreach (leads_index() as $id){
      $L = load_lead($id); if (!$L) continue;
      $fu = (int)($L['follow_up'] ?? 0);
      if ($fu > 0){
        $has = false; foreach (todos_all() as $t) if ($t['lead'] === $id && !$t['done']){ $has = true; break; }
        if (!$has){ [$t] = todo_add(['title' => 'Call back', 'lead' => $id, 'due' => date('Y-m-d', $fu), 'who' => '', 'src_kind' => 'followup', 'src_label' => 'The lead\'s Follow-up date']) + [null]; if ($t) $calls++; }
      }
      $L = load_lead($id); if (!$L) continue;   // fresh: todo_add wrote on its history
      $txt = trim((string)($L['notes'] ?? ''));
      if ($fu > 0 || $txt !== ''){
        if ($txt !== ''){ lead_log($L, 'note', 'Earlier notes: ' . $txt, 'office', 'Portal'); $notes++; }
        $L['follow_up'] = null; $L['notes'] = '';
        save_lead($L);
      }
    }
  } finally {
    if ($keep === null) unset($GLOBALS['WT_ACTOR']); else $GLOBALS['WT_ACTOR'] = $keep;
  }
  if (function_exists('portal_write_json')) portal_write_json($flag, ['ran' => time(), 'call_backs' => $calls, 'notes' => $notes]);
  else @file_put_contents($flag, json_encode(['ran' => time(), 'call_backs' => $calls, 'notes' => $notes]));
  return ['call_backs' => $calls, 'notes' => $notes];
}

// the Overview's Do next list (prompts_lib.php builds it) with each to-do's notes on it. v4.1 printed the one note in
// the grey line under the title; that copy comes out here, because the notes now show on their own line.
function wt_ov_enrich(array $m, $slug){
  if (empty($m['items']) || !is_array($m['items'])) return $m;
  $byId = [];
  foreach (todos_visible(['job' => $slug, 'done' => true]) as $t) $byId[$t['id']] = $t;
  foreach ($m['items'] as &$it){
    $tid = (string)($it['todoId'] ?? '');
    if ($tid === '' || !isset($byId[$tid])) continue;
    $t = $byId[$tid];
    $it['notes'] = array_map(fn($n) => ['id' => $n['id'], 'when' => $n['ts'] ? date('M j', $n['ts']) : '', 'who' => $n['who'], 'text' => $n['text']], array_slice($t['notes'], -20));
    $it['nn'] = count($t['notes']);
    $note = (string)($t['note'] ?? '');
    if ($note !== '' && ($it['sub'] ?? '') !== ''){
      $cut = mb_substr($note, 0, 120);
      foreach ([' · ' . $cut, $cut] as $suf){
        if (str_ends_with((string)$it['sub'], $suf)){ $it['sub'] = rtrim(mb_substr((string)$it['sub'], 0, mb_strlen((string)$it['sub']) - mb_strlen($suf))); break; }
      }
    }
  }
  unset($it);
  return $m;
}

// N1: the folder sort fix lives in its own file; loaded here because lib.php loads this file on every page, before
// admin.php and job.php define their own (older) sorter.
if (is_file(__DIR__ . '/docsort_lib.php')) require_once __DIR__ . '/docsort_lib.php';
// SV1 (2026-10-07): site visits booked on bid requests (email, Today, calendar feed). Loaded here for the same reason: every page.
if (is_file(__DIR__ . '/sv_lib.php')) require_once __DIR__ . '/sv_lib.php';
// HO1 (2026-11-05): hand out and change to-dos on Today (the tray, times, tags, send back). Loaded here for the same reason: every page.
if (is_file(__DIR__ . '/ho1_lib.php')) require_once __DIR__ . '/ho1_lib.php';
