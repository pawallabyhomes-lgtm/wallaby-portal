<?php
// today2_lib.php (pack TD1, 3 Nov 2026) - the new Today, Version A "Spotlight" (BUILD-SPEC-TODAY-SPOTLIGHT.md rev 1.2).
//
// One list per login, built on the server from what the portal already knows: the same numbers today.php works out
// (today.php hands them over through its one TD1 line), plus to-dos, website leads, trades, bid requests, the morning
// brief's suggestions and the "Needs a push" prompts. today2.js draws it: Your 3 (Now, Up next, Focus mode), the
// tiles, the light panel, the phone sheet and the call outcomes.
//
// The office login (Staff, and Sales) never gets money: items carry no money field, and every dollar amount is taken
// out of every word on its Today (typed to-do titles included), so no "$" reaches that page.
//
// Off: ?classic=1 for one page load, or define('PORTAL_TODAY2_OFF', true); in config.php (the old Today comes back).
// Its own data: data/today_prefs.json (per login: tile order, hidden tiles, who picks Your 3, Later, pins, focus,
// the day of the last "Remind Winston"). Nothing else is stored; to-dos and leads are changed through their own libs.

if (!function_exists('td2_on')){

if (!defined('TD2_VERSION')) define('TD2_VERSION', 'td1');

function td2_on(){
  if (defined('PORTAL_TODAY2_OFF') && PORTAL_TODAY2_OFF) return false;
  if (!empty($_GET['classic'])) return false;
  return true;
}

// ---------------------------------------------------------------- prefs (data/today_prefs.json)
function td2_prefs_file(){ return DATA_DIR . '/today_prefs.json'; }
// $strict: null when the file is there but is not a JSON object (someone edited it by hand), so a save never
// writes over the other logins' settings in it
function td2_prefs_all($strict = false){
  $f = td2_prefs_file();
  if (!is_file($f)) return [];
  $j = json_decode((string)@file_get_contents($f), true);
  $ok = is_array($j) && !($j && array_is_list($j));   // a list where the logins should be is damaged too
  return $ok ? $j : ($strict ? null : []);
}
// change one login's prefs under a lock, so two tabs never lose each other's change
function td2_prefs_mutate($uid, callable $fn){
  $uid = (string)$uid; if ($uid === '') $uid = 'owner';
  if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0755, true);
  $lock = @fopen(DATA_DIR . '/.today_prefs.lock', 'c');
  if ($lock) flock($lock, LOCK_EX);
  $all = td2_prefs_all(true);
  if ($all === null){ if ($lock){ flock($lock, LOCK_UN); fclose($lock); } return null; }   // data/today_prefs.json is damaged: leave it for a person to look at
  $cur = is_array($all[$uid] ?? null) ? $all[$uid] : [];
  $new = $fn($cur);
  $ok = true;
  if (is_array($new)){ $all[$uid] = $new; $ok = (bool)portal_write_json(td2_prefs_file(), $all); }
  if ($lock){ flock($lock, LOCK_UN); fclose($lock); }
  return $ok ? (is_array($new) ? $new : $cur) : null;
}
function td2_prefs($uid){
  $all = td2_prefs_all(); $p = is_array($all[(string)$uid] ?? null) ? $all[(string)$uid] : [];
  $today = date('Y-m-d');
  $strs = fn($a) => array_values(array_filter(array_map('strval', array_filter(is_array($a) ? $a : [], 'is_scalar')), fn($s) => $s !== ''));
  $later = is_array($p['later'] ?? null) ? $p['later'] : [];
  return [
    'order'  => $strs($p['order'] ?? []),
    'hidden' => $strs($p['hidden'] ?? []),
    'pick'   => ($p['pick'] ?? 'portal') === 'me' ? 'me' : 'portal',
    'pins'   => $strs($p['pins'] ?? []),
    'later'  => (($later['date'] ?? '') === $today) ? $strs($later['ids'] ?? []) : [],
    'focus'  => ($p['focus'] ?? '') === $today,
    'remind' => is_string($p['remind'] ?? null) ? $p['remind'] : '',
  ];
}

// ---------------------------------------------------------------- who
function td2_uid($u){ return (is_array($u) && ($u['id'] ?? '') !== '') ? (string)$u['id'] : 'owner'; }
function td2_is_owner($u){ return is_array($u) && (($u['role'] ?? '') === 'owner' || !empty($u['passcode'])); }
function td2_first($name){ $n = trim((string)$name); return $n === '' ? '' : preg_split('/\s+/', $n)[0]; }
// ids a to-do counts as "the owner's": owner logins, the passcode session, and to-dos given to nobody
function td2_owner_ids(){
  $ids = ['owner' => true, '' => true];
  if (function_exists('users_all')) foreach ((array)users_all() as $u) if (($u['role'] ?? '') === 'owner') $ids[(string)($u['id'] ?? '')] = true;
  return $ids;
}
function td2_owner_first(){
  if (function_exists('users_all')) foreach ((array)users_all() as $u) if (($u['role'] ?? '') === 'owner' && !empty($u['active'])){ $f = td2_first($u['name'] ?? ''); if ($f !== '') return $f; }
  return 'Winston';
}
// the office logins whose Today the owner can open (Staff first, then Sales), active only
function td2_office_people(){
  $out = [];
  if (function_exists('users_all')) foreach ((array)users_all() as $u){
    if (empty($u['active'])) continue;
    if (!in_array((string)($u['role'] ?? ''), ['staff', 'sales'], true)) continue;
    $out[] = $u;
  }
  usort($out, fn($a, $b) => ((($a['role'] ?? '') === 'staff' ? 0 : 1) <=> (($b['role'] ?? '') === 'staff' ? 0 : 1)) ?: strcasecmp((string)($a['name'] ?? ''), (string)($b['name'] ?? '')));
  return $out;
}

// ---------------------------------------------------------------- money out of the office login's words
// "$30,000", "$ 380", "$24.6k", "US$1.2M", the look-alike signs "＄" and "﹩", "€40" and "£40", "USD 380",
// "1,234.56 USD", "380 dollars", "12k", "1.2M", "30 grand" and a plain "30,000" all go; the sentence around them stays
// readable. Sizes stay: "1,200 sq ft", "12k gallons".
if (!defined('TD2_SIGNS')) define('TD2_SIGNS', '[\$\x{FF04}\x{FE69}\x{1F4B2}\x{1F4B5}\x{1F4B0}\x{20AC}\x{00A3}\x{00A2}]');
function td2_nosign($s){ return (string)preg_replace('/' . TD2_SIGNS . '/u', '', (string)$s); }
function td2_scrub($s){
  $s = (string)$s;
  if ($s === '') return $s;
  if (!preg_match('//u', $s)) $s = mb_convert_encoding($s, 'UTF-8', 'UTF-8');   // a broken character never stops the scrub
  $before = $s;
  $num = '[0-9][0-9,]*(?:\.[0-9]+)?';
  $mult = '(?:\s*(?:k|K|m|M|mm|MM|grand|thousand|million|bn|billion)\b)?';
  $size = '(?![\s-]*(?:followers?|views?|likes?|subscribers?|posts?|clicks?|visits?|visitors?|pavers?|bricks?|blocks?|rpm|gpm|gph|watts?|volts?|amps?|kw|kwh|sq|sqft|btu|BTU|ft|feet|foot|square|sf|gal|gallons?|lbs?|pounds?|miles?|mi|psi|yards?|yd|tons?|cy|hours?|hrs?|days?|weeks?|months?|years?|minutes?|mins?|people|units?|pieces?|pcs)\b)';
  $s = (string)preg_replace('/(?:US|CA|AU|C|A)?' . TD2_SIGNS . '\s*-?\s*(?:[0-9]{1,3}(?:[ \x{00A0}\x{202F}][0-9]{3})+(?:\.[0-9]+)?|' . $num . '|\.[0-9]+)' . $mult . '/u', '', $s);   // "$ 12 000", "$-500", "$.50" too
  $s = (string)preg_replace('/\b[0-9]{1,3}(?:[ ,\x{00A0}\x{202F}]?[0-9]{3})*(?:\.[0-9]+)?\s*' . TD2_SIGNS . '/u', '', $s);   // the sign after the number: "380$", "30 000$"
  $s = (string)preg_replace('/\b(?:USD|US\s+dollars?)\s*' . $num . $mult . '/iu', '', $s);
  $s = (string)preg_replace('/\b' . $num . '\s*(?:k|K|M|grand|thousand|million)?\s*(?:USD|dollars?|bucks)\b/iu', '', $s);
  $s = (string)preg_replace('/\b[0-9]+(?:\.[0-9]+)?\s*[-\x{2013}]\s*[0-9]+(?:\.[0-9]+)?\s*(?:k|grand|thousand|million|billion)\b' . $size . '/u', '', $s);   // "25-45k"
  $s = (string)preg_replace('/\b[0-9]+(?:\.[0-9]+)?(?:\s*(?:grand|thousand|million|billion)|k|K|M)\b' . $size . '/u', '', $s);   // k, K and M only joined to the number ("12k", not "8-5 M-F")
  $s = (string)preg_replace('/\b(?:a\s+)?(?:(?:one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve|fifteen|twenty|thirty|forty|fifty|sixty|seventy|eighty|ninety|hundred|couple|few|several)(?:\s+of)?[\s-]+)+(?:grand|thousand|million|billion)\b' . $size . '(?:\s+(?:dollars?|bucks))?/iu', '', $s);   // "fifty grand", "a couple thousand"
  $s = (string)preg_replace('/\b(paid|pay|pays|paying|deposit|deposits|budget|price|priced|cost|costs|charge|charged|owe|owes|owed|collect|collected|invoice|invoiced|balance|total|spend|spent|fee|fees)((?:\s+(?:of|is|was|at|around|about|roughly|for|to|be|just|over|under))*)\s*[:=]?\s*(?:[0-9]{1,3}(?:,[0-9]{3})+(?:\.[0-9]+)?|[0-9]+\.[0-9]{2}|[0-9]{3,})\b' . $size . '/iu', '$1$2', $s);   // "Paid 380", "deposit 1250.00"
  $s = (string)preg_replace('/\b[0-9]{1,3}(?:,[0-9]{3})+(?:\.[0-9]{1,2})?\b' . $size . '/u', '', $s);
  $s = td2_nosign($s);
  if ($s === $before) return $s;
  // tidy what the cut left behind
  $s = (string)preg_replace('/\(\s*\)/u', '', $s);
  $s = (string)preg_replace('/\b(at|of|for|around|about|was|is|costs?|paid|pay|owed|owes|budget of|under|over)\s*([,.;:)]|$)/iu', '$2', $s);
  $s = (string)preg_replace('/\s+([,.;:)])/u', '$1', $s);
  $s = (string)preg_replace('/(?:,\s*){2,}/u', ', ', $s);
  $s = (string)preg_replace('/\s{2,}/u', ' ', $s);
  return trim((string)$s, " \t,;:-");
}
// machine values (ids, links, phone numbers, tokens) are left alone; every word a person reads is scrubbed
function td2_scrub_deep($v, $key = ''){
  static $raw = ['id' => 1, 'href' => 1, 'slug' => 1, 'tel' => 1, 'sms' => 1, 'csrf' => 1, 'endpoint' => 1, 'todosEndpoint' => 1, 'todo' => 1, 'tile' => 1, 'key' => 1, 'icon' => 1, 'fam' => 1, 'kind' => 1, 'cls' => 1, 'site' => 1];
  if (is_string($v)){
    if (isset($raw[$key])) return td2_nosign($v);
    $o = td2_scrub($v);
    // a heading that was only an amount ("Paid 3,000") would come out empty: say so instead of a blank card
    if (($key === 'title' || $key === 'short') && $o !== $v && trim($v) !== '' && !preg_match('/\p{L}/u', $o)) $o = 'Amount hidden';
    return $o;
  }
  if (is_array($v)){ $o = []; foreach ($v as $k => $x){ if (in_array($k, ['money', 'pay', 'sum', 'sumLabel'], true)) continue; $o[$k] = td2_scrub_deep($x, is_string($k) ? $k : $key); } return $o; }
  return $v;
}

