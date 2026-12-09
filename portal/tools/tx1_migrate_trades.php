<?php
// tools/tx1_migrate_trades.php - change TX1 (9 Dec 2026): move every trade partner's trades onto the one trade list
// (trades.json, 52 ids), using Winston's checked sheet (trade-migration-FINAL.csv). Web requests get nothing.
//
//   php tools/tx1_migrate_trades.php --sheet=FILE --out=DIR                    check only: writes the diff, changes nothing
//   php tools/tx1_migrate_trades.php --sheet=FILE --go --plan=CODE --backup=DIR   applies exactly the plan that was checked
//   php tools/tx1_migrate_trades.php --undo=DIR                                 puts the records in DIR back
//
// FILE: the sheet, kept OUTSIDE the portal folder (wallaby-secure). Columns used: id, company, old_trades, NEW_trades
//   (labels joined by " ; "), dropped_fragments, action, note.
// DIR for --out and --backup must be a NEW folder outside the portal folder (use wallaby-secure).
// The check writes DIR/trade-migration-diff.csv (one line per record that changes) and DIR/summary.txt, and prints
// a plan code. --go recomputes the plan and refuses unless the code is the same, so what changes is exactly what
// Winston saw. Nothing is deleted: each changed record keeps its old words in trades_before and a line in its log.
//
// Rules (Winston's brief, 9 Dec 2026):
//   sheet row, no action or "trade set/added by research"  trades = NEW_trades (every label must be on the list)
//   sheet row, TRADE UNKNOWN                                trades = none, trade_review = none (ask on the first call)
//   sheet row, NOT A PARTNER                                trades = none, trade_review = not-partner (kept, flagged)
//   record changed since the sheet was made                 sheet trades plus the new words; words not on the list go
//                                                           to trade_other for review
//   record not in the sheet (added later)                   words on the list become ids; the rest go to trade_other
// Exit codes: 0 done (or a clean check), 1 some records failed (each one was put back), 2 refused, nothing changed.
if (PHP_SAPI !== 'cli'){ http_response_code(404); exit('Not found.'); }

require_once dirname(__DIR__) . '/lib.php';
if (!function_exists('load_partner')) require_once dirname(__DIR__) . '/partner_lib.php';
if (!function_exists('tl_find')) require_once dirname(__DIR__) . '/tradelist_lib.php';

function tx_say($s){ echo $s, "\n"; }
function tx_stop($s){ tx_say('>>> TX1 trade migration: REFUSED. ' . $s . ' Nothing was changed.'); exit(2); }
function tx_safe($s){ return preg_replace('/[^A-Za-z0-9=\-_.\/~]/', '?', (string)$s); }
function tx_pieces($s){
  $out = [];   // keyed by the trade a word names (tl_canon), so "Finish carpentry" and finish-carpentry are the same word
  foreach (preg_split('/\s*[;,]\s*/u', (string)$s) as $w){ $w = trim($w); if ($w !== '') $out[mb_strtolower(tl_canon($w))] = $w; }
  return $out;
}
/** A cell for the diff: a spreadsheet must never read applicant text as a formula. */
function tx_cell($v){ $v = (string)$v; return preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v; }
function tx_list_words($v){ return is_array($v) ? implode(' ; ', array_map('strval', $v)) : (string)$v; }
function tx_new_dir($d, $what){
  if ($d === '') tx_stop("Give $what=DIR.");
  $real = realpath(dirname(__DIR__)) ?: dirname(__DIR__);
  $abs = str_starts_with($d, '/') ? $d : getcwd() . '/' . $d;
  if (str_starts_with(rtrim($abs, '/') . '/', rtrim($real, '/') . '/')) tx_stop("$what must be outside the portal folder.");
  if (file_exists($abs)) tx_stop("$what must be a NEW folder (" . tx_safe($d) . ' already exists).');
  if (!@mkdir($abs, 0700, true)) tx_stop('Could not make ' . tx_safe($d) . '.');
  $got = realpath($abs) ?: $abs;   // where it really is, after any .. or link
  if (str_starts_with(rtrim($got, '/') . '/', rtrim($real, '/') . '/')){ @rmdir($abs); tx_stop("$what must be outside the portal folder."); }
  return $got;
}

$args = array_slice($argv ?? [], 1);
$opt = ['sheet' => '', 'out' => '', 'plan' => '', 'backup' => '', 'undo' => '']; $go = false;
foreach ($args as $a){
  if ($a === '--go'){ $go = true; continue; }
  if (preg_match('/^--(sheet|out|plan|backup|undo)=(.*)$/s', $a, $m)){ $opt[$m[1]] = $m[2]; continue; }
  tx_stop('Unknown option: ' . tx_safe($a) . '.');
}

