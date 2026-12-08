<?php
// bid_job_ui.php - the "Subs & bids" tab inside a job (pack v1.3). Self-contained so admin.php
// only needs a one-line require and a one-line nav entry. Shows who is on the job at what price
// (from $job['costs'], written by awards), every bid request for this job, and the button to
// bid the next trade out.
require_once __DIR__ . '/bid_lib.php';

function bid_job_tab_count($job){
  $n = count($job['costs'] ?? []);
  foreach (bids_index() as $id){ $r = load_bid($id); if ($r && ($r['job'] ?? '') === ($job['slug'] ?? '') && ($r['status'] ?? '') === 'open') $n++; }
  return $n;
}

function bid_job_tab_render($job, $csrf){
  $reqs = [];
  foreach (bids_all() as $r) if (($r['job'] ?? '') === ($job['slug'] ?? '')) $reqs[] = $r;
  $costs = $job['costs'] ?? [];
  $total = 0.0; foreach ($costs as $c) $total += (float)($c['amount'] ?? 0);
  $canSend = user_can('bid_send');
?>
<style>
.subs table{width:100%;border-collapse:collapse;font-size:14px;background:#fff;border:1px solid var(--line);border-radius:12px;overflow:hidden}
.subs th{text-align:left;font-size:11px;letter-spacing:.06em;text-transform:uppercase;color:var(--muted);padding:8px 10px;background:var(--sand)}
.subs td{padding:9px 10px;border-top:1px solid #f0ece2;vertical-align:top}
.subs .amt{font-family:'Cormorant Garamond',serif;font-size:19px;font-weight:600;color:var(--forest);white-space:nowrap}
.subs .pill{display:inline-block;border-radius:999px;font-size:11px;padding:2px 8px;background:var(--sand);color:var(--muted);margin-left:6px}
.subs .pill.red{background:#f8ecea;color:#7c2d21}.subs .pill.gold{background:#f3e3c3;color:#7a5a25}.subs .pill.green{background:#e6efe6;color:#2c6437}
.subs .req{display:block;text-decoration:none;color:var(--ink);background:#fff;border:1px solid var(--line);border-radius:12px;padding:12px 14px;margin:0 0 10px}
.subs .req:hover{border-color:var(--forest)}
.subs .req b{color:var(--forest)}
</style>
<div class="subs">
  <div style="display:flex;justify-content:space-between;align-items:flex-end;gap:12px;flex-wrap:wrap;margin:0 0 12px">
    <div><h2 style="margin:0">Subs &amp; bids</h2><div style="color:var(--muted);font-size:14px">Who is pricing or doing the trade work on this job, and at what price.</div></div>
    <?php if ($canSend){ ?><a class="btn" href="bids.php?view=new&job=<?=rawurlencode($job['slug'])?>" style="background:var(--forest);color:var(--ivory)">Bid a trade out</a><?php } ?>
  </div>

  <h3>On the job</h3>
  <?php if (!$costs){ ?><p style="color:var(--muted);margin:0 0 14px">Nobody awarded yet. When you award a bid, the partner and price land here.</p><?php } else { ?>
  <table style="margin:0 0 14px">
    <tr><th>Trade</th><th>Partner</th><th>Price</th><th>Start</th><th>Awarded</th></tr>
    <?php foreach ($costs as $c){ $P = !empty($c['partner']) ? load_partner($c['partner']) : null; $coiWarn = ''; if ($P){ [$d, $t, $w] = partner_docs_status($P); if ($w) $coiWarn = implode(', ', $w); } ?>
    <tr><td><?=esc($c['trade'] ?? '')?></td>
      <td><?php if ($P){ ?><a href="partners.php?id=<?=esc($P['id'])?>" style="color:var(--forest);font-weight:600;text-decoration:none"><?=esc($c['partner_name'] ?? '')?></a><?php } else echo esc($c['partner_name'] ?? ''); ?><?php if ($coiWarn){ ?><span class="pill red" title="<?=esc($coiWarn)?>">paperwork</span><?php } ?></td>
      <td class="amt"><?=bid_fmt0($c['amount'] ?? null)?></td>
      <td><?=esc($c['start'] ?? '')?></td>
      <td><?=esc($c['date'] ?? '')?><?php if (!empty($c['request'])){ ?> <a href="bids.php?id=<?=esc($c['request'])?>" style="color:var(--muted);font-size:12.5px">compare</a><?php } ?></td></tr>
    <?php } ?>
    <tr><td colspan="2" style="text-align:right;color:var(--muted)">Sub costs so far</td><td class="amt"><?=bid_fmt0($total)?></td><td colspan="2"></td></tr>
  </table>
  <?php } ?>

  <h3>Bid requests for this job</h3>
  <?php if (!$reqs){ ?><p style="color:var(--muted)">None yet.</p><?php } ?>
  <?php foreach ($reqs as $r){ $c = bid_counts($r); ?>
  <a class="req" href="bids.php?id=<?=esc($r['id'])?>"><b><?=esc($r['title'])?></b>
    <?php if ($r['status'] === 'awarded'){ ?><span class="pill green">Awarded: <?=esc($r['recipients'][$r['awarded_to']]['name'] ?? '')?>, <?=bid_fmt0($r['awarded_amount'])?></span>
    <?php } elseif ($r['status'] === 'draft'){ ?><span class="pill">Draft</span>
    <?php } elseif ($r['status'] === 'closed'){ ?><span class="pill">Closed</span>
    <?php } else { ?><span class="pill gold"><?=$c['replied']?> of <?=$c['total']?> replied</span><?php } ?>
    <div style="color:var(--muted);font-size:13px;margin-top:3px"><?=esc($r['trade'])?> &middot; due <?=esc(bid_due_label($r))?><?=$c['bid'] ? ' &middot; ' . $c['bid'] . ' bid' . ($c['bid'] === 1 ? '' : 's') . ' in' : ''?></div></a>
  <?php } ?>
</div>
<?php }
