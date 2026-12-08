<?php
// costs_lib.php (pack v3.5) - job costs, owner only.
//
// What it holds
//   data/costs/<slug>.json   one job: the planned lines (from the quote's cost lines, the bids awarded under
//                            Subs & bids, or a plain list by kind of job), costs added by hand, crew hours, and the
//                            job's QuickBooks customer + start date + labor rate.
//   data/costs/_ledger.json  every QuickBooks transaction the portal has seen (imported from a report, or pulled
//                            through the read-only link), keyed so the same purchase never lands twice. Each row
//                            remembers which job and line it counts on. QuickBooks itself is never changed.
//   data/costs/_settings.json the default labor rate, the last import, the QuickBooks link state.
//
// The numbers
//   contract   = money_totals(): contract + change orders (the same figure the Overview shows)
//   planned    = the lines' planned amounts
//   spent      = ledger rows counted on the job + costs by hand + hours x rate
//   projected  = per line, the larger of planned and spent, summed ("at today's numbers")
//   margin     = contract - projected
//   paid       = the QuickBooks payments card when the job has one, else the portal's own payment schedule
//   carrying   = spent - paid
//
// Who: owner only (PORTAL_CAPS see_cost). Staff and Sales never see a cost, a margin or the Costs link.
// Off: define('PORTAL_COSTS_OFF', true) in config.php; ?classic=1 for one page.

function costs_enabled(){ return !(defined('PORTAL_COSTS_OFF') && PORTAL_COSTS_OFF); }
function wc_dir(){ return DATA_DIR . '/costs'; }
function wc_file($slug){ return wc_dir() . '/' . $slug . '.json'; }
function wc_ledger_file(){ return wc_dir() . '/_ledger.json'; }
function wc_settings_file(){ return wc_dir() . '/_settings.json'; }
function wc_slug($s){ $s = (string)$s; return ($s !== '' && preg_match('/^[A-Za-z0-9._-]+$/', $s) && strpos($s, '..') === false && $s[0] !== '_') ? $s : ''; }
function wc_id($p){ return $p . '_' . substr(bin2hex(random_bytes(6)), 0, 10); }
function wc_clean($s, $max = 200){ $s = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string)$s)); return mb_substr($s, 0, $max); }
function wc_num($v){ if (is_string($v)) $v = str_replace([',', '$', ' '], '', $v); return is_numeric($v) ? round((float)$v, 2) : 0.0; }
function wc_date($s){ $s = trim((string)$s); if ($s === '') return ''; if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) return $s; if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{2,4})$#', $s, $m)){ $y = (int)$m[3]; if ($y < 100) $y += 2000; return sprintf('%04d-%02d-%02d', $y, (int)$m[1], (int)$m[2]); } $t = strtotime($s); return $t ? date('Y-m-d', $t) : ''; }
function wc_fmt0($n){ return ($n < 0 ? '-' : '') . '$' . number_format(abs((float)$n), 0); }
function wc_fmt2($n){ return ($n < 0 ? '-' : '') . '$' . number_format(abs((float)$n), 2); }

/** Owner only. The API sets $GLOBALS['WT_ACTOR'] (role owner) for its own calls. */
function wc_can(){
  if (!empty($GLOBALS['WT_ACTOR'])) return ($GLOBALS['WT_ACTOR']['role'] ?? '') === 'owner';
  return function_exists('user_can') ? (bool)user_can('see_cost') : (function_exists('is_admin') ? (bool)is_admin() : false);
}
function wc_actor(){ if (function_exists('wt_actor')) return wt_actor(); return ['id' => 'owner', 'name' => 'Winston', 'first' => 'Winston', 'role' => 'owner']; }

// ---------------------------------------------------------------- files (atomic, locked)
function wc_read($f, $default){
  if (!is_file($f)) return $default;
  $j = json_decode((string)file_get_contents($f), true);
  return is_array($j) ? $j : $default;
}
function wc_write($f, $data){
  if (!is_dir(wc_dir())){ @mkdir(wc_dir(), 0755, true); @file_put_contents(wc_dir() . '/.htaccess', "Require all denied\n"); }
  if (function_exists('portal_write_json')) return portal_write_json($f, $data);
  $tmp = $f . '.tmp'; file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)); return rename($tmp, $f);
}
/** Read-modify-write under a lock. $fn gets the array and returns the new array (or false to leave it). */
function wc_mutate($f, callable $fn, $default = []){
  if (!is_dir(wc_dir())){ @mkdir(wc_dir(), 0755, true); @file_put_contents(wc_dir() . '/.htaccess', "Require all denied\n"); }
  $lock = fopen($f . '.lock', 'c'); if (!$lock) return false;
  flock($lock, LOCK_EX);
  $cur = wc_read($f, $default);
  $new = $fn($cur);
  $ok = true;
  if ($new !== false) $ok = wc_write($f, $new);
  flock($lock, LOCK_UN); fclose($lock);
  return $ok;
}

// ---------------------------------------------------------------- settings
function wc_settings(){
  $s = wc_read(wc_settings_file(), []);
  return $s + ['labor_rate' => 50, 'last_import' => null, 'qb' => ['connected' => false], 'updated' => 0];
}
function wc_settings_save(array $patch){
  return wc_mutate(wc_settings_file(), function($s) use ($patch){ $s = is_array($s) ? $s : []; foreach ($patch as $k => $v) $s[$k] = $v; $s['updated'] = time(); return $s; });
}

// ---------------------------------------------------------------- categories
const WC_CATS = [
  'shell'    => 'Pool shell and delivery',
  'crane'    => 'Crane',
  'dig'      => 'Excavation and site work',
  'base'     => 'Concrete and base',
  'plumb'    => 'Plumbing and electrical',
  'finish'   => 'Coping, tile, decking and finish',
  'material' => 'Materials and supplies',
  'sub'      => 'Subcontractors',
  'equip'    => 'Equipment and rental',
  'permit'   => 'Permits and fees',
  'labor'    => 'Crew labor',
  'mgmt'     => 'Project management',
  'dump'     => 'Dump and disposal',
  'change'   => 'Change order work',
  'other'    => 'Other',
];
function wc_cat_label($cat){ return WC_CATS[$cat] ?? WC_CATS['other']; }
/** The plain list a job starts with when it has neither a quote with cost lines nor an awarded bid. */
function wc_default_cats($brand){
  switch ((string)$brand){
    case 'pools': return ['shell', 'crane', 'dig', 'base', 'plumb', 'finish', 'permit', 'labor', 'other'];
    case 'roof':  return ['material', 'sub', 'dump', 'permit', 'labor', 'other'];
    default:      return ['material', 'sub', 'equip', 'permit', 'labor', 'other'];
  }
}
/** A trade name (from a bid request) to a category. */
function wc_cat_from_trade($t){
  $t = strtolower((string)$t);
  foreach ([['crane', 'crane'], ['excavat|grading|dirt|haul|site work|demo', 'dig'], ['concrete|footing|slab|base|gunite|shotcrete', 'base'], ['electric|plumb|gas', 'plumb'],
            ['coping|tile|deck|paver|landscap|fence|sod|irrigation|finish|paint', 'finish'], ['roof|shingle', 'material'], ['permit|inspect|engineer|survey', 'permit'], ['dump|disposal|haul', 'dump']] as [$re, $cat]){
    if (preg_match('/' . $re . '/', $t)) return $cat;
  }
  return 'sub';
}
/** A QuickBooks account name to a category. */
function wc_cat_from_account($a){
  $a = strtolower((string)$a);
  foreach ([['permit|license|fee', 'permit'], ['contractor|subcontract|labor|wage|payroll', 'sub'], ['rental|equipment', 'equip'], ['dump|disposal|waste', 'dump'], ['crane', 'crane'], ['supplies|material|job supplies|lumber|hardware', 'material']] as [$re, $cat]){
    if (preg_match('/' . $re . '/', $a)) return $cat;
  }
  return 'other';
}