function td2_money($v){ return '$' . number_format(round((float)$v), 0); }
function td2_money_short($v){ $v = (float)$v; if ($v >= 100000) return '$' . round($v / 1000) . 'k'; if ($v >= 1000) return '$' . rtrim(rtrim(number_format($v / 1000, 1), '0'), '.') . 'k'; return '$' . number_format(round($v), 0); }

function td2_ymd($s){
  if (is_int($s) || (is_string($s) && ctype_digit($s) && strlen($s) >= 9)) return (int)$s > 0 ? date('Y-m-d', (int)$s) : '';
  $s = trim((string)$s); if ($s === '') return '';
  if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) return $s;
  $t = strtotime($s); return $t ? date('Y-m-d', $t) : '';
}
function td2_days($ymd){ if ($ymd === '' || $ymd === null) return null; $t = strtotime((string)$ymd); if (!$t) return null; return (int)round((strtotime(date('Y-m-d', $t)) - strtotime('today')) / 86400); }
function td2_when($ymd){
  $d = td2_days($ymd); if ($d === null) return '';
  if ($d === 0) return 'Today'; if ($d === 1) return 'Tomorrow'; if ($d === -1) return 'Yesterday';
  if ($d < 0) return -$d . ' days late';
  if ($d < 7) return date('D', strtotime($ymd));
  return date('M j', strtotime($ymd));
}
function td2_ago($ts){
  $ts = (int)$ts; if ($ts <= 0) return '';
  $s = max(0, time() - $ts);
  if ($s < 3600) return max(1, (int)floor($s / 60)) . ' min';
  if ($s < 86400){ $h = (int)floor($s / 3600); return $h . ' hr' . ($h === 1 ? '' : 's'); }
  $d = (int)floor($s / 86400); return $d . ' day' . ($d === 1 ? '' : 's');
}
function td2_clock($hm){ $t = strtotime('2000-01-01 ' . $hm); return $t ? (date('i', $t) === '00' ? date('g a', $t) : date('g:i a', $t)) : ''; }
function td2_q($href, $key){ parse_str((string)parse_url((string)$href, PHP_URL_QUERY), $q); return (string)($q[$key] ?? ''); }
function td2_h($s){ return substr(md5((string)$s), 0, 8); }

// ---------------------------------------------------------------- the tiles
// fam: the Set 3 soft tile colour (paper grey, people green, money gold, date blue); owner/office: whose tile it is;
// info: what is in it is to look at, not to do, so it never goes into Your 3
function td2_tile_defs(){
  return [
    'money'   => ['name' => 'Money',        'icon' => 'coin',   'fam' => 'money',  'owner' => true],
    'decide'  => ['name' => 'Decide',       'icon' => 'pen',    'fam' => 'paper',  'owner' => true],
    'onsite'  => ['name' => 'On site',      'icon' => 'hat',    'fam' => 'date',   'owner' => true, 'info' => true],
    'leads'   => ['name' => 'Leads',        'icon' => 'spark',  'fam' => 'people', 'owner' => true],
    'replies' => ['name' => 'Replies',      'icon' => 'msg',    'fam' => 'people'],
    'todos'   => ['name' => 'To-dos',       'icon' => 'check',  'fam' => 'people'],
    'office'  => ['name' => 'Office',       'icon' => 'user',   'fam' => 'people', 'owner' => true, 'info' => true],
    'waiting' => ['name' => 'Waiting',      'icon' => 'clock',  'fam' => 'money',  'owner' => true],
    'paper'   => ['name' => 'Paperwork',    'icon' => 'shield', 'fam' => 'paper'],
    'oldq'    => ['name' => 'Old quotes',   'icon' => 'doc',    'fam' => 'paper',  'owner' => true],
    'claude'  => ['name' => 'From Claude',  'icon' => 'spark',  'fam' => 'money',  'owner' => true, 'info' => true],
    'calls'   => ['name' => 'Calls',        'icon' => 'phone',  'fam' => 'people', 'office' => true],
    'follow'  => ['name' => 'Follow-ups',   'icon' => 'clock',  'fam' => 'people', 'office' => true],
    'book'    => ['name' => 'Book',         'icon' => 'cal',    'fam' => 'date',   'office' => true],
    'social'  => ['name' => 'Social',       'icon' => 'camera', 'fam' => 'people', 'office' => true],
    'winston' => ['name' => 'With Winston', 'icon' => 'user',   'fam' => 'paper',  'office' => true, 'info' => true],
  ];
}
function td2_default_order($owner){
  return $owner ? ['money', 'decide', 'onsite', 'leads', 'replies', 'todos', 'office', 'waiting', 'paper', 'oldq', 'claude']
                : ['calls', 'follow', 'replies', 'book', 'paper', 'social', 'winston', 'todos'];
}
function td2_tiles_for($owner){
  $out = [];
  foreach (td2_tile_defs() as $k => $t){ if ($owner && !empty($t['office'])) continue; if (!$owner && !empty($t['owner'])) continue; $out[$k] = $t; }
  return $out;
}

// "Ask about" prompts under a lead call, by kind of lead (Setup can change them later)
function td2_asks(){
  return ['pools' => ['Yard size', 'How steep', 'When they want it'], 'homes' => ['Lot size', 'What they want built', 'When'], 'dadu' => ['Lot size', 'What they want built', 'When'],
          'deck' => ['Deck size', 'Height off the ground', 'When'], 'land' => ['How many acres', 'What is on it now', 'When'], 'roof' => ['Roof age', 'Leaks', 'Insurance claim or not']];
}
function td2_lost_reasons(){ return ['small' => 'Yard or lot too small', 'budget' => 'Budget', 'timing' => 'Timing', 'area' => 'Outside our area', 'other' => 'Something else']; }

