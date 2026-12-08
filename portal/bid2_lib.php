<?php
// bid2_lib.php - Bid requests v3 (pack 3.0, 2026-10-07).
//
// What this adds on top of bid_lib.php (which still does storage, partners, leveling, award):
//   - plain words: the scope as short chunks, in English and Spanish, for subs who read on a phone
//   - pricing: one price for the whole job, item by item, or the sub's choice (the default)
//   - site visits: Winston sets times, a sub taps one, it disappears for the others
//   - the email: Winston writes it (fill-ins, "- " bullets, [button]); Spanish copy for Spanish partners
//   - the check before Send: drawings, visit, wording, reading level, paperwork, privacy, due date
//   - the charcoal and amber email, with a color on every cell so dark mode cannot wash it out
//   - the supplier move: 15 suppliers filed as trades become suppliers (run once by bid_install.php)
//
// Sub-facing text never carries the client's name, the address, dollar amounts, other subs or other
// vendors. bid2_privacy() looks for all of those before anything is sent.
//
// PHP 8.0 on the server: no enums, no readonly, no first-class callables, no array_is_list.

require_once __DIR__ . '/bid_lib.php';

const BID2_VERSION = '3.0';
const BID2_PRICING = ['either' => 'Their choice', 'lines' => 'Item by item only', 'one' => 'One price only'];
const BID2_STARTS = ['week' => 'This week', '2weeks' => 'In 2 weeks', 'month' => 'In a month', 'later' => 'Later'];
const BID2_STARTS_ES = ['week' => 'Esta semana', '2weeks' => 'En 2 semanas', 'month' => 'En un mes', 'later' => 'Más tarde'];
const BID2_TRADE_ES = [
  'concrete' => 'concreto', 'landscaping' => 'jardinería', 'roofing' => 'techos', 'excavation and site work' => 'excavación',
  'carpentry and framing' => 'carpintería', 'pool equipment and service' => 'piscinas', 'plumbing, electrical and hvac' => 'plomería y electricidad',
  'drywall, paint and finishes' => 'pintura y acabados', 'hauling and cranes' => 'acarreo y grúas', 'pavers / hardscape' => 'adoquines',
  'concrete / flatwork' => 'concreto', 'excavation / site work' => 'excavación', 'framing' => 'carpintería', 'drywall / paint' => 'pintura',
  'tile' => 'azulejo', 'fencing' => 'cercas', 'electrical' => 'electricidad', 'plumbing' => 'plomería', 'masonry' => 'albañilería',
];

// ------------------------------------------------------------------ small helpers

