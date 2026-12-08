<?php
// bid2_admin.php - the office screens for bid requests (pack 3.0). Included from bids.php.
//   bid2_view_list()      one row per request, open first, drafts, done, old and cancelled tucked away
//   bid2_view_request()   one request at a glance: due, visits, drawings, lowest, a card per sub, activity
//   bid2_view_compare()   the line by line table, only when it helps
//   bid2_view_check()     a draft: the checklist before anything goes out, then Send
//   bid2_view_email()     Winston writes the email, in English and Spanish
// Office only. Nothing here is ever shown to a sub.

require_once __DIR__ . '/bid2_lib.php';

function b2_hidden($csrf, $act, $id, array $extra = []){
  $h = '<input type="hidden" name="csrf" value="' . bid2_e($csrf) . '"><input type="hidden" name="act" value="' . bid2_e($act) . '"><input type="hidden" name="id" value="' . bid2_e($id) . '">';
  foreach ($extra as $k => $v) $h .= '<input type="hidden" name="' . bid2_e($k) . '" value="' . bid2_e($v) . '">';
  return $h;
}
function b2_chip($t, $cls = ''){ return '<span class="chip ' . bid2_e($cls) . '">' . bid2_e($t) . '</span>'; }
function b2_state_chip($r, $rc){ $s = bid2_rc_state($r, $rc); return b2_chip(BID2_STATE[$s] ?? $s, BID2_STATE_CHIP[$s] ?? ''); }
function b2_bar($p){
  if (!$p['total']) return '<div class="progress"></div>';
  $seg = ['priced' => 'c-priced', 'walk' => 'c-walk', 'opened' => 'c-opened', 'declined' => 'c-declined', 'waiting' => 'c-waiting', 'draft' => 'c-waiting'];
  $h = '<div class="progress" role="img" aria-label="' . $p['priced'] . ' of ' . $p['total'] . ' priced">';
  foreach ($seg as $k => $c) if ($p[$k]) $h .= '<span class="' . $c . '" style="width:' . round(100 * $p[$k] / $p['total'], 2) . '%"></span>';
  return $h . '</div>';
}
function b2_legend($p){
  $L = [['priced', 'c-priced', 'priced'], ['walk', 'c-walk', 'visit booked'], ['opened', 'c-opened', 'opened'], ['declined', 'c-declined', 'not for them'], ['waiting', 'c-waiting', 'not opened'], ['draft', 'c-waiting', 'not sent yet']];
  $h = '<div class="legend">';
  foreach ($L as $x) if ($p[$x[0]]) $h .= '<span><i class="dot ' . $x[1] . '"></i><b>' . $p[$x[0]] . '</b> ' . $x[2] . '</span>';
  return $h . '</div>';
}
function b2_money($v){ return $v === null ? '-' : bid_fmt0($v); }
function b2_back_field($url){ return '<input type="hidden" name="back" value="' . bid2_e($url) . '">'; }

// ===================================================================== list

