<?php
if (PHP_SAPI !== 'cli' && basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === basename(__FILE__)){ http_response_code(404); exit('Not found.'); }   // a library, never a page
// tradelist_lib.php - change TX1 (Winston, 9 Dec 2026): ONE trade list for the website and the portal.
//
// Measured 9 Dec on 404 live partners: the board's trade filter held 358 options, 271 used once, many of them
// fragments of sentences ("berms)", "ships nationwide)"). Three places held trade data and none agreed: the website's
// 14 chips plus a free-text box that was split on commas into "trades", the board's distinct() of every word ever
// saved, and an API that took any string.
//
// The model (agreed 9 Dec): one list of 52 trades in trades.json, each with a stable id. A partner record stores ids
// and nothing else. Two views over it: View A (applicant_group, 14 groups, each trade in exactly one) for the website
// form and the partner edit screen; View B (pm_stages, 10 job stages, a trade may sit in several) for the board
// filter and bid requests. A view is never stored on a record. Words that fit no trade go to a review note
// (trade_other) for a person to sort; they never become a trade.
//
// No other code is needed to read the list: this file stands alone (tradelist.php serves it to the website).

if (!function_exists('tl_data')){

function tl_file(){ return defined('PORTAL_TRADELIST_FILE') ? (string)PORTAL_TRADELIST_FILE : (__DIR__ . '/trades.json'); }

/** The whole list, read once per request. An unreadable file gives an empty list (and every check then refuses). */
function tl_data(){
  static $d = null;
  if ($d !== null) return $d;
  $j = @json_decode((string)@file_get_contents(tl_file()), true);
  if (!is_array($j) || !is_array($j['trades'] ?? null)) { error_log('WallabyPortal TX1: trades.json is missing or broken'); return $d = ['groups' => [], 'stages' => [], 'trades' => [], 'version' => 0]; }
  $d = ['version' => (int)($j['version'] ?? 0), 'groups' => array_values((array)($j['groups'] ?? [])), 'stages' => array_values((array)($j['stages'] ?? [])), 'trades' => []];
  foreach ($j['trades'] as $t){
    if (!is_array($t) || !is_string($t['id'] ?? null) || !preg_match('/^[a-z0-9-]{2,40}$/', $t['id'])) continue;
    $d['trades'][] = ['id' => $t['id'], 'label' => (string)($t['label'] ?? $t['id']), 'applicant_group' => (string)($t['applicant_group'] ?? ''),
                      'pm_stages' => array_values(array_map('strval', (array)($t['pm_stages'] ?? []))), 'old_names' => array_values(array_map('strval', (array)($t['old_names'] ?? [])))];
  }
  return $d;
}
function tl_trades(){ return tl_data()['trades']; }
function tl_groups(){ return tl_data()['groups']; }
function tl_stages(){ return tl_data()['stages']; }
function tl_ids(){ return array_column(tl_trades(), 'id'); }
function tl_get($id){ foreach (tl_trades() as $t) if ($t['id'] === (string)$id) return $t; return null; }
function tl_is_id($v){ return is_string($v) && tl_get($v) !== null; }
/** The label for an id; '' when it is not one of the list. */
function tl_label($id){ $t = tl_get($id); return $t ? $t['label'] : ''; }
/** How a stored value reads on screen: its label if it is an id, else the value as it is (an old record, before the migration). */
function tl_show($v){ $l = tl_label((string)$v); return $l !== '' ? $l : (string)$v; }
/** tl_show for a list: what people read. */
function tl_show_all($list){ return array_map('tl_show', array_values((array)$list)); }
/** The one key for a value: its id when it names a trade (old names too), else the words as they are. */
function tl_canon($v){ $id = tl_find($v); return $id !== '' ? $id : trim((string)$v); }
/** Ids and names together, for search boxes and keyword checks. */
function tl_words($list){ $o = []; foreach ((array)$list as $v){ $o[] = (string)$v; $l = tl_label((string)$v); if ($l !== '') $o[] = $l; } return implode(' ', $o); }

/** The id a value names: an id, or (any case) a trade's label, or one of the labels the old website form sent. '' = none. */
function tl_find($v){
  $v = trim((string)$v);
  if ($v === '') return '';
  if (tl_is_id($v)) return $v;
  $k = mb_strtolower(preg_replace('/\s+/u', ' ', $v));
  foreach (tl_trades() as $t){
    if (mb_strtolower($t['label']) === $k) return $t['id'];
    foreach ($t['old_names'] as $o) if (mb_strtolower($o) === $k) return $t['id'];
  }
  return '';
}
/** Office typing, until the edit screen has the list (TX2): a value that names a trade becomes its id; anything else
 *  stays as typed (an old record keeps its words until the migration). */
function tl_resolve_keep(array $values){
  $out = [];
  foreach ($values as $v){ $v = trim((string)$v); if ($v === '') continue; $id = tl_find($v); $x = $id !== '' ? $id : $v; if (!in_array($x, $out, true)) $out[] = $x; }
  return $out;
}
/** Strict check for the API: ids only. Returns [ids in list order, the values that are not ids]. */
function tl_check(array $values){
  $ids = []; $bad = [];
  foreach ($values as $v){
    if (!is_scalar($v)) { $bad[] = '(not text)'; continue; }
    $v = trim((string)$v);
    if ($v === '') continue;
    if (tl_is_id($v)) $ids[] = $v; else $bad[] = mb_substr($v, 0, 60);
  }
  return [tl_sort($ids), array_values(array_unique($bad))];
}
/** Ids once each, in the list's own order. */
function tl_sort(array $ids){
  $want = array_flip(array_map('strval', $ids));
  return array_values(array_filter(tl_ids(), fn($id) => isset($want[$id])));
}
/** The kind of partner a set of trades points at: professional or supplier when every trade is one, else trade. */
function tl_kind_for(array $ids){
  $kinds = [];
  foreach (tl_groups() as $g) $kinds[(string)($g['id'] ?? '')] = (string)($g['kind'] ?? 'trade');
  $seen = [];
  foreach ($ids as $id){ $t = tl_get($id); if ($t) $seen[$kinds[$t['applicant_group']] ?? 'trade'] = 1; }
  if (count($seen) === 1) return array_key_first($seen);
  return 'trade';
}
/** The list as the website and the API read it (no old names: those are only for reading the old form). */
function tl_public(){
  $d = tl_data();
  return ['version' => $d['version'], 'groups' => $d['groups'], 'stages' => $d['stages'],
          'trades' => array_map(fn($t) => ['id' => $t['id'], 'label' => $t['label'], 'applicant_group' => $t['applicant_group'], 'pm_stages' => $t['pm_stages']], $d['trades'])];
}

}
