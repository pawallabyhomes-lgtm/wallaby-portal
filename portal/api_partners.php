<?php
/* ==========================================================================
   api_partners.php  -  pack v3.9, 2026-10-05
   --------------------------------------------------------------------------
   The trade partner search (a scheduled Claude task, every two days) kept
   finding good names and could never put them on the board, because it went
   through Winston's browser login and that login expires. This gives it its
   own way in through api.php, with its OWN key that can do nothing else:

     GET  api.php?what=partners          every partner on the board (for the
                                          duplicate check) + the category list
     POST act=partner_add                 one new prospect, always in Applied,
                                          source "Research", never emailed
                                          TX1: trades must be ids from trade_list;
                                          other words go in trade_other

   The partners key lives outside the web root in
   wallaby-secure/partners-api-key.php (the v3.9 installer makes it). Delete
   that file and the door is shut. The main api key may use these two calls as
   well; the partners key may use nothing else (anything else answers 404).
   Nothing here deletes, approves, contacts anyone or touches a job.
   ========================================================================== */

if (!function_exists('api_partners_key')) {

function api_partners_key_file(){
  $dir = function_exists('wt_key_file') ? dirname(wt_key_file()) : (dirname(dirname(__DIR__)) . '/wallaby-secure');
  return $dir . '/partners-api-key.php';
}

function api_partners_key(){
  $f = api_partners_key_file();
  if (!is_file($f)) return '';
  $k = include $f;
  return is_string($k) ? trim($k) : '';
}

/* Lower-case letters and digits only, without LLC / Inc / Co / "and" and the like:
   "Gibbs Excavating & Grading, LLC" and "Gibbs Excavating and Grading" both -> "gibbsexcavatinggrading". */
function api_partners_norm_company($s){
  $s = strtolower(str_replace('&', ' and ', (string)$s));
  $s = preg_replace('/\b(llc|l\.l\.c|inc|co|corp|company|ltd|pllc|and|the)\b\.?/', ' ', $s);
  return preg_replace('/[^a-z0-9]/', '', $s);
}

function api_partners_list(){
  $out = [];
  foreach (partners_index() as $id) {
    $p = load_partner($id); if (!$p) continue;
    $out[] = [
      'id' => $p['id'], 'company' => (string)($p['company'] ?? ''), 'name' => (string)($p['contact']['name'] ?? ''),
      'phone' => (string)($p['contact']['phone'] ?? ''), 'email' => (string)($p['contact']['email'] ?? ''),
      'kind' => (string)($p['kind'] ?? 'trade'), 'trades' => array_values((array)($p['trades'] ?? [])),
      'service_areas' => (string)($p['service_areas'] ?? ''), 'stage' => (string)($p['stage'] ?? ''),
      'source' => (string)($p['source'] ?? ''), 'created' => date('Y-m-d', (int)($p['created'] ?? 0)),
      'tier' => function_exists('partner_tier') ? partner_tier($p) : '',   // v1.7: approved | not_approved | unapproved
    ];
  }
  return $out;
}

function api_partners_dupe(array $in){
  $co = api_partners_norm_company($in['company'] ?? '');
  $ph = function_exists('partner_norm_phone') ? partner_norm_phone($in['phone'] ?? '') : preg_replace('/\D/', '', (string)($in['phone'] ?? ''));
  $em = function_exists('partner_norm_email') ? partner_norm_email($in['email'] ?? '') : strtolower(trim((string)($in['email'] ?? '')));
  foreach (api_partners_list() as $o) {
    $why = [];
    if ($co !== '' && strlen($co) >= 4 && $co === api_partners_norm_company($o['company'])) $why[] = 'company';
    $oph = function_exists('partner_norm_phone') ? partner_norm_phone($o['phone']) : preg_replace('/\D/', '', $o['phone']);
    if ($ph !== '' && strlen($ph) >= 10 && $ph === $oph) $why[] = 'phone';
    if ($em !== '' && $em === strtolower(trim($o['email']))) $why[] = 'email';
    if ($why) return ['id' => $o['id'], 'company' => $o['company'], 'stage' => $o['stage'], 'why' => $why];
  }
  return null;
}

function api_partners_add(array $b){
  $company = trim(mb_substr((string)($b['company'] ?? ''), 0, 120));
  if ($company === '') return ['ok' => false, 'error' => 'company is required.'];
  // TX1 (Winston, 9 Dec 2026): trades are ids from the one trade list (GET api.php?what=partners gives trade_list;
  // so does tradelist.php). Anything else is refused, by name, so an automated run cannot silt the list up again.
  // Words that fit no trade go in trade_other: a person sorts them; they never become a trade.
  if (!function_exists('tl_ids') || !tl_ids()) return ['ok' => false, 'http' => 503, 'error' => 'The trade list is not available right now. Nothing was added. Try again later.'];
  $raw = $b['trades'] ?? [];
  if (!is_array($raw)) $raw = array_slice(preg_split('/\s*[,;|\n]+\s*/u', mb_substr((string)$raw, 0, 4000)), 0, 200);   // all 52 ids fit; no 25-item cap
  if (!function_exists('tl_check')) return ['ok' => false, 'error' => 'The trade list is not available. Nothing was added.'];
  [$ids, $bad] = tl_check($raw);
  if ($bad) return ['ok' => false, 'error' => 'Not on the trade list: "' . implode('", "', array_map(fn($x) => mb_substr((string)$x, 0, 80), array_slice($bad, 0, 10))) . '"' . (count($bad) > 10 ? ' and ' . (count($bad) - 10) . ' more' : '') . '. Send trade ids from trade_list (GET api.php?what=partners). Words that fit no trade go in trade_other. Nothing was added.', 'bad_trades' => array_slice($bad, 0, 50)];
  $to = $b['trade_other'] ?? '';
  if (is_array($to)) $to = implode(', ', array_filter(array_map(fn($x) => is_scalar($x) ? (string)$x : '', $to), 'strlen'));
  $other = trim(mb_substr(preg_replace('/\s+/u', ' ', is_scalar($to) ? (string)$to : ''), 0, 300));
  if (!$ids && $other === '') return ['ok' => false, 'error' => 'trades is required: at least one trade id from trade_list, or the words in trade_other for a person to sort. Nothing was added.'];
  $trades = implode(', ', $ids);
  $in = [
    'company' => $company,
    'name' => (string)($b['name'] ?? ''), 'email' => (string)($b['email'] ?? ''), 'phone' => (string)($b['phone'] ?? ''),
    'trades' => (string)$trades, 'trade_other' => $other, 'service_areas' => (string)($b['service_areas'] ?? ''),
    'work_link' => (string)($b['website'] ?? ($b['work_link'] ?? '')), 'license_number' => (string)($b['license_number'] ?? ''),
    'kind' => in_array($b['kind'] ?? '', ['trade', 'professional', 'supplier'], true) ? $b['kind'] : (function_exists('tl_kind_for') && $ids ? tl_kind_for($ids) : 'trade'),
    'cats' => is_array($b['cats'] ?? null) ? array_map('strval', $b['cats']) : [],
    'source' => 'Research', 'source_detail' => 'Claude trade partner search',
  ];
  $d = api_partners_dupe($in);
  if ($d) return ['ok' => false, 'error' => 'Already on the board.', 'duplicate' => $d];

  $p = partner_create($in, ['source_side' => 'system', 'notify' => false]);
  if (!$p) return ['ok' => false, 'error' => 'Could not save the partner.'];

  $notes = trim(mb_substr((string)($b['notes'] ?? ''), 0, 3800));
  if (stripos($notes, 'PROSPECT') !== 0) $notes = 'PROSPECT, not contacted. ' . date('j M Y') . '.' . ($notes !== '' ? ' ' . $notes : '');
  $p['notes'] = $notes;
  if (($p['stage'] ?? '') !== 'applied' && function_exists('partner_set_stage')) partner_set_stage($p, 'applied');
  if (function_exists('partner_log')) partner_log($p, 'note', 'Added by the trade partner search. Not contacted.', 'system', 'Research');
  save_partner($p);
  return ['ok' => true, 'id' => $p['id'], 'stage' => $p['stage'], 'company' => $p['company']];
}

/* Called from api.php after the key and the rate limit. Always ends the request through $out when it handles something. */
function api_partners_handle($scope, $method, $what, $body, $out){
  $mine = ($method === 'GET' && $what === 'partners') || ($method === 'POST' && $what === 'partner_add');
  if (!$mine) {
    if ($scope === 'partners') $out(['ok' => false, 'error' => 'Not found.'], 404);   // the partners key can do nothing else
    return;
  }
  if (!function_exists('partner_create') && is_file(__DIR__ . '/partner_lib.php')) require_once __DIR__ . '/partner_lib.php';
  if (!function_exists('cat_all') && is_file(__DIR__ . '/category_lib.php')) require_once __DIR__ . '/category_lib.php';
  if (!function_exists('partner_create')) $out(['ok' => false, 'error' => 'Partners are not available.'], 503);

  if ($what === 'partners') {
    $cats = function_exists('cat_all') ? array_map(fn($c) => ['id' => (string)($c['id'] ?? ''), 'name' => (string)($c['name'] ?? ($c['label'] ?? ''))], cat_all()) : [];
    $list = api_partners_list();
    $out(['ok' => true, 'count' => count($list), 'partners' => $list, 'cats' => $cats] + (function_exists('tl_public') ? ['trade_list' => tl_public()] : []));   // TX1: the ids partner_add takes
  }
  $r = api_partners_add(is_array($body) ? $body : []);
  $out($r, $r['ok'] ? 200 : (isset($r['http']) ? (int)$r['http'] : (isset($r['duplicate']) ? 409 : 400)));
}

}