// ---------------------------------------------------------------- one job's costs file
function wc_blank($slug){ return ['slug' => $slug, 'settings' => ['qb_customer' => '', 'qb_customer_id' => '', 'start' => '', 'labor_rate' => null], 'lines' => [], 'manual' => [], 'hours' => [], 'seeded' => null, 'updated' => 0]; }
function wc_load($slug){
  $slug = wc_slug($slug); if ($slug === '') return null;
  $d = wc_read(wc_file($slug), null);
  if (!is_array($d)) return null;
  return $d + wc_blank($slug);
}
function wc_load_or_blank($slug){ return wc_load($slug) ?: wc_blank($slug); }
function wc_save($slug, array $d){ $d['updated'] = time(); return wc_write(wc_file($slug), $d); }
function wc_mutate_job($slug, callable $fn){
  $slug = wc_slug($slug); if ($slug === '') return false;
  return wc_mutate(wc_file($slug), function($cur) use ($fn, $slug){ $cur = is_array($cur) && $cur ? $cur + wc_blank($slug) : wc_blank($slug); $new = $fn($cur); if ($new === false) return false; $new['updated'] = time(); return $new; }, wc_blank($slug));
}

/** Planned lines from what the job already knows: the quote's cost lines, the bids awarded, else the brand's list. Never overwrites a line Winston edited. */
function wc_seed_lines(array $job, array $d, $force = false){
  $slug = (string)($job['slug'] ?? '');
  $have = []; foreach ($d['lines'] as $l) $have[$l['src'] . ':' . ($l['src_id'] ?? '') . ($l['src'] === 'change' ? ':' . strtolower($l['label']) : '')] = true;
  $added = 0;
  $q = $job['quote'] ?? null;
  if (is_array($q)){
    foreach ((array)($q['base'] ?? []) as $b){
      $cost = wc_num($b['cost'] ?? 0); if ($cost <= 0) continue;
      $key = 'quote:' . (string)($b['id'] ?? $b['label'] ?? '');
      if (isset($have[$key])) continue;
      $label = wc_clean($b['label'] ?? 'Quote line', 90);
      $cat = ($b['kind'] ?? '') === 'shell' || preg_match('/shell|pool|plungie|tlpc/i', $label) ? 'shell' : (preg_match('/crane/i', $label) ? 'crane' : (preg_match('/excavat|dig|site/i', $label) ? 'dig' : (preg_match('/concrete|base|slab/i', $label) ? 'base' : (preg_match('/plumb|electric/i', $label) ? 'plumb' : (preg_match('/coping|tile|deck|finish|paver/i', $label) ? 'finish' : (preg_match('/permit|fee/i', $label) ? 'permit' : 'other'))))));
      $d['lines'][] = ['id' => wc_id('l'), 'label' => $label, 'cat' => $cat, 'planned' => $cost, 'src' => 'quote', 'src_id' => (string)($b['id'] ?? ''), 'src_label' => 'Quote', 'note' => ''];
      $have[$key] = true; $added++;
    }
    $mh = wc_num($q['margin']['mgmt_hours'] ?? 0); $mr = wc_num($q['margin']['mgmt_rate'] ?? 0);
    if ($mh > 0 && $mr > 0 && !isset($have['quote:mgmt'])){ $d['lines'][] = ['id' => wc_id('l'), 'label' => 'Project management', 'cat' => 'mgmt', 'planned' => round($mh * $mr, 2), 'src' => 'quote', 'src_id' => 'mgmt', 'src_label' => 'Quote: ' . (int)$mh . ' hours at ' . wc_fmt0($mr), 'note' => '']; $have['quote:mgmt'] = true; $added++; }
  }
  foreach ((array)($job['costs'] ?? []) as $c){   // v1.3 bid-out: an awarded bid lands here
    $amt = wc_num($c['amount'] ?? 0); if ($amt <= 0) continue;
    $key = 'bid:' . (string)($c['request'] ?? '');
    if (isset($have[$key])) continue;
    $trade = wc_clean($c['trade'] ?? 'Sub', 40);
    $d['lines'][] = ['id' => wc_id('l'), 'label' => $trade, 'cat' => wc_cat_from_trade($trade), 'planned' => $amt, 'src' => 'bid', 'src_id' => (string)($c['request'] ?? ''), 'src_label' => 'Bid: ' . wc_clean($c['partner_name'] ?? 'partner', 60) . ', awarded', 'note' => ''];
    $have[$key] = true; $added++;
  }
  foreach ((array)($job['money']['changes'] ?? []) as $ci => $c){   // a change order: its cost is not known yet, but its spend needs a home
    $desc = wc_clean($c['desc'] ?? '', 90); if ($desc === '' || (float)($c['amount'] ?? 0) <= 0) continue;
    $key = 'change:' . $ci . ':' . strtolower($desc); if (isset($have[$key])) continue;
    $d['lines'][] = ['id' => wc_id('l'), 'label' => $desc, 'cat' => 'change', 'planned' => 0, 'src' => 'change', 'src_id' => (string)$ci, 'src_label' => 'Change order, ' . wc_fmt0($c['amount']) . ' to the client', 'note' => ''];
    $have[$key] = true; $added++;
  }
  if (count(array_filter($d['lines'], fn($l) => $l['src'] !== 'change')) === 0 || $force){
    foreach (wc_default_cats($job['brand'] ?? '') as $cat){
      if (isset($have['plain:' . $cat])) continue;
      $d['lines'][] = ['id' => wc_id('l'), 'label' => wc_cat_label($cat), 'cat' => $cat, 'planned' => 0, 'src' => 'plain', 'src_id' => $cat, 'src_label' => 'Set the planned amount', 'note' => ''];
      $have['plain:' . $cat] = true; $added++;
    }
  }
  if (!wc_line_by_cat($d, 'labor')){ $d['lines'][] = ['id' => wc_id('l'), 'label' => 'Crew labor', 'cat' => 'labor', 'planned' => 0, 'src' => 'plain', 'src_id' => 'labor', 'src_label' => 'Hours logged on the job', 'note' => '']; $added++; }
  $d['seeded'] = ['ts' => time(), 'n' => $added];
  return [$d, $added];
}
function wc_line_by_cat(array $d, $cat){ foreach ($d['lines'] as $l) if (($l['cat'] ?? '') === $cat) return $l; return null; }
function wc_line_by_id(array $d, $id){ foreach ($d['lines'] as $l) if (($l['id'] ?? '') === $id) return $l; return null; }
/** The line a QuickBooks row lands on when nobody picked one: a line whose name shares a word with the vendor or memo, else by account, else Other. */
function wc_line_pick(array &$d, array $row){
  $stem = fn($w) => preg_replace('/(ing|es|s)$/', '', $w);
  $words = array_filter(array_unique(array_map($stem, preg_split('/[^a-z0-9]+/', strtolower(($row['name'] ?? '') . ' ' . ($row['memo'] ?? ''))))), fn($w) => strlen($w) >= 4 && !in_array($w, ['deposit', 'payment', 'invoice', 'material', 'suppli', 'supply', 'work', 'labor', 'inc', 'llc', 'return', 'draw'], true));
  $best = null; $bestN = 0;
  foreach ($d['lines'] as $l){
    $lw = array_map($stem, preg_split('/[^a-z0-9]+/', strtolower($l['label'] . ' ' . ($l['src_label'] ?? ''))));
    $n = count(array_intersect($words, array_filter($lw, fn($w) => strlen($w) >= 4)));
    if ($n > $bestN){ $bestN = $n; $best = $l['id']; }
  }
  if ($best) return $best;
  return wc_line_for_cat($d, wc_cat_from_account($row['account'] ?? ''));
}
/** The line a cost lands on when nobody picked one: the first line of that category, else Other (made if missing). */
function wc_line_for_cat(array &$d, $cat){
  $l = wc_line_by_cat($d, $cat); if ($l) return $l['id'];
  $l = wc_line_by_cat($d, 'other'); if ($l) return $l['id'];
  $id = wc_id('l'); $d['lines'][] = ['id' => $id, 'label' => 'Other', 'cat' => 'other', 'planned' => 0, 'src' => 'plain', 'src_id' => 'other', 'src_label' => 'Set the planned amount', 'note' => ''];
  return $id;
}