function bid2_e($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function bid2_lang($l){ return $l === 'es' ? 'es' : 'en'; }
function bid2_me($r){
  $n = trim((string)($r['created_by'] ?? ''));
  if ($n === '' || in_array(strtolower($n), ['owner', 'office', 'portal'], true)) $n = 'Winston';
  return preg_split('/\s+/', $n)[0];
}
function bid2_me_full($r){
  $n = trim((string)($r['created_by'] ?? ''));
  return ($n === '' || in_array(strtolower($n), ['owner', 'office', 'portal'], true)) ? 'Winston Farzan' : $n;
}
function bid2_brand($r){
  $job = load_job((string)($r['job'] ?? ''));
  $b = $job && function_exists('job_brand') ? job_brand($job) : null;
  return ['name' => (string)($b['name'] ?? 'Wallaby Homes'), 'phone' => BID2_OFFICE_PHONE[0], 'tel' => BID2_OFFICE_PHONE[1]];   // v3.2: subs always get the office line
}
const BID2_OFFICE_PHONE = ['629-231-1117', '+16292311117'];   // v3.2 (Oct 2026): every bid page and bid email shows the office number
function bid2_fill($s, array $vars){ return strtr((string)$s, $vars); }
function bid2_trade_es($r){
  $t = trim((string)($r['trade_es'] ?? ''));
  if ($t !== '') return $t;
  $k = strtolower(trim((string)($r['trade'] ?? '')));
  return BID2_TRADE_ES[$k] ?? (string)($r['trade'] ?? '');
}
function bid2_pricing($r){
  if (bid_is_price($r)) return 'lines';   // a supplier prices the items on the list
  $p = (string)($r['pricing'] ?? 'either');
  return isset(BID2_PRICING[$p]) ? $p : 'either';
}

/** Dates the way a sub reads them: "Mon Oct 12" or "lun 12 oct". */
function bid2_date($ts, $lang = 'en', $time = false){
  $ts = (int)$ts; if (!$ts) return '';
  $t = '';
  if ($time){
    $m = (int)date('i', $ts);
    $t = ', ' . date('g', $ts) . ($m ? ':' . date('i', $ts) : '') . ' ' . date('a', $ts);
  }
  if ($lang === 'es'){
    $d = ['dom', 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb'][(int)date('w', $ts)];
    $mo = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'][(int)date('n', $ts) - 1];
    return $d . ' ' . date('j', $ts) . ' ' . $mo . $t;
  }
  return date('D M j', $ts) . $t;
}
function bid2_due($r, $lang = 'en'){ return bid2_date(bid_due_ts($r), $lang); }
function bid2_until($r, $lang = 'en'){ $d = bid_due_ts($r); return $d ? bid2_date($d + BID_LINK_GRACE_DAYS * 86400, $lang) : ''; }
/** "due in 6 days", "due today", "2 days late". */
function bid2_countdown($r){
  $d = bid_due_ts($r); if (!$d) return ['', ''];
  $days = (int)floor((strtotime(date('Y-m-d', $d)) - strtotime(date('Y-m-d'))) / 86400);
  if ($days > 1) return ['due in ' . $days . ' days', $days <= 2 ? 'warn' : ''];
  if ($days === 1) return ['due tomorrow', 'warn'];
  if ($days === 0) return ['due today', 'bad'];
  return [(-$days) . ' day' . ($days === -1 ? '' : 's') . ' past due', 'bad'];
}

/** Units in plain words. */
function bid2_unit($u, $lang = 'en'){
  $k = strtolower(trim((string)$u)); $k = rtrim($k, '.');
  $map = [
    'sf' => ['sq ft', 'pies cuadrados'], 'sq ft' => ['sq ft', 'pies cuadrados'], 'sqft' => ['sq ft', 'pies cuadrados'], 'ft2' => ['sq ft', 'pies cuadrados'],
    'cy' => ['cubic yards', 'yardas cúbicas'], 'cu yd' => ['cubic yards', 'yardas cúbicas'], 'yd3' => ['cubic yards', 'yardas cúbicas'],
    'lf' => ['feet', 'pies'], 'ft' => ['feet', 'pies'], 'ea' => ['each', 'cada uno'], 'each' => ['each', 'cada uno'],
    'ton' => ['tons', 'toneladas'], 'tons' => ['tons', 'toneladas'], 'load' => ['loads', 'cargas'], 'trip' => ['trips', 'viajes'],
    'hr' => ['hours', 'horas'], 'hour' => ['hours', 'horas'], 'day' => ['days', 'días'], 'pallet' => ['pallets', 'tarimas'], 'bag' => ['bags', 'bolsas'],
  ];
  if (isset($map[$k])) return $map[$k][$lang === 'es' ? 1 : 0];
  return (string)$u;
}
/** Does this line ask the sub to measure it? (priced per unit, no quantity given) */
function bid2_line_measure($ln){ return ($ln['price_as'] ?? '') === 'unit' && bid_qty($ln['qty'] ?? '') === null; }
/** Show "586 sq ft" next to a line? Not for "1 ea" lump lines, which says nothing. */
function bid2_line_qty_label($ln, $lang = 'en'){
  $q = bid_qty($ln['qty'] ?? '');
  if ($q === null) return '';
  $u = trim((string)($ln['unit'] ?? ''));
  if (($ln['price_as'] ?? '') !== 'unit' && $q == 1 && in_array(strtolower($u), ['', 'ea', 'each'], true)) return '';
  $qs = rtrim(rtrim(number_format($q, 2, '.', ','), '0'), '.');
  return trim($qs . ' ' . bid2_unit($u, $lang));
}
function bid2_line_text($ln, $lang = 'en'){
  if ($lang === 'es' && trim((string)($ln['text_es'] ?? '')) !== '') return (string)$ln['text_es'];
  return (string)($ln['text'] ?? '');
}

// ------------------------------------------------------------------ plain words

/** Parse the plain-words box: "## Heading" (or a line ending in ":") starts a chunk, every other line is a bullet. */
function bid2_plain_parse($text){
  $out = []; $cur = null;
  foreach (preg_split('/\r\n|\r|\n/', (string)$text) as $l){
    $l = trim($l);
    if ($l === '') continue;
    $isHead = str_starts_with($l, '#') || (mb_strlen($l) <= 40 && str_ends_with($l, ':') && !preg_match('/^[-*•]/u', $l));
    if ($isHead){
      if ($cur) $out[] = $cur;
      $cur = ['h' => trim(rtrim(ltrim($l, '# '), ':')), 'items' => []];
      continue;
    }
    $l = trim(preg_replace('/^[-*•]\s*/u', '', $l));
    if ($l === '') continue;
    if (!$cur) $cur = ['h' => '', 'items' => []];
    $cur['items'][] = mb_substr($l, 0, 300);
  }
  if ($cur) $out[] = $cur;
  $out = array_values(array_filter($out, fn($c) => $c['items']));
  return array_slice($out, 0, 12);
}
function bid2_plain_text($chunks){
  $t = [];
  foreach ((array)$chunks as $c){
    if (($c['h'] ?? '') !== '') $t[] = '## ' . $c['h'];
    foreach (($c['items'] ?? []) as $i) $t[] = '- ' . $i;
    $t[] = '';
  }
  return rtrim(implode("\n", $t));
}
/** The scope as chunks for one language. Falls back to English, then to the scope paragraph split into sentences. */
function bid2_plain($r, $lang = 'en'){
  $p = $r['plain'][$lang] ?? null;
  if (is_array($p) && $p) return $p;
  if ($lang === 'es' && !empty($r['plain']['en'])) return $r['plain']['en'];
  $scope = trim((string)($r['scope'] ?? ''));
  if ($scope === '') return [];
  $out = [];
  foreach (preg_split('/(\r\n|\r|\n){2,}/', $scope) as $k => $para){
    $para = trim(preg_replace('/\s+/', ' ', $para)); if ($para === '') continue;
    $items = array_values(array_filter(array_map('trim', preg_split('/(?<=[.!?])\s+(?=[A-Z0-9(])/', $para))));
    $out[] = ['h' => $k === 0 ? 'The job' : '', 'items' => $items];
  }
  return $out;
}
function bid2_has_plain($r, $lang = 'en'){ return !empty($r['plain'][$lang]); }
function bid2_job_line($r, $lang = 'en'){
  $j = trim((string)($r['job_line'][$lang] ?? ''));
  if ($j === '' && $lang === 'es') $j = trim((string)($r['job_line']['en'] ?? ''));
  if ($j !== '') return $j;
  $p = bid2_plain($r, $lang);
  if ($p && !empty($p[0]['items'][0])) return rtrim($p[0]['items'][0], '.');
  return $lang === 'es' ? 'trabajo de ' . bid2_trade_es($r) : strtolower((string)($r['trade'] ?? '')) . ' work';
}

/** Reading level, Flesch-Kincaid grade. Good enough to say "hard to read". */
function bid2_syllables($w){
  $w = strtolower(preg_replace('/[^a-z]/i', '', $w));
  if ($w === '') return 0;
  if (strlen($w) <= 3) return 1;
  $w = preg_replace('/(?:[^laeiouy]es|[^laeiouytd]ed|[^laeiouy]e)$/', '', $w);   // silent endings; "-ted" and "-ded" still count
  $w = preg_replace('/^y/', '', $w);
  preg_match_all('/[aeiouy]{1,2}/', $w, $m);
  return max(1, count($m[0]));
}
function bid2_grade($text){
  $text = trim((string)$text);
  if ($text === '') return 0.0;
  $sent = array_values(array_filter(preg_split('/[.!?:]+(?=\s|$)|\n+/', $text), fn($s) => preg_match('/[a-z]/i', $s)));
  preg_match_all("/[A-Za-z][A-Za-z'-]*|\d[\d,.]*/", $text, $m);
  $words = $m[0]; $nw = count($words); $ns = max(1, count($sent));
  if (!$nw) return 0.0;
  $sy = 0; $letters = 0;
  foreach ($words as $w){ $sy += ctype_digit($w[0]) ? 1 : bid2_syllables($w); $letters += strlen(preg_replace('/[^A-Za-z0-9]/', '', $w)); }
  $fk = 0.39 * ($nw / $ns) + 11.8 * ($sy / $nw) - 15.59;                            // Flesch-Kincaid: sentence length and syllables
  $cli = 0.0588 * ($letters / $nw * 100) - 0.296 * ($ns / $nw * 100) - 15.8;          // Coleman-Liau: word length, no syllable guessing
  return round(max($fk, $cli), 1);   // the harder of the two, so trade jargon in short sentences still shows up
}
/** Every bit of text the sub reads, for the reading check and the privacy scan. [where => text] */
function bid2_sub_text($r, $withEmail = true){
  $o = [];
  if (bid2_has_plain($r, 'en')){ foreach ($r['plain']['en'] as $c) $o['Plain words: ' . ($c['h'] ?: 'scope')] = ($c['h'] ? $c['h'] . '. ' : '') . implode(' ', $c['items']); }
  else $o['Scope'] = (string)($r['scope'] ?? '');
  if (bid2_has_plain($r, 'es')){ foreach ($r['plain']['es'] as $c) $o['Spanish: ' . ($c['h'] ?: 'scope')] = ($c['h'] ? $c['h'] . '. ' : '') . implode(' ', $c['items']); }
  foreach (($r['lines'] ?? []) as $n => $ln){
    $o['Item ' . ($n + 1)] = (string)$ln['text'];
    if (trim((string)($ln['text_es'] ?? '')) !== '') $o['Item ' . ($n + 1) . ' (Spanish)'] = (string)$ln['text_es'];
  }
  if (trim((string)($r['walk'] ?? '')) !== '') $o['Site visit'] = (string)$r['walk'];
  foreach (['en', 'es'] as $l) if (trim((string)($r['job_line'][$l] ?? '')) !== '') $o['Email job line' . ($l === 'es' ? ' (Spanish)' : '')] = (string)$r['job_line'][$l];
  $o['Area'] = (string)($r['area'] ?? '');
  foreach (($r['files'] ?? []) as $f) $o['File name: ' . $f['label']] = (string)$f['label'];
  if ($withEmail){
    $e = $r['email'] ?? [];
    foreach (['subject' => 'Email subject', 'body' => 'Email text', 'body_es' => 'Spanish email text'] as $k => $lab) if (trim((string)($e[$k] ?? '')) !== '') $o[$lab] = (string)$e[$k];
  }
  return $o;
}

// ------------------------------------------------------------------ privacy

/** Words that would tell a sub who the client is or where they live. */
function bid2_private_words($job, $area = ''){
  $stop = ['and', 'the', 'mr', 'mrs', 'ms', 'dr', 'tennessee', 'tn', 'usa', 'united', 'states', 'of', 'america', 'place', 'pl', 'street', 'st', 'road', 'rd', 'drive', 'dr', 'lane', 'ln',
           'avenue', 'ave', 'boulevard', 'blvd', 'court', 'ct', 'way', 'pike', 'circle', 'cir', 'trail', 'trl', 'hwy', 'highway', 'north', 'south', 'east', 'west', 'n', 's', 'e', 'w',
           'nashville', 'job', 'pool', 'pools', 'homes', 'home', 'lead', 'web', 'test', 'bid', 'preview', 'delete', 'me', 'house', 'new', 'old', 'park', 'hill', 'hills', 'ridge', 'forest', 'acres', 'woods'];
  $areaW = array_map('strtolower', preg_split('/[^A-Za-z0-9]+/', (string)$area));
  $words = [];
  if (!$job) return [];
  $src = [(string)($job['client'] ?? ''), (string)($job['client_address'] ?? '')];
  if (function_exists('tc1_bid2_src')) $src = array_merge($src, tc1_bid2_src($job));   // TC1: Client 2's name too
  $nm = (string)($job['name'] ?? '');
  $src[] = $nm;
  foreach ($src as $s){
    foreach (preg_split('/[^\p{L}\p{N}\']+/u', $s) as $w){
      $w = trim($w, "'"); $lw = mb_strtolower($w);
      if ($w === '' || in_array($lw, $stop, true) || in_array($lw, $areaW, true)) continue;
      if (preg_match('/^\d+$/', $w)){ if (strlen($w) >= 3) $words[$lw] = $w; continue; }   // house numbers and the zip
      if (mb_strlen($w) >= 3) $words[$lw] = $w;
    }
  }
  foreach ((function_exists('tc1_on') && tc1_on() ? ['client_email', 'client2_email'] : ['client_email']) as $k){ /* TC1: Client 2's email too */ $e = trim((string)($job[$k] ?? '')); if ($e !== ''){ $words[strtolower($e)] = $e; $lp = strtolower(strtok($e, '@')); if (strlen($lp) >= 4) $words[$lp] = $lp; } }
  if (function_exists('mc1_on_job') && mc1_on_job($job)) foreach (mc1_bid_emails($job) as $e){ $e = trim((string)$e); if ($e !== ''){ $words[strtolower($e)] = $e; $lp = strtolower(strtok($e, '@')); if (strlen($lp) >= 4) $words[$lp] = $lp; } }   // MC1: every client's email
  return $words;
}
function bid2_digits($s){ return preg_replace('/\D/', '', (string)$s); }
/**
 * Look through everything a sub will read. Returns rows [where, what, why].
 * Why: client (name, address, email, phone), money (a dollar amount), vendor (another company's name).
 */
function bid2_privacy($r, $job = null){
  $job = $job ?: load_job((string)($r['job'] ?? ''));
  $hits = [];
  $texts = bid2_sub_text($r);
  $words = bid2_private_words($job, (string)($r['area'] ?? ''));
  $phone = $job ? bid2_digits($job['client_phone'] ?? '') : '';
  if (strlen($phone) > 10) $phone = substr($phone, -10);
  $vendors = [];
  foreach (partners_visible() as $P){
    $c = trim((string)($P['company'] ?? ''));
    if (mb_strlen($c) >= 6 && !preg_match('/^(test|fwf)\b/i', $c)) $vendors[] = $c;
  }
  foreach ($texts as $where => $t){
    if ($t === '') continue;
    foreach ($words as $lw => $w){
      $re = '/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/iu';
      if (preg_match($re, $t)) $hits[] = [$where, $w, 'client'];
    }
    if ($phone !== '' && strlen($phone) >= 7 && str_contains(bid2_digits($t), substr($phone, -7))) $hits[] = [$where, 'the client\'s phone number', 'client'];
    if ($job && function_exists('tc1_bid2_phone2') && ($tc1P = tc1_bid2_phone2($job)) !== '' && strlen($tc1P) >= 7 && str_contains(bid2_digits($t), substr($tc1P, -7))) $hits[] = [$where, 'the client\'s phone number', 'client'];   // TC1: Client 2's phone too
    if ($job && function_exists('mc1_on_job') && mc1_on_job($job)) foreach (mc1_bid_phones($job) as $mc1P) if (str_contains(bid2_digits($t), substr($mc1P, -7))){ $hits[] = [$where, 'the client\'s phone number', 'client']; break; }   // MC1: Client 3 and on
    if (preg_match('/\$\s?\d|\d\s?(dollars|usd)\b/i', $t, $m)) $hits[] = [$where, 'a dollar amount', 'money'];
    foreach ($vendors as $v){
      if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($v, '/') . '(?![\p{L}\p{N}])/iu', $t)) $hits[] = [$where, $v, 'vendor'];
    }
  }
  $seen = []; $out = [];
  foreach ($hits as $h){ $k = $h[0] . '|' . strtolower($h[1]); if (isset($seen[$k])) continue; $seen[$k] = true; $out[] = $h; }
  return $out;
}

