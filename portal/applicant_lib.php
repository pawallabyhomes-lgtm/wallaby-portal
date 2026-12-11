<?php
// applicant_lib.php - Job applicants with phone video interviews (pack v1.8, 2026-09-11).
// The careers form on wallabyhomes.com lands here through intake.php (kind=applicant).
// JSON under portal/data/applicants/, photos and VIDEOS outside the docroot.
// Same shape and style as partner_lib.php so the office learns one screen.

const APPLICANT_STAGES = ['new','video','interview','trial','hired','passed'];

const APPLICANT_PASS_REASONS = [
  'no_truck'    => 'No truck / cannot tow',
  'no_video'    => 'Never recorded the video',
  'experience'  => 'Not enough experience',
  'quality'     => 'Work quality not there',
  'rate'        => 'Rate too high',
  'availability'=> 'Hours do not work',
  'no_response' => 'No response',
  'other'       => 'Other',
];

// The six interview questions. ONE source of truth: the recorder page, the emails and the
// Applicants board all read this. Changing the wording here changes it everywhere.
// Adding or removing an entry changes the interview length; old records keep their own answers.
const APPLICANT_QUESTIONS = [
  [
    'key' => 'years',
    'en'  => 'How many years have you been in the building industry, and what trades have you worked with your hands?',
    'es'  => '¿Cuántos años lleva en la industria de la construcción, y qué oficios ha trabajado con sus manos?',
    'short_en' => 'Years in the industry, and what trades',
    'short_es' => 'Años en la industria, y qué oficios',
  ],
  [
    'key' => 'last_job',
    'en'  => 'Tell us about the last job you finished. What was it, and what did you do on it?',
    'es'  => 'Cuéntenos del último trabajo que terminó. ¿Qué era, y qué hizo usted en él?',
    'short_en' => 'The last job he finished',
    'short_es' => 'El último trabajo que terminó',
  ],
  [
    'key' => 'no_work_left',
    'en'  => 'What do you do when you run out of work on a job site?',
    'es'  => '¿Qué hace cuando se le acaba el trabajo en una obra?',
    'short_en' => 'What he does when the work runs out',
    'short_es' => 'Qué hace cuando se acaba el trabajo',
  ],
  [
    'key' => 'defect',
    'en'  => 'Tell us about the last defect you caught that somebody else missed.',
    'es'  => 'Cuéntenos del último defecto que usted detectó y que alguien más dejó pasar.',
    'short_en' => 'Last defect he caught that others missed',
    'short_es' => 'Último defecto que detectó',
  ],
  [
    'key' => 'truck',
    'en'  => 'Walk outside and show us your truck, and what is in it right now.',
    'es'  => 'Salga afuera y muéstrenos su camioneta, y lo que trae adentro ahora mismo.',
    'short_en' => 'Truck walk-around, and what is in it',
    'short_es' => 'Recorrido de la camioneta',
  ],
  [
    'key' => 'hours_rate',
    'en'  => 'What hours and days can you give us, and what rate are you looking for?',
    'es'  => '¿Qué horas y días nos puede dar, y qué pago está buscando?',
    'short_en' => 'Hours, days, and the rate he wants',
    'short_es' => 'Horas, días, y el pago que busca',
  ],
];

// IV1 (10 Dec 2026): each job has its own interview questions. The set is picked from the job's slug
// (role_slug, sent by the job page's form) and kept on the record as 'qset' once it is known, so answers
// already recorded never change meaning. Grounds Lead keeps the six above, word for word; Project Manager has seven.
// To add a job: add its slug here and in APPLICANT_ROLE_TEXT below. Same shape as the six above.
// Once a set is live, only add questions at the end (or make a new set key): answers are shown by question number.
const APPLICANT_QSET_DEFAULT = 'punch-list-grounds-lead';
const APPLICANT_QUESTION_SETS = [
  'punch-list-grounds-lead' => APPLICANT_QUESTIONS,
  'project-manager' => [
    [
      'key' => 'pm_last_job',
      'en'  => 'Tell us about the last job you ran from start to finish. What was it, how many trades were on it, and how did it end?',
      'es'  => 'Cuéntenos del último trabajo que usted dirigió de principio a fin. ¿Qué era, cuántos oficios trabajaron en él, y cómo terminó?',
      'short_en' => 'The last job they ran, start to finish',
      'short_es' => 'El último trabajo que dirigió',
    ],
    [
      'key' => 'pm_no_show',
      'en'  => 'A sub does not show up the morning they are booked, and the client is home. What do you do in the first hour?',
      'es'  => 'Un subcontratista no llega la mañana que le tocaba, y el cliente está en casa. ¿Qué hace usted en la primera hora?',
      'short_en' => 'A sub does not show: the first hour',
      'short_es' => 'Un subcontratista no llega',
    ],
    [
      'key' => 'pm_quality',
      'en'  => 'How do you check a trade\'s work before you sign it off? Tell us about a problem you caught before the client did.',
      'es'  => '¿Cómo revisa el trabajo de un oficio antes de aprobarlo? Cuéntenos de un problema que usted detectó antes que el cliente.',
      'short_en' => 'How they check work, and a problem they caught',
      'short_es' => 'Cómo revisa el trabajo',
    ],
    [
      'key' => 'pm_bad_news',
      'en'  => 'Something goes wrong, and it will cost time or money. How and when do you tell the owner? Give us a real example.',
      'es'  => 'Algo sale mal y va a costar tiempo o dinero. ¿Cómo y cuándo se lo dice al dueño? Denos un ejemplo real.',
      'short_en' => 'Bad news: how and when they tell the owner',
      'short_es' => 'Malas noticias: cómo avisa al dueño',
    ],
    [
      'key' => 'pm_truck_phone',
      'en'  => 'Show us your truck and tools. Then tell us how you track a job on your phone: photos, notes and task lists.',
      'es'  => 'Muéstrenos su camioneta y sus herramientas. Luego díganos cómo lleva el control de un trabajo en su teléfono: fotos, notas y listas de tareas.',
      'short_en' => 'Truck and tools, and how they track a job on a phone',
      'short_es' => 'Camioneta, herramientas y su teléfono',
    ],
    [
      'key' => 'pm_end_of_day',
      'en'  => 'The trades are packing up at the end of the day. Walk us through what you check before you leave the site, and what you do if a trade has left a mess.',
      'es'  => 'Los oficios están recogiendo al final del día. Explíquenos qué revisa usted antes de irse de la obra, y qué hace si un oficio dejó un desorden.',
      'short_en' => 'End of the day: what they check, and a trade\'s mess',
      'short_es' => 'Fin del día: qué revisa, y el desorden',
    ],
    [
      'key' => 'pm_hours_pay',
      'en'  => 'Where are you based, what days and hours can you give us, and what do you need to earn to make this work?',
      'es'  => '¿Dónde vive, qué días y horas nos puede dar, y cuánto necesita ganar para que esto le funcione?',
      'short_en' => 'Where they live, hours, and the pay they need',
      'short_es' => 'Dónde vive, horas, y el pago que necesita',
    ],
  ],
];

