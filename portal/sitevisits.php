<?php
// sitevisits.php - Pack SV1 (2026-10-07): every site visit subs have booked on the bid requests, soonest first,
// the times still held open, and the button that puts them all on Winston's iPhone / Mac calendar.
// Office logins only (the same people who see Bid requests). Making a new calendar link is Owner only.
require_once __DIR__ . '/lib.php';
require_admin();
if (function_exists('require_cap')) require_cap('bid_send');   // the same people who may open Bid requests
if (!function_exists('sv_enabled') || !sv_enabled()){ http_response_code(404); exit('Not found.'); }
$isOwner = !function_exists('user_can') || user_can('portal_settings');
$self = 'sitevisits.php';
$flash = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'){
  csrf_check();
  $act = (string)($_POST['act'] ?? '');
  $m = '';
  if ($act === 'newlink' && $isOwner){ sv_cal_rotate(); $m = 'new'; }
  if ($act === 'makelink' && $isOwner){ sv_cal_key(true); $m = 'made'; }
  header('Location: ' . $self . ($m !== '' ? '?m=' . $m : '')); exit;
}
$flash = ['new' => 'New calendar link made. The old one has stopped working, so subscribe again with the new one.', 'made' => 'Calendar link ready.'][(string)($_GET['m'] ?? '')] ?? '';
sv_sync(true);
$st = sv_state_read();
// a login that only sees its own jobs only sees those jobs' visits
$rows = array_values(array_filter(sv_agenda(), function($x){ if (!function_exists('user_can_open_job')) return true; $j = load_job((string)$x['r']['job']); return !$j || user_can_open_job($j); }));
// the calendar link is the Owner's: it shows every visit, and keeps working for whoever holds it
$feed = $isOwner ? sv_feed_url('webcal') : ''; $feedHttps = $isOwner ? sv_feed_url('https') : '';
$fi = sv_feed_info(); $feedLive = sv_feed_live();
$tz = sv_tz(); $todayYmd = (new DateTime('now', $tz))->format('Y-m-d'); $tomYmd = (new DateTime('tomorrow', $tz))->format('Y-m-d');
$dayName = function($ymd) use ($todayYmd, $tomYmd){ if ($ymd === $todayYmd) return 'Today'; if ($ymd === $tomYmd) return 'Tomorrow'; $d = sv_dt($ymd . ' 12:00'); return $d ? $d->format('l, F j') : $ymd; };
$byDay = []; foreach ($rows as $x){ $byDay[sv_ymd($x['when'])][] = $x; }
$nBooked = 0; $nOpen = 0; foreach ($rows as $x){ if ($x['b']) $nBooked++; else $nOpen++; }
$recent = array_reverse(array_slice((array)$st['log'], -8));
?><!DOCTYPE html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">
<title>Site visits</title>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500;600&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="sv.css?v=<?=(int)@filemtime(__DIR__ . '/sv.css')?>">
</head><body class="sv">
<?php portal_nav('sitevisits'); ?>
<main class="sv-main">
<?php if ($flash !== '') echo '<div class="flash" role="status">' . sv_h($flash) . '</div>'; ?>
<header class="sv-head">
  <div>
    <h1>Site visits</h1>
    <p class="sub">Every time a sub has booked to see a job before pricing it, soonest first, and the times you are still holding open for them.</p>
  </div>
  <a class="btn" href="bids.php">Bid requests</a>
</header>

<section class="card sv-cal" aria-labelledby="sv-cal-h">
  <div class="sv-cal-row">
    <div>
      <h2 id="sv-cal-h">On your calendar</h2>
      <?php if (!$isOwner){ ?>
        <p>Winston's calendar link lives here. Ask him if you need the visits on your own calendar.</p>
      <?php } elseif ($feed === ''){ ?>
        <p>Your calendar link has not been made yet.</p>
      <?php } elseif ($feedLive){ ?>
        <p><span class="tag t-ok">Connected</span> Your calendar last picked up the visits <?=sv_h(date_create('@' . (int)$fi['last'])->setTimezone($tz)->format('D M j, g:i a'))?>. New bookings show up there by themselves.</p>
      <?php } else { ?>
        <p>Subscribe once and every booked visit, and every time you are holding open, shows on your iPhone and Mac calendar as <b>Wallaby site visits</b>. It keeps itself up to date when a sub books, moves or cancels.</p>
      <?php } ?>
    </div>
    <div class="sv-cal-acts">
      <?php if ($feed !== ''){ ?>
        <a class="btn go" href="<?=sv_h($feed)?>">Add to my calendar</a>
        <button type="button" class="btn" data-copy="<?=sv_h($feedHttps)?>">Copy the link</button>
      <?php } elseif ($isOwner){ ?>
        <form method="post" class="inline"><input type="hidden" name="csrf" value="<?=sv_h(csrf_token())?>"><input type="hidden" name="act" value="makelink"><button class="btn go">Make my calendar link</button></form>
      <?php } ?>
    </div>
  </div>
  <?php if ($feed !== ''){ ?>
  <details class="sv-how"<?=$feedLive ? '' : ' open'?>>
    <summary>How to add it</summary>
    <ol>
      <li><b>On your iPhone:</b> open this page in Safari, tap <b>Add to my calendar</b>, then <b>Subscribe</b>.</li>
      <li><b>Better, on the Mac</b> (then it is on the iPhone and iPad too): in Calendar choose <b>File, New Calendar Subscription</b>, paste the link from <b>Copy the link</b>, press Subscribe, set <b>Location</b> to <b>iCloud</b> and <b>Auto-refresh</b> to <b>Every 5 minutes</b>, and untick <b>Alerts</b> if you do not want a reminder an hour before each visit.</li>
      <li><b>Google Calendar</b> works too (Other calendars, From URL), but Google only looks every few hours.</li>
    </ol>
    <p class="small muted">The link is private: anyone holding it can see the visits. <?php if ($isOwner){ ?>If it ever gets out, make a new one and the old one stops working.<?php } ?></p>
    <?php if ($isOwner){ ?>
    <form method="post" class="inline" onsubmit="return confirm('Make a new link? The calendar you subscribed with the old link stops updating until you subscribe again.');"><input type="hidden" name="csrf" value="<?=sv_h(csrf_token())?>"><input type="hidden" name="act" value="newlink"><button class="btn sm">Make a new link</button></form>
    <?php } ?>
  </details>
  <?php } ?>
