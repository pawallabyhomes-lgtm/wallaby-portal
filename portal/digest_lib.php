<?php
// digest_lib.php - v1.7: the morning follow-up email.
//
// Once a day, the first time anyone opens the Jobs page after 6 am, the portal emails Winston
// a short list of what needs chasing today: follow-ups overdue or due today, quotes expiring in
// the next 3 days, quotes already expired with no decision, and anything sent 7+ days ago that
// has never been nudged. Nothing to chase = no email. No cron needed; a stamp file in data/
// (.digest-YYYY-MM-DD) stops it going twice. Someone with cron can also call
// `php digest.php` if that ever gets set up - portal_daily_digest_maybe(true) forces a send.

if (!defined('PORTAL_DIGEST_TO')) define('PORTAL_DIGEST_TO', 'winston@wallabyhomes.com');
if (!defined('PORTAL_DIGEST_FROM_HOUR')) define('PORTAL_DIGEST_FROM_HOUR', 6);

function portal_digest_collect(){
  $today = strtotime('today');
  $out = ['overdue' => [], 'today' => [], 'expiring' => [], 'expired' => [], 'quiet' => []];
  foreach (jobs_index() as $slug){
    $j = load_job($slug); if (!$j || !empty($j['archived'])) continue;
    $name = (string)($j['name'] ?? $slug);
    $who = trim((string)($j['client'] ?? ''));
    $label = $name . ($who !== '' && stripos($name, $who) === false ? ' (' . $who . ')' : '');
    $fu = $j['followup'] ?? [];
    $ft = !empty($fu['date']) ? strtotime($fu['date']) : false;
    $note = trim((string)($fu['note'] ?? ''));
    if ($ft && $ft < $today) $out['overdue'][] = $label . ' - was due ' . date('D M j', $ft) . ($note !== '' ? ': ' . $note : '');
    elseif ($ft && $ft === $today) $out['today'][] = $label . ($note !== '' ? ': ' . $note : '');
    $q = $j['quote'] ?? [];
    if (($q['status'] ?? '') === 'published'){
      $et = !empty($q['expires']) ? strtotime($q['expires']) : false;
      if ($et && $et < $today) $out['expired'][] = $label . ' - expired ' . date('M j', $et);
      elseif ($et && $et <= $today + 3 * 86400) $out['expiring'][] = $label . ' - expires ' . date('D M j', $et);
      $st = strtotime((string)($q['published_ts'] ?? $q['published'] ?? ''));
      if ($st && $st <= $today - 7 * 86400 && empty($q['nudges']) && !$ft) $out['quiet'][] = $label . ' - sent ' . date('M j', $st) . ', never nudged, no follow-up set';
    }
  }
  return $out;
}

function portal_daily_digest_maybe($force = false){
  // v2.0: ONE morning email. digest.php builds it and folds these quote follow-ups in with
  // everything else (signatures, messages, bids, money, partners, leads, who opened their page).
  require_once __DIR__ . '/digest.php';
  foreach (['partner_lib', 'bid_lib', 'lead_lib'] as $l) if (is_file(__DIR__ . '/' . $l . '.php')) require_once __DIR__ . '/' . $l . '.php';
  if ($force){ [$ok] = digest_send(true); return $ok; }
  return digest_maybe_run();
}