// The words that change with the job: its name, the tile tag on the board, the recorder's tip, and the
// labels for the form answers on the card and in the office emails. The fields keep their old names
// (truck, physical, trades, crew) so the website handler and old records need no change.
const APPLICANT_ROLE_TEXT = [
  'punch-list-grounds-lead' => [
    'name' => 'Punch List & Grounds Lead',
    'tag' => 'Grounds Lead',
    'tip_en' => 'Question 5 asks you to walk out to your truck, so save it for when you are near it.',
    'tip_es' => 'La pregunta 5 le pide caminar a su camioneta, así que déjela para cuando esté cerca de ella.',
    'years' => 'Years in the trade',
    'truck' => 'Truck that can tow',
    'physical' => 'Meets physical demands',
    'trades' => 'Trades',
    'crew' => 'Crew that worked for them',
  ],
  'project-manager' => [
    'name' => 'Part-Time Project Manager',
    'tag' => 'PM',
    'tip_en' => 'Question 5 asks you to show us your truck and tools, so save it for when you are near them.',
    'tip_es' => 'La pregunta 5 le pide mostrarnos su camioneta y sus herramientas, así que déjela para cuando esté cerca de ellas.',
    'years' => 'Years in the building industry',
    'truck' => 'Own truck and tools',
    'physical' => 'Will pitch in on hands-on work',
    'trades' => 'Jobs run, and in what role',
    'crew' => 'Crews or trades managed',
  ],
];

/** Does this set fit the answers already on the record (each answer's key matches that question)? */
function applicant_qset_fits($set, $a){
  $qs = APPLICANT_QUESTION_SETS[$set] ?? null;
  if (!$qs) return false;
  foreach (($a['videos'] ?? []) as $v){
    $n = (int)($v['q'] ?? 0); $k = (string)($v['key'] ?? '');
    if ($k === '') continue;
    if ($n < 1 || !isset($qs[$n - 1]) || $qs[$n - 1]['key'] !== $k) return false;
  }
  return true;
}

/** Which question set this applicant answers. A record made before IV1 keeps the set its answers belong to. */
function applicant_qset_key($a = null){
  if (!is_array($a)) return APPLICANT_QSET_DEFAULT;
  $k = (string)($a['qset'] ?? '');
  if ($k !== '' && isset(APPLICANT_QUESTION_SETS[$k])) return $k;
  $slug = (string)($a['role_slug'] ?? '');
  $guess = isset(APPLICANT_QUESTION_SETS[$slug]) ? $slug : APPLICANT_QSET_DEFAULT;
  if (applicant_qset_fits($guess, $a)) return $guess;
  foreach (array_keys(APPLICANT_QUESTION_SETS) as $s) if (applicant_qset_fits($s, $a)) return $s;
  return $guess;
}

function applicant_qset($a = null){ return APPLICANT_QUESTION_SETS[applicant_qset_key($a)]; }

/** One of the words in APPLICANT_ROLE_TEXT for this applicant. Labels follow the job; the tip follows the questions. */
function applicant_role_text($a, $what){
  $def = APPLICANT_ROLE_TEXT[APPLICANT_QSET_DEFAULT];
  if (str_starts_with((string)$what, 'tip_')) $key = applicant_qset_key($a);
  else { $slug = is_array($a) ? (string)($a['role_slug'] ?? '') : ''; $key = isset(APPLICANT_ROLE_TEXT[$slug]) ? $slug : applicant_qset_key($a); }
  // A job the portal has no words for (an older or newer job page) is named by the record's own role, not "Grounds Lead".
  $slug = is_array($a) ? (string)($a['role_slug'] ?? '') : '';
  if (in_array($what, ['tag', 'name'], true) && !isset(APPLICANT_ROLE_TEXT[$slug]) && is_array($a) && trim((string)($a['role'] ?? '')) !== ''){
    return mb_substr(trim((string)$a['role']), 0, 24);
  }
  $t = APPLICANT_ROLE_TEXT[$key] ?? $def;
  return (string)($t[$what] ?? ($def[$what] ?? ''));
}

/**
 * A light brake on guessing interview codes at v.php (IV1). Only wrong or expired codes count, per address, for
 * 15 minutes. A real applicant opens one good link and never comes near the limit.
 */