</section>

<div class="sv-sum"><b><?=$nBooked?></b> booked<?=$nOpen ? ' · <b>' . $nOpen . '</b> time' . ($nOpen === 1 ? '' : 's') . ' still open' : ''?></div>

<?php if (!$rows){ ?>
  <div class="card"><p class="muted">No site visits booked, and no visit times being held. When you bid a job out with site visit times, the subs pick one from their link and it shows up here.</p></div>
<?php } ?>
<?php foreach ($byDay as $ymd => $list){ ?>
<section class="sv-day" aria-label="<?=sv_h($dayName($ymd))?>">
  <h2><?=sv_h($dayName($ymd))?></h2>
  <div class="card sv-list">
  <?php foreach ($list as $x){ $r = $x['r']; ?>
    <?php if ($x['b']){ $b = $x['b']; ?>
    <div class="sv-row">
      <div class="t"><?=sv_h(sv_clock($b['start']))?></div>
      <div class="w">
        <div class="who"><b><?=sv_h($b['company'])?></b><?=$b['person'] !== '' ? ' <span class="muted">· ' . sv_h($b['person']) . '</span>' : ''?> <span class="tag t-ok">Booked</span></div>
        <div class="what"><a href="<?=sv_h($r['href'])?>"><?=sv_h($r['title'])?></a><?=$r['addr'] !== '' ? ' <span class="muted">· ' . sv_h($r['addr']) . '</span>' : ''?></div>
        <div class="how"><?php if ($b['phone'] !== ''){ ?><a href="tel:<?=sv_h(preg_replace('/[^0-9+]/', '', $b['phone']))?>"><?=sv_h($b['phone'])?></a><?php } ?><?php if ($b['email'] !== ''){ ?><a href="mailto:<?=sv_h($b['email'])?>"><?=sv_h($b['email'])?></a><?php } ?>
          <?php if (!empty($b['ts'])) echo '<span class="muted small">Booked ' . sv_h(date_create('@' . (int)$b['ts'])->setTimezone($tz)->format('D M j, g:i a')) . '</span>'; ?></div>
      </div>
    </div>
    <?php } else { $sl = $x['slot']; ?>
    <div class="sv-row open">
      <div class="t"><?=sv_h(sv_clock($sl['start']))?></div>
      <div class="w">
        <div class="who"><span class="tag t-open">Open</span> <span class="muted">Held for site visits<?=((int)($sl['cap'] ?? 1)) > 1 ? ', ' . (int)$sl['left'] . ' of ' . (int)$sl['cap'] . ' places left' : ''?></span></div>
        <div class="what"><a href="<?=sv_h($r['href'])?>"><?=sv_h($r['title'])?></a></div>
      </div>
    </div>
    <?php } ?>
  <?php } ?>
  </div>
</section>
<?php } ?>

<?php if ($recent){ ?>
<section class="sv-recent">
  <h2>Latest</h2>
  <ul><?php foreach ($recent as $l){ ?><li><span class="muted small"><?=sv_h(date_create('@' . (int)$l['ts'])->setTimezone($tz)->format('D M j, g:i a'))?></span> <?=sv_h($l['t'])?></li><?php } ?></ul>
  <p class="small muted">Each new booking, move or cancel is emailed to <?=sv_h(implode(', ', sv_recipients()) ?: 'nobody (no Owner login has an email)')?> and goes on Today.</p>
</section>
<?php } ?>
</main>
<script>
document.addEventListener('click', function (e) {
  var b = e.target.closest('[data-copy]'); if (!b) return;
  var v = b.getAttribute('data-copy'), done = function () { var t = b.textContent; b.textContent = 'Copied'; setTimeout(function () { b.textContent = t; }, 1800); };
  if (navigator.clipboard) navigator.clipboard.writeText(v).then(done, function () { window.prompt('Copy this link', v); });
  else window.prompt('Copy this link', v);
});
</script>
</body></html>