// ---------------------------------------------------------------- the ledger (QuickBooks transactions)
const WC_COST_TYPES = ['expense', 'check', 'bill', 'credit card expense', 'credit card charge', 'cash expense', 'purchase', 'cash purchase', 'debit', 'expenditure'];
const WC_CREDIT_TYPES = ['vendor credit', 'credit card credit', 'supplier credit', 'refund receipt'];
const WC_SKIP_TYPES = ['bill payment', 'bill payment (check)', 'bill payment (credit card)', 'transfer', 'journal entry', 'purchase order', 'estimate', 'time activity', 'time charge'];
const WC_INCOME_TYPES = ['invoice', 'payment', 'sales receipt', 'deposit', 'credit memo', 'refund'];
function wc_kind_of($type){
  $t = strtolower(trim((string)$type));
  if ($t === '') return 'cost';
  foreach (WC_SKIP_TYPES as $s) if ($t === $s || str_starts_with($t, $s)) return 'skip';
  foreach (WC_CREDIT_TYPES as $s) if ($t === $s || str_starts_with($t, $s)) return 'credit';
  foreach (WC_INCOME_TYPES as $s) if ($t === $s || str_starts_with($t, $s)) return 'income';
  foreach (WC_COST_TYPES as $s) if ($t === $s || str_starts_with($t, $s)) return 'cost';
  return 'other';
}
function wc_ledger(){ $l = wc_read(wc_ledger_file(), []); $l += ['rows' => [], 'updated' => 0]; if (!is_array($l['rows'])) $l['rows'] = []; return $l; }
function wc_row_key(array $r){
  if (!empty($r['qb_id'])) return 'qb:' . $r['qb_id'];
  return 'r:' . substr(sha1(strtolower(implode('|', [$r['date'] ?? '', $r['type'] ?? '', $r['num'] ?? '', $r['name'] ?? '', number_format((float)($r['amount'] ?? 0), 2, '.', ''), ($r['num'] ?? '') === '' ? ($r['memo'] ?? '') : '', $r['customer'] ?? '']))), 0, 20);
}
/** Drop every row the QuickBooks link pulled from Intuit's SANDBOX company (practice data, never Winston's books).
 *  Rows carry env since v3.5.2; $untagged also drops link rows written before that, which is right only while the
 *  app being left IS the sandbox (the caller decides). Returns how many rows went. */