const APPLICANT_CODE_MISS_MAX = 30;
const APPLICANT_CODE_MISS_WINDOW = 900;
function applicant_code_ip(){
  // The portal is not behind Cloudflare (Caddy answers directly), so only the real connection address counts.
  // A header such as CF-Connecting-IP is whatever the visitor sends, so it is never read here.
  $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
  if (!filter_var($ip, FILTER_VALIDATE_IP)) return 'unknown';
  if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)){
    // One IPv6 visitor usually holds a whole block of addresses: count the block (first four groups), not each address.
    $bin = @inet_pton($ip);
    if ($bin !== false && strlen($bin) === 16 && substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff") return inet_ntop(substr($bin, 12));   // an IPv4 address written as IPv6
    if ($bin !== false && strlen($bin) === 16) return bin2hex(substr($bin, 0, 8)) . '::/64';
  }
  return $ip;
}
function applicant_code_misses_file(){ return (defined('DATA_DIR') ? DATA_DIR : (__DIR__ . '/data')) . '/applicant-code-misses.json'; }
/** True while this address may still try a code. */
function applicant_code_try_ok($ip){
  $f = applicant_code_misses_file();
  $m = is_file($f) ? json_decode((string)@file_get_contents($f), true) : [];
  $r = is_array($m) ? ($m[$ip] ?? null) : null;
  if (!is_array($r) || (int)($r[1] ?? 0) < time() - APPLICANT_CODE_MISS_WINDOW) return true;
  return (int)($r[0] ?? 0) < APPLICANT_CODE_MISS_MAX;
}
/** Count one wrong or expired code for this address. */
function applicant_code_miss($ip){
  $f = applicant_code_misses_file();
  $dir = dirname($f); if (!is_dir($dir)) @mkdir($dir, 0755, true);
  $fh = @fopen($f, 'c+'); if (!$fh) return;
  if (flock($fh, LOCK_EX)){
    $raw = stream_get_contents($fh);
    $m = json_decode((string)$raw, true); if (!is_array($m)) $m = [];
    $now = time();
    foreach ($m as $k => $r) if (!is_array($r) || (int)($r[1] ?? 0) < $now - APPLICANT_CODE_MISS_WINDOW) unset($m[$k]);
    $r = $m[$ip] ?? [0, $now];
    $m[$ip] = [(int)$r[0] + 1, (int)$r[1]];
    if (count($m) > 2000) $m = array_slice($m, -2000, null, true);
    $out = json_encode($m);   // made before the file is emptied, so a failure keeps the old counts
    if (is_string($out)){ ftruncate($fh, 0); rewind($fh); fwrite($fh, $out); }
    fflush($fh); flock($fh, LOCK_UN);
  }
  fclose($fh);
  @chmod($f, 0600);
}

/** Seconds allowed per answer. The recorder stops itself at this. */
const APPLICANT_ANSWER_SECS = 90;
/** Videos for anyone marked "passed" are removed after this many days so storage never creeps. */
const APPLICANT_VIDEO_KEEP_DAYS = 90;
/** A video link stays usable this long after the application lands. */
const APPLICANT_TOKEN_DAYS = 21;