// ------------------------------------------------------------------ recipients

/** What the office should call this recipient's state. A draft's recipients have not been sent anything. */
function bid2_rc_state($r, $rc){
  if (($r['status'] ?? '') === 'draft' || empty($rc['sent'])){
    if (($rc['status'] ?? '') === 'bid') return 'bid';   // the office entered a price before sending
    return 'draft';
  }
  $s = (string)($rc['status'] ?? 'sent');
  return in_array($s, ['sent', 'opened', 'bid', 'declined', 'late'], true) ? $s : 'sent';
}
const BID2_STATE = ['draft' => 'Not sent yet', 'sent' => 'Not opened', 'opened' => 'Opened', 'bid' => 'Price in', 'declined' => 'Not for them', 'late' => 'No reply'];
const BID2_STATE_CHIP = ['draft' => 'info', 'sent' => '', 'opened' => 'warn', 'bid' => 'ok', 'declined' => 'bad', 'late' => 'bad'];
function bid2_partner_lang($P){ return (is_array($P) && (($P['lang'] ?? '') === 'es')) ? 'es' : 'en'; }
function bid2_rc_lang($rc){ $P = load_partner((string)($rc['partner'] ?? '')); return bid2_partner_lang($P); }
/** Partners the office never sends bid requests to (its own company card). */
function bid2_no_bids($P){ return !empty($P['no_bids']); }

/** Progress for the list and the request page: counts per bucket. */
function bid2_progress($r){
  $p = ['priced' => 0, 'walk' => 0, 'opened' => 0, 'declined' => 0, 'waiting' => 0, 'draft' => 0, 'total' => 0];
  foreach (($r['recipients'] ?? []) as $rc){
    $s = bid2_rc_state($r, $rc); $p['total']++;
    if ($s === 'bid') $p['priced']++;
    elseif ($s === 'declined') $p['declined']++;
    elseif ($s === 'draft') $p['draft']++;
    elseif (!empty($rc['visit']['slot'])) $p['walk']++;
    elseif ($s === 'opened') $p['opened']++;
    else $p['waiting']++;
  }
  return $p;
}

// ------------------------------------------------------------------ site visit times