function wc_ledger_purge_sandbox($untagged = false){
  $gone = 0;
  wc_mutate(wc_ledger_file(), function($l) use ($untagged, &$gone){
    $l = is_array($l) ? $l + ['rows' => []] : ['rows' => []]; if (!is_array($l['rows'])) $l['rows'] = [];
    foreach ($l['rows'] as $k => $r){
      if (($r['src'] ?? '') !== 'qb') continue;
      $env = (string)($r['env'] ?? '');
      if ($env === 'sandbox' || ($untagged && $env === '')){ unset($l['rows'][$k]); $gone++; }
    }
    if ($gone) $l['updated'] = time();
    return $l;
  }, ['rows' => []]);
  return $gone;
}
/** Normalise a row from any source into the ledger shape. Returns null when it is not a cost we keep. */
function wc_row_norm(array $in, $src){
  $kind = wc_kind_of($in['type'] ?? '');
  if ($kind === 'skip') return null;
  $amt = wc_num($in['amount'] ?? 0);
  if ($kind === 'cost') $amt = abs($amt); elseif ($kind === 'credit'){ $amt = -abs($amt); $kind = 'cost'; }
  if ($amt == 0.0) return null;
  $r = ['src' => $src, 'qb_id' => wc_clean($in['qb_id'] ?? '', 40), 'date' => wc_date($in['date'] ?? ''), 'type' => wc_clean($in['type'] ?? '', 40), 'num' => wc_clean($in['num'] ?? '', 30),
        'name' => wc_clean($in['name'] ?? '', 80), 'memo' => wc_clean($in['memo'] ?? '', 160), 'account' => wc_clean($in['account'] ?? '', 80), 'amount' => $amt,
        'customer' => wc_clean($in['customer'] ?? '', 120), 'kind' => $kind, 'job' => '', 'line' => '', 'decided' => '', 'by' => '', 'ts' => 0, 'seen' => time(),
        'env' => in_array($in['env'] ?? '', ['sandbox', 'production'], true) ? $in['env'] : ''];
  if ($r['date'] === '') return null;
  $r['key'] = wc_row_key($r);
  return $r;
}
/** The jobs that can take a cost: not archived, and the QuickBooks customer + start date each one carries. */
function wc_job_index(){
  static $idx = null; if ($idx !== null) return $idx;
  $idx = [];
  $slugs = function_exists('wt_slugs') ? wt_slugs() : (function_exists('all_job_slugs') ? all_job_slugs() : []);
  foreach ($slugs as $s){
    $j = function_exists('load_job') ? load_job($s) : null; if (!$j || !empty($j['archived'])) continue;
    $d = wc_load($s);
    $mt = function_exists('money_totals') ? money_totals($j) : ['total' => 0];
    $idx[$s] = ['slug' => $s, 'name' => (string)($j['name'] ?? $s), 'client' => (string)($j['client'] ?? ''), 'brand' => (string)($j['brand'] ?? ''), 'contract' => (float)($mt['total'] ?? 0),
                'active' => (!empty($j['won']) || (float)($mt['total'] ?? 0) > 0), 'qb_customer' => (string)($d['settings']['qb_customer'] ?? ''), 'start' => (string)($d['settings']['start'] ?? ''), 'created' => (string)($j['created'] ?? ''), 'has' => (bool)$d];
  }
  return $idx;
}
function wc_norm_name($s){ return preg_replace('/[^a-z0-9]+/', ' ', strtolower((string)$s)); }
/** Which job a customer string belongs to. Exact or parent match on the job's QuickBooks customer; repeat clients by start date. */
function wc_match_customer($customer, $date = ''){
  $c = wc_norm_name($customer); if (trim($c) === '' || preg_match('/^\s*(not specified|no customer|unassigned)\s*$/', $c)) return '';
  $best = ''; $bestStart = '';
  foreach (wc_job_index() as $s => $j){
    $qc = wc_norm_name($j['qb_customer']); if (trim($qc) === '') continue;
    $hit = ($c === $qc) || str_starts_with($c, rtrim($qc) . ' ') || str_starts_with($c, rtrim($qc) . ' : ') || (str_contains($qc, ' : ') && str_starts_with($qc, rtrim($c)));
    if (!$hit) continue;
    if ($j['start'] !== '' && $date !== '' && $date < $j['start']) continue;
    if ($best === '' || ($j['start'] > $bestStart)){ $best = $s; $bestStart = $j['start']; }
  }
  return $best;
}
/** Add rows to the ledger. Rows that match a job's customer count on it straight away. Returns counts. */
function wc_ledger_add(array $rows, $src){
  $n = ['seen' => 0, 'new' => 0, 'matched' => 0, 'unmatched' => 0, 'income' => 0, 'skipped' => 0];
  $norm = [];
  foreach ($rows as $in){ $n['seen']++; $r = wc_row_norm($in, $src); if (!$r){ $n['skipped']++; continue; } $norm[] = $r; }
  $assign = [];
  wc_mutate(wc_ledger_file(), function($l) use ($norm, &$n, &$assign){
    $l = is_array($l) ? $l + ['rows' => []] : ['rows' => []]; if (!is_array($l['rows'])) $l['rows'] = [];
    foreach ($norm as $r){
      $k = $r['key'];
      if (isset($l['rows'][$k])){ $l['rows'][$k]['seen'] = time(); if ($r['customer'] !== '' && $l['rows'][$k]['customer'] === '') $l['rows'][$k]['customer'] = $r['customer']; continue; }
      $n['new']++;
      if ($r['kind'] !== 'cost'){ $n['income']++; $l['rows'][$k] = $r; continue; }
      $job = wc_match_customer($r['customer'], $r['date']);
      if ($job !== ''){ $r['job'] = $job; $r['decided'] = 'auto'; $r['ts'] = time(); $n['matched']++; $assign[] = $k; } else $n['unmatched']++;
      $l['rows'][$k] = $r;
    }
    $l['updated'] = time();
    return $l;
  }, ['rows' => []]);
  // give each auto-matched row a line on its job
  if ($assign){
    $l = wc_ledger();
    $byJob = [];
    foreach ($assign as $k){ $r = $l['rows'][$k] ?? null; if ($r) $byJob[$r['job']][] = $r; }
    $lineOf = [];
    foreach ($byJob as $slug => $rs){
      $job = load_job($slug); if (!$job) continue;
      wc_mutate_job($slug, function($d) use ($job, $rs, &$lineOf){
        if (!$d['lines']) [$d] = wc_seed_lines($job, $d);
        foreach ($rs as $r) $lineOf[$r['key']] = wc_line_pick($d, $r);
        return $d;
      });
    }
    if ($lineOf) wc_mutate(wc_ledger_file(), function($l) use ($lineOf){ foreach ($lineOf as $k => $line) if (isset($l['rows'][$k])) $l['rows'][$k]['line'] = $line; return $l; }, ['rows' => []]);
  }
  wc_settings_save(['last_import' => ['ts' => time(), 'src' => $src] + $n]);
  return $n;
}
/** Count a ledger row on a job (line optional). QuickBooks is not touched. */
function wc_assign($key, $slug, $line = '', $how = 'assigned'){
  $slug = wc_slug($slug); if ($slug === '') return [null, 'Which job?'];
  $l = wc_ledger(); $r = $l['rows'][$key] ?? null; if (!$r) return [null, 'That purchase is not in the ledger.'];
  if ($r['kind'] !== 'cost') return [null, 'That is not a cost.'];
  $job = load_job($slug); if (!$job) return [null, 'No such job.'];
  $lineId = '';
  wc_mutate_job($slug, function($d) use ($job, $r, $line, &$lineId){
    if (!$d['lines']) [$d] = wc_seed_lines($job, $d);
    $lineId = ($line !== '' && wc_line_by_id($d, $line)) ? $line : wc_line_pick($d, $r);
    return $d;
  });
  $who = wc_actor()['first'];
  wc_mutate(wc_ledger_file(), function($l) use ($key, $slug, $lineId, $who, $how){ if (!isset($l['rows'][$key])) return false; $l['rows'][$key]['job'] = $slug; $l['rows'][$key]['line'] = $lineId; $l['rows'][$key]['decided'] = $how === 'auto' ? 'auto' : 'assigned'; $l['rows'][$key]['by'] = $who; $l['rows'][$key]['ts'] = time(); return $l; }, ['rows' => []]);
  if ($how !== 'auto' && function_exists('log_activity')){ $j = load_job($slug); if ($j){ log_activity($j, 'cost', 'Counted ' . ($r['name'] ?: 'a purchase') . ' ' . wc_fmt2($r['amount']) . ' on this job (QuickBooks unchanged)', $who); if (function_exists('save_job')) save_job($j); } }
  return [wc_ledger()['rows'][$key], ''];
}
/** Take a row off a job ("Not this job") or mark it overhead ("No job, it's the business"). */
function wc_unassign($key, $overhead = false, $notJob = '', $undo = false){
  $who = wc_actor()['first'];
  $ok = wc_mutate(wc_ledger_file(), function($l) use ($key, $overhead, $who, $notJob, $undo){
    if (!isset($l['rows'][$key])) return false;
    $r =& $l['rows'][$key];
    $was = (string)($r['job'] ?? ''); if ($was === '') $was = wc_slug($notJob);
    if (!$overhead && !$undo && $was !== '') $r['not'] = array_values(array_unique(array_merge((array)($r['not'] ?? []), [$was])));
    $r['job'] = ''; $r['line'] = ''; $r['decided'] = $undo ? '' : ($overhead ? 'overhead' : 'not'); $r['by'] = $who; $r['ts'] = time();
    unset($r);
    return $l; }, ['rows' => []]);
  return $ok ? [wc_ledger()['rows'][$key] ?? null, ''] : [null, 'That purchase is not in the ledger.'];
}
function wc_row_move($key, $line){
  return wc_mutate(wc_ledger_file(), function($l) use ($key, $line){ if (!isset($l['rows'][$key])) return false; $l['rows'][$key]['line'] = (string)$line; return $l; }, ['rows' => []]);
}
/** Rows with no job yet (costs only), newest first, each with a guess. $slug narrows to the ones that look like that job. */
function wc_unassigned($slug = ''){
  $l = wc_ledger(); $out = [];
  $idx = wc_job_index();
  // vendor history: which job a vendor was last counted on
  $vendorJob = [];
  foreach ($l['rows'] as $r) if ($r['job'] !== '' && $r['name'] !== '') $vendorJob[strtolower($r['name'])] = $r['job'];
  foreach ($l['rows'] as $k => $r){
    if ($r['kind'] !== 'cost' || $r['job'] !== '' || in_array($r['decided'], ['overhead'], true)) continue;
    $g = wc_guess_job($r, $idx, $vendorJob);
    if ($slug !== ''){ if ($g['slug'] !== $slug || $g['score'] < 2 || in_array($slug, (array)($r['not'] ?? []), true)) continue; }
    $r['guess'] = $g; $r['key'] = $k; $out[] = $r;
  }
  usort($out, fn($a, $b) => strcmp($b['date'], $a['date']));
  return $out;
}
/** A guess at the job a stray purchase belongs to: the customer text, then the vendor's history, then the one active job. */
function wc_guess_job(array $r, array $idx, array $vendorJob){
  $c = wc_norm_name($r['customer']);
  if (trim($c) !== '' && !preg_match('/not specified/', $c)){
    foreach ($idx as $s => $j){ $cl = wc_norm_name($j['client']); $nm = wc_norm_name($j['name']); if (($cl !== '' && trim($cl) !== '' && (str_contains($c, trim($cl)) || str_contains(trim($cl), trim($c)))) || (trim($nm) !== '' && str_contains($c, trim($nm)))) return ['slug' => $s, 'score' => 3, 'why' => 'QuickBooks customer "' . $r['customer'] . '"']; }
  }
  $memo = wc_norm_name($r['memo'] . ' ' . $r['name']);
  foreach ($idx as $s => $j){
    $nm = trim(wc_norm_name($j['name'])); $short = implode(' ', array_slice(explode(' ', $nm), 0, 2));
    foreach ([$j['client'] => $j['client'], $nm => $j['name'], $short => $j['name']] as $needle => $label){ $n = trim(wc_norm_name($needle)); if (strlen($n) >= 5 && str_contains($memo, $n)) return ['slug' => $s, 'score' => 3, 'why' => 'the memo mentions ' . $label]; }
  }
  $v = strtolower($r['name']);
  if ($v !== '' && isset($vendorJob[$v]) && !empty($idx[$vendorJob[$v]]['active']) && !in_array($vendorJob[$v], (array)($r['not'] ?? []), true)) return ['slug' => $vendorJob[$v], 'score' => 2, 'why' => $r['name'] . ' was last counted on this job'];
  $active = array_values(array_filter($idx, fn($j) => $j['active'] && !in_array($j['slug'], (array)($r['not'] ?? []), true)));
  if (count($active) === 1) return ['slug' => $active[0]['slug'], 'score' => 2, 'why' => 'the only job running'];
  return ['slug' => '', 'score' => 0, 'why' => ''];
}