// ---------------------------------------------------------------- the list
// $ctx: what today.php already worked out for this login ($sig, $msgs, $due, $sched, $stale, $roofDue, $partnerNew,
// $bidAtt, $recentViews, $slugs). $for: whose Today it is (the owner may open an office login's, read mostly).
function td2_model(array $ctx, $viewer, $for){
  $owner = td2_is_owner($for);
  $forId = td2_uid($for);
  $prefs = td2_prefs($forId);
  $ownerIds = td2_owner_ids();
  $boss = td2_owner_first();
  $items = [];
  $add = function(array $it) use (&$items){
    $it += ['kind' => 'paper', 'icon' => 'doc', 'job' => '', 'slug' => '', 'href' => '', 'why' => '', 'due' => '', 'chip' => null, 'act' => null, 'act2' => null,
            'todo' => '', 'lead' => null, 'score' => 0, 'info' => false, 'top' => false, 'money' => null, 'holds' => false];
    $it['days'] = td2_days($it['due']); $it['late'] = $it['days'] !== null && $it['days'] < 0;
    // the few words a tile shows for its first thing: the job or the person for most, the thing itself for to-dos and the like
    if ((string)($it['short'] ?? '') === '') $it['short'] = preg_match('/^(todo|trd|sch|sug|otodo|push|pay):/', $it['id']) || $it['job'] === '' ? $it['title'] : $it['job'];
    if (!isset($items[$it['id']])) $items[$it['id']] = $it;
  };
  $jobHref = fn($slug, $tab = '') => 'admin.php?job=' . rawurlencode($slug) . ($tab !== '' ? '&tab=' . rawurlencode($tab) : '');
  $slugs = array_values(array_map('strval', (array)($ctx['slugs'] ?? [])));
  $slugSet = array_fill_keys($slugs, true);
  $jobCache = [];
  $job = function($slug) use (&$jobCache){ if ($slug === '') return null; if (!array_key_exists($slug, $jobCache)) $jobCache[$slug] = function_exists('load_job') ? load_job($slug) : null; return $jobCache[$slug]; };
  $jobName = function($slug) use ($job){ $j = $job($slug); return $j ? (string)($j['name'] ?? $slug) : $slug; };
  $leadCache = [];
  $lead = function($id) use (&$leadCache){ if ($id === '') return null; if (!array_key_exists($id, $leadCache)) $leadCache[$id] = function_exists('load_lead') ? load_lead($id) : null; return $leadCache[$id]; };
  $leadInfo = function($L){
    $site = function_exists('lead_site') ? lead_site($L) : 'roof';
    $phone = trim((string)($L['contact']['phone'] ?? ''));
    return ['id' => (string)($L['id'] ?? ''), 'site' => $site, 'tel' => preg_replace('/[^0-9+]/', '', $phone), 'phone' => $phone, 'tries' => (int)($L['td2_tries'] ?? 0), 'name' => trim((string)($L['contact']['name'] ?? ''))];
  };
  $officePeople = td2_office_people();
  $hasOffice = count($officePeople) > 0;

  // ---- to-dos (pack v3.4): this person's own, open, due by tomorrow (or pinned, or waiting on someone)
  $todos = function_exists('todos_visible') ? todos_visible() : [];
  $staffTodos = []; $leadTodo = [];
  foreach ($todos as $t){
    if (!empty($t['done'])) continue;
    if (!empty($t['handout'])) continue;   // HO1: waits in To hand out, on nobody's list yet
    if (($t['job'] ?? '') !== '' && !isset($slugSet[(string)$t['job']])) continue;
    if (($t['lead'] ?? '') !== '' && ($t['job'] ?? '') === '') $leadTodo[(string)$t['lead']][] = $t;
    $who = (string)($t['who'] ?? '');
    $isFollow = !empty($t['follow']);
    $mine = $owner ? isset($ownerIds[$who]) : ($who === $forId || ($isFollow && $who === ''));   // a job's follow-up belongs to whoever follows up
    if (!$mine){ if ($owner && $who !== '') $staffTodos[$who][] = $t; continue; }
    $due = (string)($t['due'] ?? ''); $d = td2_days($due);
    if ($d !== null && $d > 1 && empty($t['top'])) continue;
    if ($d === null && empty($t['top']) && ($t['wait'] ?? '') === '' && !$isFollow) continue;   // undated to-dos stay on their job's To-dos page
    $slug = (string)($t['job'] ?? '');
    $isLead = $slug === '' && ($t['lead'] ?? '') !== '';
    $L = $isLead ? $lead((string)$t['lead']) : null;
    $tile = 'todos'; $icon = 'check'; $kind = 'people';
    if (($t['wait'] ?? '') !== ''){ $tile = $owner ? 'waiting' : 'follow'; $icon = 'clock'; $kind = 'money'; }
    elseif ($isLead){ $tile = $owner ? 'leads' : 'follow'; $icon = 'phone'; }
    elseif ($isFollow){ $tile = $owner ? 'todos' : 'follow'; $icon = 'phone'; }
    elseif (!$owner && preg_match('/\b(post|reel|instagram|facebook|youtube|tiktok|social|story|stories|video)\b/i', (string)$t['title'])){ $tile = 'social'; $icon = 'camera'; }
    if (function_exists('ho1_tile')) [$tile, $icon, $kind] = ho1_tile($t, $owner, $tile, $icon, $kind);   // HO1: the office's tiles follow the tags
    $li = $L ? $leadInfo($L) : null;
    $href = $isLead ? (string)($t['lead_href'] ?? 'leads.php') : ($slug !== '' ? $jobHref($slug, 'todos') : '');
    $add(['id' => 'todo:' . $t['id'], 'tile' => $tile, 'kind' => $kind, 'icon' => $icon, 'title' => (string)$t['title'],
      'job' => $isLead ? ($li && $li['name'] !== '' ? $li['name'] : (string)($t['lead_name'] ?? 'Lead')) . (($t['lead_site'] ?? '') !== '' ? ' (' . $t['lead_site'] . ')' : '') : ($slug !== '' ? (string)($t['job_name'] ?? $jobName($slug)) : ''),
      'slug' => $slug, 'href' => $href,
      'why' => ($t['wait'] ?? '') !== '' ? (defined('WT_WAIT') ? (string)(WT_WAIT[$t['wait']] ?? 'Waiting on someone') : 'Waiting on someone') . '.' : (string)($t['note'] ?? ''),
      'due' => $due, 'todo' => (string)$t['id'], 'top' => !empty($t['top']),
      'lead' => $li,
      'act' => ($li && $li['tel'] !== '') ? ['label' => 'Call', 'tel' => $li['tel']] : ['label' => 'Done', 'todo' => 'done'],
      'act2' => ($li && $li['tel'] !== '') ? ['label' => 'Text', 'sms' => $li['tel']] : ($href !== '' ? ['label' => $isLead ? 'Open lead' : 'Open job', 'href' => $href] : null),
      'score' => 10 + ($isLead || $isFollow ? 8 : 0) + (function_exists('ho1_time_score') ? ho1_time_score($t) : 0), 'cap' => ($t['wait'] ?? '') !== '' ? 20 : null]);
  }

  // ---- website leads (pack A2): waiting for a reply (Calls), and talked to with nothing booked (Book)
  $leads = [];
  if (function_exists('leads_visible')){ try { $leads = leads_visible($for); } catch (\Throwable $e){ $leads = []; } }
  foreach ($leads as $L){
    if (!empty($L['deleted']) || !empty($L['job'])) continue;
    $leadCache[(string)$L['id']] = $L;
    $li = $leadInfo($L);
    if ($li['site'] === 'roof') continue;   // roof leads come through the Roofing CRM's "quote due" below
    $stage = (string)($L['stage'] ?? 'new');
    $nm = $li['name'] !== '' ? $li['name'] : 'New lead';
    $short = defined('LEAD_SITES') ? (string)(LEAD_SITES[$li['site']]['short'] ?? 'Website') : 'Website';
    $created = (int)($L['created'] ?? 0); $age = time() - $created;
    $href = 'leads.php?id=' . rawurlencode($li['id']);
    $waiting = function_exists('lead_waiting') ? lead_waiting($L) : ($stage === 'new' && empty($L['replied']));
    if ($waiting){
      $msg = trim(preg_replace('/\s+/u', ' ', (string)($L['enquiry']['message'] ?? '')));
      $fresh = $age < 7200 ? 45 : ($age < 86400 ? 25 : 0);
      $add(['id' => 'lead:' . $li['id'], 'tile' => $owner ? 'leads' : 'calls', 'kind' => 'people', 'icon' => 'phone',
        'title' => 'Call ' . $nm, 'short' => $nm, 'job' => $short . ' lead', 'href' => $href, 'why' => $msg !== '' ? mb_substr($msg, 0, 110) : 'Came in from the website.',
        'chip' => $created ? ['text' => td2_ago($created) . ' ago', 'cls' => $age < 86400 ? 'new' : 'late'] : null, 'lead' => $li,
        'act' => $li['tel'] !== '' ? ['label' => 'Call', 'tel' => $li['tel']] : ['label' => 'Open lead', 'href' => $href], 'act2' => $li['tel'] !== '' ? ['label' => 'Text', 'sms' => $li['tel']] : null,
        'score' => ($owner && $hasOffice) ? 2 : 10 + $fresh, 'late' => false]);
    } elseif (!$owner && $stage === 'contacted' && empty($leadTodo[$li['id']]) && $li['tries'] === 0){
      $add(['id' => 'book:' . $li['id'], 'tile' => 'book', 'kind' => 'date', 'icon' => 'cal', 'title' => 'Book a site visit', 'short' => $nm, 'job' => $nm . ' (' . $short . ')', 'href' => $href,
        'why' => 'Talked to them. No visit booked yet.', 'lead' => $li + ['book' => true], 'act' => ['label' => 'Book', 'outcome' => 'visit'], 'act2' => $li['tel'] !== '' ? ['label' => 'Call', 'tel' => $li['tel']] : ['label' => 'Open lead', 'href' => $href], 'score' => 14]);
    }
  }

  // ---- roofing quotes due (Roofing CRM)
  foreach ((array)($ctx['roofDue'] ?? []) as $rl){
    $rid = (string)($rl['id'] ?? ''); if ($rid === '' || (function_exists('lead_site') && lead_site($rl) !== 'roof')) continue;   // website leads are on Calls / Leads already
    $rnm = trim((string)(($rl['contact']['name'] ?? '') ?: ($rl['property']['address'] ?? $rid))); $rdue = (int)($rl['quote_due'] ?? 0);
    $add(['id' => 'roof:' . $rid, 'tile' => $owner ? 'leads' : 'calls', 'kind' => 'people', 'icon' => 'house', 'title' => 'Roofing quote due', 'job' => $rnm,
      'href' => 'leads.php?id=' . rawurlencode($rid), 'due' => $rdue ? date('Y-m-d', $rdue) : '', 'why' => $rdue ? 'Due ' . date('D g:i a', $rdue) . '.' : '',
      'act' => ['label' => 'Open', 'href' => 'leads.php?id=' . rawurlencode($rid)], 'score' => 15]);
  }

  // ---- unread messages
  foreach ((array)($ctx['msgs'] ?? []) as $m){
    $team = !empty($m['team']); $link = (string)($m['link'] ?? ''); $slug = td2_q($link, 'job');
    $n = (int)($m['n'] ?? 1);
    $add(['id' => 'msg:' . $slug . ':' . ($team ? 't' : 'c'), 'tile' => 'replies', 'kind' => 'people', 'icon' => 'msg', 'title' => $team ? 'Reply to the team' : 'Reply to the client',
      'job' => (string)($m['job'] ?? ''), 'slug' => $slug, 'href' => $link, 'why' => mb_substr((string)($m['text'] ?? ''), 0, 110),
      'chip' => ['text' => ($team ? 'Team' : 'Client') . ($n > 1 ? ', ' . $n . ' new' : ''), 'cls' => 'people'],
      'act' => ['label' => 'Reply', 'href' => $link], 'score' => 18 + (td2_days(td2_ymd($m['when'] ?? '')) !== null && td2_days(td2_ymd($m['when'] ?? '')) < -1 ? 6 : 0)]);
  }

  // ---- "Needs a push" (v4.1): old quotes for both; the other prompts are about the owner's own jobs
  $push = [];
  if (is_file(__DIR__ . '/prompts_lib.php')){ require_once __DIR__ . '/prompts_lib.php'; if (function_exists('ov41_today_model')){ try { $push = ov41_today_model($slugs); } catch (\Throwable $e){ $push = []; } } }
  foreach ($push as $p){
    $key = (string)($p['key'] ?? ''); $kind = (string)($p['kind'] ?? ''); $pslug = (string)($p['slug'] ?? '');
    if ($key === 'quotes'){
      foreach ((array)($p['list'] ?? []) as $qq){
        $qslug = td2_q($qq['href'] ?? '', 'job'); if ($qslug === '') continue;
        $add(['id' => 'oldq:' . $qslug, 'tile' => $owner ? 'oldq' : 'follow', 'kind' => 'paper', 'icon' => 'doc', 'title' => 'Follow up on the quote', 'job' => (string)($qq['name'] ?? ''), 'slug' => $qslug,
          'href' => (string)($qq['href'] ?? ''), 'why' => 'Sent ' . (string)($qq['sent'] ?? '') . '. No answer yet.', 'chip' => ['text' => 'Over 30 days', 'cls' => 'late'],
          'act' => ['label' => 'Open', 'href' => (string)($qq['href'] ?? '')], 'score' => $owner ? 5 : 12]);
      }
      continue;
    }
    if (!$owner) continue;
    $tile = $kind === 'wait' ? 'waiting' : (stripos($key, 'pay') !== false ? 'money' : 'decide');
    $go = is_array($p['go'] ?? null) ? $p['go'] : null; $ng = is_array($p['nudge'] ?? null) ? $p['nudge'] : null;
    $add(['id' => 'push:' . $pslug . ':' . $key, 'tile' => $tile, 'kind' => $kind === 'wait' ? 'money' : 'paper', 'icon' => $kind === 'wait' ? 'clock' : 'pen',
      'title' => (string)($p['title'] ?? ''), 'job' => (string)($p['job'] ?? ''), 'slug' => $pslug !== '_' ? $pslug : '', 'href' => (string)($p['jobHref'] ?? ''), 'why' => (string)($p['sub'] ?? ''),
      'chip' => ($p['chip'] ?? '') !== '' ? ['text' => (string)$p['chip'], 'cls' => !empty($p['late']) ? 'late' : 'soon'] : null,
      'act' => $ng ? ['label' => (string)($ng['label'] ?? 'Nudge'), 'href' => (string)($ng['href'] ?? '')] : ($go ? ['label' => (string)($go['label'] ?? 'Open'), 'href' => (string)($go['href'] ?? '')] : ['label' => 'Open', 'href' => (string)($p['jobHref'] ?? '')]),
      'act2' => ($ng || $go) && ($p['jobHref'] ?? '') !== '' ? ['label' => 'Open job', 'href' => (string)$p['jobHref']] : null,
      'score' => min(40, (int)round(((int)($p['score'] ?? 0)) / 25))]);
  }

  // ---- out for a signature (waiting on the client). A published quote that is already an old quote shows once.
  foreach ((array)($ctx['sig'] ?? []) as $s){
    $link = (string)($s['link'] ?? ''); $slug = td2_q($link, 'job');
    $isQuote = strpos($link, 'quote.php') === 0;
    if ($isQuote && isset($items['oldq:' . $slug])) continue;
    $since = td2_ymd($s['since'] ?? ''); $ago = $since !== '' ? max(0, -(int)td2_days($since)) : 0;
    $add(['id' => ($isQuote ? 'sigq:' . $slug : 'sig:' . $slug . ':' . td2_h($s['what'] ?? '')), 'tile' => $owner ? 'waiting' : 'follow', 'kind' => 'money', 'icon' => 'pen',
      'title' => 'Waiting for a signature: ' . (string)($s['what'] ?? 'document'), 'job' => (string)($s['job'] ?? ''), 'slug' => $slug, 'href' => $link,
      'why' => !empty($s['expired']) ? 'The signing window has run out.' : ($since === '' ? 'Out with the client.' : ($ago > 0 ? 'Sent ' . $ago . ' day' . ($ago === 1 ? '' : 's') . ' ago.' : 'Sent today.')),
      'chip' => !empty($s['expired']) ? ['text' => 'Expired', 'cls' => 'late'] : ($ago >= 3 ? ['text' => $ago . ' days', 'cls' => 'soon'] : null), 'act' => ['label' => 'Open', 'href' => $link], 'score' => (!empty($s['expired']) || $ago >= 3) ? 14 : 4]);
  }

  // ---- quotes ready to publish (owner: Decide) / set up and waiting on the owner (office: With Winston)
  $nWaitBoss = 0;
  foreach ($slugs as $sl){
    $j = $job($sl); if (!$j || !empty($j['archived'])) continue;
    if ((string)($j['quote']['status'] ?? '') !== 'draft') continue;
    $by = (string)(($j['roof']['sold_by'] ?? '') ?: ($j['sales_name'] ?? ''));
    if ($by === '' && empty($j['quote']['ready'])) continue;
    $nWaitBoss++;
    $href = ((($j['brand'] ?? '') === 'roof' && is_file(__DIR__ . '/roof.php')) ? 'roof.php' : 'quote.php') . '?job=' . rawurlencode($sl);
    $ts = (int)($j['updated_ts'] ?? 0); $waited = $ts ? (int)floor((time() - $ts) / 86400) : 0;
    $add(['id' => 'pub:' . $sl, 'tile' => $owner ? 'decide' : 'winston', 'kind' => 'paper', 'icon' => 'doc', 'title' => $owner ? 'Check and publish the quote' : 'Quote waiting for ' . $boss . ' to publish',
      'job' => (string)($j['name'] ?? $sl), 'slug' => $sl, 'href' => $href, 'why' => $by !== '' ? 'Built by ' . $by . '.' : 'The draft is marked ready.',
      'chip' => $waited >= 2 ? ['text' => 'Waiting ' . $waited . ' days', 'cls' => 'late'] : null, 'act' => ['label' => $owner ? 'Open quote' : 'Open', 'href' => $href],
      'score' => $owner ? (20 + min($waited * 2, 20)) : 0, 'info' => !$owner]);
  }

  // ---- trades (TR1.4): what only the owner can do, subs who have not signed, pay due, paperwork on the job
  if (function_exists('trades_attention') && ($owner || user_can('bid_send', $for))){
    $ta = []; try { $ta = trades_attention(); } catch (\Throwable $e){ $ta = []; }
    foreach ((array)($ta['you'] ?? []) as $n){
      $slug = (string)($n['slug'] ?? ''); if (!isset($slugSet[$slug])) continue;
      $txt = (string)($n['text'] ?? ''); $href = (string)($n['href'] ?? '');
      $isPay = stripos($txt, 'Pay ') === 0;
      if (!$owner && $isPay) continue;   // paying a sub is the owner's, and it carries an amount
      $tid = td2_q($href, 't');
      $holds = (bool)preg_match('/^Sign the /i', $txt);   // the sub has signed and waits on the owner to start
      $add(['id' => $isPay ? 'pay:' . $slug . ':' . $tid : 'trd:' . $slug . ':' . td2_h($txt . $href), 'tile' => $owner ? ($isPay ? 'money' : 'decide') : 'winston', 'kind' => $isPay ? 'money' : 'paper', 'icon' => $isPay ? 'coin' : 'pen',
        'title' => $txt, 'job' => (string)($n['job'] ?? ''), 'slug' => $slug, 'href' => $href, 'why' => $owner ? (string)($n['sub'] ?? '') : 'Only ' . $boss . ' can do this.', 'holds' => $holds,
        'act' => ['label' => $owner ? (string)($n['btn'] ?? 'Open') : 'Open', 'href' => $href], 'act2' => $slug !== '' ? ['label' => 'Open job', 'href' => $jobHref($slug, 'subs')] : null,
        'score' => $owner ? (25 + ($holds ? 50 : 0)) : 0, 'info' => !$owner]);
      if (!$owner) $nWaitBoss++;
    }
    foreach ((array)($ta['unsigned'] ?? []) as $u){
      $t = (array)($u['t'] ?? []); $slug = (string)($u['slug'] ?? ''); if (!isset($slugSet[$slug])) continue;
      $href = 'trades.php?job=' . rawurlencode($slug) . '&t=' . rawurlencode((string)($t['id'] ?? ''));
      $add(['id' => 'uns:' . $slug . ':' . ($t['id'] ?? ''), 'tile' => $owner ? 'waiting' : 'paper', 'kind' => 'paper', 'icon' => 'trades', 'title' => (string)($t['partner_name'] ?? 'The sub') . ' has not signed',
        'job' => (string)($u['job'] ?? ''), 'slug' => $slug, 'href' => $href, 'why' => ucfirst(strtolower((string)($t['trade'] ?? 'Trade'))) . ' contract, sent ' . (int)($u['days'] ?? 0) . ' days ago.',
        'chip' => ['text' => (int)($u['days'] ?? 0) . ' days', 'cls' => 'soon'], 'act' => ['label' => 'Nudge', 'href' => $href], 'score' => 12]);
    }
    if ($owner) foreach ((array)($ta['due'] ?? []) as $dd){
      $t = (array)($dd['t'] ?? []); $slug = (string)($dd['slug'] ?? ''); if (!isset($slugSet[$slug])) continue;
      $id = 'pay:' . $slug . ':' . ($t['id'] ?? '');
      $owed = function_exists('trades_owed') ? (float)trades_owed($t) : 0.0; $by = (string)($t['pay']['due_by'] ?? '');
      if (isset($items[$id])){ $items[$id]['due'] = $by; $items[$id]['days'] = td2_days($by); $items[$id]['late'] = $items[$id]['days'] !== null && $items[$id]['days'] < 0; $items[$id]['money'] = $owed; continue; }
      $href = 'trades.php?job=' . rawurlencode($slug) . '&t=' . rawurlencode((string)($t['id'] ?? ''));
      $add(['id' => $id, 'tile' => 'money', 'kind' => 'money', 'icon' => 'coin', 'title' => 'Pay ' . (string)($t['partner_name'] ?? 'the sub') . ' ' . td2_money($owed),
        'job' => (string)($dd['job'] ?? ''), 'slug' => $slug, 'href' => $href, 'why' => $by !== '' ? 'Due by ' . date('D M j', strtotime($by)) . '.' : '', 'due' => $by, 'money' => $owed,
        'act' => ['label' => 'Open', 'href' => $href], 'score' => 16]);
    }
    foreach ((array)($ta['expiring'] ?? []) as $e){
      $t = (array)($e['t'] ?? []); $slug = (string)($e['slug'] ?? ''); if (!isset($slugSet[$slug])) continue;
      $href = 'trades.php?job=' . rawurlencode($slug) . '&t=' . rawurlencode((string)($t['id'] ?? ''));
      $add(['id' => 'exp:' . $slug . ':' . ($t['id'] ?? ''), 'tile' => 'paper', 'kind' => 'paper', 'icon' => 'shield', 'title' => 'Paperwork: ' . (string)($t['partner_name'] ?? 'sub'),
        'job' => (string)($e['job'] ?? ''), 'slug' => $slug, 'href' => $href, 'why' => ucfirst(implode(', ', array_map('strval', (array)($e['warn'] ?? [])))) . '.', 'act' => ['label' => 'Ask for it', 'href' => $href], 'score' => 12]);
    }
  }

  // ---- trade partners: new applications and papers running out (Paperwork)
  $pa = $ctx['partnerNew'] ?? null;
  if (is_array($pa)){
    foreach (array_slice((array)($pa['new'] ?? []), 0, 8) as $P){
      $pid = (string)($P['id'] ?? ''); if ($pid === '') continue;
      $pnm = trim((string)(($P['company'] ?? '') ?: (($P['contact']['name'] ?? '') ?: $pid)));
      $add(['id' => 'pnew:' . $pid, 'tile' => 'paper', 'kind' => 'paper', 'icon' => 'trades', 'title' => 'New trade partner to look at', 'job' => $pnm,
        'href' => 'partners.php?id=' . rawurlencode($pid), 'act' => ['label' => 'Look', 'href' => 'partners.php?id=' . rawurlencode($pid)], 'score' => 4]);
    }
    foreach (array_slice((array)($pa['expiring'] ?? []), 0, 8) as $px){
      $P = (array)($px['partner'] ?? []); $pid = (string)($P['id'] ?? ''); if ($pid === '') continue;
      $pnm = trim((string)(($P['company'] ?? '') ?: (($P['contact']['name'] ?? '') ?: $pid)));
      $add(['id' => 'pexp:' . $pid, 'tile' => 'paper', 'kind' => 'paper', 'icon' => 'shield', 'title' => 'Papers running out', 'job' => $pnm,
        'href' => 'partners.php?id=' . rawurlencode($pid), 'why' => ucfirst(implode(', ', array_map('strval', (array)($px['warn'] ?? [])))) . '.',
        'act' => ['label' => 'Ask for them', 'href' => 'partners.php?id=' . rawurlencode($pid)], 'score' => 10]);
    }
  }

  // ---- bid requests: nobody answered in 3 days, and (owner) bids due this week
  $ba = $ctx['bidAtt'] ?? null;
  if (is_array($ba)){
    foreach ((array)($ba['silent'] ?? []) as $br){
      $bid = (string)($br['id'] ?? ''); if ($bid === '') continue;
      $add(['id' => 'bids:' . $bid, 'tile' => $owner ? 'waiting' : 'paper', 'kind' => 'paper', 'icon' => 'trades', 'title' => 'Nobody has answered the bid request', 'job' => (string)($br['title'] ?? ''),
        'href' => 'bids.php?id=' . rawurlencode($bid), 'why' => 'Out for 3 days or more. Nudge them.', 'act' => ['label' => 'Nudge', 'href' => 'bids.php?id=' . rawurlencode($bid)], 'score' => 10]);
    }
    if ($owner) foreach ((array)($ba['due_week'] ?? []) as $br){
      $bid = (string)($br['id'] ?? ''); if ($bid === '' || isset($items['bids:' . $bid])) continue;
      $c = function_exists('bid_counts') ? bid_counts($br) : ['replied' => 0, 'total' => 0, 'bid' => 0];
      $dueTs = function_exists('bid_due_ts') ? (int)bid_due_ts($br) : 0;
      $add(['id' => 'bidd:' . $bid, 'tile' => 'decide', 'kind' => 'paper', 'icon' => 'trades', 'title' => 'Bids due: ' . (string)($br['title'] ?? ''), 'due' => $dueTs ? date('Y-m-d', $dueTs) : '',
        'href' => 'bids.php?id=' . rawurlencode($bid), 'why' => (int)$c['replied'] . ' of ' . (int)$c['total'] . ' replied' . ((int)$c['bid'] ? ', ' . (int)$c['bid'] . ' bid' . ((int)$c['bid'] === 1 ? '' : 's') . ' in' : '') . '.',
        'act' => ['label' => 'Open', 'href' => 'bids.php?id=' . rawurlencode($bid)], 'score' => 12]);
    }
  }

  // ---- money to collect (owner only)
  if ($owner) foreach ((array)($ctx['due'] ?? []) as $r){
    $link = (string)($r['link'] ?? ''); $slug = td2_q($link, 'job');
    $next = is_array($r['next'] ?? null) ? $r['next'] : null; $nd = $next ? td2_ymd($next['due'] ?? '') : '';
    $late = $nd !== '' && td2_days($nd) < 0;
    $amt = $next && isset($next['amount']) ? (float)$next['amount'] : (float)($r['balance'] ?? 0);
    $add(['id' => 'due:' . $slug, 'tile' => 'money', 'kind' => 'money', 'icon' => 'coin', 'title' => ($next ? (string)($next['label'] ?? 'Payment') : 'Balance') . ': ' . td2_money($amt),
      'job' => (string)($r['job'] ?? ''), 'slug' => $slug, 'href' => $link, 'due' => $nd, 'money' => (float)($r['balance'] ?? 0), 'pay' => $amt,
      'why' => 'To collect on the job: ' . td2_money($r['balance'] ?? 0) . '.',
      'chip' => $late ? null : ($nd !== '' && td2_days($nd) <= 7 ? ['text' => 'Due ' . td2_when($nd), 'cls' => 'soon'] : null),
      'act' => ['label' => 'Open payments', 'href' => $link], 'score' => $late ? 10 : 3]);
  }

  // ---- this week on site (to look at, never in Your 3)
  if ($owner) foreach ((array)($ctx['sched'] ?? []) as $r){
    $link = (string)($r['link'] ?? ''); $slug = td2_q($link, 'job');
    $st = (int)($r['start'] ?? 0); $ymd = $st ? date('Y-m-d', $st) : '';
    $add(['id' => 'sch:' . $slug . ':' . td2_h(($r['title'] ?? '') . $st), 'tile' => 'onsite', 'kind' => 'date', 'icon' => 'hat', 'title' => (string)($r['title'] ?? ''), 'job' => (string)($r['job'] ?? ''), 'slug' => $slug,
      'href' => $link, 'why' => trim((string)($r['who'] ?? '')), 'info' => true,
      'chip' => ($r['status'] ?? '') === 'now' ? ['text' => 'On now', 'cls' => 'date'] : ($ymd !== '' ? ['text' => td2_when($ymd), 'cls' => 'date'] : null),
      'act' => ['label' => 'Schedule', 'href' => $link]]);
  }

  // ---- gone quiet (owner): active jobs with nothing logged in three weeks
  if ($owner) foreach ((array)($ctx['stale'] ?? []) as $r){
    $link = (string)($r['link'] ?? ''); $slug = td2_q($link, 'job');
    $add(['id' => 'quiet:' . $slug, 'tile' => 'oldq', 'kind' => 'paper', 'icon' => 'clock', 'title' => 'Gone quiet for ' . (int)($r['days'] ?? 0) . ' days', 'job' => (string)($r['job'] ?? ''), 'slug' => $slug,
      'href' => $link, 'why' => 'Nothing in the log for three weeks. Worth a call, or archive it.', 'act' => ['label' => 'Open job', 'href' => $link], 'score' => 3]);
  }

  // ---- the morning brief's suggestions (owner)
  if ($owner && function_exists('todo_suggestions_visible')) foreach (todo_suggestions_visible() as $s){
    if (($s['kind'] ?? '') === 'cost' || ($s['id'] ?? '') === '') continue;
    $sj = (string)($s['job'] ?? '');
    $add(['id' => 'sug:' . $s['id'], 'tile' => 'claude', 'kind' => 'money', 'icon' => 'spark', 'title' => (string)($s['title'] ?? ''), 'job' => $sj !== '' ? $jobName($sj) : '',
      'slug' => $sj, 'href' => $sj !== '' ? $jobHref($sj, 'todos') : '', 'why' => (string)(($s['why'] ?? '') ?: (($s['src'] ?? '') !== '' ? 'From ' . $s['src'] . '.' : '')), 'due' => (string)($s['due'] ?? ''), 'info' => true,
      'act' => ['label' => 'Add it', 'sug' => 'accept', 'sid' => (string)$s['id']], 'act2' => ['label' => 'No thanks', 'sug' => 'dismiss', 'sid' => (string)$s['id']]]);
  }

  // ---- the office tile on the owner's Today: what the office login has on, to look at
  $office = [];
  if ($owner) foreach ($officePeople as $op){
    $oid = (string)$op['id']; $open = 0; $doneToday = 0; $lateN = 0;
    foreach ($todos as $t){ if ((string)($t['who'] ?? '') !== $oid || !empty($t['done'])) continue; $open++; $dd = td2_days((string)($t['due'] ?? '')); if ($dd !== null && $dd < 0) $lateN++; }
    if (function_exists('todos_all')) foreach (todos_all() as $t){ if ((string)($t['who'] ?? '') === $oid && !empty($t['done']) && (int)($t['done_ts'] ?? 0) >= strtotime('today')) $doneToday++; }
    $office[] = ['id' => $oid, 'name' => (string)($op['name'] ?? ''), 'first' => td2_first($op['name'] ?? ''), 'role' => (string)($op['role'] ?? ''), 'open' => $open, 'done' => $doneToday, 'late' => $lateN];
    if (count($office) > 1) continue;   // the tile shows the first office login; the switch at the top opens any of them
    $mineList = $staffTodos[$oid] ?? [];
    usort($mineList, fn($a, $b) => strcmp(($a['due'] ?? '') !== '' ? $a['due'] : '9999', ($b['due'] ?? '') !== '' ? $b['due'] : '9999'));
    foreach (array_slice($mineList, 0, 12) as $t){
      $dd = (string)($t['due'] ?? ''); $tj = (string)($t['job'] ?? ''); $tl = (string)($t['lead'] ?? '');
      $href = $tj !== '' ? $jobHref($tj, 'todos') : ($tl !== '' ? 'leads.php?id=' . rawurlencode($tl) : '');
      $add(['id' => 'otodo:' . $t['id'], 'tile' => 'office', 'kind' => 'people', 'icon' => 'check', 'title' => (string)$t['title'],
        'job' => (string)($t['job_name'] ?? ''), 'slug' => $tj, 'href' => $href, 'due' => $dd, 'info' => true,
        'chip' => td2_days($dd) !== null && td2_days($dd) < 0 ? ['text' => 'Late', 'cls' => 'late'] : ($dd !== '' ? ['text' => td2_when($dd), 'cls' => 'date'] : null),
        'act' => $href !== '' ? ['label' => 'Open', 'href' => $href] : null]);
    }
  }

  // ---- score, Later, pins (spec section 7)
  foreach ($items as $id => &$it){
    $s = (int)$it['score'];
    if ($it['days'] !== null){ if ($it['days'] < 0) $s += 30 + min(2 * -$it['days'], 20); elseif ($it['days'] === 0) $s += 20; elseif ($it['days'] === 1) $s += 5; }
    if ($it['late'] && $it['chip'] === null) $it['chip'] = ['text' => -$it['days'] . ' day' . (-$it['days'] === 1 ? '' : 's') . ' late', 'cls' => 'late'];
    elseif ($it['days'] === 0 && $it['chip'] === null && !$it['info']) $it['chip'] = ['text' => 'Today', 'cls' => 'soon'];
    $pinIdx = array_search($id, $prefs['pins'], true);
    $it['pinned'] = !empty($it['top']) || $pinIdx !== false;
    $it['pinOrder'] = $pinIdx !== false ? (int)$pinIdx : (!empty($it['top']) ? 50 : 999);
    $it['laterToday'] = in_array($id, $prefs['later'], true);
    if ($it['laterToday']) $s -= 1000;
    if (isset($it['cap']) && $it['cap'] !== null && !$it['pinned']) $s = min($s, (int)$it['cap']);   // waiting on someone else: a nudge, rarely the first thing
    $it['score'] = $s;
    unset($it['cap']);
  }
  unset($it);

  // ---- Your 3, and what queues behind them
  $cands = array_values(array_filter($items, fn($i) => empty($i['info'])));
  usort($cands, function($a, $b){
    if ($a['pinned'] !== $b['pinned']) return $a['pinned'] ? -1 : 1;
    if ($a['pinned'] && $a['pinOrder'] !== $b['pinOrder']) return $a['pinOrder'] <=> $b['pinOrder'];
    return ($b['score'] <=> $a['score']) ?: strcmp($a['title'], $b['title']);
  });
  if ($prefs['pick'] === 'me') $three = array_map(fn($i) => $i['id'], array_slice(array_values(array_filter($cands, fn($i) => $i['pinned'])), 0, 3));
  else $three = array_map(fn($i) => $i['id'], array_slice($cands, 0, 3));
  $queue = array_values(array_diff(array_map(fn($i) => $i['id'], $cands), $three));

  // ---- tiles, in this person's order; empty ones go to All clear
  $defs = td2_tiles_for($owner);
  $order = array_values(array_unique(array_filter($prefs['order'], fn($k) => isset($defs[$k]))));
  foreach (td2_default_order($owner) as $k) if (isset($defs[$k]) && !in_array($k, $order, true)) $order[] = $k;
  $tiles = []; $clear = [];
  foreach ($order as $k){
    $def = $defs[$k];
    $mine = array_values(array_filter($items, fn($i) => $i['tile'] === $k));
    usort($mine, fn($a, $b) => ($b['late'] <=> $a['late']) ?: ($b['score'] <=> $a['score']) ?: strcmp($a['title'], $b['title']));
    $hidden = in_array($k, $prefs['hidden'], true);
    $n = count($mine); $late = count(array_filter($mine, fn($i) => $i['late']));
    $count = (string)$n;
    $line = $n ? (string)$mine[0]['short'] : '';
    $sum = null;
    $tag = $late ? ['text' => $late . ' late', 'cls' => 'late'] : null;
    $name = $def['name'];
    if ($k === 'money'){
      $dues = array_filter($mine, fn($i) => strpos($i['id'], 'due:') === 0);
      $tot = 0.0; $lateAmt = 0.0; foreach ($dues as $i){ $tot += (float)$i['money']; if ($i['late']) $lateAmt += (float)($i['pay'] ?? $i['money']); }
      $pays = count($mine) - count($dues);
      if ($dues) $count = td2_money_short($tot);
      $line = $lateAmt > 0 ? td2_money($lateAmt) . ' is late' : ($dues ? 'To collect on ' . count($dues) . ' job' . (count($dues) === 1 ? '' : 's') : ($pays ? $pays . ' sub' . ($pays === 1 ? '' : 's') . ' to pay' : ''));
      if ($dues) $sum = ['sum' => td2_money($tot), 'sumLabel' => 'To collect, ' . count($dues) . ' job' . (count($dues) === 1 ? '' : 's')];
    }
    if ($k === 'office' && $office){
      $o = $office[0];
      $name = $o['first'] !== '' ? $o['first'] : 'Office';
      $count = $o['done'] . '/' . ($o['done'] + $o['open']);
      $line = $nWaitBoss ? $nWaitBoss . ' wait' . ($nWaitBoss === 1 ? 's' : '') . ' on you' : $o['open'] . ' open';
      $n = max($n, $o['open'] + $o['done']);
      $tag = $o['late'] ? ['text' => $o['late'] . ' late', 'cls' => 'late'] : null;
    }
    if (($k === 'leads' || $k === 'calls') && !$late){ $new = count(array_filter($mine, fn($i) => ($i['chip']['cls'] ?? '') === 'new')); if ($new) $tag = ['text' => $new . ' new', 'cls' => 'new']; }
    if ($k === 'winston') $name = 'With ' . $boss;
    $row = ($sum ?? []) + ['key' => $k, 'name' => $name, 'icon' => $def['icon'], 'fam' => $def['fam'], 'count' => $count, 'n' => $n, 'line' => $line, 'tag' => $tag,
            'items' => array_map(fn($i) => $i['id'], $mine), 'hidden' => $hidden, 'info' => !empty($def['info'])];
    if ($n === 0) $clear[] = $row; else $tiles[] = $row;
  }

  // ---- the light panel: jobs with something today, with the reason
  $byJob = [];
  foreach ($items as $i){
    if ($i['slug'] === '' || ($i['info'] && $i['tile'] !== 'onsite') || $i['laterToday']) continue;
    $b = &$byJob[$i['slug']];
    $b['n'] = ($b['n'] ?? 0) + 1;
    if (!isset($b['score']) || $i['score'] > $b['score']){ $b['why'] = $i['title']; $b['score'] = $i['score']; $b['late'] = $i['late']; }
    unset($b);
  }
  uasort($byJob, fn($a, $b) => $b['score'] <=> $a['score']);
  $panelJobs = [];
  foreach (array_slice($byJob, 0, 8, true) as $slug => $b){ $jj = $job((string)$slug); $panelJobs[] = ['slug' => (string)$slug, 'name' => $jobName((string)$slug), 'n' => $b['n'], 'why' => $b['why'], 'late' => !empty($b['late']), 'brand' => (string)($jj['brand'] ?? ''), 'href' => $jobHref((string)$slug)]; }

  // ---- the ring: done today of all today
  $doneToday = 0;
  if (function_exists('todos_all')) foreach (todos_all() as $t){
    $who = (string)($t['who'] ?? ''); $m = $owner ? isset($ownerIds[$who]) : ($who === $forId);
    if ($m && !empty($t['done']) && (int)($t['done_ts'] ?? 0) >= strtotime('today')) $doneToday++;
  }
  $openActionable = count($cands);
  $dueCount = count(array_filter($cands, fn($i) => $i['days'] !== null && $i['days'] <= 0 && !$i['laterToday']));

  // ---- the quiet line at the foot
  $quiet = [];
  if ($owner && function_exists('portal_backup_status') && user_can('portal_settings', $viewer)){ $bk = portal_backup_status(); $quiet[] = !empty($bk['records']) ? 'Backups ran ' . date('D g:i a', (int)$bk['records']) : 'No records backup yet'; }
  $nViews = count((array)($ctx['recentViews'] ?? [])); if ($nViews) $quiet[] = $nViews . ' page open' . ($nViews === 1 ? '' : 's') . ' by clients and the team in the last 2 days';
  $nStale = count((array)($ctx['stale'] ?? [])); if ($owner && $nStale) $quiet[] = $nStale . ' job' . ($nStale === 1 ? '' : 's') . ' gone quiet';

  $viewerOwner = td2_is_owner($viewer);
  $switch = [];
  if ($viewerOwner && $officePeople){
    $switch[] = ['id' => '', 'label' => 'Mine', 'on' => $owner];
    foreach ($officePeople as $op){ $f = td2_first($op['name'] ?? ''); $switch[] = ['id' => (string)$op['id'], 'label' => ($f !== '' ? $f : 'Office') . "'s", 'on' => (string)$op['id'] === $forId]; }
  }

  $library = []; foreach ($defs as $k => $d) $library[] = ['key' => $k, 'name' => $k === 'winston' ? 'With ' . $boss : (($k === 'office' && $office) ? ($office[0]['first'] ?: 'Office') : $d['name']), 'icon' => $d['icon'], 'fam' => $d['fam']];

  $model = [
    'v' => TD2_VERSION, 'owner' => $owner, 'boss' => $boss,
    'me' => ['id' => $forId, 'first' => !empty($for['passcode']) ? $boss : (td2_first($for['name'] ?? '') ?: ($owner ? $boss : 'there')), 'role' => (string)($for['role'] ?? 'owner')],
    'viewing' => td2_uid($viewer) !== $forId, 'viewerOwner' => $viewerOwner, 'switch' => $switch,
    'date' => date('l, F j'), 'hour' => (int)date('G'), 'today' => date('Y-m-d'),
    'items' => array_values($items), 'three' => $three, 'queue' => $queue, 'tiles' => $tiles,
    'clear' => array_map(fn($t) => ['key' => $t['key'], 'name' => $t['name'], 'hidden' => $t['hidden']], $clear),
    'library' => $library, 'order' => $order,
    'prefs' => ['pick' => $prefs['pick'], 'focus' => $prefs['focus'], 'hidden' => $prefs['hidden'], 'remindedToday' => $prefs['remind'] === date('Y-m-d')],
    'panel' => $panelJobs, 'done' => $doneToday, 'all' => $doneToday + $openActionable, 'dueCount' => $dueCount, 'quiet' => $quiet,
    'csrf' => function_exists('csrf_token') ? csrf_token() : '', 'endpoint' => 'today2_act.php', 'todosEndpoint' => 'todos.php',
    'todosOn' => function_exists('todos_enabled') && todos_enabled(),
    'people' => function_exists('wt_people') ? array_map(fn($p) => ['id' => (string)$p['id'], 'first' => (string)$p['first']], wt_people()) : [],
    'jobs' => array_values(array_map(fn($s) => ['slug' => $s, 'name' => $jobName($s)], array_filter($slugs, function($s) use ($job){ $j = $job($s); return $j && empty($j['archived']); }))),
    'lost' => td2_lost_reasons(), 'asks' => td2_asks(), 'tries' => 3,
  ];
  if (function_exists('ho1_model')) $model = ho1_model($model, $viewer, $for, $owner);   // HO1: the hand-out tray and what the to-do sheet needs
  if (!$owner) $model = td2_scrub_deep($model);   // the office login: no money, anywhere
  if (function_exists('ho1_model_after')) $model = ho1_model_after($model, $viewer, $for, $owner);   // HO1: the owner looking at an office Today edits the real words (the sheet only)
  return $model;
}