/** How many questions, in words ("six", "seis"), and the minutes it takes (about one a question). IV1. */
function applicant_count_word($n, $lang = 'en', $cap = false){
  $en = [1 => 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten'];
  $es = [1 => 'una', 'dos', 'tres', 'cuatro', 'cinco', 'seis', 'siete', 'ocho', 'nueve', 'diez'];
  $w = (($lang === 'es') ? $es : $en)[(int)$n] ?? (string)(int)$n;
  return $cap ? mb_strtoupper(mb_substr($w, 0, 1)) . mb_substr($w, 1) : $w;
}
function applicant_minutes_text($a, $lang = 'en'){
  $n = applicant_question_count($a);
  return ($lang === 'es') ? ('unos ' . applicant_count_word($n, 'es') . ' minutos') : ('about ' . applicant_count_word($n, 'en') . ' minutes');
}

/** The questions for this applicant (IV1: pass the record; with none, the Grounds Lead six). */
function applicant_questions($lang = 'en', $a = null){
  $lang = ($lang === 'es') ? 'es' : 'en';
  $out = [];
  foreach (applicant_qset($a) as $i => $q){
    $out[] = [
      'n' => $i + 1,
      'key' => $q['key'],
      'text' => $q[$lang],
      'short' => $q['short_' . $lang],
    ];
  }
  return $out;
}
function applicant_question_count($a = null){ return count(applicant_qset($a)); }

function applicant_private_root(){
  if (defined('PORTAL_PRIVATE_DIR')) return rtrim(PORTAL_PRIVATE_DIR, '/') . '/applicants';
  return dirname(__DIR__, 2) . '/wallaby-portal-private/applicants';
}
function applicant_private_dir($id){ return applicant_private_root() . '/' . $id; }
function applicant_data_dir(){ return (defined('DATA_DIR') ? DATA_DIR : (__DIR__ . '/data')) . '/applicants'; }
function applicants_index_file(){ return (defined('DATA_DIR') ? DATA_DIR : (__DIR__ . '/data')) . '/applicants.json'; }
function applicant_tokens_file(){ return (defined('DATA_DIR') ? DATA_DIR : (__DIR__ . '/data')) . '/applicant-tokens.json'; }

function applicant_valid_id($id){
  return (bool)preg_match('/^app-\d{8}-[a-z0-9]{4}$/', (string)$id);
}

function applicant_new_id($ts = null){
  $ts = $ts ?? time();
  $day = date('Ymd', $ts);
  for ($i = 0; $i < 40; $i++){
    $id = 'app-' . $day . '-' . substr(bin2hex(random_bytes(3)), 0, 4);
    if (!is_file(applicant_data_dir() . '/' . $id . '/applicant.json')) return $id;
  }
  return 'app-' . $day . '-' . substr(bin2hex(random_bytes(4)), 0, 4);
}

function applicants_index(){
  $f = applicants_index_file();
  if (!is_file($f)) return [];
  $j = json_decode((string)file_get_contents($f), true);
  return is_array($j) ? array_values($j) : [];
}

function save_applicants_index($list){
  $dir = dirname(applicants_index_file());
  if (!is_dir($dir)) @mkdir($dir, 0755, true);
  $tmp = applicants_index_file() . '.tmp';
  file_put_contents($tmp, json_encode(array_values($list), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
  @chmod($tmp, 0644);
  rename($tmp, applicants_index_file());
}

function load_applicant($id){
  if (!applicant_valid_id($id)) return null;
  $f = applicant_data_dir() . '/' . $id . '/applicant.json';
  if (!is_file($f)) return null;
  $j = json_decode((string)file_get_contents($f), true);
  return is_array($j) ? $j : null;
}

function save_applicant($a){
  $id = (string)($a['id'] ?? '');
  if (!applicant_valid_id($id)) return false;
  $dir = applicant_data_dir() . '/' . $id;
  if (!is_dir($dir)) @mkdir($dir, 0755, true);
  $a['updated'] = time();
  $tmp = $dir . '/applicant.json.tmp';
  $ok = file_put_contents($tmp, json_encode($a, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX) !== false;
  if (!$ok){ @unlink($tmp); return false; }
  @chmod($tmp, 0644);
  rename($tmp, $dir . '/applicant.json');
  $idx = applicants_index();
  if (!in_array($id, $idx, true)){ $idx[] = $id; save_applicants_index($idx); }
  return true;
}

function applicant_blank($id = null){
  $now = time();
  $id = $id ?: applicant_new_id($now);
  return [
    'id' => $id,
    'stage' => 'new',
    'created' => $now,
    'updated' => $now,
    'role' => 'Punch List & Grounds Lead',
    'role_slug' => 'punch-list-grounds-lead',
    'qset' => '',           // IV1: which question set they answer (set when the record is made)
    'lang' => 'en',
    'source' => '',
    'source_detail' => '',
    'contact' => ['name'=>'','email'=>'','phone'=>''],
    'years' => '',
    'trades' => '',
    'truck' => '',          // yes / no
    'physical' => '',       // yes / no
    'work_link' => '',
    'refs' => [],           // [{name, phone, job, called:bool, note}]
    'crew' => '',           // who worked for him
    'message' => '',
    'fields' => [],
    'files' => [],          // work photos, licences, resume
    'videos' => [],         // [{q:int, key, file, bytes, secs, ts, mime}]
    'video_done' => false,
    'video_started' => 0,
    'token' => bin2hex(random_bytes(6)),
    'code' => applicant_new_code(),   // short code behind wallabyhomes.com/v/XXXXXX
    'token_exp' => $now + APPLICANT_TOKEN_DAYS * 86400,
    'reminded' => 0,
    'rating' => 0,
    'assigned_to' => '',
    'pass_reason' => '',
    'passed_at' => 0,       // when they were marked passed; the retention clock reads THIS, not 'updated'
    'notes' => '',
    'activity' => [],
    'dupe_of' => '',
    'videos_pruned' => false,
  ];
}

function applicant_log(&$a, $type, $text, $side = 'office', $who = ''){
  if ($who === '' || $who === 'You'){
    $who = function_exists('portal_actor_name') ? portal_actor_name() : '';
    $first = function_exists('user_first_name') ? user_first_name() : '';
    if ($first !== '' && str_starts_with($text, 'You ')) $text = $first . substr($text, 3);
  }
  if (!in_array($side, ['office','applicant','system'], true)) $side = 'office';
  $a['activity'] ??= [];
  $a['activity'][] = ['ts'=>time(), 'date'=>date('M j, Y g:i A'), 'type'=>$type, 'text'=>$text, 'who'=>$who, 'side'=>$side];
  if (count($a['activity']) > 250) $a['activity'] = array_slice($a['activity'], -250);
}

function applicant_norm_phone($s){
  $d = preg_replace('/\D+/', '', (string)$s);
  if (strlen($d) === 11 && $d[0] === '1') $d = substr($d, 1);
  return $d;
}
function applicant_norm_email($e){ return strtolower(trim((string)$e)); }

/** Same person applying twice lands on the same card rather than making a second one. */
function applicant_find_dupes($a){
  $id = (string)($a['id'] ?? '');
  $email = applicant_norm_email($a['contact']['email'] ?? '');
  $phone = applicant_norm_phone($a['contact']['phone'] ?? '');
  $hits = [];
  foreach (applicants_index() as $oid){
    if ($oid === $id) continue;
    $o = load_applicant($oid); if (!$o) continue;
    if (!empty($o['dupe_of'])) continue;
    $why = [];
    if ($email !== '' && $email === applicant_norm_email($o['contact']['email'] ?? '')) $why[] = 'email';
    if ($phone !== '' && strlen($phone) >= 10 && $phone === applicant_norm_phone($o['contact']['phone'] ?? '')) $why[] = 'phone';
    if ($why) $hits[] = ['id'=>$oid, 'why'=>$why, 'stage'=>$o['stage'] ?? '', 'name'=>$o['contact']['name'] ?? ''];
  }
  return $hits;
}

function applicant_stage_label($stage){
  $map = ['new'=>'New', 'video'=>'Video in', 'interview'=>'Interview',
          'trial'=>'Trial day', 'hired'=>'Hired', 'passed'=>'Passed'];
  return $map[$stage] ?? $stage;
}

function applicant_can_see($a, $u = null){
  if (!function_exists('user_can')) return true;
  return user_can('applicants', $u);
}

function applicants_visible($u = null){
  $out = [];
  foreach (applicants_index() as $id){
    $A = load_applicant($id); if (!$A) continue;
    if (!applicant_can_see($A, $u)) continue;
    $out[] = $A;
  }
  usort($out, fn($x,$y) => ((int)($y['created'] ?? 0)) <=> ((int)($x['created'] ?? 0)));
  return $out;
}

function applicant_yes($v){
  $v = strtolower(trim((string)$v));
  return in_array($v, ['yes','y','1','true','on','si','sí'], true) || str_starts_with($v, 'yes') || str_starts_with($v, 'sí') || str_starts_with($v, 'si ');
}

/** Look up an applicant by their video-link token. Returns null when unknown or expired. */
function applicant_by_token($token){
  $token = preg_replace('/[^a-f0-9]/', '', strtolower((string)$token));
  if (strlen($token) !== 12) return null;
  $f = applicant_tokens_file();
  $map = is_file($f) ? json_decode((string)file_get_contents($f), true) : [];
  if (!is_array($map)) $map = [];
  $id = (string)($map[$token] ?? '');
  if ($id === '') return null;
  $A = load_applicant($id);
  if (!$A) return null;
  if (!hash_equals((string)($A['token'] ?? ''), $token)) return null;
  if ((int)($A['token_exp'] ?? 0) < time()) return null;
  return $A;
}

function applicant_remember_token($a){
  $token = (string)($a['token'] ?? '');
  $id = (string)($a['id'] ?? '');
  if ($token === '' || !applicant_valid_id($id)) return false;
  $f = applicant_tokens_file();
  $map = is_file($f) ? json_decode((string)file_get_contents($f), true) : [];
  if (!is_array($map)) $map = [];
  // Drop tokens whose record is gone or long expired, so this file cannot grow forever.
  if (count($map) > 400){
    foreach ($map as $t => $rid){
      $R = load_applicant((string)$rid);
      if (!$R || (int)($R['token_exp'] ?? 0) < time() - 30 * 86400) unset($map[$t]);
    }
  }
  $map[$token] = $id;
  if (!empty($a['code'])) $map['c:' . strtoupper((string)$a['code'])] = $id;
  $tmp = $f . '.tmp';
  file_put_contents($tmp, json_encode($map, JSON_UNESCAPED_SLASHES), LOCK_EX);
  @chmod($tmp, 0600);
  rename($tmp, $f);
  return true;
}

/** Short code for the /v/ link. No 0/O/1/I so nobody mis-reads it off a phone screen. */
function applicant_new_code(){
  $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
  $out = '';
  for ($i = 0; $i < 6; $i++) $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
  return $out;
}


/** Give an older record a code the first time it needs one. Returns true when it saved. */
function applicant_ensure_code(&$a){
  if (!empty($a['code'])) return false;
  $a['code'] = applicant_new_code();
  applicant_remember_token($a);
  save_applicant($a);
  return true;
}

/**
 * The short link we email and text. IV1 (10 Dec 2026): it is the portal's own v.php, which sends the applicant
 * straight to the recorder. The old /v/CODE link pointed at the website, and after the portal moved to its own
 * address it landed on the home page, so applicants never reached the video step.
 */
function applicant_short_url($a){
  $base = defined('PORTAL_BASE_URL') ? rtrim((string)PORTAL_BASE_URL, '/') : '';
  if ($base === '' || empty($a['code'])) return applicant_video_url($a);
  return $base . '/v.php?c=' . rawurlencode(strtoupper((string)$a['code']));
}

function applicant_by_code($code){
  $code = strtoupper(preg_replace('/[^A-Z0-9]/i', '', (string)$code));
  if (strlen($code) < 4 || strlen($code) > 12) return null;
  $f = applicant_tokens_file();
  $map = is_file($f) ? json_decode((string)file_get_contents($f), true) : [];
  if (!is_array($map)) return null;
  $id = (string)($map['c:' . $code] ?? '');
  if ($id === '') return null;
  $A = load_applicant($id);
  if (!$A) return null;
  if (strtoupper((string)($A['code'] ?? '')) !== $code) return null;
  if ((int)($A['token_exp'] ?? 0) < time()) return null;
  return $A;
}

/**
 * Everything the applicant gets the moment they apply: a branded email carrying the interview
 * link, and a text carrying the same link. The email is the safety net; if Quo is switched off,
 * or the number is a landline, or the text silently fails, they still have the link.
 * Never lets a failure bubble up: an application is never lost because a message did not go.
 */
function applicant_invite(&$a){
  applicant_ensure_code($a);
  $link  = applicant_short_url($a);
  $name  = trim((string)($a['contact']['name'] ?? ''));
  $parts = preg_split('/\s+/', $name);
  $first = ($parts && $parts[0] !== '') ? $parts[0] : 'there';
  $role  = (string)($a['role'] ?? 'the role');
  $es    = (($a['lang'] ?? 'en') === 'es');
  $total = applicant_question_count($a);
  $minEn = applicant_minutes_text($a, 'en'); $minEs = applicant_minutes_text($a, 'es');   // IV1: "about six minutes" follows the number of questions

  // ---- the email ----
  $email = trim((string)($a['contact']['email'] ?? ''));
  if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) && function_exists('portal_notify')){
    $qs = [];
    foreach (applicant_questions($es ? 'es' : 'en', $a) as $q) $qs[] = $q['n'] . '. ' . $q['text'];
    $subject = $es ? ('Recibimos su solicitud, ' . $first) : ('We have your application, ' . $first);
    $plain = ($es
      ? ("Gracias $first. Recibimos su solicitud para $role.\n\nFalta un paso: $total preguntas cortas en video desde su telefono, $minEs.\n\n$link\n\nPuede volver a grabar cualquier respuesta antes de enviarla.\n")
      : ("Thanks $first. We have your application for $role.\n\nThere is one more step: $total short questions on video from your phone, $minEn.\n\n$link\n\nYou can re-record any answer before you send it.\n"))
      . "\n" . implode("\n", $qs) . "\n\nWinston Farzan, Wallaby Homes, 629-231-1117\n";
    try {
      portal_notify($subject, $plain, [
        'to' => $email,
        'from' => 'careers@wallabyhomes.com',
        'replyto' => 'careers@wallabyhomes.com',
        'heading' => 'Wallaby Homes',
        'sub' => $role,
        'intro' => $es
          ? ("Gracias $first. Su solicitud llego y yo mismo la leo. Falta un paso, y es el que consigue el trabajo: $total preguntas cortas grabadas con su telefono. Hasta 90 segundos cada una, $minEs en total. Sin aplicaciones y sin cita. Puede volver a grabar cualquier respuesta antes de enviarla.")
          : ("Thanks $first, we have it, and I read every one of these myself. There is one more step and it is the one that gets you the job: $total short questions recorded on your phone. Up to 90 seconds each, $minEn in total. No app to download and no appointment. You can re-record any answer as many times as you like before you send it."),
        'rows' => [ ($es ? 'Las preguntas' : 'What we ask') => implode(' | ', array_map(fn($x) => $x['short'], applicant_questions($es ? 'es' : 'en', $a))) ],
        'cta' => [$link, $es ? 'Grabar mis respuestas' : 'Record my answers'],
        'note' => $es
          ? 'El enlace funciona por tres semanas. Si tiene problemas, llame al 629-231-1117.'
          : 'The link works for three weeks. Any trouble at all, call 629-231-1117.',
      ]);
      applicant_log($a, 'email', 'Interview link emailed to the applicant.', 'system', 'Careers');
    } catch (Throwable $e) {
      applicant_log($a, 'email', 'Could not email the interview link: ' . $e->getMessage(), 'system', 'Careers');
    }
  }

  // ---- the text ----
  $phone = trim((string)($a['contact']['phone'] ?? ''));
  $quoLib = '/home/wallabyh/wallaby-secure/quo-lib.php';
  if (!is_readable($quoLib)) $quoLib = dirname(__DIR__, 2) . '/wallaby-secure/quo-lib.php';
  if ($phone !== '' && is_readable($quoLib)){
    try {
      require_once $quoLib;
      if (function_exists('quo_send_sms')){
        $body = $es
          ? ("Winston de Wallaby Homes. Recibimos su solicitud, gracias. El ultimo paso son $total preguntas cortas en video, $minEs desde su telefono: $link  Sin aplicaciones. Cualquier problema, llame a este numero.")
          : ("Winston at Wallaby Homes. Got your application, thanks. Last step is $total short questions on video, $minEn from your phone: $link  No app to download. Any trouble, just call this number.");
        $r = quo_send_sms($phone, $body, 'applicant ' . $a['id']);
        applicant_log($a, 'sms',
          !empty($r['ok']) ? 'Interview link texted to the applicant.' : ('Text not sent: ' . $r['error']),
          'system', 'Quo');
      }
    } catch (Throwable $e) {
      applicant_log($a, 'sms', 'Text not sent: ' . $e->getMessage(), 'system', 'Quo');
    }
  }

  save_applicant($a);
}

function applicant_video_url($a){
  $base = defined('PORTAL_BASE_URL') ? rtrim((string)PORTAL_BASE_URL, '/') : '';
  if ($base === '') return '';
  return $base . '/apply_video.php?t=' . rawurlencode((string)($a['token'] ?? ''));
}

/** How many of their questions they have recorded. */
function applicant_video_count($a){
  $seen = [];
  $total = applicant_question_count($a);
  foreach (($a['videos'] ?? []) as $v){
    $q = (int)($v['q'] ?? 0);
    if ($q >= 1 && $q <= $total) $seen[$q] = true;
  }
  return count($seen);
}

function applicant_video_for($a, $q){
  $best = null;
  foreach (($a['videos'] ?? []) as $v){
    if ((int)($v['q'] ?? 0) !== (int)$q) continue;
    if ($best === null || (int)($v['ts'] ?? 0) > (int)($best['ts'] ?? 0)) $best = $v;
  }
  return $best;
}

/**
 * Create an applicant from the careers form (via intake.php) or an office entry.
 * $opts: notify (bool), source_side office|client|system
 */
function applicant_create(array $in, array $opts = []){
  $f = is_array($in['fields'] ?? null) ? $in['fields'] : [];
  $pick = function($keys, $max = 200) use ($in, $f){
    foreach ((array)$keys as $k){
      if (isset($in[$k]) && is_scalar($in[$k]) && trim((string)$in[$k]) !== '') return trim(mb_substr((string)$in[$k], 0, $max));
      if (isset($f[$k]) && is_scalar($f[$k]) && trim((string)$f[$k]) !== '') return trim(mb_substr((string)$f[$k], 0, $max));
    }
    return '';
  };
  $a = applicant_blank();
  $a['source'] = trim(mb_substr((string)($in['source'] ?? 'Careers page'), 0, 80));
  $a['source_detail'] = trim(mb_substr((string)($in['source_detail'] ?? ($in['page'] ?? '')), 0, 200));
  $lang = strtolower($pick(['lang','Lang','Language'], 8));
  $a['lang'] = str_starts_with($lang, 'es') ? 'es' : 'en';
  $role = $pick(['role','Role'], 120);
  if ($role !== '') $a['role'] = $role;
  $slug = strtolower($pick(['role_slug','RoleSlug'], 80));
  $slug = preg_replace('/[^a-z0-9-]+/', '-', $slug);
  if ($slug !== '' && $slug !== '-') $a['role_slug'] = trim($slug, '-');
  $a['qset'] = applicant_qset_key($a);   // IV1: the job's own questions, kept from here on
  $a['contact'] = [
    'name'  => $pick(['name','Name'], 120),
    'email' => $pick(['email','Email'], 160),
    'phone' => $pick(['phone','Phone'], 40),
  ];
  $a['years'] = $pick(['years','Years','Experience'], 60);
  $a['trades'] = $pick(['trades','Trades'], 300);
  $a['truck'] = $pick(['truck','Truck'], 40);
  $a['physical'] = $pick(['physical','Physical'], 40);
  $a['work_link'] = $pick(['work_link','WorkLink'], 300);
  $a['crew'] = $pick(['crew','Crew'], 400);
  $a['message'] = trim(mb_substr((string)($in['message'] ?? ($f['Details'] ?? '')), 0, 4000));

  // Two references. The form sends Ref1Name / Ref1Phone / Ref1Job and the same for 2.
  for ($i = 1; $i <= 2; $i++){
    $rn = $pick(['ref' . $i . '_name', 'Ref' . $i . 'Name'], 120);
    $rp = $pick(['ref' . $i . '_phone', 'Ref' . $i . 'Phone'], 40);
    $rj = $pick(['ref' . $i . '_job', 'Ref' . $i . 'Job'], 160);
    if ($rn === '' && $rp === '') continue;
    $a['refs'][] = ['name'=>$rn, 'phone'=>$rp, 'job'=>$rj, 'called'=>false, 'note'=>''];
  }

  // Keep every raw answer too, capped, so nothing the form sent is lost.
  $n = 0;
  foreach ($f as $k => $v){
    if (!is_string($k) || (!is_string($v) && !is_numeric($v))) continue;
    $k = trim(mb_substr(preg_replace('/[^A-Za-z0-9 _\/-]/', '', $k), 0, 40));
    $v = trim(mb_substr((string)$v, 0, 500));
    if ($k === '' || $v === '') continue;
    $a['fields'][$k] = $v;
    if (++$n >= 40) break;
  }

  $dupes = applicant_find_dupes($a);
  if ($dupes){
    $a['dupe_of'] = $dupes[0]['id'];
    applicant_log($a, 'system', 'Possible duplicate of ' . $dupes[0]['id'] . ' (' . implode(', ', $dupes[0]['why']) . ').', 'system', 'Intake');
  }
  $side = $opts['source_side'] ?? 'client';
  applicant_log($a, 'created', 'Application received from ' . ($a['source'] !== '' ? $a['source'] : 'the careers page') . '.', $side === 'office' ? 'office' : 'applicant', $side === 'office' ? '' : 'Careers form');

  if (!save_applicant($a)) return null;
  applicant_remember_token($a);

  // The applicant is the one standing there with a phone wondering whether that worked.
  // Send them the link before anything else happens.
  if ($side !== 'office') applicant_invite($a);

  $notify = array_key_exists('notify', $opts) ? (bool)$opts['notify'] : ($side === 'client');
  if ($notify && function_exists('portal_notify')){
    $who = $a['contact']['name'] !== '' ? $a['contact']['name'] : 'Someone';
    $base = defined('PORTAL_BASE_URL') ? rtrim((string)PORTAL_BASE_URL, '/') : '';
    $cta = $base !== '' ? [$base . '/applicants.php?id=' . rawurlencode($a['id']), 'Open application'] : null;
    $plain = $who . " applied for " . $a['role'] . ".\n"
      . 'Phone: ' . ($a['contact']['phone'] ?: '-') . "\n"
      . 'Email: ' . ($a['contact']['email'] ?: '-') . "\n"
      . applicant_role_text($a, 'years') . ': ' . ($a['years'] ?: '-') . "\n"
      . applicant_role_text($a, 'truck') . ': ' . ($a['truck'] ?: '-') . "\n"
      . applicant_role_text($a, 'physical') . ': ' . ($a['physical'] ?: '-') . "\n"
      . 'Video link: ' . applicant_video_url($a) . "\n";
    portal_notify('New application - ' . $a['role'] . ' - ' . $who, $plain, [
      'heading' => 'Wallaby Homes',
      'sub' => 'New job application',
      'intro' => 'Somebody applied through the careers page. The video link has been created; they get it by text.',
      'rows' => [
        'Name' => $a['contact']['name'] ?: '-',
        'Phone' => $a['contact']['phone'] ?: '-',
        'Email' => $a['contact']['email'] ?: '-',
        'Role' => $a['role'],
        applicant_role_text($a, 'years') => $a['years'] ?: '-',
        applicant_role_text($a, 'truck') => $a['truck'] ?: '-',
        applicant_role_text($a, 'physical') => $a['physical'] ?: '-',
        'References given' => (string)count($a['refs']),
        'Language' => $a['lang'] === 'es' ? 'Spanish' : 'English',
        'Applicant id' => $a['id'],
      ],
      'message' => $a['message'] !== '' ? $a['message'] : null,
      'cta' => $cta,
    ]);
  }
  return $a;
}

/** Store one attachment (work photo, licence, resume) under the private applicants dir. */
function applicant_store_file(&$a, array $file){
  $id = (string)($a['id'] ?? '');
  if (!applicant_valid_id($id)) return false;
  $dir = applicant_private_dir($id);
  if (!is_dir($dir)) @mkdir($dir, 0750, true);
  $name = basename((string)($file['name'] ?? 'file.jpg'));
  $name = preg_replace('/[^A-Za-z0-9._-]+/', '_', $name);
  if ($name === '' || $name[0] === '.') $name = 'file.jpg';
  $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
  $allowed = defined('PORTAL_ALLOWED_EXT') ? PORTAL_ALLOWED_EXT : ['jpg','jpeg','png','webp','gif','heic','pdf','mp4','mov','webm'];
  if (!in_array($ext, $allowed, true)) $name .= '.bin';
  $tag = (string)($file['tag'] ?? '');
  if ($tag === ''){
    if (str_starts_with($name, 'resume')) $tag = 'resume';
    elseif (str_starts_with($name, 'licence') || str_starts_with($name, 'license') || str_starts_with($name, 'card')) $tag = 'licence';
    else $tag = 'work';
  }
  $safe = substr(bin2hex(random_bytes(4)), 0, 8) . '_' . $name;
  $path = $dir . '/' . $safe;
  if (isset($file['data'])){
    if (@file_put_contents($path, $file['data']) === false) return false;
  } elseif (!empty($file['path']) && is_file($file['path'])){
    if (!@copy($file['path'], $path)) return false;
  } else return false;
  @chmod($path, 0640);
  $a['files'][] = [
    'file' => $safe, 'name' => $name, 'tag' => $tag,
    'mime' => (string)($file['mime'] ?? 'application/octet-stream'),
    'bytes' => (int)@filesize($path), 'ts' => time(),
  ];
  return true;
}

/** Attach a finished video answer. $q is 1-based. Replaces any earlier take of the same question. */
function applicant_store_video(&$a, $q, $tmpPath, $mime = 'video/webm', $secs = 0){
  $id = (string)($a['id'] ?? '');
  $q = (int)$q;
  if (!applicant_valid_id($id) || $q < 1 || $q > applicant_question_count($a)) return false;
  if (!is_file($tmpPath)) return false;
  $dir = applicant_private_dir($id);
  if (!is_dir($dir)) @mkdir($dir, 0750, true);
  $ext = (stripos((string)$mime, 'mp4') !== false) ? 'mp4' : 'webm';
  $safe = 'q' . $q . '-' . substr(bin2hex(random_bytes(4)), 0, 8) . '.' . $ext;
  $path = $dir . '/' . $safe;
  if (!@rename($tmpPath, $path)){
    if (!@copy($tmpPath, $path)) return false;
    @unlink($tmpPath);
  }
  @chmod($path, 0640);

  // IV1: fix the question set on the record before this answer is added, so it can never drift later.
  if (empty($a['qset'])) $a['qset'] = applicant_qset_key($a);
  // Retire any earlier take of this question so one answer means one file.
  $keep = [];
  foreach (($a['videos'] ?? []) as $v){
    if ((int)($v['q'] ?? 0) === $q){
      $old = $dir . '/' . basename((string)($v['file'] ?? ''));
      if (is_file($old)) @unlink($old);
      continue;
    }
    $keep[] = $v;
  }
  $set = applicant_qset($a);
  $qs = $set[$q - 1] ?? ['key'=>'q' . $q];
  $keep[] = [
    'q' => $q, 'key' => $qs['key'], 'file' => $safe,
    'mime' => $ext === 'mp4' ? 'video/mp4' : 'video/webm',
    'bytes' => (int)@filesize($path), 'secs' => max(0, min(600, (int)$secs)), 'ts' => time(),
  ];
  usort($keep, fn($x, $y) => ((int)$x['q']) <=> ((int)$y['q']));
  $a['videos'] = $keep;
  if (!$a['video_started']) $a['video_started'] = time();
  return true;
}

function applicant_set_stage(&$a, $stage, $reason = ''){
  if (!in_array($stage, APPLICANT_STAGES, true)) return false;
  $prev = $a['stage'] ?? '';
  $a['stage'] = $stage;
  $a['pass_reason'] = $stage === 'passed' ? $reason : '';
  // Stamp the moment they were passed. The video retention clock runs from here, NOT from
  // 'updated', which every save refreshes: otherwise adding a note at day 89 would quietly
  // restart the 90 days and the videos would never go.
  if ($stage === 'passed'){ if (empty($a['passed_at'])) $a['passed_at'] = time(); }
  else { $a['passed_at'] = 0; $a['videos_pruned'] = false; }
  applicant_log($a, 'stage', 'Stage ' . applicant_stage_label($prev) . ' to ' . applicant_stage_label($stage)
    . ($stage === 'passed' && $reason !== '' ? ' (' . (APPLICANT_PASS_REASONS[$reason] ?? $reason) . ')' : '') . '.', 'office');
  return true;
}

function applicant_counts_by_stage($list = null){
  $list = $list ?? applicants_visible();
  $c = array_fill_keys(APPLICANT_STAGES, 0);
  foreach ($list as $A){ $s = $A['stage'] ?? 'new'; if (isset($c[$s])) $c[$s]++; }
  return $c;
}

/**
 * Storage housekeeping. Videos belonging to anyone marked "passed" are deleted once they are
 * older than APPLICANT_VIDEO_KEEP_DAYS. The record, the notes and the form answers all stay.
 * Cheap enough to call on every board load. Returns bytes reclaimed.
 */
function applicant_prune_videos(){
  $cut = time() - APPLICANT_VIDEO_KEEP_DAYS * 86400;
  $freed = 0;
  foreach (applicants_index() as $id){
    $A = load_applicant($id);
    if (!$A || !empty($A['videos_pruned'])) continue;
    if (($A['stage'] ?? '') !== 'passed') continue;
    // Fall back to 'updated' only for records written before passed_at existed.
    $since = (int)($A['passed_at'] ?? 0) ?: (int)($A['updated'] ?? 0);
    if ($since > $cut) continue;
    if (!($A['videos'] ?? [])) { $A['videos_pruned'] = true; save_applicant($A); continue; }
    $dir = applicant_private_dir($id);
    foreach ($A['videos'] as $v){
      $p = $dir . '/' . basename((string)($v['file'] ?? ''));
      if (is_file($p)){ $freed += (int)@filesize($p); @unlink($p); }
    }
    $n = count($A['videos']);
    $A['videos'] = [];
    $A['videos_pruned'] = true;
    applicant_log($A, 'system', $n . ' video answers removed after ' . APPLICANT_VIDEO_KEEP_DAYS . ' days (passed applicant). The application itself is kept.', 'system', 'Housekeeping');
    save_applicant($A);
  }
  return $freed;
}

/** Total bytes the applicant videos and files are using right now. */
function applicant_storage_bytes(){
  $root = applicant_private_root();
  if (!is_dir($root)) return 0;
  $sum = 0;
  $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
  foreach ($it as $f){ if ($f->isFile()) $sum += $f->getSize(); }
  return $sum;
}

function applicant_soft_delete($id){
  if (!applicant_valid_id($id)) return false;
  $dir = applicant_data_dir() . '/' . $id;
  if (function_exists('portal_trash')) portal_trash($dir);
  else { foreach (glob($dir . '/*') ?: [] as $f) @unlink($f); @rmdir($dir); }
  $priv = applicant_private_dir($id);
  if (is_dir($priv) && function_exists('portal_trash')) portal_trash($priv);
  $idx = array_values(array_filter(applicants_index(), fn($x) => $x !== $id));
  save_applicants_index($idx);
  return true;
}

/** Applications waiting on the office: video complete but not yet looked at, and stale no-video. */
function applicant_attention(){
  $out = ['ready'=>[], 'waiting'=>[]];
  foreach (applicants_visible() as $A){
    $s = $A['stage'] ?? 'new';
    if (in_array($s, ['hired','passed'], true)) continue;
    $n = applicant_video_count($A);
    $total = applicant_question_count($A);
    if ($n >= $total && in_array($s, ['new','video'], true)) $out['ready'][] = $A;
    elseif ($s === 'new' && $n === 0 && (int)($A['created'] ?? 0) < time() - 2 * 86400) $out['waiting'][] = $A;
  }
  return $out;
}
