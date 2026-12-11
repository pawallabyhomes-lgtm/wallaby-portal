<?php
/* nx_lib.php - pack NX1 (4 Nov 2026): "Your next steps" for the client, and reminder emails.
 *
 * Winston (4 Nov): a client who has something to sign could not see it anywhere, and could not tell what to do next.
 * He picked Option A: one "Your next steps" card at the very top of the client's home, numbered, with a button on each
 * (canvas "Client Portal: The Journey", 4 Nov row). He also asked for reminder emails he can switch on.
 *
 *   nx_actions($job)          everything that waits on the client, most important first (agreements, approvals,
 *                             payments due, their to-dos). One list feeds the card, the hero line, the owner's
 *                             heads-up box and the reminder emails, so they can never disagree.
 *   nx_card_html(...)         the card (cph_view.php prints it at the top of the client home and in the preview)
 *   nx_owner_flags($job)      what the owner should fix: stops past their date and not ticked, a closed agreement,
 *                             no payments entered, no client email
 *   nx_remind_*               the reminder emails. OFF until the owner switches them on in Setup > Client portal.
 *                             Each job can be switched on or off on its own Client page.
 *
 * No em dashes in anything a person reads. Plain Nashville English. Client names never leave their own job.
 * This file has no side effects when included: it only defines functions.
 */