function bid2_slots($r){
  $s = array_values(array_filter((array)($r['walk_slots'] ?? []), fn($x) => is_array($x) && !empty($x['id']) && (int)($x['ts'] ?? 0) > 0));
  usort($s, fn($a, $b) => (int)$a['ts'] <=> (int)$b['ts']);
  return $s;
}
function bid2_slot_label($s, $lang = 'en'){ return bid2_date((int)$s['ts'], $lang, true); }
function bid2_slot_find($r, $id){ foreach (bid2_slots($r) as $s) if ($s['id'] === $id) return $s; return null; }
function bid2_slot_taken($s){ return (string)($s['by'] ?? '') !== ''; }
/** Slots a sub can still pick (future, free, or their own). */
function bid2_slots_open($r, $partnerId){
  $out = [];
  foreach (bid2_slots($r) as $s){
    $mine = (string)($s['by'] ?? '') === (string)$partnerId;
    $out[] = $s + ['mine' => $mine, 'free' => !bid2_slot_taken($s) && (int)$s['ts'] > time(), 'past' => (int)$s['ts'] <= time()];
  }
  return $out;
}
/** A sub taps a time. Returns [ok, message, slot]. Their earlier booking on this request is let go. */
function bid2_book(&$r, $i, $slotId){
  if (!bid_link_alive($r)) return [false, 'closed', null];
  $rc = $r['recipients'][$i] ?? null; if (!$rc) return [false, 'nobody', null];
  $pid = (string)$rc['partner'];
  $found = false; $slot = null;
  foreach ($r['walk_slots'] as $k => $s){
    if (($s['id'] ?? '') !== $slotId) continue;
    $found = true;
    if ((int)$s['ts'] <= time()) return [false, 'past', null];
    if (bid2_slot_taken($s) && (string)$s['by'] !== $pid) return [false, 'taken', null];
    $slot = $k;
  }
  if (!$found || $slot === null) return [false, 'gone', null];
  foreach ($r['walk_slots'] as $k => &$s){ if ((string)($s['by'] ?? '') === $pid) { $s['by'] = ''; $s['booked'] = 0; } }
  unset($s);
  $r['walk_slots'][$slot]['by'] = $pid;
  $r['walk_slots'][$slot]['booked'] = time();
  $r['recipients'][$i]['visit'] = ['slot' => $slotId, 'ts' => time(), 'kind' => 'booked'];
  bid_log($r, 'visit', $rc['name'] . ' booked a site visit: ' . bid2_slot_label($r['walk_slots'][$slot]), $rc['name']);
  return [true, 'booked', $r['walk_slots'][$slot]];
}
/** "I don't need a visit" or "None of these times work". */
function bid2_visit_other(&$r, $i, $kind){
  if (!bid_link_alive($r)) return false;
  $rc = $r['recipients'][$i] ?? null; if (!$rc) return false;
  $kind = $kind === 'other_time' ? 'other_time' : 'no_need';
  $pid = (string)$rc['partner'];
  foreach ($r['walk_slots'] ?? [] as $k => $s){ if ((string)($s['by'] ?? '') === $pid){ $r['walk_slots'][$k]['by'] = ''; $r['walk_slots'][$k]['booked'] = 0; } }
  $r['recipients'][$i]['visit'] = ['slot' => '', 'ts' => time(), 'kind' => $kind];
  bid_log($r, 'visit', $rc['name'] . ($kind === 'no_need' ? ' does not need a site visit' : ' needs another time for the site visit'), $rc['name']);
  return true;
}
/** Office side: keep the ticked slots, add the new date + time rows. Bookings stay with their slot. */
function bid2_slots_from_post($r, array $in){
  $keep = (array)($in['slot_keep'] ?? []);
  $out = [];
  foreach (bid2_slots($r) as $s){
    if (!in_array($s['id'], $keep, true) && !bid2_slot_taken($s)) continue;   // a booked slot cannot be dropped by accident
    $out[] = $s;
  }
  $dates = (array)($in['slot_date'] ?? []); $times = (array)($in['slot_time'] ?? []);
  foreach ($dates as $k => $d){
    $d = trim((string)$d); $t = trim((string)($times[$k] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) continue;
    if (!preg_match('/^\d{1,2}:\d{2}$/', $t)) $t = '09:00';
    $ts = strtotime($d . ' ' . $t);
    if (!$ts) continue;
    $dupe = false; foreach ($out as $s) if ((int)$s['ts'] === $ts) $dupe = true;
    if ($dupe) continue;
    $out[] = ['id' => 'w' . substr(bin2hex(random_bytes(3)), 0, 5), 'ts' => $ts, 'by' => '', 'booked' => 0];
    if (count($out) >= 16) break;
  }
  usort($out, fn($a, $b) => (int)$a['ts'] <=> (int)$b['ts']);
  return $out;
}

// ------------------------------------------------------------------ the office's extra fields

/** Apply the v3 fields from the edit form. Returns labels of what changed. */
function bid2_edit_apply(&$r, array $in){
  $chg = [];
  if (array_key_exists('plain_en', $in)){
    $p = bid2_plain_parse((string)$in['plain_en']);
    if (json_encode($p) !== json_encode($r['plain']['en'] ?? [])){ $r['plain']['en'] = $p; $chg[] = 'plain words'; }
  }
  if (array_key_exists('plain_es', $in)){
    $p = bid2_plain_parse((string)$in['plain_es']);
    if (json_encode($p) !== json_encode($r['plain']['es'] ?? [])){ $r['plain']['es'] = $p; $chg[] = 'Spanish words'; }
  }
  foreach (['en', 'es'] as $l){
    if (!array_key_exists('job_line_' . $l, $in)) continue;
    $v = trim(mb_substr((string)$in['job_line_' . $l], 0, 140));
    if ($v !== (string)($r['job_line'][$l] ?? '')){ $r['job_line'][$l] = $v; $chg[] = 'email job line'; }
  }
  if (array_key_exists('trade_es', $in)){
    $v = trim(mb_substr((string)$in['trade_es'], 0, 60));
    if ($v !== (string)($r['trade_es'] ?? '')){ $r['trade_es'] = $v; $chg[] = 'Spanish trade'; }
  }
  if (isset($in['pricing']) && isset(BID2_PRICING[$in['pricing']]) && bid2_pricing($r) !== $in['pricing'] && !bid_is_price($r)){ $r['pricing'] = $in['pricing']; $chg[] = 'pricing'; }
  if (!empty($in['slots_form'])){
    $s = bid2_slots_from_post($r, $in);
    $key = fn($x) => array_map(fn($y) => $y['id'] . '@' . $y['ts'], $x);
    if ($key($s) !== $key(bid2_slots($r))){ $r['walk_slots'] = $s; $chg[] = 'visit times'; }
  }
  return array_values(array_unique($chg));
}

// ------------------------------------------------------------------ the email Winston writes

const BID2_STD_EN = "Hi {first_name},\n\nWe need a price for a {trade} job.\n\n- Job: {job}\n- Where: a home in {town}\n- Price due: {due}\n- Site visit: {walk}\n\n[button]\n\nYou can send one price for the whole job. Or you can price each item. Your choice.\n\nNot for you? Tap \"Not for me\". That helps us too.\n\nThanks,\n{me}\n{brand}";
const BID2_STD_ES = "Hola {first_name},\n\nNecesitamos un precio para un trabajo de {trade_es}.\n\n- Trabajo: {job_es}\n- Lugar: una casa en {town}\n- Precio para: {due_es}\n- Visita: {walk_es}\n\n[button]\n\nPuede mandar un solo precio por todo el trabajo. O puede poner precio a cada parte. Usted decide.\n\n¿No le interesa? Toque \"No es para mí\". Eso también nos ayuda.\n\nGracias,\n{me}\n{brand}";
const BID2_STD_SUBJ = 'Price needed: {trade} job, {town}, due {due}';
const BID2_STD_SUBJ_ES = 'Precio: trabajo de {trade_es}, {town}, para {due_es}';
const BID2_ES_LINE = '¿Habla español? Toque "Español" en la página.';
const BID2_FILLINS = ['{first_name}' => 'their first name', '{trade}' => 'the trade', '{town}' => 'the town', '{due}' => 'due date', '{walk}' => 'site visit', '{job}' => 'the job in one line', '{me}' => 'your name', '{brand}' => 'the company', '[button]' => 'the button'];

function bid2_std_file(){ return DATA_DIR . '/bid_email_std.json'; }
function bid2_std(){
  $d = ['subject' => BID2_STD_SUBJ, 'body' => BID2_STD_EN, 'subject_es' => BID2_STD_SUBJ_ES, 'body_es' => BID2_STD_ES, 'es_line' => true];
  $f = bid2_std_file();
  if (is_file($f)){ $j = json_decode((string)file_get_contents($f), true); if (is_array($j)) foreach ($d as $k => $v) if (isset($j[$k]) && (is_bool($v) ? true : trim((string)$j[$k]) !== '')) $d[$k] = is_bool($v) ? !empty($j[$k]) : (string)$j[$k]; }
  return $d;
}
function bid2_std_save(array $e){
  $d = bid2_std();
  foreach (['subject', 'body', 'subject_es', 'body_es'] as $k) if (isset($e[$k]) && trim((string)$e[$k]) !== '') $d[$k] = (string)$e[$k];
  if (isset($e['es_line'])) $d['es_line'] = !empty($e['es_line']);
  $d['updated'] = time();
  return file_put_contents(bid2_std_file(), json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX) !== false;
}
/** The request's email: its own text if Winston edited it, else the standard wording. */
function bid2_email($r){
  $std = bid2_std(); $e = (array)($r['email'] ?? []);
  $o = [];
  foreach (['subject', 'body', 'subject_es', 'body_es'] as $k) $o[$k] = trim((string)($e[$k] ?? '')) !== '' ? (string)$e[$k] : $std[$k];
  $o['es_line'] = array_key_exists('es_line', $e) ? !empty($e['es_line']) : $std['es_line'];
  $o['edited'] = trim((string)($e['body'] ?? '')) !== '';
  return $o;
}
function bid2_email_from_post(&$r, array $in){
  $e = (array)($r['email'] ?? []);
  foreach (['subject' => 160, 'body' => 4000, 'subject_es' => 160, 'body_es' => 4000] as $k => $max) if (array_key_exists($k, $in)) $e[$k] = mb_substr(str_replace("\r\n", "\n", (string)$in[$k]), 0, $max);
  $e['es_line'] = !empty($in['es_line']);
  $r['email'] = $e;
}
function bid2_vars($r, $rc, $lang = 'en'){
  $b = bid2_brand($r);
  $first = 'there';
  if ($rc){ $P = load_partner((string)($rc['partner'] ?? '')); if ($P) $first = bid_partner_first($P); }
  if ($lang === 'es' && $first === 'there') $first = '';
  $slots = bid2_slots($r);
  $walk = $slots ? 'pick a time on the page' : (trim((string)($r['walk'] ?? '')) !== '' ? (string)$r['walk'] : 'call me if you want to see it');
  $walkEs = $slots ? 'escoja una hora en la página' : (trim((string)($r['walk'] ?? '')) !== '' ? (string)$r['walk'] : 'llámeme si quiere verlo');
  return [
    '{first_name}' => $first, '{trade}' => strtolower((string)($r['trade'] ?? '')), '{trade_es}' => bid2_trade_es($r), '{town}' => (string)($r['area'] ?? ''),
    '{due}' => bid2_due($r, 'en'), '{due_es}' => bid2_due($r, 'es'), '{walk}' => $walk, '{walk_es}' => $walkEs,
    '{job}' => bid2_job_line($r, 'en'), '{job_es}' => bid2_job_line($r, 'es'), '{me}' => bid2_me_full($r), '{brand}' => $b['name'], '{phone}' => $b['phone'],
  ];
}
/** Text with fill-ins to [plain, html]. Blank lines split paragraphs, "- " lines become bullets, [button] places the button. */
function bid2_render_body($text, array $vars, $cta){
  $text = str_replace(["\r\n", "\r"], "\n", (string)$text);
  $text = strtr($text, $vars);
  $text = preg_replace('/^(Hi|Hola) ,/m', '$1,', $text);
  $blocks = preg_split('/\n\s*\n/', trim($text));
  $html = ''; $plain = []; $placed = false;
  $p = 'margin:0 0 14px;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.55;color:#22252a';
  foreach ($blocks as $b){
    $b = trim($b); if ($b === '') continue;
    if ($b === '[button]'){ $html .= bid2_mail_button($cta); $plain[] = $cta[1] . ': ' . $cta[0]; $placed = true; continue; }
    $ls = array_map('trim', explode("\n", $b));
    $bul = array_values(array_filter($ls, fn($l) => preg_match('/^[-*•]\s+/u', $l)));
    if ($bul && count($bul) === count($ls)){
      $html .= '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 14px">';
      foreach ($ls as $l){
        $l = preg_replace('/^[-*•]\s+/u', '', $l);
        $html .= '<tr><td valign="top" bgcolor="#ffffff" style="padding:2px 10px 2px 2px;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.5;color:#c8a15a;background:#ffffff">&#9679;</td><td bgcolor="#ffffff" style="padding:2px 0;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.5;color:#22252a;background:#ffffff">' . bid2_e($l) . '</td></tr>';
      }
      $html .= '</table>';
      $plain[] = implode("\n", array_map(fn($l) => '- ' . preg_replace('/^[-*•]\s+/u', '', $l), $ls));
      continue;
    }
    $html .= '<p style="' . $p . '">' . implode('<br>', array_map('bid2_e', $ls)) . '</p>';
    $plain[] = implode("\n", $ls);
  }
  if (!$placed){ $html .= bid2_mail_button($cta); $plain[] = $cta[1] . ': ' . $cta[0]; }
  return [implode("\n\n", $plain) . "\n", $html];
}
function bid2_mail_button($cta){
  return '<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:6px 0 18px"><tr><td align="center" bgcolor="#141414" style="background:#141414;border-radius:8px;border-bottom:3px solid #c8a15a">'
    . '<a href="' . bid2_e($cta[0]) . '" style="display:block;padding:15px 18px;font-family:Arial,Helvetica,sans-serif;font-size:17px;font-weight:700;color:#ffffff;text-decoration:none;background:#141414;border-radius:8px">' . bid2_e($cta[1]) . '</a></td></tr></table>';
}
/** The email one partner gets. Same shape as bid_request_email(): [subject, plain, htmlInner, cta, lang]. */
function bid2_request_email($r, $rc, $raw, $lang = null){
  $lang = $lang ?? bid2_rc_lang($rc);
  $e = bid2_email($r);
  if ($lang === 'es' && trim((string)$e['body_es']) === '') $lang = 'en';
  $vars = bid2_vars($r, $rc, $lang);
  $cta = [bid_link($raw) . ($lang === 'es' ? '&lang=es' : ''), $lang === 'es' ? 'Ver el trabajo y dar mi precio' : (bid_is_price($r) ? 'See the items and send my price' : 'See the job and send my price')];
  $subject = strtr($lang === 'es' ? $e['subject_es'] : $e['subject'], $vars);
  [$plain, $html] = bid2_render_body($lang === 'es' ? $e['body_es'] : $e['body'], $vars, $cta);
  if ($lang === 'en' && $e['es_line'] && trim((string)$e['body_es']) !== ''){
    $html .= '<p style="margin:0 0 6px;font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.5;color:#6b6f64;background:#f4f1ec;border-left:4px solid #c8a15a;padding:8px 10px">' . bid2_e(BID2_ES_LINE) . '</p>';
    $plain .= "\n" . BID2_ES_LINE . "\n";
  }
  return [$subject, $plain, $html, $cta, $lang];
}

// ------------------------------------------------------------------ the charcoal and amber email

/** Full HTML for a partner email. A color on every cell, so dark mode cannot wash it to pale blue. */
function bid2_mail_html($brand, $sub, $inner, $foot = ''){
  return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
    . '<meta name="color-scheme" content="light only"><meta name="supported-color-schemes" content="light only">'
    . '<style>:root{color-scheme:light only;supported-color-schemes:light only}</style></head>'
    . '<body bgcolor="#f2efe9" style="margin:0;padding:0;background:#f2efe9">'
    . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#f2efe9" style="background:#f2efe9"><tr><td align="center" bgcolor="#f2efe9" style="padding:20px 10px;background:#f2efe9">'
    . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" bgcolor="#ffffff" style="max-width:600px;width:100%;background:#ffffff;border-radius:6px">'
    . '<tr><td bgcolor="#141414" style="background:#141414;border-top:5px solid #c8a15a;padding:18px 22px;border-radius:6px 6px 0 0">'
    . '<div style="font-family:Arial,Helvetica,sans-serif;font-size:12px;font-weight:700;letter-spacing:2px;color:#ffffff;text-transform:uppercase">' . bid2_e($brand) . '</div>'
    . ($sub !== '' ? '<div style="font-family:Arial,Helvetica,sans-serif;font-size:20px;font-weight:700;color:#c8a15a;margin-top:4px;line-height:1.3">' . bid2_e($sub) . '</div>' : '')
    . '</td></tr>'
    . '<tr><td bgcolor="#ffffff" style="background:#ffffff;padding:20px 22px 8px;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.55;color:#22252a">' . $inner . '</td></tr>'
    . ($foot !== '' ? '<tr><td bgcolor="#ffffff" style="background:#ffffff;padding:0 22px 18px"><div style="border-top:1px solid #e3e0da;padding-top:10px;font-family:Arial,Helvetica,sans-serif;font-size:13px;line-height:1.5;color:#6b7683">' . $foot . '</div></td></tr>' : '')
    . '</table></td></tr></table></body></html>';
}
/** All partner email goes through here (bid_mail hands over to it). Same capture hook for test rigs. */
function bid2_mail($to, $subject, $htmlInner, $plain, $o = []){
  if (function_exists('partner_email_bid_blocked') && partner_email_bid_blocked($to)){ $GLOBALS['BID_MAIL_BLOCKED'][] = ['to' => $to, 'subject' => $subject]; return false; }   // v1.7: never email an Unapproved partner
  if (defined('BID_MAIL_CAPTURE') && BID_MAIL_CAPTURE){
    $GLOBALS['BID_MAIL_LOG'][] = ['to' => $to, 'subject' => $subject, 'plain' => $plain, 'html' => $htmlInner, 'o' => $o];
    if (defined('BID_MAIL_DUMP') && BID_MAIL_DUMP !== '') @file_put_contents(BID_MAIL_DUMP, json_encode(['to' => $to, 'subject' => $subject, 'plain' => $plain, 'html' => $htmlInner]) . "\n", FILE_APPEND);
    return true;
  }
  $brand = (string)($o['brand'] ?? 'Wallaby Homes');
  $from = function_exists('portal_from_office') ? portal_from_office() : 'info@wallabyhomes.com';
  $replyto = (string)($o['replyto'] ?? $from);
  $inner = $htmlInner;
  if (!empty($o['cta']) && empty($o['cta_placed'])) $inner .= bid2_mail_button($o['cta']);
  $foot = (string)($o['foot'] ?? '');
  if ($foot === '' && ($o['note'] ?? '') !== '') $foot = bid2_e($o['note']);
  $html = bid2_mail_html($brand, (string)($o['sub'] ?? ''), $inner, $foot);
  if (!empty($o['cta']) && empty($o['cta_placed']) && !str_contains($plain, (string)$o['cta'][0])) $plain .= "\n" . $o['cta'][1] . ': ' . $o['cta'][0] . "\n";
  $bAlt = 'alt-' . bin2hex(random_bytes(8));
  $body = "--$bAlt\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n" . $plain . "\r\n\r\n"
        . "--$bAlt\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n" . $html . "\r\n\r\n--$bAlt--\r\n";
  $hdrs = "From: " . $brand . " <" . $from . ">\r\n"
    . "Reply-To: " . $replyto . "\r\n"
    . "MIME-Version: 1.0\r\n"
    . "Content-Type: multipart/alternative; boundary=\"" . $bAlt . "\"\r\n"
    . "Message-ID: <" . bin2hex(random_bytes(12)) . "@wallabyhomes.com>\r\n"
    . "Date: " . date('r') . "\r\n"
    . "X-Mailer: WallabyPortal";
  $subjectEnc = preg_match('/[^\x20-\x7E]/', $subject) ? '=?UTF-8?B?' . base64_encode($subject) . '?=' : $subject;
  if (defined('PORTAL_SMTP_HOST') && defined('PORTAL_SMTP_PASS') && PORTAL_SMTP_HOST !== '' && PORTAL_SMTP_PASS !== '' && function_exists('portal_smtp_send')){
    return portal_smtp_send($to, $subjectEnc, $body, $hdrs, $from);
  }
  return @mail($to, $subjectEnc, $body, $hdrs, '-f' . $from);
}
/** Send the request to every recipient who has a fresh token. Like bid_send(), with the edited email and the partner's language. */
function bid2_send(&$r, array $raw){
  $sent = 0;
  $b = bid2_brand($r);
  foreach ($r['recipients'] as $i => &$rc){
    if (!isset($raw[$i]) || !empty($rc['sent'])) continue;
    if (function_exists('partner_bid_blocked') && partner_bid_blocked($rc['partner'] ?? '')) continue;   // v1.7: an Unapproved partner is never sent the request
    [$subject, $plain, $html, $cta, $lang] = bid2_request_email($r, $rc, $raw[$i]);
    $foot = $lang === 'es'
      ? 'Solo ' . bid2_e($b['name']) . ' ve su precio. ¿Preguntas? Llame a ' . bid2_e(bid2_me($r)) . ($b['phone'] !== '' ? ' al ' . bid2_e($b['phone']) : '') . ' o conteste este correo.'
      : 'Only ' . bid2_e($b['name']) . ' sees your price. Questions? Call ' . bid2_e(bid2_me($r)) . ($b['phone'] !== '' ? ' at ' . bid2_e($b['phone']) : '') . ' or reply to this email.';
    $ok = bid2_mail($rc['email'], $subject, $html, $plain, ['brand' => $b['name'], 'sub' => $lang === 'es' ? 'Precio para un trabajo' : 'Price needed', 'cta' => $cta, 'cta_placed' => true, 'foot' => $foot]);
    $rc['sent'] = time();
    $rc['send_ok'] = (bool)$ok;
    $rc['lang'] = $lang;
    if (($rc['status'] ?? '') !== 'bid') $rc['status'] = 'sent';
    $sent++;
  }
  unset($rc);
  $r['status'] = 'open';
  bid_log($r, 'sent', 'Sent to ' . $sent . ' partner' . ($sent === 1 ? '' : 's') . ' for ' . $r['trade'] . ', due ' . bid2_due($r));
  return $sent;
}
/** Plain reminder text. */
function bid2_nudge_plain($r, $first, $who, $brand, $link, $lang = 'en'){
  if ($lang === 'es') return "Hola $first,\n\nUn recordatorio: necesitamos su precio para el trabajo de " . bid2_trade_es($r) . " en " . $r['area'] . " para el " . bid2_due($r, 'es') . ".\n\nPuede mandar un solo precio. Toma un minuto.\n\n¿No le interesa? Toque \"No es para mí\" en la página.\n\nGracias,\n$who\n$brand\n\n" . $link . "\n";
  return "Hi $first,\n\nA quick reminder: we need your price for the " . strtolower($r['trade']) . " job in " . $r['area'] . " by " . bid2_due($r) . ".\n\nOne price for the whole job is fine. It takes a minute.\n\nNot for you? Tap \"Not for me\" on the page.\n\nThanks,\n$who\n$brand\n\n" . $link . "\n";
}

// ------------------------------------------------------------------ the sub's price

/**
 * A price from the new form. $post: mode (one|lines), total, lines[<id>][status|price|qty|yes], start, exclusions.
 * One price: every line counts as included. Item by item: the total is added up here, never typed.
 * Returns [ok, message key].
 */
function bid2_submit(&$r, $i, array $post, array $files = [], $ip = ''){
  if (!bid_link_alive($r)) return [false, 'closed'];
  $rc = &$r['recipients'][$i];
  if (($rc['status'] ?? '') === 'declined'){ unset($rc); return [false, 'declined']; }
  $pricing = bid2_pricing($r);
  $mode = (($post['mode'] ?? '') === 'lines') ? 'lines' : 'one';
  if ($pricing === 'one') $mode = 'one';
  if ($pricing === 'lines') $mode = 'lines';
  $lang = bid2_lang((string)($post['lang'] ?? 'en'));
  $bid = ['mode' => $mode, 'lang' => $lang, 'lines' => [], 'materials' => null, 'labour' => null, 'equipment' => null, 'total' => null, 'start' => '', 'start_key' => '', 'valid_until' => '',
          'exclusions' => '', 'attachments' => [], 'submitted' => time(), 'ip' => substr((string)$ip, 0, 45), 'revision' => 1 + count($rc['history'] ?? [])];
  $sum = 0.0; $opt = 0.0; $priced = 0;
  foreach ($r['lines'] as $ln){
    $id = $ln['id'];
    if ($mode === 'one'){
      $bid['lines'][$id] = ['status' => 'in', 'price' => null, 'amount' => null, 'yes' => ($ln['price_as'] === 'yesno' ? true : null), 'note' => '', 'qty' => null];
      continue;
    }
    $in = (array)($post['lines'][$id] ?? []);
    $st = (string)($in['status'] ?? 'in'); if (!isset(BID_LINE_STATUS[$st])) $st = 'in';
    $price = bid_money($in['price'] ?? '');
    $yes = null; $qty = null; $amount = null;
    if ($ln['price_as'] === 'yesno'){
      $st = 'in';
      $yes = (($in['yes'] ?? 'yes') !== 'no');
      $amount = $price;
    } elseif ($st === 'in'){
      if ($ln['price_as'] === 'unit'){
        $q = bid_qty($ln['qty']);
        if ($q === null){ $q = bid_qty($in['qty'] ?? ''); $qty = $q; }
        $amount = ($price !== null && $q !== null) ? round($price * $q, 2) : null;
      } else $amount = $price;
    } else $price = null;
    if ($amount !== null){
      if ($ln['optional']) $opt += $amount; else $sum += $amount;
      $priced++;
    }
    $bid['lines'][$id] = ['status' => $st, 'price' => $price, 'amount' => $amount, 'yes' => $yes, 'note' => trim(mb_substr((string)($in['note'] ?? ''), 0, 300)), 'qty' => $qty];
  }
  if ($mode === 'one'){
    $bid['total'] = bid_money($post['total'] ?? '');
    if ($bid['total'] === null || $bid['total'] <= 0){ unset($rc); return [false, 'need_price']; }
  } else {
    $bid['total'] = round($sum, 2);
    if ($bid['total'] <= 0){ unset($rc); return [false, 'need_line']; }
  }
  $bid['lines_sum'] = round($sum, 2);
  $bid['optional_sum'] = round($opt, 2);
  $sk = (string)($post['start'] ?? '');
  if (isset(BID2_STARTS[$sk])){ $bid['start'] = BID2_STARTS[$sk]; $bid['start_key'] = $sk; }
  $bid['exclusions'] = trim(mb_substr((string)($post['exclusions'] ?? ''), 0, 2000));
  // earlier files stay with the price, new ones are added (a sub who changes the number keeps their quote photo)
  $bid['attachments'] = array_values((array)($rc['bid']['attachments'] ?? []));
  if ($files){
    $dir = bid_private_dir($r['id'], $rc['partner']);
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $allowed = ['pdf', 'jpg', 'jpeg', 'png', 'heic', 'heif', 'webp', 'xlsx', 'docx'];
    $n = is_array($files['name'] ?? null) ? count($files['name']) : 0;
    for ($k = 0; $k < $n && count($bid['attachments']) < 8; $k++){
      if (($files['error'][$k] ?? 1) !== UPLOAD_ERR_OK) continue;
      if (($files['size'][$k] ?? 0) > 20 * 1048576) continue;
      $orig = (string)$files['name'][$k];
      $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
      if (!in_array($ext, $allowed, true)) continue;
      $base = preg_replace('/[^A-Za-z0-9._-]+/', '-', pathinfo($orig, PATHINFO_FILENAME));
      $name = 'r' . $bid['revision'] . '-' . substr(bin2hex(random_bytes(3)), 0, 5) . '-' . substr($base, 0, 60) . '.' . $ext;
      $ok = is_uploaded_file($files['tmp_name'][$k]) ? move_uploaded_file($files['tmp_name'][$k], $dir . '/' . $name) : @copy($files['tmp_name'][$k], $dir . '/' . $name);
      if ($ok){ @chmod($dir . '/' . $name, 0600); $bid['attachments'][] = ['file' => $name, 'label' => mb_substr($orig, 0, 120), 'size' => (int)filesize($dir . '/' . $name)]; }
    }
  }
  if (!empty($rc['bid'])) $rc['history'][] = $rc['bid'];
  $rc['bid'] = $bid;
  $rc['status'] = 'bid';
  $rc['replied'] = time();
  $name = $rc['name'];
  unset($rc);
  bid_log($r, 'bid', $name . ' sent a price of ' . bid_fmt0($bid['total']) . ($mode === 'one' ? ' (one price)' : ' (item by item)'), $name);
  return [true, 'ok'];
}

// ------------------------------------------------------------------ the check before Send

/**
 * Everything to look at before a draft goes out. Rows: ['lvl' => ok|warn|bad, 't' => title, 'd' => detail, 'fix' => [label, href], 'names' => []].
 * A "bad" row stops the Send button.
 */
function bid2_check($r, $self = 'bids.php'){
  $job = load_job((string)($r['job'] ?? ''));
  $rows = [];
  $id = rawurlencode((string)$r['id']);
  $edit = $self . '?id=' . $id . '&edit=1';
  $price = bid_is_price($r);
  // who it goes to
  $n = count($r['recipients'] ?? []); $wrong = []; $self_ = []; $noCoi = []; $notOk = []; $noMail = [];
  foreach (($r['recipients'] ?? []) as $rc){
    $P = load_partner((string)$rc['partner']);
    if (!$P){ $noMail[] = $rc['name']; continue; }
    $k = function_exists('dir_kind') ? dir_kind($P) : 'trade';
    if (!$price && $k !== 'trade') $wrong[] = $rc['name'];
    if ($price && $k !== 'supplier') $wrong[] = $rc['name'];
    if (bid2_no_bids($P)) $self_[] = $rc['name'];
    if (!filter_var($rc['email'] ?? '', FILTER_VALIDATE_EMAIL)) $noMail[] = $rc['name'];
    if (!$price && !bid_partner_coi_ok($P)) $noCoi[] = $rc['name'];
    if (!in_array($P['stage'] ?? 'applied', ['approved', 'active'], true)) $notOk[] = $rc['name'];
  }
  if (!$n) $rows[] = ['lvl' => 'bad', 't' => 'Nobody to send to', 'd' => 'Add at least one ' . ($price ? 'supplier' : 'sub') . '.', 'fix' => ['Add people', $edit . '#people']];
  else $rows[] = ['lvl' => 'ok', 't' => 'Goes to ' . $n . ' ' . ($price ? 'supplier' : 'sub') . ($n === 1 ? '' : 's'), 'd' => 'Each one gets their own email and private link. Nobody sees the others.', 'names' => array_column($r['recipients'], 'name')];
  if ($wrong) $rows[] = ['lvl' => 'bad', 't' => count($wrong) . ' ' . ($price ? 'not filed as suppliers' : 'suppliers on a job for subs'), 'd' => 'Take them off: ' . implode(', ', $wrong) . '.', 'fix' => ['Fix the list', $edit . '#people']];
  if ($self_) $rows[] = ['lvl' => 'bad', 't' => 'Your own company is on the list', 'd' => implode(', ', $self_) . '. Take it off.', 'fix' => ['Fix the list', $edit . '#people']];
  if ($noMail) $rows[] = ['lvl' => 'bad', 't' => 'No email address', 'd' => implode(', ', $noMail) . '.', 'fix' => ['Fix the list', $edit . '#people']];
  if ($notOk || $noCoi){
    $d = [];
    if ($notOk) $d[] = count($notOk) . ' not approved yet: ' . implode(', ', $notOk) . '.';
    if ($noCoi) $d[] = count($noCoi) . ' with no insurance on file' . (count($noCoi) === $n ? ' (all of them)' : ': ' . implode(', ', $noCoi)) . '.';
    $rows[] = ['lvl' => 'warn', 't' => 'Paperwork', 'd' => implode(' ', $d) . ' You can still send. Get it before you award.'];
  }
  // drawings
  $nf = count($r['files'] ?? []);
  $mentions = preg_match('/\b(sheet|plan|plans|drawing|drawings|photo|photos|pictures?|BID-\d)\b/i', (string)($r['scope'] ?? '') . ' ' . implode(' ', array_column($r['lines'] ?? [], 'text')));
  if (!$nf) $rows[] = ['lvl' => 'warn', 't' => 'No drawings or photos', 'd' => $mentions ? 'The scope talks about plans or photos, but none are attached. Upload them to the job, then tick them here.' : 'Subs price better with a plan or a photo.', 'fix' => ['Attach files', $edit . '#files']];
  else $rows[] = ['lvl' => 'ok', 't' => $nf . ' file' . ($nf === 1 ? '' : 's') . ' attached', 'd' => implode(', ', array_column($r['files'], 'label')) . '. Subs open them from their link until ' . bid2_until($r) . '.'];
  // site visit
  if (!$price){
    $slots = bid2_slots($r);
    $future = array_filter($slots, fn($s) => (int)$s['ts'] > time());
    $walk = (string)($r['walk'] ?? '');
    if (preg_match('/\breply\b/i', $walk . ' ' . (string)($r['scope'] ?? ''))) $rows[] = ['lvl' => 'warn', 't' => 'Says "reply" to book', 'd' => 'Subs book a visit on the page now. Take "reply to book" out and set visit times.', 'fix' => ['Set visit times', $edit . '#visit']];
    if ($slots && !$future) $rows[] = ['lvl' => 'warn', 't' => 'Visit times are all in the past', 'd' => 'Add new times or take them off.', 'fix' => ['Set visit times', $edit . '#visit']];
    elseif ($future) $rows[] = ['lvl' => 'ok', 't' => count($future) . ' visit time' . (count($future) === 1 ? '' : 's'), 'd' => implode(', ', array_map(fn($s) => bid2_slot_label($s), array_slice(array_values($future), 0, 4))) . (count($future) > 4 ? ', and more' : '') . '. A time disappears for the others once a sub taps it.'];
    elseif ($walk === '') $rows[] = ['lvl' => 'ok', 't' => 'No site visit', 'd' => 'Subs price from the page. Add visit times if they need to see it.', 'fix' => ['Set visit times', $edit . '#visit']];
  }
  // wording and reading level
  $txt = bid2_has_plain($r, 'en') ? implode(' ', array_map(fn($c) => implode(' ', $c['items']), $r['plain']['en'])) : (string)($r['scope'] ?? '');
  $g = bid2_grade($txt);
  $gl = bid2_grade(implode('. ', array_column($r['lines'] ?? [], 'text')));
  if (!bid2_has_plain($r, 'en') && trim((string)($r['scope'] ?? '')) !== '') $rows[] = ['lvl' => $g > 6 ? 'warn' : 'ok', 't' => $g > 6 ? 'Hard to read' : 'Easy to read', 'd' => 'The scope reads at grade ' . max(1, (int)round($g)) . '. Aim for grade 6 or lower: short sentences, everyday words.' . ($g > 6 ? ' Write it as short bullet points.' : ''), 'fix' => ['Write it in plain words', $edit . '#plain']];
  elseif (bid2_has_plain($r, 'en')) $rows[] = ['lvl' => $g > 6 ? 'warn' : 'ok', 't' => $g > 6 ? 'Still hard to read' : 'Plain words', 'd' => 'Reads at grade ' . max(1, (int)round($g)) . '.' . ($g > 6 ? ' Shorter sentences help.' : ''), 'fix' => ['Edit the words', $edit . '#plain']];
  if ($r['lines'] && $gl > 7) $rows[] = ['lvl' => 'warn', 't' => 'The items are hard to read', 'd' => 'Item text reads at grade ' . (int)round($gl) . '. Subs who price item by item read these.', 'fix' => ['Edit the items', $edit . '#items']];
  $es = []; foreach (($r['recipients'] ?? []) as $rc){ if (bid2_rc_lang($rc) === 'es') $es[] = $rc['name']; }
  if ($es && !bid2_has_plain($r, 'es')) $rows[] = ['lvl' => 'warn', 't' => 'No Spanish words yet', 'd' => count($es) . ' read Spanish: ' . implode(', ', $es) . '. They see English until you add it.', 'fix' => ['Add Spanish', $edit . '#plain']];
  // items
  $meas = array_values(array_filter($r['lines'] ?? [], 'bid2_line_measure'));
  if (!$r['lines'] && bid2_pricing($r) !== 'one') $rows[] = ['lvl' => 'bad', 't' => 'No items', 'd' => 'Add at least one item, or ask for one price only.', 'fix' => ['Add items', $edit . '#items']];
  elseif ($meas) $rows[] = ['lvl' => 'warn', 't' => count($meas) . ' item' . (count($meas) === 1 ? '' : 's') . ' with no amount', 'd' => 'Subs measure these and give a rate. Item ' . implode(', ', array_map(fn($ln) => (string)(array_search($ln, $r['lines'], true) + 1), $meas)) . '.', 'fix' => ['Add amounts', $edit . '#items']];
  // due date
  $d = bid_due_ts($r);
  $days = $d ? (int)floor((strtotime(date('Y-m-d', $d)) - strtotime(date('Y-m-d'))) / 86400) : -1;
  if ($days < 0) $rows[] = ['lvl' => 'bad', 't' => 'Due date has passed', 'd' => 'Pick a new due date.', 'fix' => ['Change it', $edit . '#basics']];
  elseif ($days < 3) $rows[] = ['lvl' => 'warn', 't' => 'Due ' . bid2_due($r) . ', ' . ($days === 0 ? 'today' : ($days === 1 ? 'tomorrow' : 'in ' . $days . ' days')), 'd' => 'That is short. Most subs need 5 to 7 days.', 'fix' => ['Change it', $edit . '#basics']];
  else $rows[] = ['lvl' => 'ok', 't' => 'Due ' . bid2_due($r), 'd' => $days . ' days from today. The link keeps working ' . BID_LINK_GRACE_DAYS . ' days after that.'];
  // privacy
  $hits = bid2_privacy($r, $job);
  if ($hits){
    $d = []; foreach (array_slice($hits, 0, 6) as $h) $d[] = $h[0] . ' has ' . ($h[2] === 'client' ? '"' . $h[1] . '"' : $h[1]) . '.';
    $rows[] = ['lvl' => 'bad', 't' => 'Private details found', 'd' => implode(' ', $d) . (count($hits) > 6 ? ' And ' . (count($hits) - 6) . ' more.' : '') . ' Subs must never see the client, the address, dollar amounts or other companies.', 'fix' => ['Fix the words', $edit . '#plain']];
  } else $rows[] = ['lvl' => 'ok', 't' => 'Private details', 'd' => 'No client name, address, dollar amounts or other companies in what subs see.'];
  return $rows;
}
function bid2_check_blocks($rows){ foreach ($rows as $x) if ($x['lvl'] === 'bad') return true; return false; }

// ------------------------------------------------------------------ deleting old requests

/** Drafts, closed, awarded, and anything titled OLD or CANCELLED can be deleted. An open one is closed first. */
function bid2_can_delete($r){
  return ($r['status'] ?? '') !== 'open' || bid2_group($r) === 'old';
}
/** Move the request to the portal trash (and the subs' files to the private trash). Nothing is emailed. */
function bid2_delete($r){
  $id = (string)($r['id'] ?? '');
  if (!bid_valid_id($id) || !bid2_can_delete($r)) return false;
  $dir = bid_dir($id);
  if (is_dir($dir) && function_exists('portal_trash')){ if (!portal_trash($dir)) return false; }
  elseif (is_dir($dir)) return false;
  $priv = bid_private_dir($id);
  if (is_dir($priv)){
    $t = bid_private_root() . '/_trash'; if (!is_dir($t)) @mkdir($t, 0700, true);
    @rename($priv, $t . '/' . date('Ymd-His') . '-' . $id);
  }
  save_bids_index(array_values(array_filter(bids_index(), fn($x) => $x !== $id)));
  return true;
}

// ------------------------------------------------------------------ lists and pickers

/** Group for the list: open, draft, done, old. Titles that start with OLD or CANCELLED are tucked away. */
function bid2_group($r){
  if (preg_match('/^\s*(old|cancelled|canceled)\b/i', (string)($r['title'] ?? ''))) return 'old';
  $s = (string)($r['status'] ?? 'draft');
  if ($s === 'open') return 'open';
  if ($s === 'draft') return 'draft';
  return 'done';
}
/** The trades for the dropdown: Setup > Categories first, then saved sheets, then clean trade words from the cards. */
function bid2_trade_options(){
  $cats = function_exists('cat_all') ? array_values(array_map(fn($c) => $c['name'], array_filter(cat_all('trade'), fn($c) => !empty($c['bid'])))) : [];
  $low = array_map('strtolower', $cats);
  $other = [];
  foreach (bid_trades() as $t){
    $t = trim($t);
    if (in_array(strtolower($t), $low, true)) continue;
    if (!bid2_clean_trade_word($t)) continue;
    $other[strtolower($t)] = $t;
  }
  return [$cats, array_values($other)];
}
function bid2_clean_trade_word($t){
  $t = trim((string)$t);
  if (mb_strlen($t) < 4 || mb_strlen($t) > 40) return false;
  if (!preg_match('/^[A-Z]/', $t)) return false;            // fragments like "and paint", "beds"
  if (preg_match('/[()\x{2014}.]|\bnot\b|test/iu', $t)) return false;
  return true;
}

// ------------------------------------------------------------------ the supplier move (run once by the installer)

/** The 15 suppliers that were filed as trades, and where they go. Ids from the directory on Oct 6, 2026. */
const BID2_SUPPLIER_MOVE = [
  'sub-20260911-ecc5' => ['building-materials', 'pool-equipment'],   // Ewing Outdoor Supply
  'sub-20260911-fc96' => ['fixtures-and-finishes'],                  // Kohler
  'sub-20260911-9312' => ['fixtures-and-finishes'],                  // Moen
  'sub-20260911-24aa' => ['fixtures-and-finishes'],                  // Delta Faucet
  'sub-20260911-883b' => ['fixtures-and-finishes'],                  // American Standard / DXV
  'sub-20260911-1efe' => ['pool-equipment'],                         // Pentair
  'sub-20260911-946c' => ['pool-equipment'],                         // PESCO
  'sub-20260911-42c5' => ['pool-equipment'],                         // Pool360 / Pool Corp
  'sub-20260911-46de' => ['pool-equipment'],                         // Southeast Leisure Reps
  'sub-20260911-04ce' => ['fixtures-and-finishes'],                  // Schluter-Systems
  'sub-20260911-60dc' => ['fixtures-and-finishes'],                  // Crossville
  'sub-20260911-ed7b' => ['fixtures-and-finishes'],                  // American Olean
  'sub-20260911-eb01' => ['fixtures-and-finishes'],                  // Hafele
  'sub-20260911-168b' => ['fixtures-and-finishes'],                  // Builder Supply Source
  'sub-20260911-d73d' => ['building-materials'],                     // Stormbreak
];
const BID2_NO_BIDS = ['sub-20260911-decb'];   // FWF Construction LLC, the office's own card

/** What the move would do, without doing it. Rows [id, name, from, to, cats_from, cats_to, skip_reason]. */
function bid2_migrate_plan(){
  $rows = [];
  foreach (BID2_SUPPLIER_MOVE as $id => $cats){
    $P = load_partner($id);
    if (!$P){ $rows[] = ['id' => $id, 'name' => '(not found)', 'from' => '', 'to' => 'supplier', 'cats_from' => [], 'cats_to' => $cats, 'skip' => 'not in the directory']; continue; }
    $k = (string)($P['kind'] ?? '');
    $rows[] = ['id' => $id, 'name' => bid_partner_label($P), 'from' => $k ?: 'trade', 'to' => 'supplier', 'cats_from' => (array)($P['cats'] ?? []), 'cats_to' => $cats,
               'skip' => ($k === 'supplier' && (array)($P['cats'] ?? []) === $cats) ? 'already done' : ''];
  }
  foreach (BID2_NO_BIDS as $id){
    $P = load_partner($id);
    $rows[] = ['id' => $id, 'name' => $P ? bid_partner_label($P) : '(not found)', 'from' => 'gets bid requests', 'to' => 'never offered for bids', 'cats_from' => [], 'cats_to' => [],
               'skip' => !$P ? 'not in the directory' : (!empty($P['no_bids']) ? 'already done' : '')];
  }
  return $rows;
}
function bid2_migrate_apply(){
  $done = [];
  foreach (BID2_SUPPLIER_MOVE as $id => $cats){
    $P = load_partner($id); if (!$P) continue;
    if (($P['kind'] ?? '') === 'supplier' && (array)($P['cats'] ?? []) === $cats) continue;
    $P['kind'] = 'supplier';
    $P['cats'] = $cats;
    if (function_exists('partner_log')) partner_log($P, 'edit', 'Filed as a supplier (bid requests pack 3.0)', 'office', 'Portal');
    save_partner($P);
    $done[] = bid_partner_label($P);
  }
  foreach (BID2_NO_BIDS as $id){
    $P = load_partner($id); if (!$P || !empty($P['no_bids'])) continue;
    $P['no_bids'] = true;
    if (function_exists('partner_log')) partner_log($P, 'edit', 'Never offered for bid requests (own company)', 'office', 'Portal');
    save_partner($P);
    $done[] = bid_partner_label($P) . ' (no bids)';
  }
  return $done;
}