// ---------------------------------------------------------------- the summary a job shows
function wc_summary(array $job, ?array $d = null){
  $slug = (string)($job['slug'] ?? '');
  $d = $d ?: wc_load_or_blank($slug);
  $set = wc_settings();
  $rate = wc_num($d['settings']['labor_rate'] ?? 0) ?: wc_num($set['labor_rate'] ?? 50);
  $l = wc_ledger();
  $entries = [];   // per line: the rows that make up spent
  foreach ($l['rows'] as $k => $r) if ($r['job'] === $slug && $r['kind'] === 'cost') $entries[$r['line']][] = ['kind' => 'qb', 'key' => $k, 'date' => $r['date'], 'name' => $r['name'], 'memo' => $r['memo'], 'amount' => (float)$r['amount'], 'src' => $r['src'] === 'qb' ? 'QuickBooks' : 'QuickBooks import', 'auto' => $r['decided'] === 'auto'];
  foreach ($d['manual'] as $m) $entries[$m['line']][] = ['kind' => 'manual', 'key' => $m['id'], 'date' => $m['date'], 'name' => $m['vendor'], 'memo' => $m['note'], 'amount' => (float)$m['amount'], 'src' => 'Added by ' . ($m['who'] ?? ''), 'auto' => false];
  $hoursTotal = 0.0; $hoursCost = 0.0;
  foreach ($d['hours'] as $h){ $hoursTotal += (float)$h['hours']; $hoursCost += round((float)$h['hours'] * ((float)($h['rate'] ?? 0) ?: $rate), 2); }
  $laborLine = wc_line_by_cat($d, 'labor');
  $lines = []; $planned = 0.0; $spent = 0.0; $projected = 0.0;
  $orphan = 0.0; foreach ($entries as $lid => $es) if (!wc_line_by_id($d, $lid)) foreach ($es as $e) $orphan += $e['amount'];
  foreach ($d['lines'] as $ln){
    $s = 0.0; foreach ($entries[$ln['id']] ?? [] as $e) $s += $e['amount'];
    $note = '';
    if ($laborLine && $ln['id'] === $laborLine['id']){ $s += $hoursCost; if ($hoursTotal > 0) $note = rtrim(rtrim(number_format($hoursTotal, 1), '0'), '.') . ' hours logged'; }
    if (($ln['cat'] ?? '') === 'other' && $orphan != 0.0){ $s += $orphan; $orphan = 0.0; }
    $p = wc_num($ln['planned'] ?? 0);
    $lines[] = ['id' => $ln['id'], 'label' => $ln['label'], 'cat' => $ln['cat'], 'planned' => $p, 'spent' => round($s, 2), 'left' => round($p - $s, 2), 'over' => $s > $p + 0.005 && $p > 0, 'src' => $ln['src'], 'src_label' => $ln['src_label'] ?? '', 'note' => $note, 'entries' => $entries[$ln['id']] ?? []];
    $planned += $p; $spent += $s; $projected += max($p, $s);
  }
  $mt = function_exists('money_totals') ? money_totals($job) : ['total' => 0, 'paid' => 0, 'co' => 0, 'contract' => 0];
  $contract = (float)($mt['total'] ?? 0);
  $paid = (float)($mt['paid'] ?? 0); $paidSrc = 'the payment schedule';
  if (function_exists('qb_payments_load') && function_exists('qb_payments_totals')){ $pd = qb_payments_load($slug); if ($pd){ $pt = qb_payments_totals($pd); $paid = (float)$pt['paid']; $paidSrc = 'QuickBooks invoices'; } }
  $next = null;
  foreach ((array)($job['money']['payments'] ?? []) as $p) if (($p['status'] ?? 'due') !== 'paid'){ if (!$next || (string)($p['due'] ?? '') < (string)($next['due'] ?? '')) $next = ['label' => (string)($p['label'] ?? 'next payment'), 'amount' => (float)($p['amount'] ?? 0), 'due' => (string)($p['due'] ?? '')]; }
  $steps = (array)($job['schedule'] ?? []); $done = 0; foreach ($steps as $st) if (($st['status'] ?? '') === 'done') $done++;
  $margin = $contract - $projected;
  $qb = $set['qb'] ?? [];
  return [
    'contract' => $contract, 'co' => (float)($mt['co'] ?? 0), 'planned' => round($planned, 2), 'spent' => round($spent, 2), 'projected' => round($projected, 2),
    'margin' => round($margin, 2), 'margin_pct' => ($contract > 0 && ($planned > 0 || $spent > 0)) ? round($margin / $contract * 100) : null,   // no lines yet: no margin to claim
    'paid' => $paid, 'paid_src' => $paidSrc, 'carrying' => round($spent - $paid, 2), 'next' => $next,
    'progress' => ['done' => $done, 'total' => count($steps)], 'pace' => $planned > 0 ? round($spent / $planned * 100) : null,
    'hours' => ['total' => $hoursTotal, 'cost' => round($hoursCost, 2), 'rate' => $rate], 'lines' => $lines, 'n_lines' => count($lines),
    'qb_customer' => (string)($d['settings']['qb_customer'] ?? ''), 'start' => (string)($d['settings']['start'] ?? ''), 'labor_rate' => $rate,
    'synced' => !empty($qb['last_pull']) ? (string)$qb['last_pull'] : (!empty($set['last_import']['ts']) ? date('M j, g:i a', (int)$set['last_import']['ts']) : ''), 'qb_linked' => !empty($qb['connected']),
    'seeded' => !empty($d['seeded']),
  ];
}
/** The one line the Overview tile and the API need. */
function wc_margin_brief(array $job){
  $d = wc_load((string)($job['slug'] ?? '')); if (!$d || !$d['lines']) return null;
  $s = wc_summary($job, $d);
  if ($s['contract'] <= 0) return null;
  return ['pct' => $s['margin_pct'], 'amount' => $s['margin'], 'spent' => $s['spent'], 'planned' => $s['planned']];
}

