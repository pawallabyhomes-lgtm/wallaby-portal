<?php
if (PHP_SAPI !== 'cli' && basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === basename(__FILE__)){ http_response_code(404); exit('Not found.'); }   // a library, never a page
// psearch_lib.php - change PS1 (Winston, 10 Dec 2026): the partner search finds close matches, not just exact spelling.
//
// Why: "Chabdellaine" found nothing although "Chapdelaine & Associates" is in the directory, and "Chapdelaine and
// Associates" found nothing because the record says "&". The old search was one lower-case substring test.
//
// The rules (Winston's, 10 Dec):
//   1. Case, punctuation and extra spaces do not count. "&" and "and" are the same. LLC, Inc, Co (and the like) do not count.
//   2. The search is split into words. Each word is matched on its own, in any order, across company, contact name,
//      trade or discipline, role, email, phone and service areas. Every word must match somewhere.
//   3. A word of 5 or more letters may be 1 letter off (2 letters off from 8 letters up), or sound the same (metaphone).
//   4. Exact matches first, then close matches.
//   6. Nothing at all: "Did you mean...?" with the 3 closest names.
// The directory is about 400 people, so this runs in PHP on every search.
//
// One matcher for every partner search: partners.php calls ps_search() directly; the pickers on a job's Team tab and on
// Bid requests ask psearch.php, which calls the same function.

if (!function_exists('ps_search')){

/** Words that never count, on either side. */
define('PS_DROP', ['and', 'llc', 'pllc', 'llp', 'lp', 'inc', 'incorporated', 'co', 'company', 'corp', 'corporation', 'ltd', 'the']);

/** How much a field counts when it is where a word matched (lower ranks higher). */
define('PS_FIELDS', ['company' => 0, 'name' => 0, 'role' => 1, 'trade' => 1, 'email' => 2, 'phone' => 2, 'area' => 2, 'jobs' => 2]);   // jobs: the Team tab's "Worked with you on"

/** Lower case, accents folded, "&" to "and", anything but letters and digits to one space. */
function ps_norm($s){
  $s = (string)$s;
  if ($s === '') return '';
  $intl = class_exists('Normalizer');
  if ($intl){ $n = Normalizer::normalize($s, Normalizer::FORM_D); if (is_string($n)) $s = preg_replace('/\p{Mn}+/u', '', $n) ?? $s; }
  $s = mb_strtolower($s, 'UTF-8');
  $s = strtr($s, ['á'=>'a','à'=>'a','â'=>'a','ä'=>'a','ã'=>'a','å'=>'a','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','í'=>'i','ì'=>'i','î'=>'i','ï'=>'i',
    'ó'=>'o','ò'=>'o','ô'=>'o','ö'=>'o','õ'=>'o','ø'=>'o','ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','ñ'=>'n','ç'=>'c','ý'=>'y','ÿ'=>'y','œ'=>'oe','æ'=>'ae','ß'=>'ss']);   // by hand too: the server may not have PHP's intl, and some letters do not come apart
  $s = str_replace('&', ' and ', $s);
  $s = preg_replace("/['\x{2019}]/u", '', $s) ?? $s;            // O'Neil and O'Neil's are one word
  $s = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s) ?? '';
  return trim($s);
}

/** The words of a text that count. */
function ps_words($s){
  $n = ps_norm($s);
  if ($n === '') return [];
  return array_values(array_filter(explode(' ', $n), fn($w) => $w !== '' && !in_array($w, PS_DROP, true)));
}

/** The words of a search. A search of only dropped words ("LLC") still searches for them. */
function ps_query_words($q){
  $w = ps_words($q);
  if (!$w){ $n = ps_norm($q); $w = $n === '' ? [] : explode(' ', $n); }
  // a phone typed with the country code: +1 615 799 0142, or 16157990142
  if (count($w) > 1 && $w[0] === '1' && ctype_digit((string)$w[1])) array_shift($w);
  foreach ($w as $i => $x) if (strlen($x) === 11 && $x[0] === '1' && ctype_digit($x)) $w[$i] = substr($x, 1);
  $out = [];
  foreach ($w as $x) if (!in_array($x, $out, true)) $out[] = $x;
  return array_slice($out, 0, 8);
}

/** A light stem, so surveyor, surveying and survey meet, and roofer and roofing. Digits are left alone. */
function ps_stem($w){
  static $memo = [];
  if (isset($memo[$w])) return $memo[$w];
  $s = $w;
  if (!preg_match('/^\d+$/', $s)){
    if (strlen($s) > 4 && str_ends_with($s, 'ies')) $s = substr($s, 0, -3) . 'y';
    elseif (strlen($s) > 4 && str_ends_with($s, 'sses')) $s = substr($s, 0, -2);
    elseif (strlen($s) > 3 && str_ends_with($s, 's') && !str_ends_with($s, 'ss') && !str_ends_with($s, 'us')) $s = substr($s, 0, -1);
    foreach (['ion', 'ing', 'ers', 'ors', 'er', 'or', 'ed'] as $suf){
      if (strlen($s) - strlen($suf) >= 3 && str_ends_with($s, $suf)){ $s = substr($s, 0, -strlen($suf)); break; }
    }
  }
  return $memo[$w] = $s;
}

