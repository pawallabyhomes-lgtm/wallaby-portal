<?php
// bid_edit_ui.php - the Edit screen for a draft or open bid request (pack 3.0).
// Included from bids.php when ?id=<request>&edit=1, inside <div class="b2">. Expects $r (the request), $csrf, $self.
// One form, one Save: basics, plain words (English and Spanish), visit times, items, files, pricing, people.
// Taking people off and adding people happen in the same Save, so nothing typed above is lost.
if (!isset($r) || !is_array($r)) return;
$job = load_job($r['job']);
$isPrice = bid_is_price($r);
$st = $r['status'] ?? 'draft';
$editable = in_array($st, ['draft', 'open'], true);
$files = $job ? bid_job_files($job) : [];
$onIdx = $job ? bid_edit_file_idx($r, $job) : [];
$priv = $job ? bid2_private_words($job, (string)$r['area']) : [];
$already = array_column($r['recipients'] ?? [], 'partner');
$matches = array_values(array_filter(bid_match_partners($r['trade'], $r['area'], false, $r['mode'] ?? 'bid', $isPrice ? ($r['cat'] ?? '') : ''), fn($m) => !in_array($m['partner']['id'], $already, true) && !bid2_no_bids($m['partner'])));
$inM = array_map(fn($m) => $m['partner']['id'], $matches);
$others = [];
foreach (partners_visible() as $P){
  if (in_array($P['id'], $already, true) || in_array($P['id'], $inM, true) || bid2_no_bids($P)) continue;
  if (function_exists('partner_is_unapproved') && partner_is_unapproved($P)) continue;   // v1.7
  $pk = function_exists('dir_kind') ? dir_kind($P) : 'trade';
  if ($isPrice ? $pk !== 'supplier' : $pk !== 'trade') continue;
  if (in_array($P['stage'] ?? 'applied', ['declined', 'inactive'], true)) continue;
  $cids = function_exists('cat_of') ? cat_of($P) : [];
  $g = $cids ? (function_exists('cat_name') ? cat_name($cids[0]) : $cids[0]) : 'No category yet';
  $others[$g][] = $P;
}
ksort($others);
$id = $r['id']; $idu = rawurlencode($id);
$plainEn = bid2_has_plain($r, 'en') ? bid2_plain_text($r['plain']['en']) : '';
$plainEs = bid2_has_plain($r, 'es') ? bid2_plain_text($r['plain']['es']) : '';
$fromScope = bid2_plain_text(bid2_plain(array_diff_key($r, ['plain' => 1]), 'en'));
$grade = bid2_grade($plainEn !== '' ? $plainEn : (string)$r['scope']);
$slots = bid2_slots($r);
$pm = bid2_pricing($r);
$whoBooked = function($s) use ($r){ foreach ($r['recipients'] as $rc) if ((string)$rc['partner'] === (string)($s['by'] ?? '')) return $rc['name']; return ''; };
?>
  <div class="crumbs"><a class="btn sm ghost" href="<?=$self?>?id=<?=$idu?>">&larr; Back to the request</a><a class="btn sm ghost" href="<?=$self?>">All bid requests</a></div>
  <div class="headrow"><div><h2 class="pt">Edit: <?=bid2_e($r['title'])?></h2>
    <div class="meta"><?=bid2_e($r['job_name'])?> &middot; <?=bid2_e($r['trade'])?> &middot; <?=$st === 'draft' ? 'draft, nothing sent yet' : bid2_e($st) . ', ' . count($r['recipients']) . ' with links'?></div></div></div>
  <?php if (!$editable){ ?><div class="note">This request is <?=bid2_e($st)?>. Reopen it from the request page to change it.</div><?php return; } ?>
  <?php if ($st === 'open'){ ?><div class="note">Already sent. Subs work from what they were sent. Tick "tell everyone" at the bottom and each sub still in gets a fresh link; anyone who already priced it is asked to check the changes.</div><?php } ?>
  <nav class="jump" aria-label="Sections"><a href="#basics">Basics</a><a href="#plain">Plain words</a><?php if (!$isPrice){ ?><a href="#visit">Visit times</a><?php } ?><a href="#items">Items</a><a href="#files">Files</a><?php if (!$isPrice){ ?><a href="#pricing">Pricing</a><?php } ?><a href="#people">People</a></nav>

  <form method="post" id="editform"><input type="hidden" name="csrf" value="<?=bid2_e($csrf)?>"><input type="hidden" name="act" value="edit_save"><input type="hidden" name="id" value="<?=bid2_e($id)?>"><input type="hidden" name="stay" value="0" id="stayf">

  <section class="esec" id="basics"><h3>Basics</h3>
    <div class="g2">
      <div><label class="el" for="title">Title, for your list only</label><input type="text" id="title" name="title" value="<?=bid2_e($r['title'])?>" maxlength="120"></div>
      <div><label class="el" for="due"><?=$isPrice ? 'Prices due by' : 'Prices due by'?></label><input type="date" id="due" name="due" value="<?=bid2_e($r['due'])?>" required></div>
      <div><label class="el" for="area">Town subs see (never the address)</label><input type="text" id="area" name="area" value="<?=bid2_e($r['area'])?>" maxlength="60"></div>
      <div><label class="el" for="trade_es">Trade in Spanish</label><input type="text" id="trade_es" name="trade_es" value="<?=bid2_e($r['trade_es'] ?? '')?>" maxlength="60" placeholder="<?=bid2_e(bid2_trade_es(array_diff_key($r, ['trade_es' => 1])))?>"></div>
    </div>
  </section>

  <section class="esec" id="plain"><h3>Plain words</h3>
    <p class="hint">This is what subs read first. Short bullet points, everyday words, one idea per line. Start a group with "## " (for example "## On site"). Every other line is a bullet. Write it for a 15 year old.</p>
    <div class="g2">
      <div><label class="el" for="plain_en">English</label>
        <textarea id="plain_en" name="plain_en" rows="12" placeholder="<?=bid2_e($fromScope !== '' ? $fromScope : "## The job\n- Add about 586 sq ft to the end of the driveway.")?>"><?=bid2_e($plainEn)?></textarea>
        <?php if ($plainEn === '' && $fromScope !== ''){ ?><button type="button" class="linkbtn" onclick="var t=document.getElementById('plain_en');t.value=t.placeholder;t.focus()">Start from the scope</button><?php } ?>
        <div class="hint">Reads at grade <?=max(1, (int)round($grade))?><?=$grade > 6 ? '. Aim for 6 or lower: shorter sentences, everyday words.' : '. Good.'?></div></div>
      <div><label class="el" for="plain_es">Español</label>
        <textarea id="plain_es" name="plain_es" rows="12" placeholder="## El trabajo&#10;- Agregar unos 586 pies cuadrados al final de la entrada."><?=bid2_e($plainEs)?></textarea>
        <div class="hint">Subs who pick Español see this. Empty means they see the English.</div></div>
    </div>
    <div class="g2">
      <div><label class="el" for="jl_en">The job in one line, for the email</label><input type="text" id="jl_en" name="job_line_en" value="<?=bid2_e($r['job_line']['en'] ?? '')?>" maxlength="140" placeholder="<?=bid2_e(bid2_job_line(array_diff_key($r, ['job_line' => 1]), 'en'))?>"></div>
      <div><label class="el" for="jl_es">En una línea, en español</label><input type="text" id="jl_es" name="job_line_es" value="<?=bid2_e($r['job_line']['es'] ?? '')?>" maxlength="140" placeholder="Agregar unos 586 pies cuadrados a la entrada"></div>
    </div>
    <details class="mt8"><summary class="el" style="cursor:pointer">The long scope, your words<?=$plainEn !== '' ? ' (subs see the plain words instead)' : ''?></summary>
      <textarea id="scope" name="scope" rows="7" maxlength="1500"><?=bid2_e($r['scope'])?></textarea></details>
  </section>

  <?php if (!$isPrice){ ?>
  <section class="esec" id="visit"><h3>Visit times</h3><input type="hidden" name="slots_form" value="1">
    <p class="hint">Set times you can meet subs on site. A sub taps one, it disappears for the others, and you get an email to text them the address.</p>
    <?php foreach ($slots as $s){ $who = $whoBooked($s); ?>
      <label class="ck mt8"><?php if ($who !== ''){ ?><input type="checkbox" checked disabled><input type="hidden" name="slot_keep[]" value="<?=bid2_e($s['id'])?>"><?php } else { ?><input type="checkbox" name="slot_keep[]" value="<?=bid2_e($s['id'])?>" checked><?php } ?>
        <span><b><?=bid2_e(bid2_slot_label($s))?></b><?=$who !== '' ? ' &middot; booked by ' . bid2_e($who) : ((int)$s['ts'] < time() ? ' &middot; <span class="bad-t">in the past</span>' : ' &middot; free')?><?=$who === '' ? ' <span class="hint">(untick to remove)</span>' : ''?></span></label>
    <?php } ?>
    <div id="newslots">
      <?php for ($k = 0; $k < 3; $k++){ ?><div class="slotrow"><input type="date" name="slot_date[]" aria-label="Date"><input type="time" name="slot_time[]" value="09:00" step="900" aria-label="Time"><span></span></div><?php } ?>
    </div>
    <button type="button" class="btn sm" onclick="var w=document.getElementById('newslots'),c=w.lastElementChild.cloneNode(true);c.querySelector('input[type=date]').value='';w.appendChild(c)">+ Another time</button>
    <label class="el" for="walk">Visit note (optional, shown only when there are no times)</label>
    <input type="text" id="walk" name="walk" value="<?=bid2_e($r['walk'])?>" maxlength="120" placeholder="e.g. Call me to see it">
  </section>
  <?php } else { ?><input type="hidden" name="walk" value="<?=bid2_e($r['walk'])?>"><?php } ?>

  <section class="esec" id="items"><h3><?=$isPrice ? 'Items' : 'Items, for subs who price each one'?></h3>
    <p class="hint">Plain words here too. Leave the amount empty on a "per unit" item and subs measure it themselves. Lines keep their identity when you rename or move them, so prices already in stay on the right line.</p>
    <div class="twrap"><table class="itab" id="scope-t">
      <tr><th style="width:34%">Item</th><th style="width:26%">Spanish</th><th>Amount</th><th>Unit</th><th>Price as</th><th>Extra</th><th></th></tr>
      <?php foreach ($r['lines'] as $n => $ln){ ?>
      <tr><td><textarea name="lines[<?=$n?>][text]" maxlength="200" rows="2" aria-label="Item"><?=bid2_e($ln['text'])?></textarea><input type="hidden" name="lines[<?=$n?>][id]" value="<?=bid2_e($ln['id'])?>"><input type="hidden" name="lines[<?=$n?>][required]" value="<?=$ln['required'] ? '1' : ''?>"></td>
        <td><textarea name="lines[<?=$n?>][text_es]" maxlength="240" rows="2" aria-label="Spanish"><?=bid2_e($ln['text_es'] ?? '')?></textarea></td>
        <td><input type="text" class="num" name="lines[<?=$n?>][qty]" value="<?=bid2_e($ln['qty'])?>" maxlength="20" aria-label="Amount"></td>
        <td><input type="text" class="num" name="lines[<?=$n?>][unit]" value="<?=bid2_e($ln['unit'])?>" maxlength="12" aria-label="Unit"></td>
        <td><select name="lines[<?=$n?>][price_as]" aria-label="Price as"><?php foreach (BID_PRICE_AS as $k => $v){ ?><option value="<?=$k?>"<?=$ln['price_as'] === $k ? ' selected' : ''?>><?=$v?></option><?php } ?></select></td>
        <td style="text-align:center"><input type="checkbox" name="lines[<?=$n?>][optional]" value="1" <?=$ln['optional'] ? 'checked' : ''?> aria-label="Extra, kept apart" style="width:18px;height:18px;min-height:0"></td>
        <td style="white-space:nowrap"><button type="button" class="rm" title="Move up" onclick="mvLine(this,-1)">&uarr;</button> <button type="button" class="rm" title="Move down" onclick="mvLine(this,1)">&darr;</button> <button type="button" class="rm" title="Remove" onclick="this.closest('tr').remove()">&times;</button></td></tr>
      <?php } ?>
    </table></div>
    <button type="button" class="btn sm mt8" onclick="addLine()">+ Add an item</button>
  </section>

  <section class="esec" id="files"><h3>Drawings and photos</h3>
    <?php if (!$files){ ?><p class="hint">No shareable files on this job yet. Upload them on the job first.</p><?php } ?>
    <div class="plans"><?php foreach ($files as $i => $f){
      $flag = false; foreach ($priv as $w) if (stripos($f['label'], (string)$w) !== false) $flag = true;
      $on = in_array($i, $onIdx, true);
    ?><label><input type="checkbox" name="files[]" value="<?=$i?>" <?=$on ? 'checked' : ''?><?=$flag && !$on ? ' disabled' : ''?>><span><b><?=bid2_e($f['label'])?></b> <span class="hint">in <?=bid2_e($f['secname'])?><?=$f['size'] ? ' &middot; ' . bid2_e(human_size($f['size'])) : ''?></span><?php if ($flag){ ?> <span class="bad-t">has the client's name or address. Rename it on the job first.</span><?php } ?></span></label><?php } ?>
    </div>
  </section>

  <?php if (!$isPrice){ ?>
  <section class="esec" id="pricing"><h3>How subs give their price</h3>
    <?php foreach (BID2_PRICING as $k => $lab){ ?><label class="ck mt8"><input type="radio" name="pricing" value="<?=$k?>" <?=$pm === $k ? 'checked' : ''?>><span><b><?=bid2_e($lab)?></b> <span class="hint"><?=$k === 'either' ? 'Opens on one price. Anyone can switch to item by item.' : ($k === 'one' ? 'One number for the whole job. No item list.' : 'Every item gets a price.')?></span></span></label><?php } ?>
  </section>
  <?php } ?>

  <section class="esec" id="people"><h3>People</h3>
    <?php if (!$r['recipients']){ ?><p class="hint">Nobody yet.</p><?php } ?>
    <div class="pick">
    <?php foreach ($r['recipients'] as $i => $rc){ $s = bid2_rc_state($r, $rc); $P = load_partner((string)$rc['partner']); $lg = bid2_partner_lang($P); ?>
      <label><?php if ($s === 'bid'){ ?><input type="checkbox" disabled title="Price in, cannot be taken off"><?php } else { ?><input type="checkbox" name="remove[]" value="<?=$i?>" aria-label="Take <?=bid2_e($rc['name'])?> off"><?php } ?>
        <span><b><?=bid2_e($rc['name'])?></b> <?=b2_state_chip($r, $rc)?> <span class="hint"><?=bid2_e($rc['email'])?><?=$s === 'bid' ? ' &middot; price in, stays on' : ' &middot; tick to take off'?></span>
          <select name="langs[<?=$i?>]" aria-label="Language for <?=bid2_e($rc['name'])?>" style="width:auto;min-height:32px;padding:3px 8px;font-size:13px;margin-left:6px"><option value="en"<?=$lg === 'en' ? ' selected' : ''?>>English</option><option value="es"<?=$lg === 'es' ? ' selected' : ''?>>Español</option></select></span></label>
    <?php } ?>
    </div>
    <h3 class="mt8" style="font-size:19px"><?=$st === 'open' ? 'Send it to more people' : 'Add more people'?></h3>
    <p class="hint"><?=$st === 'open' ? 'Ticked people are emailed their link when you save.' : 'Ticked people are added when you save. Nothing is sent.'?></p>
    <?php if (!$matches && !$others){ ?><p class="hint">Everyone who could take this already has it.</p><?php } ?>
    <div class="pick">
    <?php foreach ($matches as $m){ $P = $m['partner']; $hasEmail = filter_var($P['contact']['email'] ?? '', FILTER_VALIDATE_EMAIL); if (!empty($m['blocked'])){ ?>
      <label style="opacity:.55;cursor:not-allowed" title="<?=bid2_e($m['why'])?>"><input type="checkbox" disabled><span><b><?=bid2_e(bid_partner_label($P))?></b> <span class="hint">Unapproved, cannot be invited</span><div class="why"><?=bid2_e(partner_unapproved_reason_label($P))?></div></span></label>
    <?php continue; } ?>
      <label><input type="checkbox" name="add[]" value="<?=bid2_e($P['id'])?>" <?=$hasEmail ? '' : 'disabled'?>><span><b><?=bid2_e(bid_partner_label($P))?></b> <span class="hint"><?=bid2_e($P['contact']['name'] ?? '')?></span><div class="why"><?=bid2_e($m['why'])?><?=$hasEmail ? '' : ', no email on file'?></div></span></label>
    <?php } ?>
    </div>
    <?php if ($others){ $nO = array_sum(array_map('count', $others)); ?>
    <details class="mt8"><summary class="btn sm">Everyone else in the directory (<?=$nO?>)</summary>
      <input type="text" placeholder="Type to find a name or category" class="mt8" oninput="pfilter(this.value)" aria-label="Find" data-ps-url="psearch.php?set=partners" data-ps-list="#pothers">
      <div class="pick" id="pothers"><?php foreach ($others as $g => $list){ usort($list, fn($a, $b) => strcasecmp(bid_partner_label($a), bid_partner_label($b))); ?>
        <div class="pgrp" data-g="<?=bid2_e(strtolower($g))?>" data-ps-group><div class="k grpk"><?=bid2_e($g)?> (<?=count($list)?>)</div>
        <?php foreach ($list as $P){ $hasEmail = filter_var($P['contact']['email'] ?? '', FILTER_VALIDATE_EMAIL); $sg = $P['stage'] ?? 'applied'; ?>
          <label class="prow" data-ps-key="<?=bid2_e($P['id'])?>" data-n="<?=bid2_e(strtolower(bid_partner_label($P) . ' ' . ($P['contact']['name'] ?? '') . ' ' . (function_exists('tl_words') ? tl_words($P['trades'] ?? []) : implode(' ', (array)($P['trades'] ?? [])))))?>"><input type="checkbox" name="add[]" value="<?=bid2_e($P['id'])?>" <?=$hasEmail ? '' : 'disabled'?>><span><b><?=bid2_e(bid_partner_label($P))?></b> <span class="why"><?=bid2_e(implode(', ', array_slice((function_exists('tl_show_all') ? tl_show_all($P['trades'] ?? []) : (array)($P['trades'] ?? [])), 0, 3)) ?: 'no trades listed')?><?=in_array($sg, ['approved', 'active'], true) ? '' : ', ' . bid2_e(function_exists('partner_stage_label') ? partner_stage_label($sg) : $sg)?><?=$hasEmail ? '' : ', no email on file'?></span></span></label>
        <?php } ?></div>
      <?php } ?></div>
    </details>
    <?php } ?>
  </section>

  <div class="savebar">
    <button class="btn dark">Save</button>
    <button class="btn" onclick="document.getElementById('stayf').value='1'">Save and keep editing</button>
    <?php if ($st === 'open'){ ?><label class="ck"><input type="checkbox" name="notify" value="1"> Tell everyone still in (fresh links)</label><?php } ?>
    <a class="btn ghost" href="<?=$self?>?id=<?=$idu?>">Cancel</a>
  </div>
  </form>

  <script src="psearch.js?v=ps1" defer></script>
  <script>
  (function(){
    var f = document.getElementById('editform');
    f.addEventListener('keydown', function(e){ if (e.key === 'Enter' && e.target.tagName === 'INPUT') e.preventDefault(); });
  })();
  function mvLine(btn, d){ var tr = btn.closest('tr'), sib = d < 0 ? tr.previousElementSibling : tr.nextElementSibling; if (!sib || !sib.querySelector('textarea')) return; if (d < 0) sib.before(tr); else sib.after(tr); }
  var lineN = 1000;   // never reuse a row number, so two new items can never overwrite each other
  function addLine(){
    var t = document.getElementById('scope-t'), n = lineN++, tr = document.createElement('tr');
    tr.innerHTML = '<td><textarea name="lines[' + n + '][text]" maxlength="200" rows="2" aria-label="Item"></textarea><input type="hidden" name="lines[' + n + '][required]" value="1"></td>'
      + '<td><textarea name="lines[' + n + '][text_es]" maxlength="240" rows="2" aria-label="Spanish"></textarea></td>'
      + '<td><input type="text" class="num" name="lines[' + n + '][qty]" maxlength="20" aria-label="Amount"></td>'
      + '<td><input type="text" class="num" name="lines[' + n + '][unit]" value="ea" maxlength="12" aria-label="Unit"></td>'
      + '<td><select name="lines[' + n + '][price_as]" aria-label="Price as"><option value="lump">One price</option><option value="unit">Price per unit</option><option value="yesno">Yes / no</option></select></td>'
      + '<td style="text-align:center"><input type="checkbox" name="lines[' + n + '][optional]" value="1" aria-label="Extra" style="width:18px;height:18px;min-height:0"></td>'
      + '<td style="white-space:nowrap"><button type="button" class="rm" onclick="mvLine(this,-1)">&uarr;</button> <button type="button" class="rm" onclick="mvLine(this,1)">&darr;</button> <button type="button" class="rm" onclick="this.closest(\'tr\').remove()">&times;</button></td>';
    t.appendChild(tr); tr.querySelector('textarea').focus();
  }
  function pfilter(q){ q = q.toLowerCase().trim(); document.querySelectorAll('.prow').forEach(function(r){ var g = r.closest('.pgrp'); r.style.display = (!q || r.getAttribute('data-n').indexOf(q) >= 0 || (g && g.getAttribute('data-g').indexOf(q) >= 0)) ? '' : 'none'; }); document.querySelectorAll('.pgrp').forEach(function(g){ g.style.display = [].some.call(g.querySelectorAll('.prow'), function(r){ return r.style.display !== 'none'; }) ? '' : 'none'; }); }
  </script>