function bid2_view_list($self, $csrf = ''){
  $all = bids_all();
  if (function_exists('user_can_open_job')) $all = array_values(array_filter($all, function($r){ $j = load_job($r['job']); return $j && user_can_open_job($j); }));
  $g = ['open' => [], 'draft' => [], 'done' => [], 'old' => []];
  foreach ($all as $r) $g[bid2_group($r)][] = $r;
  usort($g['open'], fn($a, $b) => bid_due_ts($a) <=> bid_due_ts($b));
  $names = ['open' => 'Open', 'draft' => 'Drafts, not sent', 'done' => 'Awarded and closed', 'old' => 'Old and cancelled'];
  ?>
  <div class="headrow">
    <div><h2 class="pt">Bid requests</h2><div class="meta">One row per request. Open ones first, then drafts. Old and cancelled are tucked away at the bottom.</div></div>
    <div class="acts"><a class="btn dark" href="<?=$self?>?view=new">Bid a job out</a><a class="btn" href="<?=$self?>?view=new&amp;mode=price">Prices from suppliers</a></div>
  </div>
  <?php if (!$all){ ?><div class="note">Nothing bid out yet. Press <b>Bid a job out</b>, pick a job and a trade, and the portal lines up every sub who does that work.</div><?php return; } ?>
  <div class="filters" role="group" aria-label="Show">
    <button type="button" aria-pressed="true" data-f="all">All <span class="n"><?=count($all) - count($g['old'])?></span></button>
    <?php foreach (['open', 'draft', 'done'] as $k) if ($g[$k]){ ?><button type="button" aria-pressed="false" data-f="<?=$k?>"><?=bid2_e($names[$k] === 'Drafts, not sent' ? 'Drafts' : ($k === 'done' ? 'Done' : 'Open'))?> <span class="n"><?=count($g[$k])?></span></button><?php } ?>
  </div>
  <div class="rows">
    <div class="lrow lhead"><div>Request</div><div>Due</div><div>Progress</div><div>Lowest</div></div>
    <?php foreach (['open', 'draft', 'done', 'old'] as $k){ if (!$g[$k]) continue; ?>
    <?php if ($k === 'old'){ ?><details class="oldgrp"><summary class="grp"><span><?=bid2_e($names[$k])?> (<?=count($g[$k])?>)</span><span>show</span></summary><?php } else { ?><div class="grp" data-g="<?=$k?>"><span><?=bid2_e($names[$k])?></span><span><?=count($g[$k])?></span></div><?php } ?>
    <?php foreach ($g[$k] as $r){
      $p = bid2_progress($r); [$cd, $cdc] = bid2_countdown($r);
      $lv = ($p['priced'] && $k !== 'old') ? bid_level($r) : null; $low = $lv && $lv['lowest'] !== null ? $lv['totals'][$lv['lowest']]['leveled'] : null;
      $st = $r['status'] ?? 'draft';
    ?>
    <a class="lrow" data-g="<?=$k?>" href="<?=$self?>?id=<?=bid2_e($r['id'])?>">
      <div><div class="tt"><?=bid2_e($r['title'])?></div><div class="mm"><?=bid2_e($r['job_name'])?> &middot; <?=bid2_e($r['trade'])?><?=bid_is_price($r) ? ' &middot; prices' : ''?> &middot; <?=$p['total']?> <?=bid_is_price($r) ? 'supplier' : 'sub'?><?=$p['total'] === 1 ? '' : 's'?></div></div>
      <div><?php if ($st === 'awarded'){ ?><?=b2_chip('Awarded', 'ok')?><?php } elseif ($st === 'closed'){ ?><?=b2_chip('Closed', 'info')?><?php } elseif ($st === 'draft'){ ?><?=b2_chip('Draft', 'info')?><div class="mm">due <?=bid2_e(bid2_due($r))?></div><?php } else { ?><span class="chip <?=$cdc?>"><?=bid2_e($cd)?></span><div class="mm"><?=bid2_e(bid2_due($r))?></div><?php } ?></div>
      <div class="pr"><?php if ($st === 'draft'){ ?><div class="mm"><?=$p['total']?> lined up, nothing sent</div><?php } else { ?><?=b2_bar($p)?><div class="mm"><?=$p['priced']?> of <?=$p['total']?> priced<?=$p['walk'] ? ' &middot; ' . $p['walk'] . ' visit' . ($p['walk'] === 1 ? '' : 's') . ' booked' : ''?><?=$p['declined'] ? ' &middot; ' . $p['declined'] . ' not for them' : ''?></div><?php } ?></div>
      <div class="lo"><?php if ($st === 'awarded'){ ?><b><?=bid2_e(b2_money($r['awarded_amount']))?></b><div class="mm"><?=bid2_e($r['recipients'][$r['awarded_to']]['name'] ?? '')?></div><?php } elseif ($low !== null){ ?><b><?=bid2_e(b2_money($low))?></b><div class="mm">same scope</div><?php } else { ?><span class="mm">-</span><?php } ?></div>
    </a>
    <?php } ?>
    <?php if ($k === 'old'){ ?>
      <div class="grp delall"><details class="conf"><summary class="btn sm warn">Delete all <?=count($g['old'])?> old and cancelled</summary>
        <form method="post" class="confirm"><input type="hidden" name="csrf" value="<?=bid2_e($csrf)?>"><input type="hidden" name="act" value="delete_old"><p><b>Delete all <?=count($g['old'])?>?</b> They go to the trash. Nobody is emailed.</p>
          <div class="inl"><button type="button" class="btn sm" onclick="this.closest('details').open=false">Go back</button><button class="btn sm dark">Yes, delete them</button></div></form></details></div>
    </details><?php } ?>
    <?php } ?>
  </div>
  <script>
  (function(){
    var bs = document.querySelectorAll('.filters button');
    bs.forEach(function(b){ b.addEventListener('click', function(){
      bs.forEach(function(x){ x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
      var f = b.getAttribute('data-f');
      document.querySelectorAll('.rows .lrow[data-g], .rows .grp[data-g]').forEach(function(r){ r.hidden = !(f === 'all' || r.getAttribute('data-g') === f); });
      var o = document.querySelector('.oldgrp'); if (o) o.hidden = (f !== 'all');
    }); });
  })();
  </script>
  <?php
}

// ===================================================================== one request

function b2_head($r, $self, $tab, $csrf = ''){
  $id = rawurlencode($r['id']); $job = load_job($r['job']);
  $st = $r['status'] ?? 'draft';
  $c = count($r['recipients'] ?? []);
  $sent = 0; foreach (($r['recipients'] ?? []) as $rc) if (!empty($rc['sent'])) $sent = $sent ? min($sent, (int)$rc['sent']) : (int)$rc['sent'];
  ?>
  <div class="crumbs"><a class="btn sm ghost" href="<?=$self?>">&larr; All bid requests</a><?php if ($tab !== 'req' && $tab !== 'check'){ ?><a class="btn sm ghost" href="<?=$self?>?id=<?=$id?>">&larr; Back to the request</a><?php } ?><?php if ($job){ ?><a class="btn sm ghost" href="admin.php?job=<?=bid2_e($r['job'])?>">Open the job</a><?php } ?></div>
  <div class="headrow">
    <div><h2 class="pt"><?=bid2_e($r['title'])?></h2>
      <div class="meta"><?=bid2_e($r['job_name'])?> &middot; <?=bid2_e($r['trade'])?> &middot; subs see &ldquo;<?=bid2_e($r['trade'] . ' job, ' . $r['area'])?>&rdquo;<?php if ($st !== 'draft'){ ?> &middot; sent <?=$sent ? bid2_e(bid2_date($sent)) : 'not yet'?> to <?=$c?><?php } ?></div></div>
    <div class="acts">
      <?php if ($st !== 'draft' && $tab !== 'cmp'){ ?><a class="btn" href="<?=$self?>?id=<?=$id?>&amp;cmp=1">Compare</a><?php } ?>
      <?php if ($c){ ?><a class="btn" href="bid.php?preview=<?=$id?>&amp;as=0" target="_blank" rel="noopener">See it as a sub</a><?php } ?>
      <?php if (in_array($st, ['draft', 'open'], true)){ ?><a class="btn" href="<?=$self?>?id=<?=$id?>&amp;edit=1">Edit</a><a class="btn" href="<?=$self?>?id=<?=$id?>&amp;mail=1">Email text</a><?php } ?>
      <?php if (bid2_can_delete($r) && $csrf !== ''){ ?><details class="conf delconf"><summary class="btn warn">Delete</summary>
        <form method="post" class="confirm"><?=b2_hidden($csrf, 'delete', $r['id'], ['sure' => 'yes'])?><p><b>Delete this request?</b> It goes to the trash. Nobody is emailed.</p>
          <div class="inl"><button type="button" class="btn sm" onclick="this.closest('details').open=false">Go back</button><button class="btn sm dark">Yes, delete it</button></div></form></details><?php } ?>
    </div>
  </div>
  <?php
}

function b2_scope_box($r){
  $chunks = bid2_plain($r, 'en');
  if (!$chunks && trim((string)$r['scope']) === '') return;
  ?>
  <div class="scope" id="scopebox">
    <div class="k">What subs read<?=bid2_has_plain($r, 'en') ? '' : ' (from your scope, not yet in plain words)'?></div>
    <div class="txt"><?php foreach ($chunks as $ch){ ?><div class="chunk"><?php if ($ch['h'] !== ''){ ?><b><?=bid2_e($ch['h'])?></b><?php } ?><ul><?php foreach ($ch['items'] as $it){ ?><li><?=bid2_e($it)?></li><?php } ?></ul></div><?php } ?></div>
    <button type="button" class="linkbtn" onclick="var b=document.getElementById('scopebox');b.classList.toggle('open');this.textContent=b.classList.contains('open')?'Show less':'Show all'">Show all</button>
  </div>
  <?php
}

function bid2_view_request($r, $self, $csrf){
  $id = $r['id']; $idu = rawurlencode($id);
  $st = $r['status'] ?? 'open';
  $lv = bid_level($r); $p = bid2_progress($r);
  [$cd, $cdc] = bid2_countdown($r);
  $slots = bid2_slots($r);
  $booked = array_values(array_filter($slots, 'bid2_slot_taken'));
  $tot = []; foreach ($lv['totals'] as $i => $t) $tot[$i] = $t['leveled'];
  $back = $self . '?id=' . $idu;
  b2_head($r, $self, 'req', $csrf);
  ?>
  <div class="strip">
    <div class="tile due"><div class="k">Prices due</div><div class="big"><?=bid2_e($st === 'open' ? ucfirst($cd) : ucfirst($st))?></div><div class="s"><?=bid2_e(bid2_due($r))?><?=$st === 'open' ? ' &middot; link works until ' . bid2_e(bid2_until($r)) : ''?></div></div>
    <div class="tile"><div class="k">Site visits</div><?php if ($slots){ ?><div class="big"><?=count($booked)?> <span class="s">of <?=count($slots)?> booked</span></div><div class="s"><?php foreach (array_slice($booked, 0, 3) as $s){ $who = ''; foreach ($r['recipients'] as $rc) if ((string)$rc['partner'] === (string)$s['by']) $who = $rc['name']; ?><div><?=bid2_e(bid2_slot_label($s))?>: <?=bid2_e($who !== '' ? $who : 'booked')?></div><?php } ?><?=!$booked ? 'Nobody has picked a time yet.' : ''?></div><?php } else { ?><div class="big">None</div><div class="s"><?=trim((string)$r['walk']) !== '' ? bid2_e($r['walk']) : 'No visit times set.'?></div><?php } ?></div>
    <div class="tile"><div class="k">Drawings and photos</div><div class="big"><?=count($r['files'])?></div><div class="s"><?=$r['files'] ? bid2_e(implode(', ', array_slice(array_column($r['files'], 'label'), 0, 3))) : 'None attached. Subs price better with a plan or a photo.'?></div></div>
    <div class="tile"><div class="k">Lowest, same scope</div><?php if ($lv['lowest'] !== null){ $lo = $tot[$lv['lowest']]; $hi = max($tot); ?><div class="big"><?=bid2_e(b2_money($lo))?></div><div class="s"><?=bid2_e($r['recipients'][$lv['lowest']]['name'])?><?=count($tot) > 1 ? ' &middot; spread ' . bid2_e(b2_money($lo)) . ' to ' . bid2_e(b2_money($hi)) : ''?></div><?php } else { ?><div class="big">-</div><div class="s">No prices in yet.</div><?php } ?></div>
  </div>
  <?=b2_bar($p)?><?=b2_legend($p)?>
  <?php if (is_file(__DIR__ . '/sv_ui.php')){ require_once __DIR__ . '/sv_ui.php'; echo sv_ui_assets(), sv_ui_panel($id); }   // SV1: the site visits time ruler ?>
  <?php $as = bid_assist($r); if ($as['text'] !== ''){ ?><p class="assist"><?=bid2_e($as['text'])?></p><?php } ?>

  <div class="body2">
    <div>
      <div class="cards">
      <?php foreach ($r['recipients'] as $i => $rc){
        $s = bid2_rc_state($r, $rc); $b = $rc['bid'] ?? null; $t = $lv['totals'][$i] ?? null;
        $isLow = ($lv['lowest'] === $i && count($lv['totals']) > 1);
        $gaps = $t ? $t['gaps'] : [];
        $P = load_partner((string)$rc['partner']); $lang = bid2_partner_lang($P);
        $visit = $rc['visit'] ?? null; $vtxt = '';
        if ($visit){ if (($visit['kind'] ?? '') === 'booked'){ $sl = bid2_slot_find($r, (string)$visit['slot']); $vtxt = $sl ? 'Booked ' . bid2_slot_label($sl) : 'Booked'; } elseif ($visit['kind'] === 'no_need') $vtxt = 'Does not need a visit'; else $vtxt = 'Needs another time. Call them.'; }
      ?>
        <div class="card<?=$isLow ? ' low' : ''?><?=in_array($s, ['declined', 'late'], true) ? ' dim' : ''?>" data-sv-card="<?=bid2_e($rc['partner'])?>"><?=function_exists('sv_ui_band') ? sv_ui_band($id, (string)$rc['partner']) : ''?>
          <div class="top"><div class="nm"><a href="partners.php?id=<?=bid2_e($rc['partner'])?>"><?=bid2_e($rc['name'])?></a></div><?=b2_state_chip($r, $rc)?></div>
          <?=function_exists('sv_ui_contact') ? sv_ui_contact($id, (string)$rc['partner']) : ''?>
          <?php if ($b){ ?>
            <div><div class="tot"><?=bid2_e(b2_money($b['total']))?></div>
              <div class="lev"><?=($b['mode'] ?? '') === 'one' || !empty($b['office']) ? 'One price for the whole job' : 'Priced item by item'?><?=!empty($b['office']) ? ', entered ' . bid2_e(strtolower(BID_OFFICE_HOW[$b['office']['how']] ?? 'by the office')) : ''?><?php if ($t && abs($t['leveled'] - $t['as_bid']) > 0.5){ ?>. Same scope <b><?=bid2_e(b2_money($t['leveled']))?></b><?php } ?><?=$isLow ? ' &middot; <b style="color:var(--green)">lowest</b>' : ''?></div></div>
            <?php if ($gaps){ ?><div class="flag">Left out: <?=bid2_e(implode('; ', array_map(fn($x) => mb_strimwidth($x, 0, 60, '...'), array_slice($gaps, 0, 3))))?><?=count($gaps) > 3 ? ' and ' . (count($gaps) - 3) . ' more' : ''?>. <a href="<?=$self?>?id=<?=$idu?>&amp;cmp=1">Compare</a></div><?php } ?>
          <?php } elseif ($s === 'declined'){ ?><div class="lev"><?=bid2_e(BID_DECLINE_REASONS[$rc['declined_reason']] ?? 'Not for them')?><?=($rc['declined_note'] ?? '') !== '' ? ': ' . bid2_e($rc['declined_note']) : ''?></div><?php } ?>
          <dl class="facts">
            <?php if ($b && ($b['start'] ?? '') !== ''){ ?><dt>Start</dt><dd><?=bid2_e($b['start'])?></dd><?php } ?>
            <?php if ($b && trim((string)($b['exclusions'] ?? '')) !== ''){ ?><dt>Not in it</dt><dd><?=bid2_e($b['exclusions'])?></dd><?php } ?>
            <?php if ($b && ($b['optional_sum'] ?? 0) > 0){ ?><dt>Extras</dt><dd>+<?=bid2_e(b2_money($b['optional_sum']))?></dd><?php } ?>
            <?php if ($vtxt !== ''){ ?><dt>Visit</dt><dd><?=bid2_e($vtxt)?></dd><?php } ?>
            <?php if (!empty($b['attachments'])){ ?><dt>Files</dt><dd><?php foreach ($b['attachments'] as $ai => $at){ ?><div><a href="bid_file.php?id=<?=bid2_e($id)?>&amp;i=<?=$i?>&amp;f=<?=$ai?>"><?=bid2_e($at['label'])?></a></div><?php } ?></dd><?php } ?>
            <?php if (!empty($rc['opened']) && $s !== 'bid'){ ?><dt>Opened</dt><dd><?=bid2_e(bid2_date((int)$rc['opened'], 'en', true))?><?=count($rc['views'] ?? []) > 1 ? ', ' . count($rc['views']) . ' looks' : ''?></dd><?php } ?>
            <?php if (!empty($rc['nudges'])){ ?><dt>Reminders</dt><dd><?=count($rc['nudges'])?> sent</dd><?php } ?>
          </dl>
          <?php foreach (($rc['questions'] ?? []) as $qi => $qq){ ?>
            <div class="qbox">Asked: &ldquo;<?=bid2_e($qq['text'])?>&rdquo;<?php if (!empty($qq['answered'])){ ?><div class="mm">You: <?=bid2_e($qq['answer'])?></div><?php } elseif ($st === 'open'){ ?>
              <form method="post" class="inl"><?=b2_hidden($csrf, 'answer', $id, ['i' => $i, 'q' => $qi])?><input type="text" name="answer" placeholder="Your answer, emailed to them" aria-label="Your answer"><button class="btn sm dark">Send</button></form><?php } ?></div>
          <?php } ?>
          <div class="contact">
            <?php if ($s === 'bid' && $st !== 'awarded'){ ?>
              <?php if (function_exists('trades_on_award') && (!function_exists('user_can') || user_can('bid_award'))){ ?><a class="btn sm" href="trades.php?job=<?=rawurlencode((string)($r['job'] ?? ''))?>&amp;v=award&amp;bid=<?=rawurlencode((string)$id)?>&amp;i=<?=(int)$i?>">Award and send</a> <?php } ?>   <?php /* TRADES: award, draft the subcontract and send it in one go */ ?>
              <details class="conf"><summary class="btn sm dark"<?=cap_attr('bid_award')?>>Award</summary>
                <form method="post" class="confirm"><?=b2_hidden($csrf, 'award', $id, ['i' => $i])?><p><b>Award to <?=bid2_e($rc['name'])?> at <?=bid2_e(b2_money($b['total']))?>?</b> The price goes on the job and they get an email.</p>
                  <label class="ck"><input type="checkbox" name="notify_others" value="1" checked> Tell the others we went another way</label>
                  <button class="btn sm dark">Yes, award</button></form></details><?=cap_note('bid_award')?>
            <?php } elseif ($st === 'awarded' && ($r['awarded_to'] ?? -1) === $i){ ?><?=b2_chip('Awarded', 'ok')?><?=function_exists('trades_bid_card_link') ? trades_bid_card_link($r) : ''?><?php } ?><?php /* TRADES TR1.4: open the subcontract, or make it for a bid awarded before Subcontracts */ ?>
            <?php if (in_array($s, ['sent', 'opened', 'late'], true) && $st === 'open'){ ?><form method="post" class="inl"><?=b2_hidden($csrf, 'nudge', $id, ['i' => $i])?><button class="btn sm">Send a reminder</button></form><?php } ?>
            <?php if (function_exists('bid_enter_office') && in_array($s, ['sent', 'opened', 'late', 'declined', 'draft'], true) && in_array($st, ['open', 'draft'], true)){ ?>
              <details class="conf"><summary class="btn sm">Enter their price</summary>
                <form method="post" class="confirm"><?=b2_hidden($csrf, 'enter_bid', $id, ['i' => $i])?>
                  <p>They gave you a price by phone, text or email.</p>
                  <input type="text" name="total" placeholder="Total $" required inputmode="decimal" aria-label="Total">
                  <select name="how" aria-label="How they sent it"><?php foreach (BID_OFFICE_HOW as $hk => $hv){ ?><option value="<?=$hk?>"><?=$hv?></option><?php } ?></select>
                  <input type="text" name="start" placeholder="When they can start" aria-label="When they can start">
                  <input type="text" name="exclusions" placeholder="Not in their price" aria-label="Not in their price">
                  <button class="btn sm dark">Save their price</button></form></details>
            <?php } ?>
            <form method="post" class="inl"><?=b2_hidden($csrf, 'lang', $id, ['i' => $i, 'lang' => $lang === 'es' ? 'en' : 'es'])?><?=b2_back_field($self . '?id=' . $idu)?><button class="btn sm ghost" title="The language of their email and page"><?=$lang === 'es' ? 'Español' : 'English'?> &#8644;</button></form>
          </div>
        </div>
      <?php } ?>
      </div>
      <p class="cmpnote">Subs never see each other's numbers. "Same scope" adds your plug, or the other prices, for anything a sub left out.</p>
      <?php b2_scope_box($r); ?>
    </div>
    <aside>
      <?php if ($st === 'open'){ ?>
      <div class="feed side">
        <h3>Ask everyone</h3>
        <form method="post"><?=b2_hidden($csrf, 'ask_all', $id)?><textarea name="text" rows="3" placeholder="One short question. It is emailed to every sub still in." aria-label="Question for everyone"></textarea><button class="btn sm dark mt8">Send question</button></form>
        <form method="post" class="mt8"><?=b2_hidden($csrf, 'redue', $id)?><label class="el" for="redue">Move the due date</label><div class="inl"><input type="date" id="redue" name="due" value="<?=bid2_e($r['due'])?>"><button class="btn sm">Save</button></div></form>
        <details class="conf mt8"><summary class="btn sm warn">Close without awarding</summary><form method="post" class="confirm"><?=b2_hidden($csrf, 'close', $id)?><p>Close it? Nobody is emailed.</p><button class="btn sm dark">Yes, close it</button></form></details>
      </div>
      <?php } elseif ($st === 'closed'){ ?><form method="post" class="feed side"><?=b2_hidden($csrf, 'reopen', $id)?><button class="btn sm">Reopen</button></form><?php } ?>
      <div class="feed">
        <h3>Activity</h3>
        <?php $acts = array_reverse($r['activity'] ?? []); $li = function($a){ return '<li><span>' . bid2_e($a['text']) . '</span><span class="when">' . bid2_e($a['who']) . ' &middot; ' . bid2_e(bid2_date((int)$a['ts'], 'en', true)) . '</span></li>'; }; ?>
        <ol><?php foreach (array_slice($acts, 0, 8) as $a) echo $li($a); ?></ol>
        <?php if (count($acts) > 8){ ?><details><summary class="linkbtn">Show <?=count($acts) - 8?> more</summary><ol><?php foreach (array_slice($acts, 8, 200) as $a) echo $li($a); ?></ol></details><?php } ?>
      </div>
    </aside>
  </div>
  <?php
}

// ===================================================================== compare

function bid2_view_compare($r, $self, $csrf){
  $id = $r['id']; $idu = rawurlencode($id);
  $lv = bid_level($r); $c = bid_counts($r);
  $bidders = array_keys($lv['totals']);
  b2_head($r, $self, 'cmp', $csrf);
  $wait = $c['total'] - $c['bid'] - $c['declined'];
  ?>
  <div class="meta" style="margin:6px 0 10px"><?=$c['bid']?> price<?=$c['bid'] === 1 ? '' : 's'?> in &middot; <?=$c['declined']?> not for them &middot; <?=$wait?> still waiting &middot; due <?=bid2_e(bid2_due($r))?></div>
  <?php if (!$bidders){ ?><div class="note">No prices in yet. This table fills in as they arrive.</div><?php return; } ?>
  <div class="toolbar"><div class="seg" role="group" aria-label="Show"><button type="button" aria-pressed="true" data-cf="all">All items</button><button type="button" aria-pressed="false" data-cf="gaps">Only items with gaps</button></div>
    <span class="hint">Green is the lowest. Amber is a gap; set a plug so the totals compare.</span></div>
  <div class="cmpwrap"><table class="cmp">
    <thead><tr><th class="sc">Item</th><?php foreach ($bidders as $i){ $b = $r['recipients'][$i]['bid']; ?><th class="b"><span class="bname"><?=bid2_e($r['recipients'][$i]['name'])?></span><?=(($b['mode'] ?? '') === 'one' || !empty($b['office'])) ? b2_chip('one price', 'info') : ''?></th><?php } ?></tr>
      <tr class="tot"><th class="sc">Total as sent</th><?php foreach ($bidders as $i){ ?><td class="b"><?=bid2_e(b2_money($lv['totals'][$i]['as_bid']))?></td><?php } ?></tr>
      <tr class="tot lev"><th class="sc">Same scope<div class="q">adds plugs for what they left out</div></th><?php foreach ($bidders as $i){ $t = $lv['totals'][$i]; ?><td class="b<?=$lv['lowest'] === $i && count($bidders) > 1 ? ' lowtot' : ''?>"><?=bid2_e(b2_money($t['leveled']))?><?=$t['plugged'] ? '<small>' . $t['plugged'] . ' plugged</small>' : ''?></td><?php } ?></tr>
      <tr><th class="sc">Extras, kept apart</th><?php foreach ($bidders as $i){ ?><td class="b"><?=$lv['totals'][$i]['optional'] ? '+' . bid2_e(b2_money($lv['totals'][$i]['optional'])) : '<span class="mm">-</span>'?></td><?php } ?></tr>
    </thead>
    <tbody>
    <?php foreach ($lv['lines'] as $lid => $row){
      $ln = $row['line']; $amts = [];
      foreach ($row['cells'] as $i => $cell) if ($cell['status'] === 'in' && $cell['amount'] !== null) $amts[$i] = (float)$cell['amount'];
      $best = $amts && count($amts) > 1 ? array_keys($amts, min($amts)) : [];
      $isGap = false; foreach ($row['cells'] as $cell) if ($cell['source'] !== '' || ($cell['plug'] === null && ($cell['status'] !== 'in' || ($cell['amount'] === null && $cell['price'] !== null) || ($ln['price_as'] === 'yesno' && $cell['yes'] === false)))) { if (!$ln['optional'] && ($cell['status'] !== 'in' || ($cell['amount'] === null && $cell['price'] !== null) || ($ln['price_as'] === 'yesno' && $cell['yes'] === false))) $isGap = true; }
      $ql = bid2_line_qty_label($ln);
    ?>
      <tr data-gap="<?=$isGap ? '1' : '0'?>">
        <th class="sc"><div class="lt" onclick="this.parentNode.classList.toggle('open')"><?=bid2_e($ln['text'])?></div><div class="q"><?=$ql !== '' ? bid2_e($ql) : (bid2_line_measure($ln) ? 'they measure' : '')?><?=$ln['optional'] ? ' &middot; extra, kept apart' : ''?></div>
          <?php if ($isGap && !$ln['optional']){ $pl = $r['plugs'][$lid] ?? null; ?><form method="post" class="inl plugform"><?=b2_hidden($csrf, 'plug', $id, ['line' => $lid])?><?=b2_back_field($self . '?id=' . $idu . '&cmp=1')?><input type="text" name="amount" inputmode="decimal" value="<?=$pl ? bid2_e(number_format($pl['amount'], 0, '.', '')) : ''?>" placeholder="your plug $" aria-label="Your plug"><button class="btn sm">Set</button></form><?php } ?></th>
        <?php foreach ($bidders as $i){ $cell = $row['cells'][$i] ?? null; $b = $r['recipients'][$i]['bid'];
          $one = (($b['mode'] ?? '') === 'one' || !empty($b['office']));
          $cls = 'b'; $txt = '';
          if (!$cell){ $txt = '<span class="mm">-</span>'; }
          elseif ($ln['price_as'] === 'yesno' && $cell['status'] === 'in' && !$one){
            if ($cell['yes'] === false){ $cls .= ' gap'; $txt = 'No' . ($cell['plug'] !== null ? '<small>plug ' . bid2_e(b2_money($cell['plug'])) . '</small>' : ''); }
            else $txt = 'Yes' . ($cell['amount'] !== null ? ' ' . bid2_e(b2_money($cell['amount'])) : '');
          } elseif ($cell['status'] === 'in'){
            if ($cell['amount'] !== null){
              $txt = bid2_e(b2_money($cell['amount']));
              $q = bid_qty($ln['qty']) ?? ($b['lines'][$lid]['qty'] ?? null);
              if ($ln['price_as'] === 'unit' && $cell['price'] !== null && $q !== null) $txt .= '<small>' . bid2_e(rtrim(rtrim(number_format((float)$q, 2, '.', ','), '0'), '.') . ' ' . bid2_unit($ln['unit']) . ' x ' . bid_fmt($cell['price'])) . '</small>';
              if (in_array($i, $best, true)) $cls .= ' best';
            } elseif ($cell['price'] !== null){ $cls .= ' gap'; $txt = bid2_e(bid_fmt($cell['price'])) . '/' . bid2_e(bid2_unit($ln['unit'])) . '<small>no amount' . ($cell['plug'] !== null ? ', plug ' . bid2_e(b2_money($cell['plug'])) : '') . '</small>'; }
            else $txt = '<span class="mm">' . ($one ? 'in one price' : 'included') . '</span>';
          } else {
            $cls .= ' gap'; $txt = bid2_e(BID_LINE_STATUS[$cell['status']] === 'Out' ? 'Not them' : 'Someone else') . ($cell['plug'] !== null ? '<small>plug ' . bid2_e(b2_money($cell['plug'])) . ' (' . bid2_e($cell['source']) . ')</small>' : ($ln['optional'] ? '' : '<small>no plug yet</small>'));
          }
          if ($cell && $cell['note'] !== '') $txt .= '<small>' . bid2_e($cell['note']) . '</small>';
        ?><td class="<?=$cls?>"><?=$txt?></td><?php } ?>
      </tr>
    <?php } ?>
    <tr><th class="sc">When they can start</th><?php foreach ($bidders as $i){ $b = $r['recipients'][$i]['bid']; ?><td class="b"><?=bid2_e(($b['start'] ?? '') ?: '-')?></td><?php } ?></tr>
    <tr><th class="sc">Not in their price</th><?php foreach ($bidders as $i){ $b = $r['recipients'][$i]['bid']; ?><td class="b wrap"><?=trim((string)($b['exclusions'] ?? '')) !== '' ? bid2_e($b['exclusions']) : '<span class="mm">nothing noted</span>'?></td><?php } ?></tr>
    </tbody>
  </table></div>
  <p class="cmpnote">A plug is your number for an item a sub left out. With no plug, the middle of the other prices is used. "In one price" means they gave one number for the whole job.</p>
  <script>
  (function(){
    var top = 0; document.querySelectorAll('table.cmp thead tr').forEach(function(tr){ [].forEach.call(tr.children, function(c){ c.style.top = top + 'px'; }); top += tr.getBoundingClientRect().height; });
    var bs = document.querySelectorAll('[data-cf]');
    bs.forEach(function(b){ b.addEventListener('click', function(){
      bs.forEach(function(x){ x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
      var g = b.getAttribute('data-cf') === 'gaps';
      document.querySelectorAll('table.cmp tbody tr[data-gap]').forEach(function(tr){ tr.hidden = g && tr.getAttribute('data-gap') !== '1'; });
    }); });
  })();
  </script>
  <?php
}

// ===================================================================== draft: check before Send

function bid2_view_check($r, $self, $csrf){
  $id = $r['id']; $idu = rawurlencode($id);
  $rows = bid2_check($r, $self);
  $block = bid2_check_blocks($rows);
  $n = count($r['recipients'] ?? []);
  $noun = bid_is_price($r) ? 'supplier' : 'sub';
  b2_head($r, $self, 'check', $csrf);
  $ic = ['ok' => '&#10003;', 'warn' => '!', 'bad' => '&#10005;'];
  ?>
  <div class="draftnote"><?=b2_chip('Draft', 'info')?> Nothing has gone out. Look down the list, fix anything red, then send.</div>
  <?php if (!bid_is_price($r)){ $pm = bid2_pricing($r); ?>
  <form method="post" class="pricing"><?=b2_hidden($csrf, 'pricing', $id)?><?=b2_back_field($self . '?id=' . $idu)?>
    <span class="k">How subs give their price</span>
    <div class="seg" role="group" aria-label="How subs give their price"><?php foreach (BID2_PRICING as $k => $lab){ ?><button name="pricing" value="<?=$k?>" aria-pressed="<?=$pm === $k ? 'true' : 'false'?>"><?=bid2_e($lab)?></button><?php } ?></div>
    <span class="hint"><?=$pm === 'either' ? 'The page opens on one price. Anyone can switch to item by item.' : ($pm === 'one' ? 'Subs give one number for the whole job. No item list.' : 'Subs price every item on the list.')?></span>
  </form>
  <?php } ?>
  <div class="check">
    <?php foreach ($rows as $x){ ?>
    <div class="ci"><span class="ic <?=$x['lvl']?>" aria-label="<?=$x['lvl'] === 'ok' ? 'fine' : ($x['lvl'] === 'warn' ? 'look at this' : 'must fix')?>"><?=$ic[$x['lvl']]?></span>
      <div><div class="t"><?=bid2_e($x['t'])?></div><div class="d"><?=bid2_e($x['d'])?></div>
        <?php if (!empty($x['names'])){ ?><div class="subs"><?php foreach ($r['recipients'] as $i => $rc){ $P = load_partner((string)$rc['partner']); $okP = $P && in_array($P['stage'] ?? '', ['approved', 'active'], true); ?><span class="<?=$okP ? '' : 'app'?>"><?=bid2_e($rc['name'])?><?=bid2_partner_lang($P) === 'es' ? ' &middot; ES' : ''?></span><?php } ?></div><?php } ?></div>
      <div><?php if (!empty($x['fix'])){ ?><a class="btn sm" href="<?=bid2_e($x['fix'][1])?>"><?=bid2_e($x['fix'][0])?></a><?php } ?></div></div>
    <?php } ?>
  </div>

  <?php
  // the email the first sub will get, exactly as it will look
  $rc0 = $r['recipients'][0] ?? null;
  if ($rc0){
    [$subj, $plain, $html, $cta, $lang] = bid2_request_email($r, $rc0, 'PREVIEW-LINK', null);
    $b = bid2_brand($r);
    $full = bid2_mail_html($b['name'], $lang === 'es' ? 'Precio para un trabajo' : 'Price needed', $html, 'Only ' . bid2_e($b['name']) . ' sees your price. Questions? Call ' . bid2_e(bid2_me($r)) . ($b['phone'] !== '' ? ' at ' . bid2_e($b['phone']) : '') . ' or reply to this email.');
  ?>
  <div class="mailprev">
    <div class="headrow"><div><div class="k">The email <?=bid2_e($rc0['name'])?> gets</div><div class="t"><b>Subject:</b> <?=bid2_e($subj)?></div></div><a class="btn sm" href="<?=$self?>?id=<?=$idu?>&amp;mail=1">Change the email</a></div>
    <iframe title="Email preview" class="mailframe" sandbox="" srcdoc="<?=bid2_e($full)?>"></iframe>
  </div>
  <?php } ?>

  <div class="sendbar">
    <a class="btn" href="<?=$self?>?id=<?=$idu?>&amp;edit=1">Edit</a>
    <?php if ($n){ ?><a class="btn" href="bid.php?preview=<?=$idu?>&amp;as=0" target="_blank" rel="noopener">See it as a sub</a><?php } ?>
    <?php if ($block){ ?><button class="btn dark" disabled>Send to <?=$n?> <?=$noun?><?=$n === 1 ? '' : 's'?></button><span class="hint">Fix the red items first.</span>
    <?php } else { ?>
    <details class="conf sendconf"><summary class="btn dark">Send to <?=$n?> <?=$noun?><?=$n === 1 ? '' : 's'?></summary>
      <form method="post" class="confirm"><?=b2_hidden($csrf, 'send_draft', $id, ['sure' => 'yes'])?><p><b>Send to <?=$n?> <?=$noun?><?=$n === 1 ? '' : 's'?> now?</b> Each one gets their own email and private link.</p>
        <button type="button" class="btn" onclick="this.closest('details').open=false">Go back</button><button class="btn dark">Yes, send</button></form></details>
    <?php } ?>
  </div>
  <?php
}

// ===================================================================== the email Winston writes

function bid2_view_email($r, $self, $csrf){
  $id = $r['id']; $idu = rawurlencode($id);
  $e = bid2_email($r);
  $rc0 = $r['recipients'][0] ?? null;
  $vars = bid2_vars($r, $rc0, 'en');
  $varsEs = bid2_vars($r, $rc0, 'es');
  $b = bid2_brand($r);
  $nEs = 0; foreach (($r['recipients'] ?? []) as $rc) if (bid2_rc_lang($rc) === 'es') $nEs++;
  b2_head($r, $self, 'mail', $csrf);
  ?>
  <div class="mailgrid">
    <form method="post" class="editor" id="mailform"><?=b2_hidden($csrf, 'email_save', $id)?>
      <h3 class="edh">The email</h3>
      <p class="hint">Write it the way you talk. Short lines. A line that starts with "- " becomes a bullet. [button] is where the big button goes.</p>
      <div class="chips" aria-label="Fill-ins">
        <?php foreach (BID2_FILLINS as $k => $lab){ ?><button type="button" data-ins="<?=bid2_e($k)?>" title="<?=bid2_e($lab)?>"><?=bid2_e($k)?></button><?php } ?>
      </div>
      <label class="el" for="m-subj">Subject</label>
      <input class="ei" id="m-subj" name="subject" value="<?=bid2_e($e['subject'])?>" maxlength="160">
      <label class="el" for="m-body">Text</label>
      <textarea class="ei" id="m-body" name="body" rows="16"><?=bid2_e($e['body'])?></textarea>
      <label class="ck mt8"><input type="checkbox" name="es_line" value="1" <?=$e['es_line'] ? 'checked' : ''?>> Add one line in Spanish at the bottom: &ldquo;<?=bid2_e(BID2_ES_LINE)?>&rdquo;</label>
      <details class="mt8" <?=$nEs ? 'open' : ''?>><summary class="el" style="cursor:pointer">Spanish email<?=$nEs ? ' (' . $nEs . ' sub' . ($nEs === 1 ? '' : 's') . ' read Spanish)' : ''?></summary>
        <p class="hint">Partners marked Español get this one. Fill-ins: {trade_es}, {job_es}, {due_es}, {walk_es}.</p>
        <label class="el" for="m-subj-es">Asunto</label>
        <input class="ei" id="m-subj-es" name="subject_es" value="<?=bid2_e($e['subject_es'])?>" maxlength="160">
        <label class="el" for="m-body-es">Texto</label>
        <textarea class="ei" id="m-body-es" name="body_es" rows="14"><?=bid2_e($e['body_es'])?></textarea>
      </details>
      <div class="sendbar">
        <button class="btn" name="std" value="load" title="Put your standard wording back">Use my standard wording</button>
        <button class="btn" name="std" value="save" title="Next requests start from this text">Save as my standard wording</button>
        <button class="btn dark">Save the email</button>
      </div>
    </form>
    <div>
      <div class="k" style="margin-bottom:6px">How it looks to <?=bid2_e($rc0['name'] ?? 'a sub')?></div>
      <div class="emh2"><b>Subject:</b> <span id="pv-subj"></span></div>
      <iframe title="Email preview" class="mailframe tall" id="pv" sandbox=""></iframe>
    </div>
  </div>
  <script>
  (function(){
    var V = <?=json_encode($vars, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)?>;
    var BRAND = <?=json_encode($b['name'], JSON_HEX_TAG | JSON_HEX_AMP)?>, ESL = <?=json_encode(BID2_ES_LINE, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG)?>;
    var FOOT = <?=json_encode('Only ' . $b['name'] . ' sees your price. Questions? Call ' . bid2_me($r) . ($b['phone'] !== '' ? ' at ' . $b['phone'] : '') . ' or reply to this email.', JSON_HEX_TAG | JSON_HEX_AMP)?>;
    function esc(s){ return String(s).replace(/[&<>"']/g, function(c){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
    function fill(s){ Object.keys(V).forEach(function(k){ s = s.split(k).join(V[k]); }); return s.replace(/^(Hi|Hola) ,/m, '$1,'); }
    var P = 'margin:0 0 14px;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.55;color:#22252a';
    function btn(){ return '<table role="presentation" width="100%" style="margin:6px 0 18px"><tr><td align="center" style="background:#141414;border-radius:8px;border-bottom:3px solid #c8a15a"><a style="display:block;padding:15px 18px;font-family:Arial,Helvetica,sans-serif;font-size:17px;font-weight:700;color:#ffffff;text-decoration:none">See the job and send my price</a></td></tr></table>'; }
    function body(t){
      var blocks = fill(t.replace(/\r\n?/g, '\n')).trim().split(/\n\s*\n/), h = '', placed = false;
      blocks.forEach(function(b){
        b = b.trim(); if (!b) return;
        if (b === '[button]'){ h += btn(); placed = true; return; }
        var ls = b.split('\n').map(function(l){ return l.trim(); });
        if (ls.every(function(l){ return /^[-*•]\s+/.test(l); })){ h += '<table role="presentation" style="margin:0 0 14px">' + ls.map(function(l){ return '<tr><td style="padding:2px 10px 2px 2px;color:#c8a15a;font-family:Arial;font-size:16px;vertical-align:top">&#9679;</td><td style="padding:2px 0;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.5;color:#22252a">' + esc(l.replace(/^[-*•]\s+/, '')) + '</td></tr>'; }).join('') + '</table>'; return; }
        h += '<p style="' + P + '">' + ls.map(esc).join('<br>') + '</p>';
      });
      if (!placed) h += btn();
      return h;
    }
    function draw(){
      var f = document.getElementById('mailform');
      var inner = body(f.body.value);
      if (f.es_line.checked && f.body_es.value.trim()) inner += '<p style="margin:0 0 6px;font-family:Arial;font-size:14px;color:#6b6f64;background:#f4f1ec;border-left:4px solid #c8a15a;padding:8px 10px">' + esc(ESL) + '</p>';
      document.getElementById('pv-subj').textContent = fill(f.subject.value);
      document.getElementById('pv').srcdoc = '<!doctype html><html><body style="margin:0;background:#f2efe9"><div style="padding:16px 8px"><div style="max-width:600px;margin:0 auto;background:#fff;border-radius:6px;overflow:hidden"><div style="background:#141414;border-top:5px solid #c8a15a;padding:16px 20px"><div style="font-family:Arial;font-size:12px;font-weight:700;letter-spacing:2px;color:#fff;text-transform:uppercase">' + esc(BRAND) + '</div><div style="font-family:Arial;font-size:20px;font-weight:700;color:#c8a15a;margin-top:4px">Price needed</div></div><div style="padding:18px 20px 6px">' + inner + '</div><div style="padding:0 20px 16px"><div style="border-top:1px solid #e3e0da;padding-top:10px;font-family:Arial;font-size:13px;color:#6b7683">' + esc(FOOT) + '</div></div></div></div></body></html>';
    }
    var last = document.getElementById('m-body');
    document.querySelectorAll('#mailform textarea, #mailform input.ei').forEach(function(el){ el.addEventListener('focus', function(){ last = el; }); el.addEventListener('input', draw); });
    document.getElementById('mailform').es_line.addEventListener('change', draw);
    document.querySelectorAll('[data-ins]').forEach(function(b){ b.addEventListener('click', function(){
      var t = b.getAttribute('data-ins'), el = last, s = el.selectionStart || el.value.length, e = el.selectionEnd || s;
      el.value = el.value.slice(0, s) + t + el.value.slice(e); el.focus(); el.selectionStart = el.selectionEnd = s + t.length; draw();
    }); });
    draw();
  })();
  </script>
  <?php
}