// ---------------------------------------------------------------- edits from the Costs page
function wc_line_add($slug, array $in){
  $label = wc_clean($in['label'] ?? '', 90); if ($label === '') return [null, 'Give the line a name.'];
  $cat = isset(WC_CATS[$in['cat'] ?? '']) ? $in['cat'] : 'other';
  $line = ['id' => wc_id('l'), 'label' => $label, 'cat' => $cat, 'planned' => wc_num($in['planned'] ?? 0), 'src' => 'manual', 'src_id' => '', 'src_label' => 'Added by ' . wc_actor()['first'], 'note' => wc_clean($in['note'] ?? '', 160)];
  $ok = wc_mutate_job($slug, function($d) use ($line){ $d['lines'][] = $line; return $d; });
  return $ok ? [$line, ''] : [null, 'Could not save.'];
}
function wc_line_update($slug, $id, array $in){
  $out = null;
  wc_mutate_job($slug, function($d) use ($id, $in, &$out){
    foreach ($d['lines'] as &$l){ if ($l['id'] !== $id) continue;
      if (array_key_exists('label', $in)){ $v = wc_clean($in['label'], 90); if ($v !== '') $l['label'] = $v; }
      if (array_key_exists('planned', $in)) $l['planned'] = wc_num($in['planned']);
      if (array_key_exists('cat', $in) && isset(WC_CATS[$in['cat']])) $l['cat'] = $in['cat'];
      if (array_key_exists('note', $in)) $l['note'] = wc_clean($in['note'], 160);
      $out = $l; } unset($l);
    return $out ? $d : false;
  });
  return $out ? [$out, ''] : [null, 'No such line.'];
}
function wc_line_remove($slug, $id){
  $moved = 0; $removed = null;
  wc_mutate_job($slug, function($d) use ($id, &$removed, &$moved){
    $keep = []; foreach ($d['lines'] as $l){ if ($l['id'] === $id) $removed = $l; else $keep[] = $l; }
    if (!$removed) return false;
    $d['lines'] = $keep;
    $to = wc_line_for_cat($d, 'other');
    foreach ($d['manual'] as &$m) if ($m['line'] === $id){ $m['line'] = $to; $moved++; } unset($m);
    $d['_moved_to'] = $to;
    return $d;
  });
  if (!$removed) return [null, 'No such line.'];
  $d = wc_load($slug); $to = $d['_moved_to'] ?? '';
  if ($to !== ''){ wc_mutate(wc_ledger_file(), function($l) use ($slug, $id, $to, &$moved){ foreach ($l['rows'] as &$r) if ($r['job'] === $slug && $r['line'] === $id){ $r['line'] = $to; $moved++; } unset($r); return $l; }, ['rows' => []]); wc_mutate_job($slug, function($d){ unset($d['_moved_to']); return $d; }); }
  return [$removed, $moved ? $moved . ' cost' . ($moved > 1 ? 's' : '') . ' moved to Other.' : ''];
}
function wc_manual_add($slug, array $in){
  $amt = wc_num($in['amount'] ?? 0); if ($amt == 0.0) return [null, 'How much?'];
  $date = wc_date($in['date'] ?? '') ?: date('Y-m-d');
  $entry = ['id' => wc_id('m'), 'date' => $date, 'line' => (string)($in['line'] ?? ''), 'amount' => $amt, 'vendor' => wc_clean($in['vendor'] ?? '', 80), 'note' => wc_clean($in['note'] ?? '', 160), 'who' => wc_actor()['first'], 'ts' => time()];
  $job = load_job($slug); if (!$job) return [null, 'No such job.'];
  wc_mutate_job($slug, function($d) use ($job, &$entry){ if (!$d['lines']) [$d] = wc_seed_lines($job, $d); if ($entry['line'] === '' || !wc_line_by_id($d, $entry['line'])) $entry['line'] = wc_line_for_cat($d, 'other'); $d['manual'][] = $entry; return $d; });
  if (function_exists('log_activity')){ $j = load_job($slug); log_activity($j, 'cost', 'Cost added by hand: ' . ($entry['vendor'] ?: 'no name') . ' ' . wc_fmt2($amt), $entry['who']); if (function_exists('save_job')) save_job($j); }
  return [$entry, ''];
}
function wc_manual_remove($slug, $id){
  $gone = null;
  wc_mutate_job($slug, function($d) use ($id, &$gone){ $keep = []; foreach ($d['manual'] as $m){ if ($m['id'] === $id) $gone = $m; else $keep[] = $m; } if (!$gone) return false; $d['manual'] = $keep; return $d; });
  return $gone ? [$gone, ''] : [null, 'Not found.'];
}
function wc_manual_move($slug, $id, $line){
  $ok = wc_mutate_job($slug, function($d) use ($id, $line){ if (!wc_line_by_id($d, $line)) return false; foreach ($d['manual'] as &$m) if ($m['id'] === $id) $m['line'] = $line; unset($m); return $d; });
  return $ok;
}
function wc_hours_add($slug, array $in){
  $h = wc_num($in['hours'] ?? 0); if ($h <= 0) return [null, 'How many hours?'];
  $entry = ['id' => wc_id('h'), 'date' => wc_date($in['date'] ?? '') ?: date('Y-m-d'), 'who' => wc_clean($in['who'] ?? '', 60) ?: 'Crew', 'hours' => $h, 'rate' => wc_num($in['rate'] ?? 0), 'note' => wc_clean($in['note'] ?? '', 160), 'by' => wc_actor()['first'], 'ts' => time()];
  $job = load_job($slug); if (!$job) return [null, 'No such job.'];
  wc_mutate_job($slug, function($d) use ($job, $entry){ if (!$d['lines']) [$d] = wc_seed_lines($job, $d); if (!wc_line_by_cat($d, 'labor')) $d['lines'][] = ['id' => wc_id('l'), 'label' => 'Crew labor', 'cat' => 'labor', 'planned' => 0, 'src' => 'plain', 'src_id' => 'labor', 'src_label' => 'Hours logged on the job', 'note' => '']; $d['hours'][] = $entry; return $d; });
  return [$entry, ''];
}
function wc_hours_remove($slug, $id){
  $gone = null;
  wc_mutate_job($slug, function($d) use ($id, &$gone){ $keep = []; foreach ($d['hours'] as $h){ if ($h['id'] === $id) $gone = $h; else $keep[] = $h; } if (!$gone) return false; $d['hours'] = $keep; return $d; });
  return $gone ? [$gone, ''] : [null, 'Not found.'];
}
function wc_job_settings($slug, array $in){
  $job = load_job($slug); if (!$job) return [null, 'No such job.'];
  $set = null;
  wc_mutate_job($slug, function($d) use ($job, $in, &$set){
    if (!$d['lines']) [$d] = wc_seed_lines($job, $d);
    if (array_key_exists('qb_customer', $in)) $d['settings']['qb_customer'] = wc_clean($in['qb_customer'], 120);
    if (array_key_exists('qb_customer_id', $in)) $d['settings']['qb_customer_id'] = wc_clean($in['qb_customer_id'], 40);
    if (array_key_exists('start', $in)) $d['settings']['start'] = wc_date($in['start']);
    if (array_key_exists('labor_rate', $in)) $d['settings']['labor_rate'] = wc_num($in['labor_rate']) ?: null;
    $set = $d['settings']; return $d;
  });
  // a new customer match: any ledger row waiting with that customer now counts on this job
  $n = 0;
  if ($set && $set['qb_customer'] !== ''){
    $l = wc_ledger();
    foreach ($l['rows'] as $k => $r) if ($r['kind'] === 'cost' && $r['job'] === '' && $r['decided'] !== 'overhead' && wc_match_customer($r['customer'], $r['date']) === $slug){ wc_assign($k, $slug, '', 'auto'); $n++; }
  }
  return [$set, $n ? $n . ' waiting purchase' . ($n > 1 ? 's' : '') . ' now count on this job.' : ''];
}
function wc_reseed($slug){
  $job = load_job($slug); if (!$job) return [0, 'No such job.'];
  $n = 0; wc_mutate_job($slug, function($d) use ($job, &$n){ [$d, $n] = wc_seed_lines($job, $d); return $d; });
  return [$n, ''];
}