// today.php worked its numbers out for the login looking; for another login's Today keep only what that login sees
function td2_ctx_for(array $ctx, $for){
  $slugs = (function_exists('user_job_slugs') && function_exists('jobs_index')) ? (array)user_job_slugs(jobs_index(), $for) : (array)($ctx['slugs'] ?? []);
  $set = array_fill_keys(array_map('strval', $slugs), true);
  $keep = fn($list) => array_values(array_filter((array)$list, fn($r) => is_array($r) && isset($set[td2_q($r['link'] ?? '', 'job')])));
  foreach (['sig', 'msgs', 'due', 'sched', 'stale'] as $k) $ctx[$k] = $keep($ctx[$k] ?? []);
  $ctx['slugs'] = array_values(array_filter(array_map('strval', (array)($ctx['slugs'] ?? [])), fn($s) => isset($set[$s])));
  $ctx['roofDue'] = user_can('roof_leads', $for) ? array_values(array_filter((array)($ctx['roofDue'] ?? []), fn($L) => !function_exists('lead_can_see') || lead_can_see($L, $for))) : [];
  if (!user_can('partners', $for)) $ctx['partnerNew'] = null;
  if (!user_can('bid_send', $for)) $ctx['bidAtt'] = null;
  $ctx['recentViews'] = [];
  return $ctx;
}