// ---- run as the user that owns the partner records (www-data on the server), never as root
if (function_exists('posix_geteuid') && is_dir(partner_data_dir()) && posix_geteuid() !== fileowner(partner_data_dir())){
  $who = function_exists('posix_getpwuid') ? (posix_getpwuid(fileowner(partner_data_dir()))['name'] ?? 'the owner') : 'the owner';
  tx_stop('Run this as the user that owns the partner records (' . tx_safe($who) . '), for example:  runuser -u ' . tx_safe($who) . ' -- php tools/tx1_migrate_trades.php ...');
}

// ---- undo
if ($opt['undo'] !== ''){
  $dir = rtrim($opt['undo'], '/');
  $man = json_decode((string)@file_get_contents($dir . '/manifest.json'), true);
  if (!is_array($man) || !isset($man['written'])) tx_stop('No manifest.json in ' . tx_safe($dir) . '.');
  $back = 0; $skip = []; $same = 0;
  foreach ($man['written'] as $id => $sha){
    if (!partner_valid_id($id)) continue;
    $f = partner_data_dir() . '/' . $id . '/partner.json';
    $old = $dir . '/' . $id . '.json';
    if (!is_file($old)){ $skip[] = "$id (no saved copy)"; continue; }
    if (is_file($f) && hash_file('sha256', $f) === hash_file('sha256', $old)){ $same++; continue; }   // already back
    if (!is_file($f) || hash_file('sha256', $f) !== $sha){ $skip[] = "$id (changed since the migration, left as it is)"; continue; }
    $tmp = $f . '.tmp';
    if (@copy($old, $tmp) && @rename($tmp, $f)) $back++; else { @unlink($tmp); $skip[] = "$id (could not write)"; }
  }
  tx_say("TX1 trade migration undo: $back record(s) put back." . ($same ? " $same were already back." : ''));
  foreach ($skip as $s) tx_say('  skipped ' . $s);
  exit($skip ? 1 : 0);
}

// ---- read the list and the sheet
if (count(tl_ids()) !== 52) tx_stop('The trade list (trades.json) did not load 52 trades.');
if ($opt['sheet'] === '' || !is_readable($opt['sheet'])) tx_stop('Give --sheet=FILE (the checked CSV, readable by this user).');
$fh = fopen($opt['sheet'], 'r');
$head = fgetcsv($fh, 0, ',', '"', '');
if (!$head) tx_stop('The sheet is empty.');
$head[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$head[0]);
foreach (['id', 'old_trades', 'NEW_trades', 'action'] as $c) if (!in_array($c, $head, true)) tx_stop("The sheet has no $c column.");
$sheet = []; $bad = []; $line = 1;
while (($r = fgetcsv($fh, 0, ',', '"', '')) !== false){
  $line++;
  if (count($r) === 1 && trim((string)$r[0]) === '') continue;
  $row = array_combine($head, array_pad(array_slice($r, 0, count($head)), count($head), ''));
  $id = trim((string)$row['id']);
  if (!partner_valid_id($id)){ $bad[] = "line $line: id is not a partner id"; continue; }
  if (isset($sheet[$id])){ $bad[] = "line $line: $id is in the sheet twice"; continue; }
  $act = strtoupper(trim((string)$row['action']));
  if ($act === '' || str_starts_with($act, 'TRADE SET BY RESEARCH') || str_starts_with($act, 'TRADE ADDED BY RESEARCH')) $kind = 'set';
  elseif (str_starts_with($act, 'TRADE UNKNOWN')) $kind = 'unknown';
  elseif (str_starts_with($act, 'NOT A PARTNER')) $kind = 'not-partner';
  else { $bad[] = "line $line: the action \"" . mb_substr((string)$row['action'], 0, 60) . '" is not one this tool knows (blank, trade set or added by research, TRADE UNKNOWN, NOT A PARTNER)'; continue; }
  $ids = [];
  foreach (preg_split('/\s*;\s*/u', trim((string)$row['NEW_trades'])) as $lab){
    if (trim($lab) === '') continue;
    $tid = tl_find($lab);
    if ($tid === '') $bad[] = "line $line: \"" . mb_substr($lab, 0, 60) . '" is not on the trade list';
    else $ids[] = $tid;
  }
  if ($kind === 'set' && !$ids) $bad[] = "line $line: no NEW_trades and no TRADE UNKNOWN or NOT A PARTNER action";
  if ($kind !== 'set' && $ids) $bad[] = "line $line: has NEW_trades but the action says " . ($kind === 'unknown' ? 'TRADE UNKNOWN' : 'NOT A PARTNER');
  $sheet[$id] = ['kind' => $kind, 'ids' => tl_sort($ids), 'old' => (string)$row['old_trades'], 'company' => (string)($row['company'] ?? ''),
                 'frag' => trim((string)($row['dropped_fragments'] ?? '')), 'note' => trim((string)($row['note'] ?? ''))];
}
fclose($fh);
if ($bad) tx_stop("The sheet has problems:\n  " . implode("\n  ", array_slice($bad, 0, 20)) . (count($bad) > 20 ? "\n  ... and " . (count($bad) - 20) . ' more' : ''));
if (!$sheet) tx_stop('The sheet has no rows.');

