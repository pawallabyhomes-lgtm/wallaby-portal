<?php
// sm1_lib.php - SM1 (23 Nov 2026): move a job from stage to stage on the Jobs page.
// Winston, 23 Nov: "I don't see the button where I can move it from process to process." He picked both ideas:
// the stages listed in the job's panel on the right (Option A) and the stage tag in each row opening a menu (Option B).
//
// The stages, in order: New lead, Ready to quote, Quote sent, In progress, Past client; and two side exits, Not now and
// Lost. The first three normally follow the quote by themselves (no price yet, priced, published). A stage set by hand
// holds until the quote itself changes (priced or not, published or not); then the quote leads again. Moving a job back
// never unpublishes or deletes its quote: the client still sees whatever was published.
//
// Switch off: define('PORTAL_SM1_OFF', true) in config.php. The Jobs page then looks and works as before SM1.
if (PHP_SAPI !== 'cli' && basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === basename(__FILE__)){ http_response_code(404); exit('Not found.'); }   // a library, never a page
if (defined('SM1_LOADED')) return;
define('SM1_LOADED', '1');

const SM1_STAGES = ['new' => 'New lead', 'ready' => 'Ready to quote', 'sent' => 'Quote sent', 'active' => 'In progress', 'past' => 'Past client', 'notnow' => 'Not now', 'lost' => 'Lost'];

function sm1_on(): bool { return !(defined('PORTAL_SM1_OFF') && PORTAL_SM1_OFF); }

// is the quote priced? (the same test the Jobs page uses to tell New lead from Ready to quote)
function sm1_priced(array $j): bool {
  $q = is_array($j['quote'] ?? null) ? $j['quote'] : [];
  if (!$q) return false;
  if (!function_exists('quote_client_base') && is_file(__DIR__ . '/quote_lib.php')) require_once __DIR__ . '/quote_lib.php';
  if (!function_exists('quote_client_base')) return false;
  try { return (float)quote_client_base($q) > 0; } catch (Throwable $e) { return false; }
}
// what the quote alone says: sent (published or approved), ready (priced), new (no price yet)
function sm1_from_quote(array $j): string {
  $qs = (string)($j['quote']['status'] ?? '');
  if (in_array($qs, ['published', 'approved'], true)) return 'sent';
  return sm1_priced($j) ? 'ready' : 'new';
}
// a fingerprint of the quote when a stage was set by hand: a change to the quote itself (a price, a line, published or
// taken down, approved) lets the hand-set stage go, and the quote leads again. A Nudge does not.
function sm1_quote_mark(array $j): string {
  $q = is_array($j['quote'] ?? null) ? $j['quote'] : [];
  // what is not the quote itself stays out: a Nudge's record, the Notion sync's stamps, when the client looked at it
  foreach (array_keys($q) as $k) if ($k === 'nudges' || preg_match('/notion|sync|view|seen|opened/i', (string)$k)) unset($q[$k]);
  return substr(hash('sha256', json_encode($q, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR)), 0, 16);
}
// a stage set by hand that still holds ('new', 'ready', 'sent'), or ''. With $tidy (the Jobs page), one that no longer
// holds is taken off the job, so it cannot come back if the quote is later put back exactly as it was.
function sm1_pin(array $j, bool $tidy = false): string {
  if (!sm1_on()) return '';
  $p = is_array($j['sm1_pin'] ?? null) ? $j['sm1_pin'] : null;
  if (!$p || !isset(SM1_STAGES[$p['to'] ?? '']) || !in_array($p['to'], ['new', 'ready', 'sent'], true)) return '';
  if (!empty($j['archived']) || !empty($j['notnow']) || ($j['stage'] ?? '') !== 'quote') return '';
  if ((string)($p['mark'] ?? '') !== sm1_quote_mark($j)){
    if ($tidy && !empty($j['slug'])){
      // under the job's own lock and without marking it updated (the Jobs list sorts by updated_ts; this is not news)
      $drop = function(&$f){ if (!isset($f['sm1_pin']) || (string)($f['sm1_pin']['mark'] ?? '') === sm1_quote_mark($f)) return false; unset($f['sm1_pin']); return true; };
      if (function_exists('cph_job_write')) cph_job_write((string)$j['slug'], $drop);
      else { $f = load_job((string)$j['slug']); if ($f && $drop($f) && defined('DATA_DIR') && function_exists('portal_write_json')) portal_write_json(DATA_DIR . '/' . $f['slug'] . '/job.json', $f); }
    }
    return '';
  }
  return (string)$p['to'];
}
// where the job is now, as the Jobs page shows it
function sm1_stage(array $j): string {
  if (!empty($j['archived'])) return !empty($j['lost']) ? 'lost' : 'past';
  if (($j['stage'] ?? '') !== 'quote') return 'active';
  if (!empty($j['notnow'])) return 'notnow';
  $p = sm1_pin($j);
  return $p !== '' ? $p : sm1_from_quote($j);
}