// ---------------------------------------------------------------- the page (today.php hands over its own variables)
function td2_page(array $ctx){
  $viewer = function_exists('current_user') ? current_user() : null;
  if (!$viewer) $viewer = ['id' => '', 'name' => 'Owner', 'role' => 'owner', 'passcode' => true];
  $for = $viewer;
  $want = (string)($_GET['who'] ?? '');
  if ($want !== '' && td2_is_owner($viewer)) foreach (td2_office_people() as $op) if ((string)$op['id'] === $want){ $for = $op; break; }
  if ($for !== $viewer) $ctx = td2_ctx_for($ctx, $for);
  $model = td2_model($ctx, $viewer, $for);
  // The to-do layer's own Today box is not used on this page. Its include would print every to-do this login can see
  // (words people typed, amounts included) into the page; switched off for this one page load only.
  if (!defined('PORTAL_TODOS_OFF')) define('PORTAL_TODOS_OFF', true);
  portal_simple_head('Today');
  portal_nav('today');
  $vj = @filemtime(__DIR__ . '/today2.js') ?: 1; $vc = @filemtime(__DIR__ . '/today2.css') ?: 1;
  $json = json_encode($model, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
  echo '<link rel="stylesheet" href="today2.css?v=' . (int)$vc . '">' . "\n";
  $ho1On = function_exists('ho1_off') && !ho1_off() && is_file(__DIR__ . '/ho1.js');   // HO1
  if ($ho1On) echo '<link rel="stylesheet" href="ho1.css?v=' . (int)(@filemtime(__DIR__ . '/ho1.css') ?: 1) . '">' . "\n";
  echo '<script>window.WP_TD2=' . $json . ';</script>' . "\n";
  echo '<main class="td2" id="td2"><noscript><p class="td2-nojs">The new Today needs JavaScript switched on.' . ($model['owner'] && empty($model['viewing']) ? ' <a href="today.php?classic=1">Open the classic Today</a>.' : '') . '</p></noscript></main>' . "\n";   // the classic page shows money: its link is the owner's
  if (!empty($ho1On)) echo '<script src="ho1.js?v=' . (int)(@filemtime(__DIR__ . '/ho1.js') ?: 1) . '" defer></script>' . "\n";   // HO1: before today2.js, which calls it
  echo '<script src="today2.js?v=' . (int)$vj . '" defer></script>' . "\n";
  echo '</body></html>';
}

// ---------------------------------------------------------------- one lead call's outcome (spec section 5)
// $in: when (Y-m-d), time (H:i), reason, text (1 = a text went instead), todo (the to-do this call came from)
// Returns [ok, message, extra]. Every outcome marks the lead replied and writes a line in its log with the real name.
function td2_lead_outcome($leadId, $outcome, array $in, $actor){
  if (!function_exists('load_lead') && is_file(__DIR__ . '/lead_lib.php')) require_once __DIR__ . '/lead_lib.php';
  if (!function_exists('load_lead') || !function_exists('save_lead')) return [false, 'Leads are not switched on here.', []];
  $L = load_lead((string)$leadId); if (!$L) return [false, 'That lead is not here any more.', []];
  if (function_exists('lead_can_see') && !lead_can_see($L, $actor)) return [false, 'That lead is not yours to change.', []];
  if (!empty($L['job']) || !empty($L['deleted']) || in_array((string)($L['stage'] ?? ''), ['won', 'lost'], true)) return [false, 'That lead is already closed or a job. Open it on the Leads page.', []];
  $first = td2_first($actor['name'] ?? '') ?: 'Office';
  $nm = trim((string)($L['contact']['name'] ?? '')) ?: 'the lead';
  $when = td2_ymd($in['when'] ?? ''); $time = trim((string)($in['time'] ?? ''));
  if (!preg_match('/^([01]?\d|2[0-3]):[0-5]\d$/', $time)) $time = '';
  $clock = $time !== '' ? td2_clock($time) : '';
  $nice = $when !== '' ? date('D M j', strtotime($when)) . ($clock !== '' ? ' at ' . $clock : '') : '';
  $actorId = td2_uid($actor);
  $ownerId = ''; if (function_exists('users_all')) foreach ((array)users_all() as $u) if (($u['role'] ?? '') === 'owner' && !empty($u['active'])){ $ownerId = (string)$u['id']; break; }
  $todo = null; $extra = [];
  switch ((string)$outcome){
    case 'visit':
      if ($when === '') return [false, 'Pick the day of the visit.', []];
      if ($when < date('Y-m-d')) return [false, 'That day has gone. Pick today or later.', []];
      lead_mark_replied($L, $first . ' called: site visit booked for ' . $nice . '.');
      if (in_array((string)($L['stage'] ?? ''), ['', 'new', 'contacted'], true)) lead_set_stage($L, 'measured');   // only ever forward: a quoted lead stays quoted
      $todo = ['title' => 'Site visit' . ($clock !== '' ? ' at ' . $clock : '') . ': ' . $nm, 'lead' => (string)$leadId, 'due' => $when, 'who' => $ownerId !== '' ? $ownerId : $actorId];
      $msg = 'site visit booked for ' . $nice;
      break;
    case 'noanswer':
      $tries = (int)($L['td2_tries'] ?? 0) + 1; $L['td2_tries'] = $tries;
      lead_mark_replied($L, $first . ' called: no answer (try ' . $tries . ').' . (!empty($in['text']) ? ' Sent a text instead.' : ''));
      if ($when === '' || $when < date('Y-m-d')) $when = date('Y-m-d', strtotime('tomorrow'));
      if ($clock === '') $clock = '10 am';
      $todo = ['title' => 'Call again at ' . $clock . ': ' . $nm, 'lead' => (string)$leadId, 'due' => $when, 'who' => $actorId];
      $msg = 'no answer, next try ' . date('D M j', strtotime($when)) . ' at ' . $clock;
      $extra['tries'] = $tries; $extra['askClose'] = $tries >= 3;
      break;
    case 'callback':
      if ($when === '') return [false, 'Pick the day they asked for.', []];
      if ($when < date('Y-m-d')) return [false, 'That day has gone. Pick today or later.', []];
      lead_mark_replied($L, $first . ' called: they asked for a call back ' . $nice . '.');
      $todo = ['title' => 'Call back' . ($clock !== '' ? ' at ' . $clock : '') . ': ' . $nm, 'lead' => (string)$leadId, 'due' => $when, 'who' => $actorId];
      $msg = 'call back ' . $nice;
      break;
    case 'notfit':
      $map = ['budget' => 'price', 'area' => 'out_of_area', 'small' => 'other', 'timing' => 'other', 'other' => 'other'];
      $labels = td2_lost_reasons();
      $r = (string)($in['reason'] ?? 'other'); if (!isset($map[$r])) $r = 'other';
      lead_mark_replied($L, $first . ' called: not a fit (' . $labels[$r] . ').');
      lead_set_stage($L, 'lost', $map[$r]);
      $msg = 'not a fit (' . strtolower($labels[$r]) . '), lead closed';
      break;
    case 'close':   // after the tries with no answer
      if ((int)($L['td2_tries'] ?? 0) < 3) return [false, 'This one is for a lead with 3 calls and no answer. Use Not a fit, or close it on the Leads page.', []];
      lead_mark_replied($L, $first . ' closed the lead after ' . (int)($L['td2_tries'] ?? 0) . ' calls with no answer.');
      lead_set_stage($L, 'lost', 'no_response');
      $msg = 'lead closed, no response';
      break;
    default: return [false, 'Unknown outcome.', []];
  }
  if (!save_lead($L)) return [false, 'The lead could not be saved. Try again.', []];
  // the to-do the call came from (a retry, a call back) is done now; so are the lead's other "call" to-dos when it closes
  if (function_exists('todo_set_done') && function_exists('todos_all')){
    foreach (todos_all(true) as $t){
      if (!empty($t['done']) || (string)($t['lead'] ?? '') !== (string)$leadId) continue;
      $isFrom = (string)$t['id'] === (string)($in['todo'] ?? '');
      $isCall = (bool)preg_match('/^(Call again|Call back)/i', (string)$t['title']);
      if ($isFrom || ($isCall && in_array($outcome, ['visit', 'notfit', 'close', 'noanswer', 'callback'], true))) todo_set_done((string)$t['id'], true);
    }
  }
  if ($todo && function_exists('todo_add')){
    [$t, $err] = todo_add($todo + ['at' => $time, 'ho1_direct' => '1', 'src_kind' => 'manual', 'src_label' => 'Call outcome on Today']);   // HO1: the time the visit or call is for; a booked visit goes straight on the owner's Today   // todo_add emails the person it is given to
    if ($t) $extra['todo'] = (string)$t['id']; else $msg .= ' The to-do did not save: ' . $err;
  }
  return [true, $msg, $extra];
}

// "Remind Winston": one email to the owner logins, at most once a day per office login, through portal_notify
// what is waiting on the owner for this office login: quotes it set up to publish, trades only the owner can finish
function td2_winston_lines($actor){
  $lines = []; $slugs = [];
  $mine = (function_exists('user_job_slugs') && function_exists('jobs_index')) ? (array)user_job_slugs(jobs_index(), $actor) : [];
  $set = array_fill_keys(array_map('strval', $mine), true);
  foreach ($mine as $sl){
    $j = function_exists('load_job') ? load_job($sl) : null; if (!$j || !empty($j['archived'])) continue;
    if ((string)($j['quote']['status'] ?? '') !== 'draft') continue;
    $by = (string)(($j['roof']['sold_by'] ?? '') ?: ($j['sales_name'] ?? ''));
    if ($by === '' && empty($j['quote']['ready'])) continue;
    $lines[] = 'Publish the quote (' . (string)($j['name'] ?? $sl) . ')'; $slugs[] = (string)$sl;
  }
  if (function_exists('trades_attention') && function_exists('user_can') && user_can('bid_send', $actor)){   // the same gate as the With Winston tile
    $ta = []; try { $ta = trades_attention(); } catch (\Throwable $e){ $ta = []; }
    foreach ((array)($ta['you'] ?? []) as $n){
      $sl = (string)($n['slug'] ?? ''); if (!isset($set[$sl]) || stripos((string)($n['text'] ?? ''), 'Pay ') === 0) continue;
      $lines[] = (string)($n['text'] ?? '') . ' (' . (string)($n['job'] ?? '') . ')'; $slugs[] = $sl;
    }
  }
  return [array_slice($lines, 0, 10), array_slice(array_values(array_unique($slugs)), 0, 10)];
}
function td2_remind_owner($actor, array $lines = [], array $slugs = []){
  [$lines, $slugs] = td2_winston_lines($actor);   // never the words the page posted
  $aid = td2_uid($actor); $today = date('Y-m-d');
  if (td2_prefs($aid)['remind'] === $today) return [false, 'You already reminded him today.'];
  $to = [];
  if (function_exists('users_all')) foreach ((array)users_all() as $u) if (($u['role'] ?? '') === 'owner' && !empty($u['active']) && filter_var((string)($u['email'] ?? ''), FILTER_VALIDATE_EMAIL)) $to[] = (string)$u['email'];
  if (!$to) return [false, 'There is no owner email to send to.'];
  $first = td2_first($actor['name'] ?? '') ?: 'The office';
  $lines = array_slice(array_values(array_filter(array_map(fn($l) => trim(mb_substr(td2_scrub((string)$l), 0, 160)), $lines), fn($l) => $l !== '')), 0, 10);
  if (!$lines) return [false, 'Nothing is waiting on him.'];
  $base = defined('PORTAL_BASE_URL') ? rtrim((string)PORTAL_BASE_URL, '/') : '';
  $list = '- ' . implode("\n- ", $lines);
  $plain = $first . " has these waiting on you:\n\n" . $list . "\n\nOpen Today: " . $base . '/today.php';
  $sent = false;
  foreach (array_unique($to) as $e){
    try { portal_notify($first . ' is waiting on you', $plain, ['to' => $e, 'heading' => 'WallabyPortal', 'sub' => 'Waiting on you', 'intro' => $first . ' has these waiting on you:', 'message' => $list, 'cta' => [$base . '/today.php', 'Open Today']]); $sent = true; } catch (\Throwable $x){}
  }
  if (!$sent) return [false, 'The email did not go. Try again later.'];
  td2_prefs_mutate($aid, function($c) use ($today){ $c['remind'] = $today; return $c; });
  $mayOpen = function_exists('jobs_index') ? (function_exists('user_job_slugs') ? user_job_slugs(jobs_index(), $actor) : jobs_index()) : [];
  foreach (array_slice(array_unique(array_map('strval', $slugs)), 0, 10) as $slug){
    if (!function_exists('job_update') || !function_exists('valid_slug') || !valid_slug($slug) || !in_array($slug, $mayOpen, true)) continue;
    job_update($slug, function(&$j) use ($first){ if (function_exists('log_activity')) log_activity($j, 'note', $first . ' sent a reminder from Today about this job.', $first); return true; });
  }
  return [true, 'Reminder sent.'];
}

// Logins: change a person's name (Joanna becomes Celine). The email stays; old Activity lines keep the name they were
// written with; open to-dos given to them show the new name.
function td2_user_rename($id, $name){
  $raw = (string)$name;
  if (preg_match('/[<>]/', $raw)) return 'A name cannot have < or > in it.';
  $name = trim(preg_replace('/\s+/u', ' ', mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', '', $raw), 0, 80)));
  $id = (string)$id;
  if ($name === '') return 'Give them a name.';
  if (!function_exists('user_by_id') || !function_exists('user_update') || !user_by_id($id)) return 'No such person.';
  user_update($id, function($f) use ($name){ $f['name'] = $name; return $f; });
  if (function_exists('wt_mutate') && function_exists('wt_file')){
    wt_mutate(wt_file(), function($list) use ($id, $name){ $ch = false; foreach ($list as &$t){ if ((string)($t['who'] ?? '') === $id && empty($t['done'])){ $t['who_name'] = $name; $ch = true; } } unset($t); return $ch ? $list : false; });
  }
  return '';
}

}