/** Sounds-like code. Only plain letters count; short codes are too common to mean anything. */
function ps_sound($w){
  static $memo = [];
  if (isset($memo[$w])) return $memo[$w];
  $a = preg_replace('/[^a-z]/', '', $w) ?? '';
  return $memo[$w] = ($a === '' ? '' : (string)metaphone($a));
}

/** One searchable record: key, the name to show, and its fields (see PS_FIELDS). */
function ps_doc($key, $label, array $f){
  return ['key' => (string)$key, 'label' => (string)$label, 'f' => $f];
}

/** A trade partner record from the directory. */
function ps_partner_doc($P, $key = null){
  $c = (array)($P['contact'] ?? []);
  $trades = (array)($P['trades'] ?? []);
  $tw = function_exists('tl_show_all') ? tl_show_all($trades) : array_map('strval', $trades);
  if (function_exists('cat_labels')) $tw = array_merge($tw, cat_labels($P));
  if (function_exists('dir_kind_label')) $tw[] = dir_kind_label($P);
  $company = trim((string)($P['company'] ?? '')); $name = trim((string)($c['name'] ?? ''));
  return ps_doc($key ?? (string)($P['id'] ?? ''), $company !== '' ? $company : ($name !== '' ? $name : (string)($P['id'] ?? '')), [
    'company' => $company, 'name' => $name, 'role' => (string)($c['role'] ?? ''), 'trade' => implode(', ', $tw),
    'email' => (string)($c['email'] ?? ''), 'phone' => (string)($c['phone'] ?? ''), 'area' => (string)($P['service_areas'] ?? ''),
  ]);
}

/** A person from people_directory() (a job's Team tab). With $full, a directory card gives the whole record (service
 *  areas too); without it (a Sales login, which cannot open Trade partners) only what the Team tab shows is searched. */
function ps_person_doc(array $p, $full = true){
  $jobs = implode(', ', array_map('strval', (array)($p['jobs'] ?? [])));
  $rid = (string)($p['roster_id'] ?? '');
  if ($full && $rid !== '' && function_exists('partner_valid_id') && partner_valid_id($rid) && function_exists('load_partner')){
    $P = load_partner($rid);
    if ($P){
      $d = ps_partner_doc($P, (string)$p['key']);
      $nm = trim((string)($p['name'] ?? '')); $co = trim((string)($d['f']['company'] ?? ''));
      $d['label'] = $nm === '' ? $d['label'] : ($co !== '' && stripos($co, $nm) === false && stripos($nm, $co) === false ? $nm . ', ' . $co : $nm);   // a person, and who they work for
      // a detail typed on a job team that the card does not have still counts
      foreach (['role', 'company', 'phone', 'email'] as $k){
        $v = trim((string)($p[$k] ?? ''));
        if ($v !== '' && stripos((string)($d['f'][$k] ?? ''), $v) === false) $d['f'][$k] = trim(($d['f'][$k] ?? '') . ' ' . $v);
      }
      $d['f']['jobs'] = $jobs;
      return $d;
    }
  }
  $tw = function_exists('tl_show_all') ? tl_show_all((array)($p['trades'] ?? [])) : array_map('strval', (array)($p['trades'] ?? []));
  return ps_doc((string)($p['key'] ?? ''), (string)($p['name'] ?? ''), [
    'company' => (string)($p['company'] ?? ''), 'name' => (string)($p['name'] ?? ''), 'role' => (string)($p['role'] ?? ''),
    'trade' => implode(', ', $tw), 'email' => $full ? (string)($p['email'] ?? '') : '', 'phone' => $full ? (string)($p['phone'] ?? '') : '', 'area' => '', 'jobs' => $jobs,
  ]);
}

/** The words of one record, each with where it came from. A phone also gives its digits in one run. */
function ps_tokens(array $doc){
  $t = [];
  foreach (PS_FIELDS as $fk => $wt){
    $v = (string)($doc['f'][$fk] ?? '');
    if ($v === '') continue;
    foreach (ps_words($v) as $w) if (strlen($w) <= 60) $t[] = [$w, $wt];
    if ($fk === 'phone'){
      $d = preg_replace('/\D+/', '', $v) ?? '';
      if (strlen($d) >= 7){ $t[] = [$d, $wt]; if (strlen($d) === 11 && $d[0] === '1') $t[] = [substr($d, 1), $wt]; }
    }
  }
  return $t;
}

/** How one search word meets one record word: [0, 0] the whole word, [0, 1] its start or the same stem, [1, distance]
 *  close, or null. $inside: letters inside the word count as close (company and name words only, so "ford" does not
 *  bring in every partner that serves Rutherford). */
