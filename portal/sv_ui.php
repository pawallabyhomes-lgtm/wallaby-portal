<?php
// sv_ui.php - Pack SV1 (2026-10-07): the "Site visits" time ruler on a bid request page (Winston picked design B,
// 7 Oct 9:28 pm). One ruler per day you offered times, 8 am to 5 pm (wider if a time falls outside it): a booked time is
// a green block with the sub's name, a free time is a dotted block. Under the rulers, "Who's coming": each booked sub
// with Call, Text and Email. Tapping a green block or a name jumps to that sub's card, which carries a green
// "Site visit" band (sv_ui_band) and sits at the front of the grid (sv_ui.js).
// Office pages only. Reads through sv_lib.php; writes nothing.
if (defined('SV_UI')) return;
define('SV_UI', true);

function sv_ui_icon($id, $cls = ''){
  static $p = [
    'cal'   => '<rect x="3.5" y="5" width="17" height="15.5" rx="2.5"/><path d="M3.5 10h17M8 3v4M16 3v4"/>',
    'calok' => '<rect x="3.5" y="5" width="17" height="15.5" rx="2.5"/><path d="M3.5 10h17M8 3v4M16 3v4M8.8 15l2.2 2.2 4.4-4.4"/>',
    'phone' => '<path d="M6.6 3.8h2.6l1.4 4-1.9 1.3a11 11 0 0 0 6.2 6.2l1.3-1.9 4 1.4v2.6a2 2 0 0 1-2.2 2A16.4 16.4 0 0 1 4.6 6a2 2 0 0 1 2-2.2z"/>',
    'text'  => '<path d="M4 5.5h16v10H9.5L5.5 19v-3.5H4z"/>',
    'mail'  => '<rect x="3" y="5.5" width="18" height="13" rx="2"/><path d="m3.8 7 8.2 6 8.2-6"/>',
    'clock' => '<circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/>',
  ];
  return '<svg class="sv-i' . ($cls !== '' ? ' ' . $cls : '') . '" viewBox="0 0 24 24" aria-hidden="true">' . ($p[$id] ?? '') . '</svg>';
}
function sv_ui_initials($name){
  $w = preg_split('/\s+/', trim(preg_replace('/\b(LLC|Inc|Co|Corp|Company|Ltd|of|and|the)\b\.?/i', ' ', (string)$name)));
  $w = array_values(array_filter($w, fn($x) => $x !== '' && preg_match('/[A-Za-z0-9]/', $x)));
  $i = ''; foreach (array_slice($w, 0, 2) as $x) $i .= mb_strtoupper(mb_substr($x, 0, 1));
  return $i !== '' ? $i : '?';
}
// "Mid Tenn renovation pros LLC" -> "Mid Tenn" (what fits on a block)
function sv_ui_short($name){
  $w = preg_split('/\s+/', trim((string)$name));
  $s = implode(' ', array_slice($w, 0, 2));
  return mb_strlen($s) > 16 ? mb_substr($s, 0, 15) . '…' : $s;
}
function sv_ui_hour($start){ $d = sv_dt($start); return $d ? $d->format('g') . ($d->format('i') !== '00' ? ':' . $d->format('i') : '') : ''; }
function sv_ui_tel($p){ return preg_replace('/[^0-9+]/', '', (string)$p); }
function sv_ui_req($reqId){ foreach (sv_requests() ?? [] as $r) if ($r['id'] === (string)$reqId) return $r; return null; }