if (!defined('NX_V')){
define('NX_V', 'nx1');

/* ------------------------------------------------------------------ small helpers */
// The off switch for Web Developer: PORTAL_NX_OFF = true in config.php takes the card, the heads-up box and every reminder
// email away at once (the fixes to the countdown, the Contracts tab and the signing room stay).
function nx_off(){ return defined('PORTAL_NX_OFF') && PORTAL_NX_OFF; }
function nx_e($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function nx_tz(){ static $tz = null; return $tz ?: ($tz = new DateTimeZone('America/Chicago')); }
function nx_today(){ $t = $GLOBALS['NX_NOW'] ?? null; return ($t ? (new DateTimeImmutable('@' . (int)$t))->setTimezone(nx_tz()) : new DateTimeImmutable('now', nx_tz()))->format('Y-m-d'); }   // NX_NOW: a reminder run's own clock
function nx_ts_day($ts){ return (new DateTimeImmutable('@' . (int)$ts))->setTimezone(nx_tz())->format('Y-m-d'); }
function nx_ymd($s){
  $s = trim((string)$s);
  if ($s === '') return '';
  if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) return checkdate((int)substr($s, 5, 2), (int)substr($s, 8, 2), (int)substr($s, 0, 4)) ? $s : '';
  // only real calendar dates ("Nov 10, 2026", "November 10th 2026", "11/10/2026", "Nov 10"); never words like "Monday"
  // or "On swim day". A date with no year is the one nearest today (within six months either way).
  $s = preg_replace('/^(?:due:?|by|on)\s+/i', '', $s);
  $s = preg_replace('/(\d)(st|nd|rd|th)\b/i', '$1', $s);
  if (preg_match('/^(?:[A-Z][a-z]{2,8}\.? \d{1,2},? \d{4}|\d{1,2}\/\d{1,2}\/\d{4})$/', $s)){
    $t = strtotime($s);
    return $t ? date('Y-m-d', $t) : '';
  }
  if (preg_match('/^([A-Z][a-z]{2,8})\.? (\d{1,2})$/', $s, $m)){
    $base = DateTimeImmutable::createFromFormat('!Y-m-d', nx_today(), nx_tz());
    $best = ''; $bestGap = 999;
    foreach ([-1, 0, 1] as $dy){ $t = strtotime($m[1] . ' ' . $m[2] . ', ' . ((int)$base->format('Y') + $dy)); if (!$t) continue; $c = date('Y-m-d', $t);
      $gap = abs((int)$base->diff(DateTimeImmutable::createFromFormat('!Y-m-d', $c, nx_tz()))->format('%r%a')); if ($gap < $bestGap){ $bestGap = $gap; $best = $c; } }
    return $bestGap <= 183 ? $best : '';
  }
  return '';
}
function nx_fmt($ymd, $f){ if ($ymd === '') return ''; $d = DateTimeImmutable::createFromFormat('!Y-m-d', $ymd, nx_tz()); return $d ? $d->format($f) : ''; }
function nx_days($ymd){   // whole days from today (Central) to $ymd; negative = past
  if ($ymd === '') return null;
  $a = DateTimeImmutable::createFromFormat('!Y-m-d', nx_today(), nx_tz()); $b = DateTimeImmutable::createFromFormat('!Y-m-d', $ymd, nx_tz());
  if (!$a || !$b) return null;
  return (int)$a->diff($b)->format('%r%a');
}
function nx_words($n){ $w = ['None', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten']; return $w[$n] ?? (string)$n; }
function nx_first($name){ $w = preg_split('/\s+/', trim((string)$name)); return (string)($w[0] ?? ''); }
function nx_lcfirst($s){ $s = (string)$s; return ($s !== '' && !preg_match('/^[A-Z]{2}/', $s)) ? mb_strtolower(mb_substr($s, 0, 1)) . mb_substr($s, 1) : $s; }
function nx_icon($n){
  $p = [
    'pen' => '<path d="M4 20h4L19 9l-4-4L4 16zM14 6l4 4"/>',
    'check' => '<path d="M5 12.5l4.5 4.5L19 7.5"/>',
    'card' => '<rect x="3" y="6" width="18" height="13" rx="2"/><path d="M3 10h18M7 15h4"/>',
    'flag' => '<path d="M5 21V4M5 4h11l-2 4 2 4H5"/>',
    'lock' => '<rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/>',
    'photo' => '<rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="9" cy="10" r="1.6"/><path d="m4 18 5-5 4 4 3-3 4 4"/>',
    'bell' => '<path d="M6 16V11a6 6 0 0 1 12 0v5l2 2H4zM10 20a2 2 0 0 0 4 0"/>',
    'alert' => '<path d="M12 4 2.5 20h19z"/><path d="M12 10v4M12 17h.01"/>',
    'clock' => '<circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/>',
  ][$n] ?? '';
  return '<svg class="nx-i" viewBox="0 0 24 24" aria-hidden="true">' . $p . '</svg>';
}
// the sections a client can see, the same rules job.php uses for its folders
function nx_client_sections($job){
  $out = [];
  foreach ((array)($job['sections'] ?? []) as $si => $sec){
    if (function_exists('acc_can_see_folder')){ if (acc_can_see_folder($sec, 'client')) $out[$si] = $sec; continue; }   // CORE2: the rulebook says
    $vis = (string)($sec['vis'] ?? 'all');
    if (in_array($vis, ['owner', 'permit'], true)) continue;
    if (($sec['shown'] ?? 'show') === 'hide') continue;
    if (function_exists('sec_is_internal') && sec_is_internal($sec)) continue;
    $out[$si] = $sec;
  }
  return $out;
}
// the side-menu key shell.js gives a folder's screen (job.php's heading id is "sec-" + the id's letters and digits)
function nx_folder_go($sec){ return 'f-sec-' . preg_replace('/[^a-z0-9]/', '', (string)($sec['id'] ?? '')); }
function nx_brand_name($job){ $b = function_exists('job_brand') ? job_brand($job) : []; return (string)($b['name'] ?? 'Wallaby'); }
function nx_office_tel(){ return defined('CX4_OFFICE_TEL') ? CX4_OFFICE_TEL : '(629) 231-1117'; }
function nx_project_url($job){
  if (function_exists('cx4_project_url')) return cx4_project_url($job);
  return (defined('PORTAL_BASE_URL') ? PORTAL_BASE_URL : '') . '/' . rawurlencode((string)($job['slug'] ?? '')) . '?k=' . urlencode((string)($job['clientkey'] ?? ''));
}
function nx_agreement_title($it){
  if (function_exists('cx4_title')) return cx4_title($it);
  $t = (string)($it['label'] ?? ($it['file'] ?? 'Agreement'));
  return trim(preg_replace('/(\s+[\x{2014}-]+\s+|,\s+)(please read and sign|signed)$/u', '', $t));
}
function nx_item_label($it){
  $t = trim((string)($it['label'] ?? '')) !== '' ? (string)$it['label'] : (string)($it['file'] ?? 'Document');
  $t = trim(preg_replace('/(\s+[\x{2014}-]+\s+|,\s+)please (approve|read and sign|sign)$/iu', '', $t));
  return $t;
}
// when an approval was asked for: admin.php writes "<name> requested client approval on <label>" in the job's Activity.
// The file's own date is only a fallback (a photo from September can be asked about today).
function nx_approval_since($job, $it){
  $lbl = trim((string)($it['label'] ?? '')) !== '' ? (string)$it['label'] : (string)($it['file'] ?? '');
  $ts = 0;
  foreach ((array)($job['activity'] ?? []) as $a) if (($a['type'] ?? '') === 'approval' && str_ends_with((string)($a['text'] ?? ''), ' requested client approval on ' . $lbl)) $ts = max($ts, (int)($a['ts'] ?? 0));
  return $ts ?: (strtotime((string)($it['date'] ?? '')) ?: 0);
}
// the date a client asked (through the message box) about this item, after it closed: '' when they have not
function nx_asked($job, $re, $sinceYmd){
  $since = $sinceYmd !== '' ? strtotime($sinceYmd . ' 00:00:00') : 0;
  foreach (array_reverse((array)($job['messages'] ?? [])) as $m){
    if (($m['from'] ?? 'client') === 'owner') continue;
    if (trim((string)($m['re'] ?? '')) !== trim((string)$re)) continue;
    if (!preg_match('/\breopen|\bre-?send\b|\bsend\b.{0,80}\bagain\b/i', (string)($m['text'] ?? ''))) continue;   // "Please send my ... again", or the client's own words
    $t = strtotime((string)($m['date'] ?? ''));
    if ($t && $t >= $since) return date('Y-m-d', $t);
  }
  return '';
}

/* ------------------------------------------------------------------ everything waiting on the client */
// Each action: key, kind (agree | agree_closed | approve | approve_closed | pay | todo), title, sub, short (for the hero
// line), btn, href or go, since (ts it started waiting), due (Y-m-d or ''), remind (true when a reminder email may
// mention it), plus what the card needs to draw its button (todo id, the item's label for "Ask").
function nx_load_contracts(){   // the agreement helpers (cx4_*), when a page has not loaded them yet
  if (!function_exists('cx4_state') && is_file(__DIR__ . '/contract_sign.php')) require_once __DIR__ . '/contract_sign.php';
  if (!function_exists('cph_todos') && function_exists('cph_view_load')) cph_view_load();   // the client's own to-dos (cph_view.php reads them)
}
function nx_actions($job){
  nx_load_contracts();
  $acts = [];
  $today = nx_today();
  $openAgree = false;
  foreach (nx_client_sections($job) as $si => $sec){
    foreach ((array)($sec['items'] ?? []) as $ii => $it){
      if (empty($it['sig_req']) || !empty($it['approval'])) continue;
      $openUntil = nx_ymd((string)($it['open_until'] ?? ''));
      $closed = $openUntil !== '' && $openUntil < $today;
      $since = strtotime((string)($it['date'] ?? '')) ?: 0;
      if (!empty($it['contract'])){
        $cid = (string)$it['contract'];
        if (function_exists('cx4_superseded') && cx4_superseded($job, $it)) continue;   // a newer version is the one to sign
        $rel = $job['contracts'][$cid]['released'] ?? null;
        if (is_array($rel) && !empty($rel['ts'])) $since = (int)$rel['ts'];
        foreach ((array)($it['reopened'] ?? []) as $ro) $since = max($since, (int)($ro['ts'] ?? 0));   // a reopened one starts waiting again
        $title = nx_agreement_title($it);
        $stale = function_exists('cx_item_stale') && cx_item_stale($job, $it);
        $room = function_exists('cx4_room_url') ? cx4_room_url($job, $cid, (int)($it['cver'] ?? 0)) : '';
        if ($closed || $stale){
          $asked = nx_asked($job, $title, $closed ? $openUntil : '');
          $readable = $closed && !$stale;   // the signing room shows a stale one as "updated, call the office", with no text
          $acts[] = ['key' => 'agr:' . $cid . ':' . (int)($it['cver'] ?? 0), 'kind' => 'agree_closed', 'cid' => $cid, 'stale' => $stale, 'closed_on' => $closed ? $openUntil : '',
            'title' => 'Your ' . $title . ' needs to be sent again',
            'sub' => ($stale ? 'It was updated after we sent it. ' : 'Signing closed on ' . nx_fmt($openUntil, 'D, M j') . '. ')
                   . ($asked !== '' ? 'You asked Winston on ' . nx_fmt($asked, 'M j') . '. We will email you when it is ready to sign.' : ($readable ? 'You can still read it. ' : '') . 'Ask Winston and he will send you ' . ($stale ? 'the new version' : 'it again') . ' to sign.'),
            'short' => 'ask Winston to send your ' . $title . ' again', 'href' => $readable ? $room : '', 'btn' => 'Read it', 'ask' => $asked === '' ? $title : '', 'asked' => $asked,
            'waiting' => $asked !== '', 'since' => $since, 'due' => '', 'remind' => false, 'urgent' => true];
          continue;
        }
        $st = function_exists('cx4_state') ? cx4_state($job, $it) : ['done' => 0, 'total' => max(1, count((array)($it['signers'] ?? []))), 'signers' => []];
        $sub = '';
        if ($st['total'] > 1 && $st['done'] > 0){
          $did = []; $left = [];
          foreach ((array)$st['signers'] as $s) { if (!empty($s['ap'])) $did[] = nx_first($s['name']); else $left[] = nx_first($s['name']); }
          $sub = implode(' and ', $did) . ' signed. Still to sign: ' . implode(' and ', $left) . '. ';
        }
        $sub .= ($openUntil !== '' ? 'Open until ' . nx_fmt($openUntil, 'D, M j') . '. ' : '') . 'About 10 minutes.';
        $acts[] = ['key' => 'agr:' . $cid . ':' . (int)($it['cver'] ?? 0), 'kind' => 'agree', 'title' => 'Sign your ' . $title, 'sub' => $sub,
          'short' => 'sign your ' . $title, 'href' => $room, 'btn' => ($st['done'] ?? 0) > 0 ? 'Continue signing' : 'Read and sign',
          'since' => $since, 'due' => $openUntil, 'remind' => true, 'urgent' => true];
        $openAgree = true;
        continue;
      }
      // any other document Winston asked them to approve
      $lbl = nx_item_label($it);
      $since = nx_approval_since($job, $it);
      if ($closed){
        $asked = nx_asked($job, $lbl, $openUntil);
        $acts[] = ['key' => 'apr:' . ($sec['id'] ?? $si) . ':' . (string)($it['file'] ?? $ii), 'kind' => 'approve_closed', 'title' => $lbl . ': approval closed', 'closed_on' => $openUntil,
          'sub' => 'It was open until ' . nx_fmt($openUntil, 'D, M j') . '. ' . ($asked !== '' ? 'You asked us to send it again on ' . nx_fmt($asked, 'M j') . '.' : 'Ask us and we will send it again.'),
          'short' => 'ask us to send ' . $lbl . ' again', 'go' => nx_folder_go($sec), 'btn' => 'See it', 'ask' => $asked === '' ? $lbl : '', 'asked' => $asked,
          'waiting' => $asked !== '', 'since' => $since, 'due' => '', 'remind' => false, 'urgent' => false];
        continue;
      }
      $acts[] = ['key' => 'apr:' . ($sec['id'] ?? $si) . ':' . (string)($it['file'] ?? $ii), 'kind' => 'approve', 'title' => 'Approve: ' . $lbl,
        'sub' => 'In ' . (string)($sec['name'] ?? 'Documents') . '.' . ($openUntil !== '' ? ' Open until ' . nx_fmt($openUntil, 'D, M j') . '.' : ''),
        'short' => 'approve ' . $lbl, 'go' => nx_folder_go($sec), 'btn' => 'Review and approve',
        'since' => $since, 'due' => $openUntil, 'remind' => true, 'urgent' => true];
    }
  }
  // a proposal (quote) published and waiting for their signature (quote_lib.php draws it under Proposal)
  $q = is_array($job['quote'] ?? null) ? $job['quote'] : [];
  $qExp = nx_ymd((string)($q['expires'] ?? ''));
  if (($q['status'] ?? '') === 'published' && empty($q['approval']) && !($qExp !== '' && $qExp < nx_today()) && !(function_exists('quote_expired') && quote_expired($q))){   // expired: checked here too (today.php and the command line do not load quote_lib.php)
    $isRoof = ($job['brand'] ?? '') === 'roof';
    $acts[] = ['key' => 'quote:' . substr(md5((string)($q['published'] ?? '') . '|' . (string)($q['model_label'] ?? '')), 0, 8), 'kind' => 'quote',
      'title' => 'Review and sign your ' . ($isRoof ? 'roof quote' : 'proposal'), 'sub' => 'Under ' . ($isRoof ? 'Your roof quote' : 'Proposal') . '.' . (($e = nx_ymd((string)($q['expires'] ?? ''))) !== '' ? ' Good until ' . nx_fmt($e, 'D, M j') . '.' : ''),
      'short' => 'review and sign your ' . ($isRoof ? 'roof quote' : 'proposal'), 'go' => 'quote', 'btn' => 'Review and sign',
      'since' => strtotime((string)($q['published'] ?? '')) ?: 0, 'due' => nx_ymd((string)($q['expires'] ?? '')), 'remind' => empty($job['stage']) || $job['stage'] !== 'quote', 'urgent' => true];
  }
  // payments: the first one not paid that is due within two weeks, overdue, or due on signing (an agreement waits, or
  // has just been signed). Payments with word-only due dates ("On swim day") are passed over, never in the way.
  $signedAgree = false;   // an agreement signed in the last 14 days: an "on signing" payment is due now
  foreach (nx_client_sections($job) as $sec) foreach ((array)($sec['items'] ?? []) as $it){
    if (empty($it['contract']) || empty($it['approval'])) continue;
    $ap = (array)$it['approval']; $at = strtotime((string)($ap['iso'] ?? '')) ?: strtotime((string)($ap['date'] ?? ''));
    if ($at && nx_days(nx_ts_day($at)) !== null && nx_days(nx_ts_day($at)) >= -14) $signedAgree = true;
  }
  if (function_exists('money_has') && money_has($job)){
    foreach ((array)($job['money']['payments'] ?? []) as $pi => $p){
      if (($p['status'] ?? 'due') === 'paid') continue;
      $amt = function_exists('money_fmt') ? money_fmt((float)($p['amount'] ?? 0)) : '$' . number_format((float)($p['amount'] ?? 0));
      $dueTxt = trim((string)($p['due'] ?? '')); $due = nx_ymd($dueTxt); $d = nx_days($due);
      $onSign = $due === '' && preg_match('/\b(on|at|upon|when|after)\s+(you\s+)?sign(ing|ed)?\b(?!\s*-?\s*off)/i', $dueTxt) && ($openAgree || $signedAgree);   // "On signing this Agreement", never "At final walkthrough sign-off"
      if (!$onSign && $d === null) continue;   // a word-only due date: shown under Payments, not a next step
      if (!$onSign && $d > 14) break;          // the next dated payment is not due yet, nor are the ones after it
      $sub = $onSign ? ($openAgree ? 'Due when you sign your agreement.' : 'Due now that your agreement is signed.') : ($d < 0 ? 'It was due ' . nx_fmt($due, 'D, M j') . '.' : ($d === 0 ? 'Due today.' : 'Due ' . nx_fmt($due, 'D, M j') . '.'));
      $acts[] = ['key' => 'pay:' . $pi . ':' . substr(md5((string)($p['label'] ?? '') . '|' . (string)($p['amount'] ?? '')), 0, 8), 'kind' => 'pay',
        'title' => 'Payment due: ' . (string)($p['label'] ?? 'Payment') . ', ' . $amt, 'sub' => $sub, 'short' => 'your ' . nx_lcfirst((string)($p['label'] ?? 'payment')) . ' payment',
        'go' => 'payments', 'btn' => 'See payments', 'since' => $due !== '' ? strtotime($due) : time(), 'due' => $due, 'remind' => !$onSign || !$openAgree, 'urgent' => $onSign || ($d !== null && $d <= 3)];
      break;   // one payment at a time
    }
  }
  // their own to-dos (v3.4): waiting on the client, shown to the client, not done. Not when the office hid the Get ready
  // block on this job's client page (Edit this page): that is the office saying "not on the page".
  $hiddenBlocks = (array)($job['client_home']['hidden'] ?? []);
  if (function_exists('cph_todos') && !in_array('ready', $hiddenBlocks, true)){
    [$mine] = cph_todos($job);
    $title = function_exists('wt_client_title') ? 'wt_client_title' : fn($t) => (string)($t['title'] ?? '');
    foreach ($mine as $t){
      $due = nx_ymd((string)($t['due'] ?? '')); $d = nx_days($due);
      $acts[] = ['key' => 'todo:' . (string)$t['id'], 'kind' => 'todo', 'title' => $title($t),
        'sub' => $due !== '' ? (($d !== null && $d < 0) ? 'We were hoping for this by ' . nx_fmt($due, 'D, M j') . '.' : 'By ' . nx_fmt($due, 'D, M j') . '.') : 'When you can.',
        'short' => nx_lcfirst($title($t)), 'todo' => (string)$t['id'], 'btn' => 'Mark it done',
        'since' => (int)($t['created_ts'] ?? 0) ?: time(), 'due' => $due, 'remind' => true, 'urgent' => $d !== null && $d <= 2];
    }
  }
  // most important first: agreements (open, then closed), approvals, the payment, then to-dos by date
  $rank = ['agree' => 0, 'agree_closed' => 1, 'quote' => 2, 'approve' => 3, 'pay' => 4, 'todo' => 5, 'approve_closed' => 6];
  usort($acts, function($a, $b) use ($rank){
    $w = (int)!empty($a['waiting']) <=> (int)!empty($b['waiting']); if ($w) return $w;   // what they asked us for goes after what is theirs to do
    $r = $rank[$a['kind']] <=> $rank[$b['kind']]; if ($r) return $r;
    return strcmp($a['due'] !== '' ? $a['due'] : '9999', $b['due'] !== '' ? $b['due'] : '9999');
  });
  return $acts;
}
// the hero's line, when something waits on the client: "Next for you: sign your Pool Installation Agreement."
function nx_hero_line($job){
  if (nx_off()) return '';
  $a = array_values(array_filter(nx_actions($job), fn($x) => empty($x['waiting'])));
  if (!$a) return '';
  $s = (string)$a[0]['short'];
  return 'Next for you: <b>' . nx_e($s) . '</b>.' . (count($a) > 1 ? ' ' . nx_e(nx_words(count($a) - 1)) . ' more ' . (count($a) === 2 ? 'thing' : 'things') . ' above.' : '');
}

/* ------------------------------------------------------------------ the card (Option A) */
// $mode: 'client' (job.php) or 'preview' (the Client page tab). $k is the client's key (the tick and ask forms need it).
function nx_card_html($job, $mode = 'client', $k = ''){
  if (nx_off()) return '';
  $all = nx_actions($job);
  $acts = array_values(array_filter($all, fn($a) => empty($a['waiting'])));
  $wait = array_values(array_filter($all, fn($a) => !empty($a['waiting'])));
  $pre = $mode === 'preview';
  $can = !$pre && $k !== '' && (string)($job['clientkey'] ?? '') !== '' && hash_equals((string)$job['clientkey'], (string)$k) && empty($GLOBALS['owner']);
  $n = count($acts);
  $assets = '<link rel="stylesheet" href="nx.css?v=' . nx_asset_v() . '"><script src="nx.js?v=' . nx_asset_v() . '" defer></script>';
  $covers = []; foreach ($all as $a) if (!empty($a['go']) && !str_starts_with((string)$a['go'], 'f-') && $a['go'] !== 'payments') $covers[$a['go']] = 1;   // what shell.js must not list twice
  $h = '<section class="nx-card' . ($pre ? ' nx-pre' : '') . '" id="nx-steps" data-nx-card data-cph-solo data-nx-n="' . $n . '" data-nx-covers="' . nx_e(implode(' ', array_keys($covers))) . '"' . ($all ? '' : ' hidden') . ' aria-labelledby="nx-h">';
  $h .= '<div class="nx-head"><div><div class="nx-lbl">Your next steps</div><h2 id="nx-h" data-cph-count="' . $n . '">' . ($n || !$wait ? nx_e(nx_words($n)) . ' thing' . ($n === 1 ? '' : 's') . ' for you' : 'Nothing waiting on you') . '</h2></div>'
      . ($n ? '<p class="nx-why">Take care of ' . ($n === 1 ? 'this' : 'these') . ' and your build stays on schedule.</p>' : '') . '</div>';
  $h .= '<ol class="nx-list">';
  foreach ($acts as $i => $a){
    $first = $i === 0;
    $h .= '<li class="nx-row nx-' . nx_e($a['kind']) . ($first ? ' nx-first' : '') . '" data-nx-key="' . nx_e($a['key']) . '">';
    $h .= '<span class="nx-num" aria-hidden="true">' . ($i + 1) . '</span>';
    $h .= '<span class="nx-tt"><b>' . nx_e($a['title']) . '</b><small>' . nx_e($a['sub']) . '</small></span>';
    $h .= '<span class="nx-acts">' . nx_buttons($job, $a, $first, $can, $pre, $k) . '</span>';
    $h .= '</li>';
  }
  $h .= '</ol>';
  $h .= '<div class="nx-extra" data-nx-extra hidden></div>';   // shell.js adds "new photos since your last visit" here
  if ($wait){
    $h .= '<div class="nx-lbl nx-wlbl">Waiting on Winston</div><ul class="nx-list nx-wlist">';
    foreach ($wait as $a) $h .= '<li class="nx-row nx-wait nx-' . nx_e($a['kind']) . '" data-nx-key="' . nx_e($a['key']) . '"><span class="nx-num nx-clock" aria-hidden="true">' . nx_icon('clock') . '</span><span class="nx-tt"><b>' . nx_e($a['title']) . '</b><small>' . nx_e($a['sub']) . '</small></span><span class="nx-acts">' . nx_buttons($job, $a, false, $can, $pre, $k) . '</span></li>';
    $h .= '</ul>';
  }
  if ($pre) $h .= '<p class="nx-prenote">This is what the client sees. In this preview the buttons open their page in a new tab; the Done and Ask buttons are theirs to press.</p>';
  return $assets . $h . '</section>';
}
function nx_buttons($job, $a, $first, $can, $pre, $k){
  $cls = 'nx-btn' . ($first ? '' : ' nx-ghost');
  $out = '';
  // "Ask Winston to send it again": a message from the client through the page's own message box (job.php client_msg)
  if (!empty($a['ask'])){
    $msg = 'Please send my ' . $a['ask'] . ' again so I can ' . ($a['kind'] === 'agree_closed' ? 'sign it' : 'approve it') . '.';
    if ($can){
      $out .= '<form method="post" action="job.php" class="nx-ask" onsubmit="var b=this.querySelector(\'button\');if(b.disabled)return false;b.disabled=true;return true;"><input type="hidden" name="act" value="client_msg">'
            . '<input type="hidden" name="csrf" value="' . nx_e(function_exists('csrf_token') ? csrf_token() : '') . '">'
            . '<input type="hidden" name="j" value="' . nx_e($job['slug']) . '"><input type="hidden" name="k" value="' . nx_e($k) . '">'
            . '<input type="text" name="company" value="" style="display:none" tabindex="-1" autocomplete="off">'
            . '<input type="hidden" name="name" value="' . nx_e(function_exists('tc1_viewer_name') ? tc1_viewer_name($job, (string)($job['client'] ?? '')) : (string)($job['client'] ?? '')) . '"><input type="hidden" name="re" value="' . nx_e($a['ask']) . '">'
            . '<input type="hidden" name="message" value="' . nx_e($msg) . '">'
            . '<button type="submit" class="nx-btn">' . ($a['kind'] === 'agree_closed' ? 'Ask Winston to send it again' : 'Ask us to send it again') . '</button></form>';
    } else {
      $out .= '<span class="nx-btn nx-dead" title="The client\'s button: it sends you a message asking for it again">' . ($a['kind'] === 'agree_closed' ? 'Ask Winston to send it again' : 'Ask us to send it again') . '</span>';
    }
    $cls = 'nx-btn nx-ghost';
  } elseif (!empty($a['asked'])){
    $out .= '<span class="nx-tag">Asked ' . nx_e(nx_fmt($a['asked'], 'M j')) . '</span>';
  }
  if ($a['kind'] === 'todo'){
    if ($can){
      $out .= '<form method="post" action="client_todo.php" class="nx-tick"><input type="hidden" name="j" value="' . nx_e($job['slug']) . '"><input type="hidden" name="k" value="' . nx_e($k) . '">'
            . '<input type="hidden" name="id" value="' . nx_e($a['todo']) . '"><input type="hidden" name="act" value="done">'
            . '<button type="submit" class="' . $cls . '">' . nx_icon('check') . 'Mark it done</button></form>';
    } else $out .= '<span class="' . $cls . ' nx-dead" title="The client ticks this off on their page">' . nx_icon('check') . 'Mark it done</span>';
    return $out;
  }
  if (!empty($a['href'])) $out .= '<a class="' . $cls . '" href="' . nx_e($a['href']) . '"' . ($pre ? ' target="_blank" rel="noopener"' : '') . '>' . nx_e($a['btn']) . '</a>';
  elseif (!empty($a['go'])) $out .= '<button type="button" class="' . $cls . '" data-go="' . nx_e($a['go']) . '">' . nx_e($a['btn']) . '</button>';
  return $out;
}
function nx_asset_v(){ return max((int)@filemtime(__DIR__ . '/nx.css'), (int)@filemtime(__DIR__ . '/nx.js'), 1); }

/* ------------------------------------------------------------------ the countdown never ticks a date that is only "the last date" */
// cph_countdown falls back to the last date on the Schedule when no task is called Swim day / Your keys. When that date
// is past, the hero said "&#10003; swim day, Wednesday, Sep 9" on a pool not yet built (it was the BZA hearing). Now it says
// "Dates to come". A Swim day the office picked, or a task really called Swim day, still shows its tick once past.
function nx_cd_fix($cd, $tasks){
  if (!is_array($cd) || ($cd['why'] ?? '') !== 'latest' || $cd['days'] === null || $cd['days'] >= 0) return $cd;
  // the task cph_countdown used: by id, or (no ids) the last one with that date, as cph_countdown picks it
  $hit = null;
  foreach ((array)$tasks as $t){
    if ((string)($cd['id'] ?? '') !== ''){ if ((string)($t['id'] ?? '') === (string)$cd['id']){ $hit = $t; break; } continue; }
    if ((string)($t['date'] ?? '') === (string)$cd['date'] && (!empty($cd['trade']) || empty($t['trade']))) $hit = $t;
  }
  $name = $hit ? (string)($hit['title'] ?? '') : '';
  if ($hit && ($hit['status'] ?? '') === 'done'){   // done and behind them: ticked under its own name, never as swim day (a finished job: "✓ Final walkthrough")
    $cd['why'] = 'latest_done'; $cd['own'] = $name !== '' ? $name : 'Last stop';   // a task with no title: still never "swim day"
    return $cd;
  }
  $cd['past'] = ['id' => $cd['id'], 'date' => $cd['date'], 'name' => $name];
  $cd['days'] = null; $cd['date'] = ''; $cd['id'] = ''; $cd['why'] = 'latest_past';
  return $cd;
}
// the line on the big photo: with a past "last date" ticked under its own name, its date is named by that task too
function nx_line_fix($vm, $parts){
  $cd = (array)($vm['cd'] ?? []);
  if (($cd['why'] ?? '') !== 'latest_done' || (string)($cd['own'] ?? '') === '' || !$parts || (string)($vm['ch']['line'] ?? '') !== '') return $parts;
  $parts[count($parts) - 1] = nx_e(nx_ucfirst((string)$cd['own'])) . ': <b>' . nx_e(nx_fmt((string)$cd['date'], 'l, M j')) . '</b>.';
  return $parts;
}
function nx_cd_words_done($cd){
  $names = (array)($cd['names'] ?? []);
  return (string)($cd['own'] ?? 'the last task') . ', done ' . nx_fmt((string)($cd['date'] ?? ''), 'M j') . ' (picked for you: no task is called ' . implode(' or ', $names) . ', so the last date on your own Schedule. It is ticked under its own name. Add a dated ' . (string)($names[0] ?? 'Swim day') . ' task if the build is still ahead)';
}
function nx_cd_words($cd){
  $p = (array)($cd['past'] ?? []); $names = (array)($cd['names'] ?? []);
  return 'nothing yet. No task is called ' . implode(' or ', $names) . ', and the last date on the Schedule (' . (string)($p['name'] ?? 'a task') . ', ' . nx_fmt((string)($p['date'] ?? ''), 'M j') . ') has passed, so the client sees "Dates to come". Pick a task, or add a dated ' . (string)($names[0] ?? 'Swim day') . ' task';
}

/* ------------------------------------------------------------------ Payments when none are entered yet */
// The Payments card used to vanish when the job had no payments. With an agreement out for signature it now says what
// the agreement's price is and that the schedule shows once it is signed. Nothing at all to say: still hidden.
function nx_money_card($vm, $o){
  if (nx_off()) return null;
  $job = $vm['job']; $edit = !empty($o['edit']);
  $fee = ''; $title = '';
  foreach (nx_client_sections($job) as $sec) foreach ((array)($sec['items'] ?? []) as $it){
    if (empty($it['contract']) || !empty($it['approval']) || empty($it['sig_req'])) continue;
    if (function_exists('cx4_superseded') && cx4_superseded($job, $it)) continue;
    $vals = function_exists('contract_item_vals') ? contract_item_vals($job, $it) : null;
    $f = is_array($vals) ? trim((string)($vals['FEE'] ?? '')) : '';
    $title = nx_agreement_title($it);
    if ($f !== '' && preg_match('/\d/', $f)){ $num = (float)preg_replace('/[^0-9.]/', '', $f); if ($num > 0) $fee = function_exists('money_fmt') ? money_fmt($num) : '$' . number_format($num); }
  }
  if ($title === '') return null;   // nothing to say: the old empty card (hidden for the client)
  $t = $vm['ch']['titles']['money'] ?? 'Payments';
  $lbl = function_exists('cph_ed') ? cph_ed('t:money', $t, $edit) : nx_e($t);
  $h = '<div class="cph-card cph-pad cph-money nx-money"><h3>' . $lbl . '</h3>';
  if ($fee !== '') $h .= '<div class="cph-mline"><span>Price in your agreement</span><b>' . nx_e($fee) . '</b></div>';
  $h .= '<div class="cph-mnote">Your payment schedule is in your ' . nx_e($title) . '. It shows here, with what is paid and what is next, once the agreement is signed.</div>';
  if ($edit) $h .= '<p class="cph-empty-note">No payments are entered on this job yet (Payments in the job menu). Until then the client sees this.</p>';
  return ['html' => $h . '</div>', 'empty' => false];
}

/* ------------------------------------------------------------------ the Get ready block, when the card is on top */
// The client's open to-dos moved into "Your next steps". This block keeps what is left: what they ticked lately and what
// Wallaby is working on. Empty: the client does not see it (the preview still does, marked).
function nx_b_ready($vm, $o){
  if (nx_off() && function_exists('cph_b_ready')) return cph_b_ready($vm, $o);   // the to-dos go back where they were
  $job = $vm['job']; $edit = !empty($o['edit']);
  [$mine, $done, $ours] = function_exists('cph_todos') ? cph_todos($job) : [[], [], []];
  $title = function_exists('wt_client_title') ? 'wt_client_title' : fn($t) => (string)$t['title'];
  $t0 = $vm['ch']['titles']['ready'] ?? 'Get ready';
  $h = '<div class="cph-card cph-pad cph-ready"><div class="cph-lbl">' . (function_exists('cph_ed') ? cph_ed('t:ready', $t0, $edit) : nx_e($t0)) . '</div>';
  $h .= '<h3>' . ($ours ? 'What we are working on' : ($done ? 'Done lately. Thank you.' : 'Nothing here yet')) . '</h3>';
  $box = function($on){ return '<span class="cph-check' . ($on ? ' on' : '') . '" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M6 12.5l4 4 8-9"/></svg></span>'; };
  foreach (array_slice($ours, 0, 6) as $t) $h .= '<div class="cph-tick cph-our"><span class="cph-check cph-dash" aria-hidden="true"></span><span class="cph-tt"><b>' . nx_e($title($t)) . '</b>' . (($d = nx_ymd((string)$t['due'])) !== '' ? '<small>Planned for ' . nx_e(nx_fmt($d, 'M j')) . '</small>' : '') . '</span></div>';
  if ($ours && $done) $h .= '<div class="cph-lbl cph-ours">Done lately</div>';
  foreach ($done as $t) $h .= '<div class="cph-tick cph-done">' . $box(true) . '<span class="cph-tt"><b>' . nx_e($title($t)) . '</b><small>Done ' . nx_e(date('M j', $t['done_ts'] ?: time())) . '. Thank you.</small></span></div>';
  if ($mine) $h .= '<p class="cph-empty-note nx-moved">' . nx_e(nx_words(count($mine))) . ' of your to-dos ' . (count($mine) === 1 ? 'is' : 'are') . ' in Your next steps, at the top of the page.</p>';
  $empty = !$done && !$ours;
  if ($empty && $edit) $h .= '<p class="cph-empty-note">Your own to-dos for this job and what the client ticked lately show here. What waits on the client is in Your next steps, at the top.</p>';
  return ['html' => $h . '</div>', 'empty' => $empty, 'soft' => false];
}

/* ------------------------------------------------------------------ the owner's heads-up (Client page tab) */
function nx_owner_flags($job){
  $f = [];
  $first = nx_first((string)($job['client'] ?? '')) ?: 'The client';
  $today = nx_today();
  // stops past their date and not ticked done: the client's page still says "Next up" about them
  $stale = 0; $staleMore = 0;
  foreach ((array)($job['schedule'] ?? []) as $t){
    $st = (string)($t['status'] ?? 'next');
    if ($st === 'done' || !empty($t['trade'])) continue;
    $end = nx_ymd((string)($t['end'] ?? '')) ?: nx_ymd((string)($t['start'] ?? ''));
    if ($end === '' || $end >= $today) continue;
    if (++$stale > 3){ $staleMore++; continue; }
    $f[] = ['kind' => 'stale', 'text' => (string)($t['title'] ?? 'A task') . ' was ' . nx_fmt($end, 'D, M j') . ' and is not ticked done. ' . $first . '\'s page still shows it as ' . ($st === 'now' ? 'happening now' : 'coming up') . '.',
            'link' => 'admin.php?job=' . rawurlencode((string)$job['slug']) . '&tab=sched', 'linkText' => 'Open the Schedule'];
  }
  if (function_exists('cph_vm') && empty($job['archived']) && !in_array((string)($job['status'] ?? 'active'), ['closed', 'done', 'lost', 'archived'], true)){
    $cdv = (array)(cph_vm($job)['cd'] ?? []);
    if (($cdv['why'] ?? '') === 'latest_done'){ $g = (string)(((array)($cdv['names'] ?? []))[0] ?? 'Swim day');
      $f[] = ['kind' => 'stale', 'text' => 'Nothing on the Schedule comes after ' . (string)$cdv['own'] . ' (' . nx_fmt((string)$cdv['date'], 'D, M j') . ', done) and there is no ' . $g . ' task, so ' . $first . '\'s countdown ends there. If the build is still ahead, add its tasks with a dated ' . $g . ' task.',
              'link' => 'admin.php?job=' . rawurlencode((string)$job['slug']) . '&tab=sched', 'linkText' => 'Open the Schedule']; }
  }
  if ($staleMore) $f[] = ['kind' => 'stale', 'text' => 'And ' . $staleMore . ' more past their date.', 'link' => 'admin.php?job=' . rawurlencode((string)$job['slug']) . '&tab=sched', 'linkText' => 'Open the Schedule'];
  foreach (nx_actions($job) as $a){
    if ($a['kind'] === 'agree_closed'){
      $t0 = preg_replace('/^Your (.*) needs to be sent again$/', '$1', $a['title']);
      $f[] = ['kind' => 'closed', 'text' => 'The ' . $t0 . ($a['stale'] ? ' was released from older wording, so ' . $first . ' cannot sign it. Generate and release a new version.' : ' closed on ' . nx_fmt((string)$a['closed_on'], 'D, M j') . ' without a signature.') . ($a['asked'] !== '' ? ' ' . $first . ' asked for it on ' . nx_fmt($a['asked'], 'M j') . '.' : ''),
              'reopen' => $a['stale'] ? '' : (string)$a['cid']];
    }
    if ($a['kind'] === 'approve_closed') $f[] = ['kind' => 'closed', 'text' => preg_replace('/: approval closed$/', '', $a['title']) . ': the approval window closed on ' . nx_fmt((string)$a['closed_on'], 'D, M j') . '. ' . $first . ' cannot approve it until you ask again.' . ($a['asked'] !== '' ? ' ' . $first . ' asked on ' . nx_fmt($a['asked'], 'M j') . '.' : '')];
  }
  if (!(function_exists('money_has') && money_has($job))) $f[] = ['kind' => 'money', 'text' => 'No payments are entered on this job, so ' . $first . ' sees no payment schedule.', 'link' => 'admin.php?job=' . rawurlencode((string)$job['slug']) . '&tab=money', 'linkText' => 'Open Payments'];
  if (trim((string)($job['client_email'] ?? '')) === '') $f[] = ['kind' => 'email', 'text' => 'No client email saved on this job, so reminder emails cannot go out.', 'link' => 'admin.php?job=' . rawurlencode((string)$job['slug']) . '&tab=setup', 'linkText' => 'Job details'];
  return $f;
}
function nx_admin_box($job, $csrf){
  if (nx_off()) return '';
  $first = nx_first((string)($job['client'] ?? '')) ?: 'the client';
  $flags = nx_owner_flags($job);
  $set = nx_settings(); $jr = (string)($job['nx']['remind'] ?? '');
  $on = nx_job_remind_on($job);
  $slug = (string)$job['slug'];
  $h = '<link rel="stylesheet" href="nx.css?v=' . nx_asset_v() . '"><script src="nx.js?v=' . nx_asset_v() . '" defer></script>';
  $h .= '<div class="nx-admin" data-nx-admin>';
  if ($flags){
    $h .= '<div class="nx-heads"><div class="nx-lbl">Heads-up</div><ul>';
    foreach ($flags as $fl){
      $h .= '<li class="nx-fl nx-fl-' . nx_e($fl['kind']) . '">' . nx_icon($fl['kind'] === 'stale' ? 'flag' : ($fl['kind'] === 'money' ? 'card' : ($fl['kind'] === 'closed' ? 'lock' : 'alert'))) . '<span>' . nx_e($fl['text']) . '</span>';
      if (!empty($fl['link'])) $h .= ' <a class="nx-alink" href="' . nx_e($fl['link']) . '">' . nx_e($fl['linkText']) . '</a>';
      if (!empty($fl['reopen'])) $h .= nx_reopen_forms($job, $csrf, (string)$fl['reopen']);
      $h .= '</li>';
    }
    $h .= '</ul></div>';
  }
  // reminder emails for this job
  $last = (array)($job['nx']['log'] ?? []); $lastOne = $last ? end($last) : null;
  $h .= '<div class="nx-rem"><div><div class="nx-lbl">Reminder emails for this job</div><p>'
      . ($on ? 'On. When something has waited on ' . nx_e($first) . ' for 3 days, the portal emails a short reminder.' : 'Off. ' . nx_e(nx_ucfirst($first)) . ' gets no reminder emails.')
      . ($lastOne ? ' Last one: ' . nx_e(date('M j', (int)$lastOne['ts'])) . ' (' . (int)$lastOne['n'] . ' thing' . ((int)$lastOne['n'] === 1 ? '' : 's') . ').' : '')
      . ' <a class="nx-alink" href="nx_api.php?act=preview&amp;job=' . rawurlencode($slug) . '" target="_blank" rel="noopener">See the email</a></p></div>';
  $opt = function($v, $label) use ($jr, $csrf, $slug){
    return '<form method="post" action="nx_api.php"><input type="hidden" name="act" value="job_remind"><input type="hidden" name="csrf" value="' . nx_e($csrf) . '"><input type="hidden" name="job" value="' . nx_e($slug) . '"><input type="hidden" name="v" value="' . $v . '">'
         . '<button type="submit" class="nx-seg' . ($jr === $v ? ' on' : '') . '" aria-pressed="' . ($jr === $v ? 'true' : 'false') . '">' . $label . '</button></form>';
  };
  $h .= '<div class="nx-segs" role="group" aria-label="Reminder emails for this job">' . $opt('', 'Same as Setup (' . (!empty($set['remind']) ? 'on' : 'off') . ')') . $opt('on', 'On') . $opt('off', 'Off') . '</div></div>';
  return $h . '</div>';
}
function nx_ucfirst($s){ $s = (string)$s; return $s === '' ? $s : mb_strtoupper(mb_substr($s, 0, 1)) . mb_substr($s, 1); }
function nx_reopen_forms($job, $csrf, $only = ''){
  if (function_exists('user_can') && !user_can('publish_quote')) return '';
  $o = '';
  foreach ((array)($job['contracts'] ?? []) as $cid => $c){
    if ($only !== '' && (string)$cid !== $only) continue;
    $rel = $c['released'] ?? null;
    if (!is_array($rel) || !empty($rel['signed_file'])) continue;
    $it = nx_released_item($job, (string)$cid);
    if (!$it || !empty($it['approval'])) continue;
    $ou = nx_ymd((string)($it['open_until'] ?? ''));
    if ($ou === '' || $ou >= nx_today()) continue;
    if (function_exists('cx_item_stale') && cx_item_stale($job, $it)) continue;   // older wording: a new version is the way
    $o .= ' <form method="post" action="nx_api.php" class="nx-inl" onsubmit="return confirm(\'Open it for signature for 14 more days and email the client the link?\')"><input type="hidden" name="act" value="reopen"><input type="hidden" name="csrf" value="' . nx_e($csrf) . '"><input type="hidden" name="job" value="' . nx_e($job['slug']) . '"><input type="hidden" name="cid" value="' . nx_e($cid) . '"><input type="hidden" name="back" value="client"><button type="submit" class="nx-btn nx-sm">Reopen for 14 days</button></form>';
  }
  return $o;
}
// the Contracts tab: under the released version, when its signing window has closed
function nx_reopen_box($job, $cid, $csrf){
  $rel = $job['contracts'][$cid]['released'] ?? null;
  if (!is_array($rel) || !empty($rel['signed_file'])) return '';
  $it = nx_released_item($job, (string)$cid);
  if (!$it || !empty($it['approval'])) return '';
  $ou = nx_ymd((string)($it['open_until'] ?? ''));
  $css = '<link rel="stylesheet" href="nx.css?v=' . nx_asset_v() . '">';
  if (function_exists('cx_item_stale') && cx_item_stale($job, $it)) return $css . '<div class="nx-closedbox">' . nx_icon('lock') . '<span><b>This version was made from older wording.</b> The client cannot sign it. Generate a new version and release that one.</span></div>';
  if ($ou === '') return '';
  if ($ou >= nx_today()) return $css . '<div class="nx-openbox">' . nx_icon('pen') . '<span>On the client page and open for signature until <b>' . nx_e(nx_fmt($ou, 'D, M j')) . '</b>.</span></div>';
  $can = !function_exists('user_can') || user_can('publish_quote');
  return $css . '<div class="nx-closedbox">' . nx_icon('lock') . '<span><b>The signing window closed on ' . nx_e(nx_fmt($ou, 'D, M j')) . '.</b> The client can read it but cannot sign it.</span> '
       . ($can ? '<form method="post" action="nx_api.php" class="nx-inl" onsubmit="return confirm(\'Open it for signature for 14 more days and email the client the link?\')"><input type="hidden" name="act" value="reopen"><input type="hidden" name="csrf" value="' . nx_e($csrf) . '"><input type="hidden" name="job" value="' . nx_e($job['slug']) . '"><input type="hidden" name="cid" value="' . nx_e($cid) . '"><input type="hidden" name="back" value="contracts"><button type="submit" class="nx-btn nx-sm">Reopen for 14 days</button></form>' : 'Only the owner can reopen it.')
       . '</div>';
}
function nx_released_item($job, $cid){
  $rel = $job['contracts'][$cid]['released'] ?? null;
  if (!is_array($rel)) return null;
  foreach ((array)($job['sections'] ?? []) as $sec) foreach ((array)($sec['items'] ?? []) as $it)
    if ((string)($it['contract'] ?? '') === (string)$cid && (string)($it['file'] ?? '') === (string)($rel['file'] ?? '')) return $it;
  return null;
}
// Reopen: the same released version, open for $days more days, and the client gets the usual "Please sign" email.
function nx_reopen($slug, $cid, $days = 14){
  $days = max(1, min(60, (int)$days));
  $until = (new DateTimeImmutable('now', nx_tz()))->modify('+' . $days . ' days')->format('Y-m-d');
  $err = ''; $title = '';
  $job = job_update($slug, function(&$j) use ($cid, $until, &$err, &$title){
    $rel = $j['contracts'][$cid]['released'] ?? null;
    if (!is_array($rel) || (string)($rel['file'] ?? '') === ''){ $err = 'Nothing is out for signature for that agreement.'; return false; }
    if (!empty($rel['signed_file'])){ $err = 'That agreement is already signed.'; return false; }
    foreach ($j['sections'] as $si => $sec) foreach ((array)($sec['items'] ?? []) as $ii => $it){
      if ((string)($it['contract'] ?? '') !== (string)$cid || (string)($it['file'] ?? '') !== (string)$rel['file']) continue;
      if (!empty($it['approval'])){ $err = 'That agreement is already signed.'; return false; }
      if (function_exists('cx_item_stale') && cx_item_stale($j, $it)){ $err = 'That version was made from older wording, so it cannot be signed. Generate a new version and release it.'; return false; }
      $j['sections'][$si]['items'][$ii]['open_until'] = $until;
      unset($j['nx']['sent']['agr:' . $cid . ':' . (int)($it['cver'] ?? 0)]);   // reminders about it start again from now
      $j['sections'][$si]['items'][$ii]['reopened'][] = ['ts' => time(), 'until' => $until, 'by' => function_exists('portal_actor_name') ? portal_actor_name() : ''];
      $title = nx_agreement_title($it);
      log_activity($j, 'send', $title . ' reopened for signature until ' . nx_fmt($until, 'M j'), '');
      return true;
    }
    $err = 'The agreement is not on the client page any more.'; return false;
  });
  if (!$job) return [false, $err !== '' ? $err : 'Could not save. Nothing was changed.'];
  $mailed = false;
  if (function_exists('cx4_release_notify')) $mailed = (bool)cx4_release_notify($job, $cid, (int)($job['contracts'][$cid]['released']['v'] ?? 0), $days);
  return [true, $title . ' is open for signature again until ' . nx_fmt($until, 'D, M j') . '. ' . ($mailed ? 'The client has been emailed the link.' : (trim((string)($job['client_email'] ?? '')) === '' ? 'There is no client email on this job, so send them the link yourself.' : 'The email did not go out, so send them the link yourself.'))];
}

/* ------------------------------------------------------------------ the signing room, when signing has closed */
// It used to say "has closed, call the office" and show nothing. Now the client reads the agreement (read only, no
// signature boxes) and can ask Winston to send it again with one button (a message through job.php, as if typed).
function nx_room_closed($job, $it, $st, $title, $cx, $project){
  $until = nx_ymd((string)($it['open_until'] ?? ''));
  $asked = nx_asked($job, $title, $until);
  $staff = function_exists('is_admin') && is_admin();
  $canRead = $cx && !empty($cx['ok']);
  $h = '<div class="sr-card plain"><h1>' . nx_e($title) . '</h1><p>Signing closed on ' . nx_e(nx_fmt($until, 'l, M j')) . '. ' . ($canRead ? 'You can read it below. ' : '')
     . ($asked !== '' ? 'You asked Winston to send it again on ' . nx_e(nx_fmt($asked, 'M j')) . '. We will email you when it is ready to sign.' : 'Ask Winston and he will send it again for you to sign.') . '</p>';
  if ($asked === ''){
    if ($staff) $h .= '<p class="sr-staff">You are signed in as the office. The client\'s button here sends you a message asking for it again. To send it again, use Reopen for 14 days on the job\'s Contracts tab.</p>';
    else $h .= '<form method="post" action="job.php?' . nx_e(http_build_query(['j' => $job['slug'], 'k' => $job['clientkey']])) . '" style="margin:0" onsubmit="var b=this.querySelector(\'button\');if(b.disabled)return false;b.disabled=true;return true;">'
       . '<input type="hidden" name="act" value="client_msg"><input type="hidden" name="csrf" value="' . nx_e(function_exists('csrf_token') ? csrf_token() : '') . '">'
       . '<input type="hidden" name="j" value="' . nx_e($job['slug']) . '"><input type="hidden" name="k" value="' . nx_e($job['clientkey']) . '">'
       . '<input type="text" name="company" value="" style="display:none" tabindex="-1" autocomplete="off">'
       . '<input type="hidden" name="name" value="' . nx_e(function_exists('tc1_viewer_name') ? tc1_viewer_name($job, (string)($job['client'] ?? '')) : (string)($job['client'] ?? '')) . '"><input type="hidden" name="re" value="' . nx_e($title) . '">'
       . '<input type="hidden" name="message" value="' . nx_e('Please send my ' . $title . ' again so I can sign it.') . '">'
       . '<button type="submit" class="sr-btn" style="width:100%;border:0;cursor:pointer">Ask Winston to send it again</button></form>';
  }
  $h .= '<a class="sr-btn ghost" href="' . nx_e($project) . '">Back to my project</a><p class="sr-note">Questions? Call the office at ' . nx_e(nx_office_tel()) . '.</p></div>';
  if ($canRead) $h .= '<div class="sr-sub" style="margin:18px 0 8px"><b>Read only.</b> This is the agreement as it was sent. There is nothing to sign on this copy.</div>'
     . '<div class="sr-doc" tabindex="0" aria-label="The agreement, read only"><div class="cx-doc">' . $cx['body'] . '</div><div class="sr-end">End of the agreement</div></div>';
  return $h;
}

/* ------------------------------------------------------------------ reminder emails */
function nx_settings_file(){ return DATA_DIR . '/nx_settings.json'; }
function nx_settings(){
  $s = is_file(nx_settings_file()) ? json_decode((string)@file_get_contents(nx_settings_file()), true) : null;
  $s = is_array($s) ? $s : [];
  return ['remind' => !empty($s['remind']), 'changed' => (int)($s['changed'] ?? 0), 'by' => (string)($s['by'] ?? '')];
}
function nx_settings_save($remind){
  $s = ['remind' => (bool)$remind, 'changed' => time(), 'by' => (PHP_SAPI !== 'cli' && function_exists('portal_actor_name')) ? portal_actor_name() : ''];
  return portal_write_json(nx_settings_file(), $s);
}
function nx_job_remind_on($job){
  $v = (string)($job['nx']['remind'] ?? '');
  if ($v === 'on') return true;
  if ($v === 'off') return false;
  return nx_settings()['remind'];
}
define('NX_FIRST_DAYS', 3);     // a thing has waited this long before the first reminder
define('NX_EVERY_DAYS', 4);     // then this long between reminders about the same thing
define('NX_MAX_EACH', 3);     // reminders about one thing, ever (plus one the day before an agreement closes)
define('NX_MAX_RUN', 25);    // emails in one run, whatever the data says
define('NX_FROM_HOUR', 9);     // not before 9 am Central
function nx_job_live($job){
  if (!empty($job['archived'])) return false;
  if (in_array((string)($job['status'] ?? 'active'), ['closed', 'done', 'lost', 'archived'], true)) return false;
  if ((string)($job['stage'] ?? '') === 'quote' || !empty($job['notnow'])) return false;   // a lead being quoted has its own follow-ups (Nudge, the morning digest)
  if (function_exists('cph_brand_ok') ? !cph_brand_ok($job) : !in_array((string)($job['brand'] ?? 'homes'), ['pools', 'homes'], true)) return false;   // Roofing pages have no Your next steps card yet, so no reminders either
  return true;
}
// What one job would get today: ['send' => bool, 'why' => words, 'items' => actions to list, 'due' => keys that are due]
function nx_remind_plan($job, $now = null, $assumeOn = false){
  $now = $now ?? time();
  $out = ['send' => false, 'why' => '', 'items' => [], 'due' => []];
  if (!nx_job_live($job)) { $out['why'] = 'job archived or closed'; return $out; }
  if (!($assumeOn ? (string)($job['nx']['remind'] ?? '') !== 'off' : nx_job_remind_on($job))) { $out['why'] = 'reminders off'; return $out; }
  $to = (function_exists('mc1_on_job') && mc1_on_job($job)) ? (string)(mc1_emails($job)[0] ?? '') : trim((string)($job['client_email'] ?? ''));   // MC1: anyone who gets messages
  if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) { $out['why'] = 'no client email'; return $out; }
  if ((string)($job['clientkey'] ?? '') === '') { $out['why'] = 'no client page'; return $out; }
  $acts = array_values(array_filter(nx_actions($job), fn($a) => !empty($a['remind'])));
  if (!$acts) { $out['why'] = 'nothing waiting on the client'; return $out; }
  $today = nx_ts_day($now);
  $lastJob = (int)($job['nx']['last'] ?? 0);
  if ($lastJob && nx_ts_day($lastJob) === $today) { $out['why'] = 'already reminded today'; return $out; }
  $seen = (int)($job['views']['client']['ts'] ?? 0);
  if ($seen && nx_ts_day($seen) === $today) { $out['why'] = 'the client opened their page today'; return $out; }
  $sent = (array)($job['nx']['sent'] ?? []);
  foreach ($acts as $a){
    $s = (array)($sent[$a['key']] ?? []); $n = (int)($s['n'] ?? 0); $last = (int)($s['ts'] ?? 0);
    $waited = $a['since'] ? ($now - (int)$a['since']) / 86400 : 999;
    $ok = false;
    if ($a['kind'] === 'pay') $ok = $n < NX_MAX_EACH && ($last === 0 || ($now - $last) >= NX_EVERY_DAYS * 86400) && $a['due'] !== '' && nx_days($a['due']) !== null && nx_days($a['due']) <= 2;
    elseif ($a['kind'] === 'todo' && $a['due'] !== '') $ok = $n < NX_MAX_EACH && ($last === 0 || ($now - $last) >= NX_EVERY_DAYS * 86400) && nx_days($a['due']) <= 1 && $waited >= 1;
    else $ok = $n < NX_MAX_EACH && $waited >= ($a['kind'] === 'todo' ? 7 : NX_FIRST_DAYS) && ($last === 0 || ($now - $last) >= NX_EVERY_DAYS * 86400);   // a to-do with no date waits a week
    // the day before an agreement or approval closes: one more, if the last reminder was not today or yesterday
    if (!$ok && in_array($a['kind'], ['agree', 'approve'], true) && $a['due'] !== '' && nx_days($a['due']) === 1 && $n <= NX_MAX_EACH && ($last === 0 || ($now - $last) >= 2 * 86400) && empty($s['closing'])) { $ok = true; $out['closing'][] = $a['key']; }
    if ($ok) $out['due'][] = $a['key'];
  }
  if (!$out['due']) { $out['why'] = 'nothing has waited long enough'; return $out; }
  $out['send'] = true; $out['items'] = $acts; $out['why'] = count($out['due']) . ' due';
  return $out;
}
function nx_email_parts($job, $items){
  $first = nx_first((string)($job['client'] ?? '')) ?: 'there';
  $brand = nx_brand_name($job);
  $n = count($items);
  $subject = $brand . ': ' . strtolower(nx_words($n)) . ' thing' . ($n === 1 ? '' : 's') . ' waiting on you';
  $rows = ''; $text = '';
  foreach ($items as $i => $a){
    $rows .= '<tr><td style="padding:10px 0;border-top:1px solid #ece4d6;vertical-align:top;width:34px"><span style="display:inline-block;width:26px;height:26px;line-height:26px;border-radius:13px;text-align:center;font:600 14px Arial,Helvetica,sans-serif;' . ($i === 0 ? 'background:#2c6437;color:#ffffff' : 'background:#ffffff;color:#6e4f1f;border:1px solid #b08850') . '">' . ($i + 1) . '</span></td>'
           . '<td style="padding:10px 0;border-top:1px solid #ece4d6;font:16px/1.45 Arial,Helvetica,sans-serif;color:#23271f"><b>' . nx_e($a['title']) . '</b><br><span style="font-size:14px;color:#6b6f64">' . nx_e($a['sub']) . '</span></td></tr>';
    $text .= ($i + 1) . '. ' . $a['title'] . "\n   " . $a['sub'] . "\n";
  }
  $url = nx_project_url($job);
  $intro = 'Hi ' . nx_e($first) . '. A quick reminder: ' . ($n === 1 ? 'this is' : 'these are') . ' waiting on you on your project page.';
  $parts = ['<p style="margin:0 0 12px">' . $intro . '</p>', '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 12px">' . $rows . '</table>'];
  $foot = 'Questions? Call or text Winston at ' . nx_office_tel() . '. This is an automatic reminder from your project page.';
  if (function_exists('cx4_email_html')) $html = cx4_email_html($brand, 'A quick reminder', $parts, [$url, 'Open my project page'], $foot);
  else $html = '<!doctype html><html><body style="font:16px/1.5 Arial,sans-serif;color:#23271f">' . implode('', $parts) . '<p><a href="' . nx_e($url) . '">Open my project page</a></p><p style="color:#6b6f64">' . nx_e($foot) . '</p></body></html>';
  $plain = "Hi $first. A quick reminder: " . ($n === 1 ? 'this is' : 'these are') . " waiting on you on your project page.\n\n" . $text . "\nOpen my project page: $url\n\n" . $foot;
  return [$subject, $html, $plain, $brand];
}
function nx_mail($to, $subject, $html, $plain, $fromName){
  if (defined('NX_MAIL_DUMP') && NX_MAIL_DUMP){   // test rigs only: never set in the live config.php
    @file_put_contents(NX_MAIL_DUMP, json_encode(['to' => $to, 'subject' => $subject, 'plain' => $plain, 'ts' => time()]) . "\n", FILE_APPEND | LOCK_EX);
    return true;
  }
  if (function_exists('cx4_mail')) return (bool)cx4_mail($to, $subject, $html, $plain, $fromName);
  if (function_exists('portal_notify')) { portal_notify($subject, $plain, ['to' => $to, 'heading' => $fromName, 'sub' => 'A quick reminder']); return true; }
  return false;
}
// One run: every job, at most one email each, at most NX_MAX_RUN in all. $dry: work it out and change nothing.
// Returns ['sent' => n, 'lines' => [..]] (lines never name a client; the CLI prints them).
function nx_remind_run($dry = false, $now = null, $assumeOn = false){
  if (nx_off()) return ['sent' => 0, 'lines' => ['NX1 is switched off (PORTAL_NX_OFF in config.php)'], 'would' => []];
  $now = $now ?? time();
  $res = ['sent' => 0, 'lines' => [], 'would' => []];
  $GLOBALS['NX_NOW'] = $now;
  if (!function_exists('jobs_index')) return $res;
  $sentN = 0; $failRow = 0;
  foreach (jobs_index() as $slug){
    $job = load_job($slug); if (!$job) continue;
    $plan = nx_remind_plan($job, $now, $assumeOn);
    if (!$plan['send']) continue;
    if ($sentN >= NX_MAX_RUN) { $res['lines'][] = 'stopped at ' . NX_MAX_RUN . ' emails for this run'; break; }
    $res['would'][] = ['slug' => $slug, 'n' => count($plan['items'])];
    if ($dry) { $res['lines'][] = 'would remind: ' . count($plan['items']) . ' thing(s) on one job'; $sentN++; continue; }
    [$subject, $html, $plain, $brand] = nx_email_parts($job, $plan['items']);
    // every thing named in the email counts as reminded (the client was told about it), so one job settles into one email
    // every few days instead of one for each thing on a different day
    $due = array_map(fn($a) => $a['key'], $plan['items']); $titles = array_map(fn($a) => $a['title'], $plan['items']);
    $closing = (array)($plan['closing'] ?? []);
    // written down BEFORE the email goes: if the job cannot be written (a full disk, the wrong owner), nothing is sent and
    // the run stops, so a portal that cannot remember never emails the same client again and again
    $w = function_exists('cph_job_write') ? cph_job_write($slug, function(&$j) use ($due, $closing, $now){
      $j['nx'] = is_array($j['nx'] ?? null) ? $j['nx'] : [];
      foreach ($due as $k){ $s = (array)($j['nx']['sent'][$k] ?? []); $s['n'] = (int)($s['n'] ?? 0) + 1; $s['ts'] = $now; if (in_array($k, $closing, true)) $s['closing'] = 1; $j['nx']['sent'][$k] = $s; }
      $j['nx']['last'] = $now;
      return true;
    }) : null;
    if (!$w) { $res['lines'][] = 'could not write to a job, so the run stopped before emailing it'; break; }
    $ok = function_exists('tc1_nx_mail') ? tc1_nx_mail($job, $subject, $html, $plain, $brand) : nx_mail(trim((string)$job['client_email']), $subject, $html, $plain, $brand);   // TC1: each client
    cph_job_write($slug, function(&$j) use ($ok, $titles, $now, $subject, $plain){
      if ($ok){
        $j['nx']['log'][] = ['ts' => $now, 'n' => count($titles), 'what' => array_slice($titles, 0, 6)];
        $j['nx']['log'] = array_slice((array)$j['nx']['log'], -10);
        log_activity($j, 'send', 'Reminder email sent to the client: ' . implode('; ', array_slice($titles, 0, 4)) . (count($titles) > 4 ? ' and more' : ''), 'Portal');
        $j['sends'][] = ['subject' => $subject, 'date' => date('M j, Y g:i A', $now), 'count' => 1, 'to' => ['Client (automatic reminder)'], 'body' => $plain];
      } else log_activity($j, 'send', 'A reminder email to the client could not be sent. The next one is due in ' . NX_EVERY_DAYS . ' days.', 'Portal');
      return true;
    });
    if (!$ok) { $res['lines'][] = 'email failed on one job'; if (++$failRow >= 2) { $res['lines'][] = 'two emails failed in a row, so the run stopped (the mail server may be down)'; break; } continue; }
    $failRow = 0; $sentN++; $res['sent']++;
    $res['lines'][] = 'reminded: ' . count($titles) . ' thing(s) on one job';
  }
  unset($GLOBALS['NX_NOW']);
  return $res;
}
// Once a day, from the first office visit to Today or Jobs after 9 am Central (or from nx_remind.php on a timer).
function nx_remind_maybe($force = false){
  if (nx_off()) return null;
  $now = new DateTimeImmutable('now', nx_tz()); $day = $now->format('Y-m-d');
  if (!$force && (int)$now->format('G') < NX_FROM_HOUR) return null;
  $stamp = nx_stamp_file();
  if (!$force && nx_stamp_day() === $day) return null;   // done today: costs one small read
  $lock = @fopen(DATA_DIR . '/.nx-remind.lock', 'c'); if (!$lock) return null;
  if (!flock($lock, LOCK_EX | LOCK_NB)) { fclose($lock); return null; }
  $r = null;
  if ($force || nx_stamp_day() !== $day){
    $on = nx_settings()['remind'];
    if (!$on) foreach (jobs_index() as $sl){ $j = load_job($sl); if ($j && (string)($j['nx']['remind'] ?? '') === 'on'){ $on = true; break; } }   // a job switched on by itself
    $idle = !$on; if ($force) $on = true;   // --force runs anyway; with nothing switched on the day still stays "idle" for a later switch-on
    // first: a slow run never runs twice in a day. "idle" = it was off when the day was checked, so switching it on later today wakes it.
    @file_put_contents($stamp, $day . ($idle ? ' idle' : ''), LOCK_EX);
    if (nx_stamp_day() !== $day){ flock($lock, LOCK_UN); fclose($lock); return null; }   // cannot remember today: send nothing
    if ($on) $r = nx_remind_run(false);
  }
  flock($lock, LOCK_UN); fclose($lock);
  return $r;
}
function nx_stamp_file(){ return DATA_DIR . '/.nx-remind-day'; }
function nx_stamp_day(){ return substr(trim((string)@file_get_contents(nx_stamp_file())), 0, 10); }
// switched on (Setup, or one job): if today was only checked while it was off, forget that, so the next office visit runs it
function nx_remind_wake(){
  $f = nx_stamp_file(); $day = (new DateTimeImmutable('now', nx_tz()))->format('Y-m-d');
  $lock = @fopen(DATA_DIR . '/.nx-remind.lock', 'c');
  if ($lock){   // a run that is checking the day right now finishes first (a few seconds at most), so its "idle" is seen here
    for ($i = 0; $i < 20 && !flock($lock, LOCK_EX | LOCK_NB); $i++) usleep(250000);
  }
  if (trim((string)@file_get_contents($f)) === $day . ' idle') @unlink($f);
  if ($lock){ @flock($lock, LOCK_UN); fclose($lock); }
}

// today.php and admin.php call this at shutdown: the page is sent to the browser first, then the run (if one is due)
// happens, so the first office visit after 9 am never waits on the mail server.
function nx_remind_after_page(){
  if (nx_off()) return;
  $now = new DateTimeImmutable('now', nx_tz());
  if ((int)$now->format('G') < NX_FROM_HOUR || nx_stamp_day() === $now->format('Y-m-d')) return;   // the usual case: nothing to do, no cost
  if (session_status() === PHP_SESSION_ACTIVE) @session_write_close();
  if (function_exists('litespeed_finish_request')) @litespeed_finish_request();
  elseif (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
  @ignore_user_abort(true);
  @set_time_limit(300);
  try { nx_remind_maybe(); } catch (Throwable $e){ if (function_exists('error_log')) @error_log('NX1 reminders: ' . $e->getMessage()); }
}

/* ------------------------------------------------------------------ Setup > Client portal: the reminders card */
function nx_setup_card($csrf){
  $s = nx_settings();
  $plan = nx_remind_run(true, null, !$s['remind']);
  $h = '<link rel="stylesheet" href="nx.css?v=' . nx_asset_v() . '">';
  if (nx_off()) return $h . '<section class="cph-card cph-pad nx-setup" id="nx-reminders"><div class="nx-lbl">Reminder emails to clients</div><h2>Switched off</h2><p>PORTAL_NX_OFF is set in config.php, so no reminder email goes out and clients do not see Your next steps. Ask Web Developer to take it out to turn this back on.</p></section>';
  $h .= '<section class="cph-card cph-pad nx-setup" id="nx-reminders"><div class="nx-shead"><div><div class="nx-lbl">Reminder emails to clients</div><h2>' . ($s['remind'] ? 'On' : 'Off') . '</h2></div>';
  $h .= '<form method="post" action="nx_api.php"><input type="hidden" name="act" value="settings"><input type="hidden" name="csrf" value="' . nx_e($csrf) . '"><input type="hidden" name="remind" value="' . ($s['remind'] ? '0' : '1') . '">'
      . '<button type="submit" class="nx-switch' . ($s['remind'] ? ' on' : '') . '" role="switch" aria-checked="' . ($s['remind'] ? 'true' : 'false') . '"><i></i><span>' . ($s['remind'] ? 'Turn reminders off' : 'Turn reminders on') . '</span></button></form></div>';
  if (isset($_GET['nx'])) $h .= '<p class="nx-saved" role="status">Saved.</p>';
  $h .= '<ul class="nx-rules">'
      . '<li>When something has waited on a client for ' . NX_FIRST_DAYS . ' days (an agreement to sign, a document to approve, a payment that is due, or one of their to-dos), the portal emails them one short reminder with a button to their page.</li>'
      . '<li>Then again every ' . NX_EVERY_DAYS . ' days, ' . NX_MAX_EACH . ' times at most for each thing, plus one the day before an agreement closes.</li>'
      . '<li>Never more than one email a day, never on a day they opened their page, and never once it is done. A closed agreement is never in it: that one waits on you.</li>'
      . '<li>It goes out once a day after ' . NX_FROM_HOUR . ' am, the first time anyone in the office opens Today or Jobs. Every one is written in the job\'s Activity.</li>'
      . '<li>Any one job can be switched on or off on its own Client page.</li></ul>';
  $h .= '<div class="nx-would"><b>' . ($s['remind'] ? 'Going out today' : 'If it were on today') . ':</b> ';
  if (!$plan['would']) $h .= 'nobody needs a reminder.';
  else {
    $names = [];
    foreach ($plan['would'] as $w){ $j = load_job($w['slug']); $names[] = '<a href="admin.php?job=' . rawurlencode($w['slug']) . '&amp;tab=client">' . nx_e((string)($j['name'] ?? $w['slug'])) . '</a> (' . (int)$w['n'] . ')'; }
    $h .= count($plan['would']) . ' client' . (count($plan['would']) === 1 ? '' : 's') . ': ' . implode(', ', $names) . '.';
  }
  $h .= '</div>';
  if ($s['changed']) $h .= '<p class="nx-meta">Last changed ' . nx_e(date('M j, Y g:i A', $s['changed'])) . ($s['by'] !== '' ? ' by ' . nx_e($s['by']) : '') . '.</p>';
  return $h . '</section>';
}

} // NX_V guard