function ps_word_match($w, $r, $inside = false){
  if ($r === $w) return [0, 0];
  if (str_starts_with($r, $w)) return [0, 1];
  $digits = ctype_digit($w);
  if ($digits) return (ctype_digit($r) && strlen($w) >= 3 && strpos($r, $w) !== false) ? [0, 1] : null;
  if (ctype_digit($r)) return null;
  $sw = ps_stem($w); $sr = ps_stem($r);
  if ($sw === $sr && strlen($sw) >= 3) return [0, 1];
  $short = strlen($sw) <= strlen($sr) ? $sw : $sr; $long = $short === $sw ? $sr : $sw;
  if (strlen($short) >= 4 && strlen($long) - strlen($short) <= 1 && str_starts_with($long, $short)) return [0, 1];
  if ($inside && strlen($w) >= 4 && strpos($r, $w) !== false) return [1, 1];   // inside a name ("roofing" in ABCRoofing): close
  // close: 5 letters or more, 1 letter off (2 from 8 letters), or the same sound
  $lw = strlen($w);
  if ($lw < 5 || strlen($r) < 4) return null;
  $allow = $lw >= 8 ? 2 : 1;
  $best = 99;
  if (abs(strlen($r) - $lw) <= $allow) $best = levenshtein($w, $r);
  if (strlen($r) > $lw) $best = min($best, levenshtein($w, substr($r, 0, $lw)));   // still typing a longer word
  if ($best <= $allow) return [1, $best];
  $a = ps_sound($w);
  if (strlen($a) >= 3 && $a === ps_sound($r)) return [1, $allow];
  return null;
}

/**
 * The search. $docs from ps_doc(). Returns:
 *   words    the search words that counted
 *   exact    keys whose every word matched exactly, best first
 *   close    keys with every word matched and at least one close, best first
 *   suggest  [['key','label'], ...] the closest names (up to $nSuggest), for "Did you mean...?"; always filled
 */
function ps_search(array $docs, $q, $nSuggest = 3){
  $words = ps_query_words($q);
  $out = ['words' => $words, 'exact' => [], 'close' => [], 'suggest' => []];
  if (!$words) return $out;
  $ex = []; $cl = [];
  foreach (array_values($docs) as $i => $doc){
    $toks = ps_tokens($doc);
    $tier = 0; $dist = 0; $wt = 0; $all = true;
    foreach ($words as $w){
      $hit = null;
      foreach ($toks as [$r, $rw]){
        $m = ps_word_match($w, $r, $rw === 0);
        if ($m === null) continue;
        $cand = [$m[0], $rw, $m[1]];   // the same order the results are ranked in: exact, then where, then how close
        if ($hit === null || $cand < $hit) $hit = $cand;
        if ($hit === [0, 0, 0]) break;
      }
      if ($hit === null){ $all = false; break; }
      $tier = max($tier, $hit[0]); $wt += $hit[1]; $dist += $hit[2];
    }
    if (!$all) continue;
    if ($tier === 0) $ex[] = [$wt, $dist, $i, $doc['key']];
    else $cl[] = [$dist, $wt, $i, $doc['key']];
  }
  sort($ex); sort($cl);
  $out['exact'] = array_map(fn($x) => $x[3], $ex);
  $out['close'] = array_map(fn($x) => $x[3], $cl);
  $out['suggest'] = ps_suggest($docs, $words, $nSuggest);
  return $out;
}

/** The closest names to the search, by letters off, whole name or one of its words. */
function ps_suggest(array $docs, array $words, $n = 3){
  $qs = implode(' ', $words);
  if ($qs === '' || $n < 1) return [];
  $rank = [];
  foreach (array_values($docs) as $i => $doc){
    if (trim((string)$doc['label']) === '') continue;
    $cands = [];
    foreach (['company', 'name'] as $fk){
      $ws = ps_words($doc['f'][$fk] ?? '');
      if (!$ws) continue;
      $cands[] = implode(' ', $ws);
      foreach ($ws as $x) if (strlen($x) >= 3) $cands[] = $x;
    }
    $cands[] = implode(' ', ps_words($doc['label']));
    $best = 9.0;
    foreach (array_unique($cands) as $c){
      if ($c === '' || strlen($c) > 200 || strlen($qs) > 200) continue;
      $best = min($best, levenshtein($qs, $c) / max(strlen($qs), strlen($c)));
    }
    if ($best < 9.0) $rank[] = [$best, mb_strtolower($doc['label']), $i, $doc];
  }
  usort($rank, fn($a, $b) => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);
  $out = []; $seen = [];
  foreach ($rank as $r){
    $lk = $r[1];
    if (isset($seen[$lk])) continue;
    $seen[$lk] = true;
    $out[] = ['key' => $r[3]['key'], 'label' => $r[3]['label']];
    if (count($out) >= $n) break;
  }
  return $out;
}

}