// the move itself (POST act=sm1_move, to=<stage>; Not now also nn_date and nn_note, Lost also reason and reason_note).
// Changes only the job's own stage fields and writes one Activity line. Returns the message for the page.
function sm1_move(array &$job, array $post): string {
  if (!sm1_on()) return 'Moving stages is switched off.';
  $to = (string)($post['to'] ?? '');
  if (!isset(SM1_STAGES[$to])) return 'Pick a stage to move this job to. Nothing was changed.';
  $from = sm1_stage($job);
  $cn = trim((string)($job['client'] ?? '')); $who = $cn !== '' ? $cn . "'s job" : 'This job';
  $by = function_exists('user_display_name') && user_display_name() !== '' ? user_display_name() : 'You';
  if ($to === $from) return $who . ' is already under ' . SM1_STAGES[$to] . '. Nothing was changed.';
  $note = '';

  $wonWas = !empty($job['won']['date']) ? (string)$job['won']['date'] : '';
  $fromQuote = in_array($from, ['new', 'ready', 'sent', 'notnow', 'lost'], true) || ($from === 'past' && $wonWas === '');   // not won yet
  $markWon = false;
  if (in_array($to, ['new', 'ready', 'sent'], true)){
    $job['stage'] = 'quote';
    unset($job['archived'], $job['lost'], $job['notnow'], $job['won']);
    if (sm1_from_quote($job) === $to) unset($job['sm1_pin']);
    else $job['sm1_pin'] = ['to' => $to, 'mark' => sm1_quote_mark($job), 'set' => date('M j, Y'), 'by' => $by];
    $qs = (string)($job['quote']['status'] ?? '');
    if ($to !== 'sent' && in_array($qs, ['published', 'approved'], true)) $note = ' The quote itself is unchanged, so the client can still see it.';
    if ($to === 'sent' && !in_array($qs, ['published', 'approved'], true)) $note = ' No quote is published on the portal, so Nudge stays off for this one.';
  } elseif ($to === 'active'){
    unset($job['stage'], $job['archived'], $job['lost'], $job['notnow'], $job['sm1_pin']);
    if ($fromQuote){ $job['won'] = ['date' => date('M j, Y'), 'ts' => date('Y-m-d')]; unset($job['followup']); $markWon = true; }
  } elseif ($to === 'past'){
    // a finished job: one that never got to In progress is marked won now, so it shows under Won as well
    $job['archived'] = true;
    unset($job['lost'], $job['notnow'], $job['sm1_pin'], $job['followup']);
    if ($fromQuote && $from !== 'active'){ $job['won'] = ['date' => date('M j, Y'), 'ts' => date('Y-m-d')]; $markWon = true; }
  } elseif ($to === 'notnow'){
    $nd = trim((string)($post['nn_date'] ?? ''));
    $nn = trim(mb_substr((string)($post['nn_note'] ?? ''), 0, 140));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $nd) || !strtotime($nd)) return 'Pick the day this one comes back to you. Nothing was changed.';
    if (strtotime($nd) <= strtotime('today')) return 'The return date has to be after today. Nothing was changed.';
    $job['stage'] = 'quote';
    unset($job['archived'], $job['lost'], $job['won'], $job['sm1_pin'], $job['followup']);
    $job['notnow'] = ['date' => $nd, 'note' => $nn, 'set' => date('M j, Y'), 'ts' => date('Y-m-d'), 'by' => $by];
    $note = ' It comes back to To chase on ' . date('D M j', strtotime($nd)) . '.';
  } elseif ($to === 'lost'){
    $reasons = ['price' => 'Price', 'competitor' => 'Went with someone else', 'timing' => 'Not now / postponed', 'site' => 'Site or permit problem', 'noresponse' => 'Went quiet', 'other' => 'Other'];
    $rk = (string)($post['reason'] ?? 'other'); if (!isset($reasons[$rk])) $rk = 'other';
    $rn = trim(mb_substr((string)($post['reason_note'] ?? ''), 0, 140));
    $job['lost'] = ['date' => date('M j, Y'), 'ts' => date('Y-m-d'), 'reason' => $rk, 'label' => $reasons[$rk], 'note' => $rn];
    $job['archived'] = true;
    unset($job['followup'], $job['notnow'], $job['sm1_pin'], $job['won']);
    $note = ' Reason: ' . $reasons[$rk] . ($rn !== '' ? ' (' . $rn . ')' : '') . '.';
  }

  $line = 'Moved from ' . SM1_STAGES[$from] . ' to ' . SM1_STAGES[$to];
  if ($markWon) $line .= ' (marked won)';
  if ($to === 'lost') $line .= ' (' . $job['lost']['label'] . ($job['lost']['note'] !== '' ? ': ' . $job['lost']['note'] : '') . ')';
  if ($to === 'notnow') $line .= ' until ' . date('D M j, Y', strtotime($job['notnow']['date'])) . ($job['notnow']['note'] !== '' ? ' (' . $job['notnow']['note'] . ')' : '');
  $tookWon = $wonWas !== '' && empty($job['won']);
  if ($tookWon){ $line .= '. Won date ' . $wonWas . ' taken off.'; $note .= ' The won date (' . $wonWas . ') came off.'; }
  if (function_exists('log_activity')) log_activity($job, 'note', $line, 'You');
  save_job($job);
  // ARC1: Past client and Lost are archived, and an archived job is locked
  if (in_array($to, ['past', 'lost'], true)) $note .= ' It is archived and locked now: the client, team, inspector and subs can no longer open it. Only an owner login can bring it back.';
  elseif (in_array($from, ['past', 'lost'], true)) $note .= ' It is open again for everyone on it.';
  return $who . ' moved to ' . SM1_STAGES[$to] . '.' . $note;
}

// the extra fields the Jobs page needs for each row
function sm1_row(array $j): array {
  if (!sm1_on()) return [];
  return ['stg' => sm1_stage($j), 'pin' => sm1_pin($j)];
}
