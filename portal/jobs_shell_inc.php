<?php
// jobs_shell_inc.php (v3.1, v3.4 adds the next to-do) - included by admin.php on the Jobs page, just before the section list prints.
// Turns the card stack into the "list and record" screen: a rail down the left, one row per job in the
// middle, the client's record on the right. Every card, form and button the page already prints is still
// printed; the script moves them into the new places, it does not re-make them.
// Switch off: add ?classic=1 to the address for one page load, or define('PORTAL_JOBS_SHELL_OFF', true) in config.php.
if (defined('PORTAL_JOBS_SHELL_OFF') && PORTAL_JOBS_SHELL_OFF) return;
if (!empty($_GET['classic'])) return;
if (!isset($ready, $sent, $active, $archived)) return;
$notnow = isset($notnow) && is_array($notnow) ? $notnow : [];

$__e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$__day = function($ymd){ $t = $ymd !== '' ? strtotime((string)$ymd) : false; return $t ? (int)round((strtotime(date('Y-m-d', $t)) - strtotime('today')) / 86400) : null; };
$__rec = function(array $j, string $list) use ($__day){
  $q = is_array($j['quote'] ?? null) ? $j['quote'] : [];
  $qs = (string)($q['status'] ?? '');
  $amt = 0.0;
  if ($q && function_exists('quote_client_base')){ try { $amt = (float)quote_client_base($q); } catch (Throwable $e){ $amt = 0.0; } }
  $sentTs = strtotime((string)($q['published_ts'] ?? $q['published'] ?? '')) ?: 0;
  $fu = is_array($j['followup'] ?? null) ? $j['followup'] : [];
  $nn = is_array($j['notnow'] ?? null) ? $j['notnow'] : [];
  $tt = function_exists('money_totals') ? money_totals($j) : ['total' => 0, 'paid' => 0, 'balance' => 0];
  $acts = is_array($j['activity'] ?? null) ? $j['activity'] : [];
  $hist = [];
  foreach (array_slice(array_reverse($acts), 0, 8) as $a) $hist[] = ['t' => (string)($a['text'] ?? ''), 'd' => (string)($a['date'] ?? '')];
  $msgs = $j['messages'] ?? []; $newMsg = ($msgs && count($msgs) > ($j['msgs_seen_n'] ?? 0) && (end($msgs)['from'] ?? 'client') !== 'owner');
  $sig = 0; foreach (($j['sections'] ?? []) as $sc) foreach (($sc['items'] ?? []) as $it) if (!empty($it['sig_req']) && empty($it['approval'])) $sig++;
  $brand = function_exists('job_brand') ? (string)(job_brand($j)['name'] ?? '') : '';
  $cover = function_exists('job_cover_url') ? (string)job_cover_url($j) : '';
  $nudges = is_array($q['nudges'] ?? null) ? $q['nudges'] : [];
  $cr = trim((string)($j['created'] ?? '')); $crTs = ctype_digit($cr) ? (int)$cr : (strtotime($cr) ?: 0);   // some jobs carry created as a unix stamp
  return [
    'slug' => (string)$j['slug'], 'name' => (string)($j['name'] ?? ''), 'list' => $list, 'brand' => $brand, 'cover' => $cover,
    'client' => (string)($j['client'] ?? ''), 'phone' => (string)($j['client_phone'] ?? ''), 'email' => (string)($j['client_email'] ?? ''), 'address' => (string)($j['client_address'] ?? ''),
  ] + (function_exists('tc1_jobs_row') ? tc1_jobs_row($j) : []) + [   // TC1: Client 2 on the Jobs list
    'created' => $crTs ? date('M j, Y', $crTs) : $cr, 'createdDays' => $crTs ? $__day(date('Y-m-d', $crTs)) : null,
    'qs' => $qs, 'amt' => $amt, 'sent' => $sentTs ? date('M j', $sentTs) : '', 'sentDays' => $sentTs ? $__day(date('Y-m-d', $sentTs)) : null,
    'exp' => !empty($q['expires']) && strtotime((string)$q['expires']) ? date('M j', strtotime((string)$q['expires'])) : '', 'expDays' => $__day((string)($q['expires'] ?? '')),
    'nudges' => count($nudges), 'nudgeLast' => $nudges ? (string)(end($nudges)['ts'] ?? '') : '', 'model' => (string)($q['model_label'] ?? ''),
    'opened' => (string)($j['client_last_view'] ?? ''),
    'fu' => $fu ? ['date' => (string)($fu['date'] ?? ''), 'days' => $__day((string)($fu['date'] ?? '')), 'note' => (string)($fu['note'] ?? '')] : null,
    'nn' => $nn ? ['date' => (string)($nn['date'] ?? ''), 'days' => $__day((string)($nn['date'] ?? '')), 'note' => (string)($nn['note'] ?? ''), 'set' => (string)($nn['set'] ?? '')] : null,
    'won' => !empty($j['won']) ? (string)($j['won']['date'] ?? '') : '', 'lost' => !empty($j['lost']) ? (string)($j['lost']['label'] ?? 'no reason') : '', 'lostNote' => !empty($j['lost']) ? (string)($j['lost']['note'] ?? '') : '', 'lostDate' => !empty($j['lost']) ? (string)($j['lost']['date'] ?? '') : '',
    'total' => (float)($tt['total'] ?? 0), 'paid' => (float)($tt['paid'] ?? 0), 'balance' => (float)($tt['balance'] ?? 0),
    'newMsg' => $newMsg, 'sig' => $sig, 'hist' => $hist,
  ] + (function_exists('sm1_row') ? sm1_row($j) : []) + [   // SM1: where the job is (stg) and a stage set by hand (pin)
    // v3.4: the job's next open to-do (not a follow-up: those already show above), so Next step reads from one list
    'todo' => (function_exists('todos_next_for_job') && ($__nt = todos_next_for_job((string)$j['slug'])) && empty($__nt['follow'])) ? ['t' => (string)$__nt['t'], 'due' => (string)$__nt['due'], 'days' => $__nt['days'], 'who' => (string)$__nt['who']] : null,
  ];
};
$__jobs = [];
foreach ($active as $j) $__jobs[] = $__rec($j, 'active');
foreach ($sent as $j) $__jobs[] = $__rec($j, 'sent');
foreach ($ready as $j) $__jobs[] = $__rec($j, 'ready');
foreach ($notnow as $j) $__jobs[] = $__rec($j, 'notnow');
foreach ($archived as $j) $__jobs[] = $__rec($j, 'archived');
$__cfg = [
  'jobs' => $__jobs,
  'order' => (string)($dsort ?? 'new'),
  'me' => function_exists('user_first_name') ? (string)user_first_name() : '',
  'today' => date('Y-m-d'),
  'v' => '3.4',
] + ((function_exists('sm1_on') && sm1_on() && is_file(__DIR__ . '/sm1.js')) ? ['sm1' => ['csrf' => (string)($csrf ?? '')]] : []);   // SM1: the form token for a move (nothing when SM1 is off)
$__v = @filemtime(__DIR__ . '/jobs_shell.js') ?: 1;
$__vc = @filemtime(__DIR__ . '/jobs_shell.css') ?: 1;   // its own stamp, so a css-only change still reaches the browser
?>
<script>window.WP_JOBS=<?=json_encode($__cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR)?>;</script>
<link rel="stylesheet" href="jobs_shell.css?v=<?=$__vc?>">
<?php if (function_exists('sm1_on') && sm1_on() && is_file(__DIR__ . '/sm1.js')){ /* SM1: loads before jobs_shell.js */ ?><link rel="stylesheet" href="sm1.css?v=<?=@filemtime(__DIR__ . '/sm1.css') ?: 1?>">
<script src="sm1.js?v=<?=@filemtime(__DIR__ . '/sm1.js') ?: 1?>" defer></script>
<?php } ?>
<script src="jobs_shell.js?v=<?=$__v?>" defer></script>
<?php
