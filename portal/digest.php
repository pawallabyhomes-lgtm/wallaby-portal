<?php
// digest.php - the one morning email, and the helpers behind it (pack v2.0).
//
// HISTORY, so nobody breaks this again: pack v1.4 built a morning digest here (signatures waiting,
// unread messages, money, bids, partner paperwork, roofing leads, who opened their page). Pack v1.7
// then REPLACED this file with a command-line-only follow-up mailer that answered 404 to any browser
// request. today.php loads this file first, so the whole Today screen was a 404 from 11 Sep 2026
// until v2.0, and the "who opened their page" section vanished with it.
//
// This file is safe to include from a web page. It only refuses to be OPENED directly in a browser.
// It merges both digests: v1.4's "what needs a hand" sections plus v1.7's quote follow-up sections.
// Sent once per day, whichever comes first: cron, or the first office visit to Today / Jobs after 6 am.
//
// Cron (cPanel > Cron Jobs), server time:
//   5 6 * * *   /usr/local/bin/php /home/wallabyh/public_html/portal/digest.php >> /home/wallabyh/wallaby-secure/data-backups/digest.log 2>&1

if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)){ http_response_code(404); exit('Not found.'); }

if (!defined('PORTAL_DIGEST_LIB')){
  define('PORTAL_DIGEST_LIB', true);
  if (!defined('PORTAL_DIGEST_FROM_HOUR')) define('PORTAL_DIGEST_FROM_HOUR', 6);
  if (!defined('PORTAL_DIGEST_TO')) define('PORTAL_DIGEST_TO', 'winston@wallabyhomes.com');
  if (is_file(__DIR__ . '/digest_lib.php')) require_once __DIR__ . '/digest_lib.php';   // v1.7 quote follow-up collector

  function digest_stamp_file(){ return DATA_DIR . '/.digest-sent'; }

  /** Owner logins with an email address (fallback: PORTAL_DIGEST_TO). Used for login alerts and the digest. */
  function portal_owner_emails(){
    $to = [];
    if (function_exists('users_all')) foreach ((array)users_all() as $u){
      if (empty($u['active']) || ($u['role'] ?? '') !== 'owner') continue;
      $e = trim((string)($u['email'] ?? ''));
      if ($e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL) && !in_array(strtolower($e), array_map('strtolower', $to), true)) $to[] = $e;
    }
    if (!$to) $to[] = PORTAL_DIGEST_TO;
    return $to;
  }

  /** Who gets the digest: every active owner and staff login with an email (fallback: PORTAL_DIGEST_TO). */
  function digest_recipients(){
    $to = portal_owner_emails();
    if (function_exists('users_all')) foreach ((array)users_all() as $u){
      if (empty($u['active']) || ($u['role'] ?? '') !== 'staff') continue;
      $e = trim((string)($u['email'] ?? ''));
      if ($e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL) && !in_array(strtolower($e), array_map('strtolower', $to), true)) $to[] = $e;
    }
    return $to;
  }

  /** Plain label for a views[] key: client / permit / team / team:<id>. */
  function digest_view_label($job, $k){
    if ($k === 'client') return trim((string)($job['client'] ?? '')) !== '' ? $job['client'] . ' (client)' : 'the client';
    if ($k === 'permit') return 'the inspector';
    if (str_starts_with((string)$k, 'permit:')){   // RL1: one of the people on the inspector page
      $mid = substr($k, 7);
      foreach (($job['team'] ?? []) as $tm) if (($tm['id'] ?? '') === $mid) return ($tm['name'] ?? 'an inspector') . ' (inspector)';
      return 'an inspector';
    }
    if (str_starts_with((string)$k, 'team:')){
      $mid = substr($k, 5);
      foreach (($job['team'] ?? []) as $tm) if (($tm['id'] ?? '') === $mid) return ($tm['name'] ?? 'a team member') . ' (team)';
    }
    return 'a team member';
  }

  /**
   * Everyone who opened a client / team / inspector page, or asked for their link from the website,
   * since $since (unix). Returns rows: [job, link, who, what, ts]. Newest first.
   */
  function digest_recent_views($since){
    $rows = [];
    foreach (jobs_index() as $s){
      $j = load_job($s); if (!$j || !empty($j['archived'])) continue;
      $name = (string)($j['name'] ?? $s);
      foreach (($j['views'] ?? []) as $k => $v){
        $ts = (int)($v['ts'] ?? 0);
        if ($ts >= $since) $rows[] = ['job' => $name, 'slug' => $s, 'who' => digest_view_label($j, $k), 'what' => 'opened their page', 'ts' => $ts];
      }
      foreach (($j['activity'] ?? []) as $a){
        if (($a['who'] ?? '') === 'Website' && (int)($a['ts'] ?? 0) >= $since && str_contains((string)($a['text'] ?? ''), 'asked for it from the website')){
          $rows[] = ['job' => $name, 'slug' => $s, 'who' => trim((string)($j['client'] ?? '')) !== '' ? $j['client'] . ' (client)' : 'the client', 'what' => 'asked for their link from the website', 'ts' => (int)$a['ts']];
        }
      }
    }
    usort($rows, fn($a, $b) => $b['ts'] <=> $a['ts']);
    return $rows;
  }

  /** Build the digest. Returns ['lines' => [...plain text lines], 'rows' => [label => value], 'count' => n]. */
  function digest_build(){
    $now = time(); $today = date('Y-m-d'); $yday = date('Y-m-d', $now - 86400);
    $sig = []; $msgs = []; $due = []; $views = []; $sched = [];
    foreach (jobs_index() as $s){
      $j = load_job($s); if (!$j || !empty($j['archived'])) continue;
      $name = $j['name'] ?? $s;
      foreach (($j['sections'] ?? []) as $sc) foreach (($sc['items'] ?? []) as $it){
        if (!empty($it['sig_req']) && empty($it['approval'])) $sig[] = $name . ': ' . ($it['label'] ?? ($it['file'] ?? 'document'));
      }
      if (($j['quote']['status'] ?? '') === 'published') $sig[] = $name . ': quote';
      $ms = $j['messages'] ?? [];
      if ($ms && count($ms) > ($j['msgs_seen_n'] ?? 0) && (end($ms)['from'] ?? 'client') !== 'owner') $msgs[] = $name . ': "' . mb_substr(trim((string)(end($ms)['text'] ?? '')), 0, 90) . '"';
      $tm = $j['teammsgs'] ?? [];
      if ($tm && count($tm) > ($j['team_seen_n'] ?? 0) && (end($tm)['from'] ?? 'team') !== 'owner') $msgs[] = $name . ' (team): "' . mb_substr(trim((string)(end($tm)['text'] ?? '')), 0, 90) . '"';
      if (function_exists('money_has') && money_has($j)){ $tt = money_totals($j); if ($tt['balance'] > 0) $due[] = $name . ': ' . money_fmt($tt['balance']) . ' outstanding'; }
      foreach (($j['views'] ?? []) as $k => $v){ if (date('Y-m-d', (int)($v['ts'] ?? 0)) === $yday) $views[] = $name . ': ' . digest_view_label($j, $k) . ' opened their page'; }
      foreach (($j['activity'] ?? []) as $a){
        if (($a['who'] ?? '') === 'Website' && date('Y-m-d', (int)($a['ts'] ?? 0)) === $yday && str_contains((string)($a['text'] ?? ''), 'asked for it from the website')) $views[] = $name . ': the client asked for their link from the website';
      }
      foreach (($j['schedule'] ?? []) as $row){
        $st = !empty($row['start']) ? strtotime($row['start']) : 0;
        if ($st && $st >= strtotime('today') && $st < strtotime('today') + 7 * 86400 && ($row['status'] ?? '') !== 'done') $sched[] = $name . ': ' . ($row['title'] ?? $row['label'] ?? $row['name'] ?? 'task') . ' starts ' . date('D j M', $st);
      }
    }
    $bids = [];
    if (function_exists('bid_attention')){
      $ba = bid_attention();
      foreach ($ba['due_week'] as $r){ $c = bid_counts($r); $bids[] = $r['title'] . ': due ' . bid_due_label($r) . ', ' . $c['replied'] . ' of ' . $c['total'] . ' replied'; }
      foreach ($ba['silent'] as $r) $bids[] = $r['title'] . ': no replies yet';
    }
    $partners = [];
    if (function_exists('partner_attention')){
      $pa = partner_attention();
      foreach (($pa['new'] ?? []) as $p) $partners[] = (($p['company'] ?? '') ?: ($p['contact']['name'] ?? 'someone')) . ' applied';
      foreach (($pa['expiring'] ?? []) as $x) $partners[] = (($x['partner']['company'] ?? '') ?: 'a partner') . ': ' . implode(', ', $x['warn']);
    }
    $leads = [];
    if (function_exists('lead_quote_due_open')){ foreach ((array)lead_quote_due_open() as $l){ if (!is_array($l)) continue; $ln = (string)(($l['contact']['name'] ?? '') ?: ($l['name'] ?? 'a lead')); $leads[] = $ln . ': quote due ' . (!empty($l['quote_due']) ? date('D g:i a', (int)$l['quote_due']) : 'soon'); } }
    // v1.7 quote follow-ups (digest_lib.php)
    $fu = function_exists('portal_digest_collect') ? portal_digest_collect() : ['overdue' => [], 'today' => [], 'expiring' => [], 'expired' => [], 'quiet' => []];
    $sections = [
      ...(function_exists('todos_digest_sections') ? todos_digest_sections() : []),   // v3.4: to-dos late, to do today, nudges due
      ['Follow-ups overdue', $fu['overdue'] ?? []],
      ['Follow up today', $fu['today'] ?? []],
      ...(function_exists('trades_digest_sections') ? trades_digest_sections() : []),   // TRADES: subs to send, sign, sign off, pay
      ['Waiting for a signature', $sig],
      ['Unread messages', $msgs],
      ['Bid requests', $bids],
      ['Money to collect', $due],
      ['This week on site', $sched],
      ['Quotes expiring in the next 3 days', $fu['expiring'] ?? []],
      ['Quotes expired, no decision yet', $fu['expired'] ?? []],
      ['Sent a week or more ago, never nudged', $fu['quiet'] ?? []],
      ['Trade partners', $partners],
      ['Roofing leads', $leads],
      ['Opened their page yesterday', $views],
    ];
    $lines = []; $count = 0; $rows = [];
    foreach ($sections as [$h, $list]){
      if (!$list) continue;
      $count += count($list);
      $rows[$h] = count($list);
      $lines[] = strtoupper($h) . ' (' . count($list) . ')';
      foreach (array_slice($list, 0, 10) as $l) $lines[] = '  - ' . $l;
      if (count($list) > 10) $lines[] = '  ... and ' . (count($list) - 10) . ' more';
      $lines[] = '';
    }
    return ['lines' => $lines, 'rows' => $rows, 'count' => $count];
  }

  function digest_send($force = false){
    $d = digest_build();
    if (!$d['count'] && !$force) return [true, 'Nothing needs a hand today; no digest sent.'];
    $subject = 'Good morning: ' . $d['count'] . ' thing' . ($d['count'] === 1 ? '' : 's') . ' need a hand (' . date('D j M') . ')';
    $base = rtrim(PORTAL_BASE_URL, '/');
    $plain = "Morning. Here is the portal at " . date('g:i a') . ".\n\n" . implode("\n", $d['lines']) . "\nOpen Today: " . $base . "/today.php\n";
    $n = 0;
    foreach (digest_recipients() as $to){
      portal_notify($subject, $plain, ['to' => $to, 'heading' => 'WallabyPortal', 'sub' => 'Morning digest, ' . date('l M j'),
        'intro' => "Here is what needs a hand today.\n\n" . implode("\n", $d['lines']), 'cta' => [$base . '/today.php', 'Open Today'],
        'note' => 'Sent once a day when there is something to do. Follow-up dates are set on the Jobs page cards.']);
      $n++;
    }
    @file_put_contents(digest_stamp_file(), date('Y-m-d'));
    return [true, 'Digest sent to ' . $n . ' address' . ($n === 1 ? '' : 'es') . ' (' . $d['count'] . ' items).'];
  }

  /** Called from today.php and the Jobs page: send once per day after 6 am if cron has not already. Cheap when it has. */
  function digest_maybe_run(){
    if ((int)date('G') < PORTAL_DIGEST_FROM_HOUR) return false;
    $f = digest_stamp_file();
    if (is_file($f) && trim((string)file_get_contents($f)) === date('Y-m-d')) return false;
    @file_put_contents($f, date('Y-m-d'));   // claim the day first so two office tabs do not both send
    try { digest_send(); } catch (Throwable $e){ return false; }
    return true;
  }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)){
  require_once __DIR__ . '/lib.php';
  if (is_file(__DIR__ . '/partner_lib.php')) require_once __DIR__ . '/partner_lib.php';
  if (is_file(__DIR__ . '/bid_lib.php')) require_once __DIR__ . '/bid_lib.php';
  if (is_file(__DIR__ . '/lead_lib.php')) require_once __DIR__ . '/lead_lib.php';
  [$ok, $msg] = digest_send(in_array('--force', $argv ?? [], true));
  echo date('Y-m-d H:i:s'), ' ', $msg, "\n";
  exit($ok ? 0 : 1);
}
