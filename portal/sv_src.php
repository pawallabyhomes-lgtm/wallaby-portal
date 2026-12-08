<?php
// sv_src.php - Pack SV1 (2026-10-07): the one file that knows how bid requests keep their site visit times.
// Read off the live bid code (bid_lib.php 3.0 / bid2_lib.php, 7 Oct 2026):
//   data/bids.json                      the list of request ids
//   data/bids/<id>/request.json         one request: status draft|open|awarded|closed, job, title, trade, area, due,
//                                       walk_slots [{id, ts, by (partner id), booked (time)}], one sub per time,
//                                       recipients [{partner, name, email, visit {slot, ts, kind booked|no_need|other_time}}]
//   partner cards (partner_lib.php)     contact {name, email, phone}
// Times: bid2 stores a unix time made with the server's own clock setting and shows it with date(). The same date()
// call here gives the wall-clock time Winston typed, which is then read as Nashville time everywhere in sv_lib.php.
// READ ONLY. Nothing in this file writes a bid.
if (defined('SV_SRC')) return;
define('SV_SRC', true);

function sv_bid_files(){ return defined('DATA_DIR') ? (glob(DATA_DIR . '/bids/*/request.json') ?: []) : []; }
function sv_source_sig(){
  $s = '';
  foreach (sv_bid_files() as $f){ $st = @stat($f); if ($st) $s .= basename(dirname($f)) . ':' . $st['size'] . ':' . $st['mtime'] . ';'; }
  return md5($s);
}
function sv_bid_lib(){
  if (function_exists('load_bid') && function_exists('bid2_slots')) return true;
  foreach (['partner_lib.php', 'bid_lib.php', 'bid2_lib.php'] as $f) if (is_file(__DIR__ . '/' . $f)) require_once __DIR__ . '/' . $f;
  return function_exists('load_bid');
}
// a bid file read under a shared lock, the way save_bid() writes it (LOCK_EX), so a half-written file is never seen.
// null when the file is missing or not valid JSON.
function sv_read_json($f){
  $h = @fopen($f, 'r'); if (!$h) return null;
  @flock($h, LOCK_SH);
  $raw = stream_get_contents($h);
  @flock($h, LOCK_UN); fclose($h);
  $j = json_decode((string)$raw, true);
  return is_array($j) ? $j : null;
}
function sv_wall($ts){ $ts = (int)$ts; return $ts > 0 ? date('Y-m-d H:i', $ts) : ''; }
// every bid request, or null when one of the files could not be read (the watcher then waits for the next change
// instead of taking a half-read file to mean "cancelled")
// "Mason: driveway extension (exposed aggregate)" -> "driveway extension"
function sv_short_title($t){
  $t = trim((string)$t);
  if (($p = strpos($t, ':')) !== false) $t = trim(substr($t, $p + 1));
  $t = trim(preg_replace('/\s*\([^)]*\)\s*$/', '', $t));
  return $t;
}
// where the job is, for the calendar: the job's address if it has one, else the street from its name ("Mason: 4821 Hollander Place")
function sv_job_addr($job, $area){
  $a = trim((string)($job['client_address'] ?? $job['address'] ?? ''));
  if ($a === ''){ $n = (string)($job['name'] ?? ''); if (($p = strpos($n, ':')) !== false) $a = trim(substr($n, $p + 1)); }
  if ($a !== '' && $area !== '' && stripos($a, $area) === false) $a .= ', ' . $area;
  return $a !== '' ? $a : $area;
}
function sv_requests(){
  static $memo = null, $memoSig = null;
  $sig = sv_source_sig();
  if ($memo !== null && $memoSig === $sig) return $memo;
  $out = [];
  if (!sv_bid_lib()) return null;
  $partners = [];
  foreach (sv_bid_files() as $f){
    $r = sv_read_json($f);
    if (!is_array($r)) return null;
    if (empty($r['id'])) continue;
    $status = (string)($r['status'] ?? 'open');
    if ($status === 'draft') continue;   // nothing was sent, nobody can book
    $job = function_exists('load_job') ? load_job((string)($r['job'] ?? '')) : null;
    $area = trim((string)($r['area'] ?? ''));
    $byPid = [];   // partner id => recipient
    foreach ((array)($r['recipients'] ?? []) as $rc) if (!empty($rc['partner'])) $byPid[(string)$rc['partner']] = $rc;
    $slots = []; $book = [];
    $raw = function_exists('bid2_slots') ? bid2_slots($r) : (array)($r['walk_slots'] ?? []);
    foreach ($raw as $s){
      if (empty($s['id']) || (int)($s['ts'] ?? 0) <= 0) continue;
      $by = (string)($s['by'] ?? '');
      $start = sv_wall($s['ts']);
      $slots[] = ['id' => (string)$s['id'], 'start' => $start, 'end' => '', 'cap' => 1, 'taken' => $by !== '' ? 1 : 0];
      if ($by === '') continue;
      $rc = $byPid[$by] ?? null;
      if (!array_key_exists($by, $partners)) $partners[$by] = function_exists('load_partner') ? load_partner($by) : null;
      $P = $partners[$by];
      $company = trim((string)($rc['name'] ?? '')) ?: (function_exists('bid_partner_label') && $P ? bid_partner_label($P) : 'A sub');
      $book[] = ['key' => $r['id'] . '|' . $by, 'pid' => $by, 'company' => $company,
        'person' => trim((string)($P['contact']['name'] ?? '')), 'phone' => trim((string)($P['contact']['phone'] ?? '')),
        'email' => trim((string)($P['contact']['email'] ?? ($rc['email'] ?? ''))) ?: trim((string)($rc['email'] ?? '')),
        'slot' => (string)$s['id'], 'start' => $start, 'end' => '', 'ts' => (int)($s['booked'] ?? 0)];
    }
    // subs who said none of the times work: Winston has to call them (sv_lib.php emails him and puts it on Today)
    $other = [];
    foreach ((array)($r['recipients'] ?? []) as $rc){
      if ((string)($rc['visit']['kind'] ?? '') !== 'other_time') continue;
      $pid = (string)($rc['partner'] ?? '');
      if (!array_key_exists($pid, $partners)) $partners[$pid] = function_exists('load_partner') ? load_partner($pid) : null;
      $P = $partners[$pid];
      $other[] = ['key' => $r['id'] . '|' . $pid . '|other', 'pid' => $pid, 'company' => trim((string)($rc['name'] ?? 'A sub')),
        'person' => trim((string)($P['contact']['name'] ?? '')), 'phone' => trim((string)($P['contact']['phone'] ?? '')),
        'email' => trim((string)($P['contact']['email'] ?? ($rc['email'] ?? ''))), 'ts' => (int)($rc['visit']['ts'] ?? 0)];
    }
    $out[] = ['id' => (string)$r['id'], 'title' => trim((string)($r['title'] ?? '')) ?: 'Bid request', 'short' => sv_short_title($r['title'] ?? ''),
      'job' => (string)($r['job'] ?? ''), 'job_name' => (string)($job['name'] ?? ($r['job_name'] ?? '')), 'addr' => sv_job_addr($job, $area), 'area' => $area,
      'trade' => (string)($r['trade'] ?? ''), 'due' => (string)($r['due'] ?? ''), 'status' => $status,
      'href' => sv_base() . '/bids.php?id=' . rawurlencode((string)$r['id']), 'slots' => $slots, 'bookings' => $book, 'other_time' => $other];
  }
  $memoSig = $sig;
  return $memo = $out;
}