// ---- work out the plan
$plan = []; $count = ['set' => 0, 'unknown' => 0, 'not-partner' => 0, 'drift' => 0, 'later' => 0, 'same' => 0, 'done' => 0];
$onBoard = [];
foreach (partners_index() as $id){
  if (!partner_valid_id($id)) continue;
  $p = load_partner($id);
  if (!$p || !empty($p['deleted'])) continue;
  $onBoard[$id] = 1;
  $words = is_array($p['trades'] ?? null) ? array_values(array_filter(array_map('trim', array_map('strval', $p['trades'])), 'strlen')) : array_values(tx_pieces((string)($p['trades'] ?? '')));
  $cur = tx_list_words($words);
  $other = trim((string)($p['trade_other'] ?? ''));
  $review = (string)($p['trade_review'] ?? '');
  $new = []; $addOther = []; $newReview = $review; $why = ''; $log = []; $cat = ''; $drift = false;
  if (isset($sheet[$id])){
    $s = $sheet[$id];
    if (isset($p['trades_before']) && ($p['tx1_migrated'] ?? '') !== ''){ $count['done']++; continue; }   // already moved: never twice
    if ($s['kind'] === 'set'){ $new = $s['ids']; $why = 'sheet'; $cat = 'set'; }
    elseif ($s['kind'] === 'unknown'){ $newReview = 'none'; $why = 'trade unknown, ask on the first call'; $cat = 'unknown'; }
    else { $newReview = 'not-partner'; $why = 'not a partner, kept and flagged for Winston'; $cat = 'not-partner'; }
    $then = tx_pieces($s['old']); $now = tx_pieces(implode(' ; ', $words));
    $added = array_diff_key($now, $then);
    if ($added){
      $drift = true; $why .= '; changed since the sheet';
      foreach ($added as $w){ $tid = tl_find($w); if ($tid !== '') $new[] = $tid; else $addOther[] = $w; }
    }
    if ($s['frag'] !== '') $log[] = 'Words that fit no trade, kept here for the record: ' . mb_substr($s['frag'], 0, 300) . '.';
  } else {
    $allIds = $words && count(array_filter($words, 'tl_is_id')) === count($words);
    if ($allIds || ($p['tx1_migrated'] ?? '') !== ''){ $count['same']++; continue; }
    $cat = 'later'; $why = 'added after the sheet was made';
    foreach ($words as $w){ $tid = tl_find($w); if ($tid !== '') $new[] = $tid; else $addOther[] = $w; }
    if (!$new && !$addOther && $other === '') $newReview = 'none';
  }
  $new = tl_sort(array_values(array_unique($new)));
  $newOther = $other;
  if ($addOther){
    $newOther = mb_substr(trim(implode(', ', array_filter([$other, implode(', ', $addOther)], 'strlen'))), 0, 300);
    $newReview = 'other';
  }
  if ($newReview === 'none' && $new) $newReview = '';
  if ($words === $new && $newOther === $other && $newReview === $review && !$log){ $count['same']++; continue; }   // nothing would change
  $count[$cat]++; if ($drift) $count['drift']++;
  $plan[$id] = ['company' => (string)($p['company'] ?? ''), 'stage' => (string)($p['stage'] ?? ''), 'before' => $cur,
                'trades' => $new, 'other' => $newOther, 'review' => $newReview, 'why' => $why, 'log' => $log];
}
$notOnBoard = array_values(array_diff(array_keys($sheet), array_keys($onBoard)));
ksort($plan);
$code = substr(hash('sha256', json_encode(array_map(fn($x) => [$x['trades'], $x['other'], $x['review']], $plan)) . '|' . hash_file('sha256', $opt['sheet'])), 0, 12);