// ---------------------------------------------------------------- report files (QuickBooks "Transaction List by Customer", Excel or CSV)
/** Rows of a .xlsx (first sheet) as arrays of cell strings. No library: the sheet is XML inside a zip. */
function wc_parse_xlsx($path){
  if (!class_exists('ZipArchive')) return [null, 'This server cannot open Excel files; export the report as CSV instead.'];
  $z = new ZipArchive(); if ($z->open($path) !== true) return [null, 'That is not an Excel file.'];
  $shared = [];
  $ss = $z->getFromName('xl/sharedStrings.xml');
  if ($ss !== false){ $x = @simplexml_load_string($ss); if ($x) foreach ($x->si as $si){ $t = ''; foreach ($si->xpath('.//*[local-name()="t"]') as $tn) $t .= (string)$tn; $shared[] = $t; } }
  $sheetName = null;
  $wb = $z->getFromName('xl/workbook.xml'); $rels = $z->getFromName('xl/_rels/workbook.xml.rels');
  if ($wb !== false && $rels !== false){ $wx = @simplexml_load_string($wb); $rx = @simplexml_load_string($rels);
    if ($wx && $rx){ $wx->registerXPathNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main'); $first = $wx->xpath('//m:sheets/m:sheet')[0] ?? null;
      if ($first){ $rid = (string)$first->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id']; foreach ($rx->Relationship as $rel) if ((string)$rel['Id'] === $rid){ $t = (string)$rel['Target']; $sheetName = 'xl/' . ltrim(str_replace('/xl/', '', $t), '/'); } } } }
  $sx = $sheetName ? $z->getFromName($sheetName) : false; if ($sx === false) $sx = $z->getFromName('xl/worksheets/sheet1.xml');
  $z->close();
  if ($sx === false) return [null, 'The Excel file has no sheet.'];
  $x = @simplexml_load_string($sx); if (!$x) return [null, 'Could not read the sheet.'];
  $x->registerXPathNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
  $rows = [];
  foreach ($x->xpath('//m:sheetData/m:row') as $row){
    $cells = [];
    foreach ($row->c as $c){
      $ref = (string)$c['r']; preg_match('/^([A-Z]+)/', $ref, $m); $col = 0; foreach (str_split($m[1] ?? 'A') as $ch) $col = $col * 26 + (ord($ch) - 64); $col--;
      $t = (string)$c['t']; $v = '';
      if ($t === 's') $v = $shared[(int)$c->v] ?? '';
      elseif ($t === 'inlineStr'){ $v = ''; foreach ($c->xpath('.//*[local-name()="t"]') as $tn) $v .= (string)$tn; }
      else { $v = (string)$c->v; if ($t !== 'str' && $v !== '' && is_numeric($v) && (float)$v > 30000 && (float)$v < 80000 && strpos($v, '.') === false){ $v = 'D:' . $v; } }   // a likely date serial; decided by the column later
      $cells[$col] = $v;
    }
    if ($cells){ $max = max(array_keys($cells)); $line = []; for ($i = 0; $i <= $max; $i++) $line[] = $cells[$i] ?? ''; $rows[] = $line; }
  }
  return [$rows, ''];
}
function wc_parse_csv($path){
  $rows = []; $h = fopen($path, 'r'); if (!$h) return [null, 'Could not open the file.'];
  $first = fgets($h); if ($first === false) return [[], '']; if (str_starts_with($first, "\xEF\xBB\xBF")) $first = substr($first, 3); rewind($h); if (str_starts_with((string)fgets($h), "\xEF\xBB\xBF")) fseek($h, 3); else rewind($h);
  while (($r = fgetcsv($h, 0, ',', '"', '\\')) !== false) $rows[] = array_map(fn($v) => (string)$v, $r);
  fclose($h);
  return [$rows, ''];
}
function wc_serial_date($v){ if (str_starts_with((string)$v, 'D:')) $v = substr($v, 2); if (!is_numeric($v)) return wc_date($v); return gmdate('Y-m-d', (int)round(((float)$v - 25569) * 86400)); }
/** Turn a report table into ledger rows. Handles the customer group rows of "Transaction List by Customer" and a plain table with a Customer column. */
function wc_rows_from_table(array $rows){
  $hdrAt = -1; $map = [];
  $want = ['date' => '/^date$/i', 'type' => '/^(transaction )?type$/i', 'num' => '/^(num|no\.?|number|ref)$/i', 'name' => '/^(name|payee|vendor|supplier)$/i', 'memo' => '/^(memo|description|memo\/description)$/i', 'account' => '/^(account|account name)$/i', 'split' => '/^split$/i', 'amount' => '/^(amount|total|total amount)$/i', 'customer' => '/^(customer|customer\/project|customer:project|customer name|project)$/i'];
  foreach ($rows as $i => $r){
    $m = [];
    foreach ($r as $ci => $cell){ $c = trim((string)$cell); if ($c === '') continue; foreach ($want as $k => $re) if (!isset($m[$k]) && preg_match($re, $c)) $m[$k] = $ci; }
    if (isset($m['date']) && isset($m['amount'])){ $hdrAt = $i; $map = $m; break; }
  }
  if ($hdrAt < 0) return [null, 'Could not find the header row (it needs at least Date and Amount). Export "Transaction List by Customer" from QuickBooks and try again.'];
  $out = []; $group = ''; $n = count($rows);
  $get = function($r, $k) use ($map){ return isset($map[$k]) ? trim((string)($r[$map[$k]] ?? '')) : ''; };
  for ($i = $hdrAt + 1; $i < $n; $i++){
    $r = $rows[$i]; $nonEmpty = 0; foreach ($r as $c) if (trim((string)$c) !== '') $nonEmpty++;
    if (!$nonEmpty) continue;
    $date = $get($r, 'date'); $amount = $get($r, 'amount');
    $firstCell = trim((string)($r[0] ?? ''));
    if ($nonEmpty === 1 && $firstCell !== ''){ if (!preg_match('/^total( for)?\b/i', $firstCell)) $group = $firstCell; continue; }   // a customer group row: the name sits alone in column A
    if (preg_match('/^total( for)?\b/i', $firstCell) || preg_match('/^total( for)?\b/i', $date)) { continue; }
    if ($date === '' || $amount === '') continue;
    $d = wc_serial_date($date); if ($d === '') continue;
    $cust = $get($r, 'customer'); if ($cust === '') $cust = $group;
    if (preg_match('/^(not specified|no customer|unassigned)$/i', $cust)) $cust = '';
    $out[] = ['date' => $d, 'type' => $get($r, 'type'), 'num' => $get($r, 'num'), 'name' => $get($r, 'name'), 'memo' => $get($r, 'memo'), 'account' => $get($r, 'account') ?: $get($r, 'split'), 'amount' => $amount, 'customer' => $cust];
  }
  return [$out, ''];
}
/** Import an uploaded report file. */
function wc_import_file($path, $origName){
  $ext = strtolower(pathinfo((string)$origName, PATHINFO_EXTENSION));
  if ($ext === 'xlsx' || $ext === 'xlsm') [$rows, $err] = wc_parse_xlsx($path);
  elseif ($ext === 'csv' || $ext === 'txt') [$rows, $err] = wc_parse_csv($path);
  else return [null, 'Send the QuickBooks export as Excel (.xlsx) or CSV.'];
  if ($rows === null) return [null, $err];
  [$table, $err] = wc_rows_from_table($rows);
  if ($table === null) return [null, $err];
  if (!$table) return [null, 'No transactions in that file.'];
  $n = wc_ledger_add($table, 'import');
  $n['file'] = wc_clean($origName, 80);
  return [$n, ''];
}

// ---------------------------------------------------------------- the Setup screen's overview
function wc_overview(){
  $jobs = [];
  foreach (wc_job_index() as $s => $j){
    if (!$j['active'] && !$j['has']) continue;
    $job = load_job($s); if (!$job) continue;
    $d = wc_load($s);
    $sum = $d ? wc_summary($job, $d) : null;
    $jobs[] = ['slug' => $s, 'name' => $j['name'], 'client' => $j['client'], 'brand' => $j['brand'], 'contract' => $j['contract'], 'qb_customer' => $j['qb_customer'], 'start' => $j['start'], 'has' => (bool)$d,
               'planned' => $sum['planned'] ?? 0, 'spent' => $sum['spent'] ?? 0, 'margin' => $sum['margin'] ?? null, 'margin_pct' => $sum['margin_pct'] ?? null, 'active' => $j['active']];
  }
  usort($jobs, fn($a, $b) => ($b['active'] <=> $a['active']) ?: ($b['contract'] <=> $a['contract']));
  $set = wc_settings();
  $l = wc_ledger(); $nRows = 0; $nCost = 0; foreach ($l['rows'] as $r){ $nRows++; if ($r['kind'] === 'cost') $nCost++; }
  return ['jobs' => $jobs, 'unassigned' => wc_unassigned(), 'settings' => ['labor_rate' => $set['labor_rate'], 'last_import' => $set['last_import'], 'qb' => $set['qb'] ?? ['connected' => false]], 'ledger' => ['rows' => $nRows, 'costs' => $nCost, 'updated' => (int)($l['updated'] ?? 0)], 'cats' => WC_CATS];
}
/** What the browser needs for a job's Costs page. */
function wc_ui_config(?array $job, $page){
  $cfg = ['v' => '3.5', 'page' => $page, 'csrf' => function_exists('csrf_token') ? csrf_token() : '', 'endpoint' => 'costs.php', 'cats' => WC_CATS, 'me' => wc_actor()['first'], 'today' => date('Y-m-d')];
  if ($job){
    $d = wc_load_or_blank((string)$job['slug']);
    $cfg['job'] = ['slug' => (string)$job['slug'], 'name' => (string)($job['name'] ?? ''), 'client' => (string)($job['client'] ?? ''), 'brand' => (string)($job['brand'] ?? ''), 'has' => (bool)$d['lines'],
                   'summary' => wc_summary($job, $d), 'unassigned' => wc_unassigned((string)$job['slug']), 'hours' => $d['hours'], 'settings' => $d['settings']];
  }
  return $cfg;
}