// the panel. $reqId: the bid request. Prints nothing when the request offered no visit times.
function sv_ui_panel($reqId){
  if (!function_exists('sv_enabled') || !sv_enabled()) return '';
  try { sv_sync(); } catch (Throwable $e){ }
  $r = sv_ui_req($reqId);
  if (!$r || $r['status'] !== 'open' || (!$r['slots'] && !$r['bookings'])) return '';
  $tz = sv_tz();
  $book = []; foreach ($r['bookings'] as $b){ $b['end'] = sv_end_of($b); $book[] = $b; }
  // every time offered, plus any booking that is not on an offered time (entered by the office, say)
  $items = [];
  foreach ($r['slots'] as $sl){
    $who = array_values(array_filter($book, fn($b) => (string)$b['slot'] === (string)$sl['id']));
    $items[] = ['start' => $sl['start'], 'end' => $sl['end'] !== '' ? $sl['end'] : sv_end_of($sl), 'who' => $who, 'cap' => max(1, (int)($sl['cap'] ?? 1))];
  }
  $slotIds = array_map(fn($s) => (string)$s['id'], $r['slots']);
  foreach ($book as $b) if (!in_array((string)$b['slot'], $slotIds, true)) $items[] = ['start' => $b['start'], 'end' => $b['end'], 'who' => [$b], 'cap' => 1];
  $days = [];
  foreach ($items as $it){ $d = sv_ymd($it['start']); if ($d === '') continue; $days[$d][] = $it; }
  ksort($days);
  // the ruler: 8 am to 5 pm, stretched to the earliest and latest time offered
  $h0 = 8; $h1 = 17;
  foreach ($items as $it){
    $a = sv_dt($it['start']); $z = sv_dt($it['end']); if (!$a) continue;
    $h0 = min($h0, (int)$a->format('G')); $h1 = max($h1, $z ? (int)ceil(((int)$z->format('G') * 60 + (int)$z->format('i')) / 60) : (int)$a->format('G') + 1);
  }
  $span = max(1, ($h1 - $h0) * 60);
  $pct = function($dt) use ($h0, $span){ $d = sv_dt($dt); if (!$d) return 0; $m = (int)$d->format('G') * 60 + (int)$d->format('i') - $h0 * 60; return max(0, min(100, $m / $span * 100)); };
  $nBooked = count($book); $cap = 0; foreach ($r['slots'] as $sl) $cap += max(1, (int)($sl['cap'] ?? 1));
  $open = max(0, $cap - count(array_filter($book, fn($b) => in_array((string)$b['slot'], $slotIds, true))));
  $today = (new DateTime('now', $tz))->format('Y-m-d'); $tom = (new DateTime('tomorrow', $tz))->format('Y-m-d');
  $feedOn = sv_feed_live();

  $h = '<section class="sv-panel" aria-labelledby="sv-h-' . sv_h($r['id']) . '">';
  $h .= '<div class="sv-ph"><h3 id="sv-h-' . sv_h($r['id']) . '">' . sv_ui_icon('cal') . 'Site visits</h3><div class="sv-ph-r">';
  $h .= $feedOn ? '<a class="sv-calok" href="sitevisits.php">' . sv_ui_icon('calok', 'sm') . 'On your calendar</a>' : '<a class="sv-caladd" href="sitevisits.php">' . sv_ui_icon('cal', 'sm') . 'Add to my calendar</a>';
  $h .= '<span class="sv-count"><b>' . $nBooked . '</b> booked' . ($cap ? ' · <b>' . $open . '</b> open' : '') . '</span></div></div>';
  // hour labels
  $h .= '<div class="sv-ruler" style="--sv-hours:' . ($h1 - $h0) . '">';
  $h .= '<div class="sv-hours" aria-hidden="true"><span></span><div>';
  for ($x = $h0; $x <= $h1; $x++) $h .= '<span>' . (($x % 12) ?: 12) . '</span>';
  $h .= '</div></div>';
  foreach ($days as $ymd => $list){
    $d = sv_dt($ymd . ' 12:00');
    $sub = $ymd === $today ? 'today' : ($ymd === $tom ? 'tomorrow' : ($d ? (int)round((strtotime($ymd) - strtotime($today)) / 86400) . ' days' : ''));
    if ($d && $d->format('Y-m-d') < $today) $sub = 'past';
    $h .= '<div class="sv-row"><div class="sv-day"><b>' . sv_h($d ? $d->format('D j') : $ymd) . '</b><span>' . ($d ? '<i class="sv-m">' . sv_h($d->format('M')) . ' · </i>' : '') . sv_h($sub) . '</span></div><div class="sv-track">';
    usort($list, fn($a, $b) => strcmp($a['start'], $b['start']));
    foreach ($list as $k => $it){
      // drawn at least an hour wide (a 30 minute walk is too thin to read), but never over the next time
      $a0 = sv_dt($it['start']); $e0 = sv_dt($it['end']); $nx = isset($list[$k + 1]) ? sv_dt($list[$k + 1]['start']) : null;
      $mins = $a0 && $e0 ? max(15, ($e0->getTimestamp() - $a0->getTimestamp()) / 60) : 30;
      $gap = $a0 && $nx ? ($nx->getTimestamp() - $a0->getTimestamp()) / 60 : 60;
      $mins = max($mins, min(60, $gap));
      $l = $pct($it['start']); $w = max(3, $mins / $span * 100);
      $style = 'left:' . round($l, 3) . '%;width:calc(' . round($w, 3) . '% - 4px)';
      if ($it['who']){
        $b = $it['who'][0]; $more = count($it['who']) - 1;
        $label = sv_ui_short($b['company']) . ($more > 0 ? ' +' . $more : '');
        $h .= '<button type="button" class="sv-blk bk" data-sv-pid="' . sv_h($b['pid']) . '" style="' . $style . '" title="' . sv_h(sv_clock($it['start']) . ': ' . implode(', ', array_map(fn($x) => $x['company'], $it['who']))) . '">'
            . '<span class="sv-t">' . sv_h(sv_clock($it['start'])) . '</span><span class="sv-l">' . sv_h($label) . '</span><span class="sv-h" aria-hidden="true">' . sv_h(sv_ui_hour($it['start'])) . '</span></button>';
      } else {
        $h .= '<span class="sv-blk free" style="' . $style . '" title="' . sv_h(sv_clock($it['start']) . ': open') . '"><span class="sv-t">' . sv_h(sv_clock($it['start'])) . '</span><span class="sv-l">Open</span><span class="sv-h" aria-hidden="true">' . sv_h(sv_ui_hour($it['start'])) . '</span></span>';
      }
    }
    $h .= '</div></div>';
  }
  $h .= '</div>';
  // who's coming
  usort($book, fn($a, $b) => strcmp($a['start'], $b['start']));
  $h .= '<div class="sv-coming"><span class="sv-lab">Who\'s coming</span>';
  if (!$book) $h .= '<span class="sv-none">' . sv_ui_icon('clock', 'sm') . 'Nobody has booked yet. You get an email the moment someone does.</span>';
  foreach ($book as $b){
    $h .= '<div class="sv-who"><button type="button" class="sv-who-go" data-sv-pid="' . sv_h($b['pid']) . '"><span class="sv-av">' . sv_h(sv_ui_initials($b['company'])) . '</span>'
        . '<span class="sv-who-t"><b>' . sv_h($b['company']) . '</b><span>' . sv_h(sv_when($b['start'])) . '</span></span></button><span class="sv-acts">';
    if ($b['phone'] !== ''){
      $h .= '<a class="sv-act" href="tel:' . sv_h(sv_ui_tel($b['phone'])) . '" title="Call ' . sv_h($b['phone']) . '" aria-label="Call ' . sv_h($b['company']) . '">' . sv_ui_icon('phone', 'sm') . '</a>';
      $h .= '<a class="sv-act" href="sms:' . sv_h(sv_ui_tel($b['phone'])) . '" title="Text ' . sv_h($b['phone']) . '" aria-label="Text ' . sv_h($b['company']) . '">' . sv_ui_icon('text', 'sm') . '</a>';
    }
    if ($b['email'] !== '') $h .= '<a class="sv-act" href="mailto:' . sv_h($b['email']) . '" title="Email ' . sv_h($b['email']) . '" aria-label="Email ' . sv_h($b['company']) . '">' . sv_ui_icon('mail', 'sm') . '</a>';
    $h .= '</span></div>';
  }
  $h .= '</div></section>';
  return $h;
}