$summary = [
  'TX1 trade migration plan ' . $code . ' (' . date('Y-m-d H:i') . ')',
  'Records that change: ' . count($plan),
  '  from the sheet, trades set: ' . $count['set'],
  '  from the sheet, trade unknown (review queue): ' . $count['unknown'],
  '  from the sheet, not a partner (kept, flagged): ' . $count['not-partner'],
  '  of those, changed on the board since the sheet was made: ' . $count['drift'],
  '  added after the sheet was made: ' . $count['later'],
  'Already on the new list, left alone: ' . $count['same'] . ' (and ' . $count['done'] . ' already moved by an earlier run)',
  'In the sheet but not on the board (skipped): ' . count($notOnBoard) . ($notOnBoard ? ' (' . implode(', ', array_slice($notOnBoard, 0, 10)) . ')' : ''),
];

// ---- check only
if (!$go){
  $out = tx_new_dir($opt['out'], '--out');
  $fo = fopen($out . '/trade-migration-diff.csv', 'w');
  fputcsv($fo, ['id', 'company', 'stage', 'trades now', 'trades after', 'other words (review note)', 'review', 'why'], ',', '"', '');
  foreach ($plan as $id => $x){
    fputcsv($fo, array_map('tx_cell', [$id, $x['company'], $x['stage'], $x['before'], implode(' ; ', array_map('tl_label', $x['trades'])), $x['other'], $x['review'], $x['why']]), ',', '"', '');
  }
  fclose($fo);
  file_put_contents($out . '/summary.txt', implode("\n", $summary) . "\n");
  foreach ($summary as $s) tx_say($s);
  tx_say('Check only: nothing was changed. The diff is in ' . tx_safe($out) . '/trade-migration-diff.csv');
  tx_say('To apply exactly this plan after Winston says yes:  --go --plan=' . $code . ' --backup=NEW_FOLDER');
  exit(0);
}

// ---- apply
if ($opt['plan'] !== $code) tx_stop('The plan code is ' . $code . ', not ' . tx_safe($opt['plan']) . '. The board or the sheet changed since the check: run the check again and show Winston the new diff.');
$bk = tx_new_dir($opt['backup'], '--backup');
$written = []; $failed = [];
$manifest = function() use ($bk, $code, &$written){   // rewritten after every record, so a run that is cut off can still be undone
  $tmp = $bk . '/manifest.json.tmp';
  file_put_contents($tmp, json_encode(['plan' => $code, 'when' => date('c'), 'written' => $written], JSON_PRETTY_PRINT));
  rename($tmp, $bk . '/manifest.json');
};
$manifest();
foreach ($plan as $id => $x){
  $f = partner_data_dir() . '/' . $id . '/partner.json';
  if (!@copy($f, $bk . '/' . $id . '.json')){ $failed[] = "$id (could not save a copy first)"; continue; }
  try {
  $p = load_partner($id);
  if (!$p){ $failed[] = "$id (could not read)"; continue; }
  if (!is_array($p['activity'] ?? [])) $p['activity'] = [];
  $p['trades_before'] = $p['trades'] ?? [];
  $p['trades'] = $x['trades'];
  if ($x['other'] !== '') $p['trade_other'] = $x['other']; else unset($p['trade_other']);
  if ($x['review'] !== '') $p['trade_review'] = $x['review']; else unset($p['trade_review']);
  $p['tx1_migrated'] = date('Y-m-d');
  partner_log($p, 'system', 'Trades moved to the new trade list. Before: ' . ($x['before'] !== '' ? mb_substr($x['before'], 0, 300) : 'none') . '. After: ' . ($x['trades'] ? implode(', ', array_map('tl_label', $x['trades'])) : 'none') . '.', 'system', 'Portal');
  foreach ($x['log'] as $l) partner_log($p, 'system', $l, 'system', 'Portal');
  if ($x['review'] === 'not-partner') partner_log($p, 'system', 'Flagged: this may not be a trade partner. Winston to decide. Nothing was deleted.', 'system', 'Portal');
  if (save_partner($p)){ $written[$id] = hash_file('sha256', $f); $manifest(); }
  else { @copy($bk . '/' . $id . '.json', $f); $failed[] = "$id (could not save, put back)"; }
  } catch (\Throwable $e){
    $tmp = $f . '.tx1tmp';
    if (@copy($bk . '/' . $id . '.json', $tmp)) @rename($tmp, $f);
    $failed[] = "$id (stopped on an error, put back: " . tx_safe(mb_substr($e->getMessage(), 0, 80)) . ')';
  }
}
$manifest();
foreach ($summary as $s) tx_say($s);
tx_say('Applied plan ' . $code . ': ' . count($written) . ' record(s) changed. Copies of each one as it was are in ' . tx_safe($bk) . '.');
tx_say('Undo:  php tools/tx1_migrate_trades.php --undo=' . tx_safe($bk));
foreach ($failed as $s) tx_say('  FAILED ' . $s);
exit($failed ? 1 : 0);