// the green band at the top of a booked sub's card, plus their phone and email. '' when they have not booked.
function sv_ui_band($reqId, $pid){
  static $cache = [];
  if (!function_exists('sv_enabled') || !sv_enabled()) return '';
  if (!isset($cache[$reqId])) $cache[$reqId] = sv_bookings_by_partner($reqId);
  $b = $cache[$reqId][(string)$pid] ?? null;
  if (!$b || sv_is_past($b['start'], 1440)) return '';   // a visit that is over: the card's own "Visit" line is enough
  return '<div class="sv-band" data-sv-booked="' . sv_h($b['pid']) . '" data-sv-start="' . sv_h($b['start']) . '">' . sv_ui_icon('calok') . '<b>Site visit · ' . sv_h(preg_replace('/ at /', ', ', sv_when($b['start']), 1)) . '</b></div>';
}
// their phone and email, under the name on a booked sub's card ('' when they have not booked)
function sv_ui_contact($reqId, $pid){
  if (!function_exists('sv_enabled') || !sv_enabled()) return '';
  $all = sv_bookings_by_partner($reqId);
  $b = $all[(string)$pid] ?? null;
  if (!$b || sv_is_past($b['start'], 1440)) return '';
  $c = '';
  if ($b['phone'] !== '') $c .= '<a href="tel:' . sv_h(sv_ui_tel($b['phone'])) . '">' . sv_ui_icon('phone', 'sm') . sv_h($b['phone']) . '</a>';
  if ($b['email'] !== '') $c .= '<a href="mailto:' . sv_h($b['email']) . '">' . sv_ui_icon('mail', 'sm') . sv_h($b['email']) . '</a>';
  return $c !== '' ? '<div class="sv-contact">' . $c . '</div>' : '';
}
// the stylesheet and the little script, once per page
function sv_ui_assets(){
  static $done = false; if ($done) return ''; $done = true;
  $v = (int)@filemtime(__DIR__ . '/sv_ui.css') . '-' . (int)@filemtime(__DIR__ . '/sv_ui.js');
  return '<link rel="stylesheet" href="sv_ui.css?v=' . $v . '"><script src="sv_ui.js?v=' . $v . '" defer></script>';
}
