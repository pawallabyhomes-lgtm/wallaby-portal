<?php
// trades_ui.php - the Trades tab inside a job (replaces the v1.3 "Subs & bids" tab body) plus the pieces trades.php
// reuses: the four-segment bar, the needs-you cards, the calendar strip. Owner and Staff (cap bid_send).
require_once __DIR__ . '/trades_lib.php';
if (!function_exists('load_partner') && is_file(__DIR__ . '/partner_lib.php')) require_once __DIR__ . '/partner_lib.php';
if (!function_exists('bids_all') && is_file(__DIR__ . '/bid_lib.php')) require_once __DIR__ . '/bid_lib.php';

function trades_tab_count($job){ return count(trades_needs_you($job)); }

function trades_css(){ static $done = false; if ($done) return ''; $done = true; return '<style>
.tr{--tr-green:#2c6437;--tr-pale:#e4eee6;--tr-bronze:#b08850;--tr-tan:#f3eadb;--tr-tand:#7a5a2a;--tr-redp:#f4e3e0;font-size:14px;color:var(--ink)}
.tr h2{font-family:"Cormorant Garamond",serif;font-size:28px;color:var(--forest);margin:0;font-weight:600}
.tr .sub{color:var(--muted);font-size:14px;margin:2px 0 0}
.tr .top{display:flex;justify-content:space-between;align-items:flex-end;gap:12px;flex-wrap:wrap;margin:0 0 14px}
.tr .lbl{font-size:12px;letter-spacing:.08em;text-transform:uppercase;font-weight:500;color:var(--muted);margin:14px 0 8px}
.tr .lbl.b{color:var(--tr-tand)}
.tr .need{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:10px}
.tr .nc{background:var(--paper);border:1px solid var(--line);border-left:3px solid var(--tr-bronze);border-radius:12px;padding:10px 14px;display:flex;align-items:center;gap:10px}
.tr .nc .t{flex:1;min-width:0}.tr .nc .t b{display:block;font-weight:500}.tr .nc .t small{color:var(--muted);font-size:14px}
.tr .btn,.tr button.btn{display:inline-flex;align-items:center;justify-content:center;height:40px;padding:0 14px;border-radius:12px;font:inherit;font-size:14px;font-weight:500;text-decoration:none;cursor:pointer;background:var(--tr-green)!important;color:#fff!important;border:0;white-space:nowrap}
.tr .btn.ghost{background:#fff!important;color:var(--tr-green)!important;border:1px solid var(--tr-green)}
.tr .btn.plain{background:#fff!important;color:var(--ink)!important;border:1px solid var(--line)}
.tr .btn.big{height:48px;font-size:16px;padding:0 22px}
.tr .rows{background:var(--paper);border:1px solid var(--line);border-radius:12px;overflow:hidden}
.tr .row{display:grid;grid-template-columns:220px 1fr 90px 120px 150px;gap:14px;padding:12px 16px;border-top:1px solid var(--line);align-items:center;text-decoration:none;color:var(--ink)}
.tr .row:first-child{border-top:0}.tr .row.h{font-size:12px;letter-spacing:.06em;text-transform:uppercase;font-weight:500;color:var(--muted);padding:9px 16px;background:#fff}
.tr .row:hover:not(.h){background:#fff}
.tr .row .n b{display:block;font-weight:500}.tr .row .n small{color:var(--muted)}
.tr .bar{display:grid;grid-template-columns:repeat(4,1fr);gap:4px;height:8px}.tr .bar span{border-radius:6px;background:var(--sand)}
.tr .bar span.d{background:var(--tr-green)}.tr .bar span.c{background:var(--tr-bronze)}.tr .bar span.c.faint{opacity:.5}
.tr .bar4{display:grid;grid-template-columns:repeat(4,1fr);gap:4px;font-size:12px;color:var(--muted);margin-top:4px}
.tr .sent{margin-top:6px;color:var(--tr-tand)}.tr .sent.sub{color:var(--muted)}.tr .sent.ok{color:var(--tr-green)}
.tr .chip{display:inline-block;font-size:12px;letter-spacing:.04em;text-transform:uppercase;font-weight:500;padding:3px 8px;border-radius:6px;background:var(--sand);color:var(--muted);white-space:nowrap}
.tr .chip.g{background:var(--tr-pale);color:var(--tr-green)}.tr .chip.r{background:var(--tr-redp);color:var(--red)}.tr .chip.b{background:var(--tr-tan);color:var(--tr-tand)}
.tr .foot{display:flex;justify-content:space-between;align-items:center;gap:18px;padding:11px 16px;background:var(--sand);font-size:14px;flex-wrap:wrap}
.tr .foot .pb{flex:1;max-width:260px;min-width:120px;height:8px;border-radius:6px;background:var(--paper);overflow:hidden}.tr .foot .pb i{display:block;height:100%;background:var(--tr-green)}
.tr .cal{background:var(--paper);border:1px solid var(--line);border-radius:12px;padding:12px 16px;margin-top:14px}
.tr .cal .leg{display:flex;gap:14px;flex-wrap:wrap;color:var(--muted);font-size:13px}.tr .cal .leg i{display:inline-block;width:16px;height:8px;border-radius:3px;vertical-align:middle;margin-right:5px}
.tr .cg{display:grid;grid-template-columns:130px 1fr;gap:8px 12px;align-items:center;margin-top:8px;position:relative}
.tr .cg .ax{display:grid;color:var(--muted);font-size:11px;letter-spacing:.04em;text-transform:uppercase;font-weight:500}
.tr .cg .lane{position:relative;height:20px;background:#f6f2ea;border-radius:6px}.tr .cg .lane i{position:absolute;top:3px;bottom:3px;border-radius:6px;background:var(--tr-bronze)}
.tr .cg .lane i.g{background:var(--tr-green)}.tr .cg .lane i.p{background:transparent;border:2px dashed var(--tr-bronze);box-sizing:border-box}
.tr .cg .lane em{position:absolute;top:-2px;bottom:-2px;width:2px;background:var(--red);opacity:.45}
.tr .warn{margin-top:10px;padding:9px 12px;border-radius:12px;background:#fbf2e3;color:var(--tr-tand);font-size:14px}
.tr .card{background:var(--paper);border:1px solid var(--line);border-radius:12px;padding:16px 18px}
.tr .cols{display:grid;grid-template-columns:1.25fr 1fr 1fr;gap:14px;margin-top:14px}
.tr .stages{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;background:var(--paper);border:1px solid var(--line);border-radius:12px;padding:14px 16px;margin-top:14px}
.tr .stages .sb{height:8px;border-radius:6px;background:var(--sand)}.tr .stages .sb.d{background:var(--tr-green)}.tr .stages .sb.c{background:var(--tr-bronze)}
.tr .stages b{display:block;font-weight:500;margin:8px 0 4px}.tr .stages .cur b{color:var(--tr-tand)}.tr .stages small{color:var(--muted);font-size:14px;line-height:1.4}
.tr .steps{font-size:14px;display:flex;flex-direction:column;gap:3px}.tr .steps span{display:flex;align-items:center;gap:6px;color:var(--muted)}.tr .steps span.on{color:var(--tr-tand);font-weight:500}.tr .steps span.ok{color:var(--ink)}
.tr .steps i{width:14px;height:14px;border-radius:50%;border:1px solid var(--line);box-sizing:border-box;flex-shrink:0}.tr .steps span.on i{border:2px solid var(--tr-bronze)}.tr .steps span.ok i{background:var(--tr-green);border-color:var(--tr-green)}
.tr .kv{display:flex;justify-content:space-between;gap:10px;font-size:14px;padding:4px 0}.tr .kv.t{border-top:1px solid var(--line);padding-top:8px;color:var(--muted)}
.tr ul.sc{margin:0;padding:0 0 0 18px;line-height:1.5}
.tr .act{list-style:none;margin:0;padding:0}.tr .act li{display:flex;gap:10px}.tr .act li em{display:block;width:2px;background:var(--line);margin:0 auto;flex:1}.tr .act li .dot{width:10px;height:10px;border-radius:50%;background:var(--tr-green);margin-top:5px;flex-shrink:0}.tr .act li .dot.b{background:var(--tr-bronze)}.tr .act li .w{padding-bottom:12px}.tr .act li .w b{display:block;font-weight:500}.tr .act li .w small{color:var(--muted)}
.tr form.inl{display:inline}
.tr label{text-transform:none;letter-spacing:0;font-size:14px;color:var(--ink);margin:0}.tr label.fl{text-transform:uppercase;letter-spacing:.06em;font-size:12px;color:var(--muted)}
.tr input[type=text],.tr input[type=date],.tr input[type=number],.tr textarea,.tr select{width:100%;border:1px solid var(--line);border-radius:6px;padding:8px 10px;font:inherit;font-size:14px;background:#fff;min-height:40px;box-sizing:border-box}
.tr textarea{min-height:64px;resize:vertical}
.tr .fl{font-size:12px;letter-spacing:.06em;text-transform:uppercase;font-weight:500;color:var(--muted);margin:8px 0 4px;display:block}
.tr .scl{background:var(--paper);border:1px solid var(--line);border-radius:12px;padding:12px 14px;display:grid;grid-template-columns:36px 1fr 120px 44px;gap:12px;align-items:start;margin-bottom:8px}
.tr .xa-doc{background:#fffdf8;border:1px solid var(--line);border-radius:12px;padding:18px 22px 16px;box-shadow:0 1px 0 rgba(0,0,0,.02)}
.tr .xa-lead{font-size:15px;margin:0 0 10px;line-height:1.5}
.tr .xa-list{list-style:none;margin:0;padding:0}
.tr .xa-li{border-bottom:1px solid #efe7d8}.tr .xa-li:last-child{border-bottom:0}
.tr .ed.xa-wide{grid-template-columns:210px minmax(0,1fr) 250px}.tr .ed.xa-wide>div{min-width:0}
@media(max-width:1280px){.tr .ed.xa-wide{grid-template-columns:200px minmax(0,1fr)}.tr .ed.xa-wide>div:nth-child(3){grid-column:2}}
@media(max-width:860px){.tr .ed.xa-wide{grid-template-columns:1fr}.tr .ed.xa-wide>div:nth-child(3){grid-column:auto}}
.tr .xa-face{display:grid;grid-template-columns:34px minmax(0,1fr) auto;gap:10px;align-items:start;padding:10px 4px;line-height:1.5;font-size:15px;cursor:pointer;list-style:none}
.tr div.xa-face{cursor:default}.tr .xa-face::-webkit-details-marker{display:none}.tr .xa-face:hover{background:#faf5ea}
.tr .xa-c{font-weight:600;color:var(--tr-tand);font-size:14px;padding-top:1px}
.tr .xa-b{min-width:0}.tr .xa-t{white-space:pre-line}
.tr .xa-sub{margin:4px 0 0;padding-left:20px;color:var(--ink);font-size:14px}.tr .xa-sub:empty{display:none}.tr .xa-sub li{margin:1px 0;list-style:disc}
.tr .xa-x{display:block;color:var(--tr-tand);font-size:13px;margin-top:3px}.tr .xa-x[hidden]{display:none}
.tr .xa-tag{display:inline-block;font-size:12px;color:var(--muted);background:var(--sand);border-radius:6px;padding:1px 8px;margin-top:4px}
.tr .xa-flag{display:block;font-size:12.5px;color:#8a4b14;background:#fbf0de;border-radius:6px;padding:4px 8px;margin-top:5px}
.tr .xa-p{white-space:nowrap;font-weight:500;padding-top:1px;text-align:right;min-width:64px;display:flex;flex-direction:column;align-items:flex-end;gap:4px}
.tr .xa-pen{font-size:12px;font-weight:400;color:var(--tr-green);border:1px solid var(--line);border-radius:6px;padding:0 8px;opacity:.6}
.tr .xa-face:hover .xa-pen{opacity:1}.tr details[open]>.xa-face .xa-pen{visibility:hidden}
.tr .xa-li.out .xa-t,.tr .xa-li.out .xa-sub,.tr .xa-li.out .xa-amt{color:var(--muted);text-decoration:line-through}
.tr .xa-ed{background:#f6f2ea;border-radius:10px;padding:4px 14px 12px;margin:0 0 12px 44px}
.tr .xa-ed .fl{margin-top:10px}.tr .xa-grow{min-height:44px;resize:none;overflow:hidden;line-height:1.45}
.tr .xa-row{display:grid;grid-template-columns:1fr 170px;gap:12px}
.tr .xa-row2{display:flex;justify-content:space-between;align-items:center;gap:10px;margin-top:10px;flex-wrap:wrap}.tr .xa-row2 input{width:18px;height:18px;vertical-align:-4px;margin-right:6px}
.tr .xa-add{margin:12px 0 2px;background:none;border:1px dashed var(--tr-green);color:var(--tr-green);border-radius:10px;padding:10px 16px;font:inherit;font-weight:500;cursor:pointer;width:100%}
.tr .xa-add:hover{background:var(--tr-pale)}
.tr .xa-not{margin-top:12px;padding-top:10px;border-top:1px solid #efe7d8;font-size:14px}
.tr .xa-bar{position:sticky;bottom:10px;z-index:5;margin-top:12px;background:var(--tr-tan);border:1px solid #e3d5bb;border-radius:12px;padding:10px 14px;display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;box-shadow:0 6px 18px rgba(40,30,10,.12)}
.tr .xa-dirty{color:#8a4b14}.tr .xa-rl summary{cursor:pointer;color:var(--muted);font-size:14px}
@media(max-width:700px){.tr .xa-doc{padding:12px}.tr .xa-face{grid-template-columns:30px minmax(0,1fr) auto}.tr .ed.xa-wide{grid-template-columns:1fr}.tr .ed.xa-wide>div:nth-child(3){grid-column:auto}.tr .xa-ed{margin-left:0}.tr .xa-row{grid-template-columns:1fr}}
.tr .scl.alt{background:#f6f2ea;border-style:dashed}.tr .scl .code{width:28px;height:28px;border-radius:6px;background:var(--sand);display:flex;align-items:center;justify-content:center;font-weight:500;color:var(--muted);margin-top:2px}
.tr .flag{color:var(--tr-tand);font-size:13px;margin-top:4px}
.tr .seclist a{display:flex;justify-content:space-between;padding:8px 10px;border-radius:12px;font-size:14px;color:var(--ink);text-decoration:none}.tr .seclist a.on{background:var(--sand);font-weight:500}.tr .seclist a small{color:var(--muted)}
.tr .ed{display:grid;grid-template-columns:260px 1fr 320px;gap:14px;margin-top:14px}
.tr .checks .ck{display:flex;align-items:center;gap:12px;padding:10px 12px;border:1px solid var(--line);border-radius:12px;background:#fff;margin-bottom:8px}.tr .checks .ck i{width:26px;height:26px;border-radius:50%;background:var(--tr-pale);display:flex;align-items:center;justify-content:center;flex-shrink:0;color:var(--tr-green);font-weight:700}.tr .checks .ck.no i{background:var(--tr-redp);color:var(--red)}
.tr .sigpad{border:1px dashed var(--tr-bronze);border-radius:6px;background:#fff;height:120px;touch-action:none}
.tr .mono{font-family:ui-monospace,Menlo,monospace;font-size:12px;word-break:break-all;color:var(--muted)}
@media(max-width:860px){.tr .row{grid-template-columns:1fr;gap:6px}.tr .row.h{display:none}.tr .row .n small::after{content:""}.tr .cols,.tr .ed{grid-template-columns:1fr}.tr .stages{grid-template-columns:1fr 1fr}.tr .cg{grid-template-columns:90px 1fr}}
</style>'; }

function trades_bar_html($big, $done = false, $faint = false){
  $h = '<div class="bar">';
  for ($i = 1; $i <= 4; $i++){ $cls = $i < $big || $done ? 'd' : ($i === $big ? 'c' . ($faint ? ' faint' : '') : ''); $h .= '<span class="' . $cls . '"></span>'; }
  return $h . '</div>';
}
function trades_docs_chip($docs){
  if ($docs === null) return '<span style="color:var(--muted)">after award</span>';
  if (!empty($docs['unapproved'])) return '<span class="chip r">Unapproved</span>';   // TR1.3: v1.7
  if ($docs['ok']) return '<span class="chip g">All in</span>';
  $m = $docs['missing'][0] ?? 'Paperwork'; $m = str_replace([' certificate', ' or TN exemption'], '', $m);
  return '<span class="chip r">' . tr_h($m) . ' missing' . (count($docs['missing']) > 1 ? ' +' . (count($docs['missing']) - 1) : '') . '</span>';
}
function trades_needs_html($job, $cards){
  if (!$cards) return '';
  $h = '<div class="lbl b">Needs you &middot; ' . count($cards) . '</div><div class="need">';
  foreach ($cards as $c) $h .= '<div class="nc"><div class="t"><b>' . tr_h($c['text']) . '</b><small>' . tr_h($c['sub']) . '</small></div><a class="btn' . ($c['primary'] ? '' : ' ghost') . '" href="' . tr_h($c['href']) . '">' . tr_h($c['btn']) . '</a></div>';
  return $h . '</div>';
}
function trades_calendar_html($job, $rows){
  $dated = array_values(array_filter($rows, fn($r) => $r['start'] !== '' || $r['end'] !== ''));
  if (!$dated) return '';
  $ts = []; foreach ($dated as $r){ $ts[] = strtotime($r['start'] ?: $r['end']); $ts[] = strtotime($r['end'] ?: $r['start']); } $ts[] = time();
  $min = strtotime('monday this week', min($ts)); $max = max($ts) + 7 * 86400; $span = max(1, $max - $min);
  $pct = fn($t) => max(0, min(100, ($t - $min) / $span * 100));
  $weeks = []; for ($c = $min; $c < $max; $c += 7 * 86400) $weeks[] = date('M j', $c);
  $cols = count($weeks);
  $h = '<div class="cal"><div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap"><div class="lbl" style="margin:0">When each trade is on site</div><div class="leg"><span><i style="background:var(--tr-green)"></i>Signed</span><span><i style="background:var(--tr-bronze)"></i>Not signed yet</span><span><i style="border:2px dashed var(--tr-bronze);box-sizing:border-box"></i>No sub yet</span></div></div>';
  $tp = round($pct(time()), 2);
  $h .= '<div class="cg"><div></div><div class="ax" style="grid-template-columns:repeat(' . $cols . ',1fr)">' . implode('', array_map(fn($w) => '<span>' . tr_h($w) . '</span>', $weeks)) . '</div>';
  foreach ($dated as $r){
    $s = strtotime($r['start'] ?: $r['end']); $e = strtotime($r['end'] ?: $r['start']) + 86400;
    $cls = $r['kind'] === 'bid' ? 'p' : (in_array($r['stage'], ['booked', 'working', 'done_claimed', 'signed_off', 'paid'], true) ? 'g' : '');
    $h .= '<div style="color:var(--muted);font-size:14px;overflow:hidden;white-space:nowrap;text-overflow:ellipsis">' . tr_h($r['trade']) . '</div><div class="lane"><i class="' . $cls . '" style="left:' . round($pct($s), 2) . '%;width:' . max(1.5, round($pct($e) - $pct($s), 2)) . '%"></i><em style="left:' . $tp . '%"></em></div>';
  }
  $h .= '<div></div><div style="position:relative;height:16px"><em style="position:absolute;left:' . $tp . '%;transform:translateX(-50%);font-size:10px;letter-spacing:.06em;text-transform:uppercase;font-weight:500;color:var(--red);opacity:.85;font-style:normal;white-space:nowrap">Today</em></div></div>';
  foreach (trades_sequence_warnings($job) as $w) $h .= '<div class="warn">' . tr_h($w) . '</div>';
  return $h . '</div>';
}

function trades_tab_render($job, $csrf){
  $rows = trades_rows($job); $need = trades_needs_you($job); $bo = trades_buyout($job);
  $nTr = count(array_filter($rows, fn($r) => in_array($r['kind'], ['trade', 'oldaward'], true))); $nSigned = count(array_filter($rows, fn($r) => $r['kind'] === 'trade' && $r['big'] >= 3));
  echo trades_css();
?>
<div class="tr">
  <div class="top"><div><h2>Trades</h2><div class="sub"><?=count($rows)?> trade<?=count($rows) === 1 ? '' : 's'?> on this job &middot; <?=$nSigned?> signed on &middot; <?=count($rows) - $nSigned?> still to lock in</div></div>
    <div style="display:flex;gap:8px;flex-wrap:wrap"><?php if (tr_staff_ok()){ ?><a class="btn plain" href="bids.php?view=new&job=<?=rawurlencode($job['slug'])?>">Bid out a trade</a><a class="btn plain" href="trades.php?job=<?=rawurlencode($job['slug'])?>&v=manual">Add a sub without a bid</a><?php } ?></div></div>
  <?=trades_needs_html($job, $need)?>
  <div class="lbl">All trades</div>
  <div class="rows">
    <div class="row h"><div>Trade &middot; sub</div><div style="display:grid;grid-template-columns:repeat(4,1fr);gap:4px"><span>1 Bidding</span><span>2 Contract</span><span>3 On site</span><span>4 Done and paid</span></div><div>Price</div><div>On site</div><div>Paperwork</div></div>
    <?php if (!$rows){ ?><div class="row"><div style="color:var(--muted);grid-column:1/-1">No trades yet. Bid one out, or add a sub you already use.</div></div><?php } ?>
    <?php foreach ($rows as $r){ $href = trades_row_href($job, $r); ?>
    <a class="row" href="<?=tr_h($href)?>">
      <div class="n"><b><?=tr_h($r['trade'])?></b><small><?=tr_h($r['sub'])?></small></div>
      <div><?=trades_bar_html($r['big'], $r['done'], $r['stage'] === 'bid_out')?><div class="sent <?=$r['who'] === 'you' ? '' : ($r['who'] === 'sub' ? 'sub' : 'ok')?>"><?=tr_h($r['sentence'])?></div></div>
      <div><?=$r['price'] !== null ? '<b style="font-weight:500">' . tr_fmt0($r['price']) . '</b>' : '<span style="color:var(--muted)">' . ($r['allow'] !== null ? 'allow ' . tr_fmt0($r['allow']) : 'bidding') . '</span>'?></div>
      <div style="color:var(--muted)"><?=tr_h(tr_range($r['start'], $r['end']) ?: ($r['kind'] === 'bid' ? '' : 'dates to come'))?></div>
      <div><?=trades_docs_chip($r['docs'])?></div>
    </a>
    <?php } ?>
    <?php if ($nTr){ ?><div class="foot"><div style="color:var(--muted)">Locked in so far <b style="color:var(--ink);font-weight:500"><?=tr_fmt0($bo['locked'])?></b><?=$bo['allow'] !== null ? ' of the <b style="color:var(--ink);font-weight:500">' . tr_fmt0($bo['allow']) . '</b> your quote set aside for trades' : ''?></div><?php if ($bo['allow']){ ?><div class="pb"><i style="width:<?=min(100, round($bo['locked'] / max(1, $bo['allow']) * 100))?>%"></i></div><?php } ?><div style="color:var(--muted)"><?=$bo['to_buy']?> still to buy<?=$bo['under'] != 0 ? ' &middot; <span style="color:' . ($bo['under'] >= 0 ? 'var(--tr-green)' : 'var(--red)') . ';font-weight:500">' . tr_fmt0(abs($bo['under'])) . ($bo['under'] >= 0 ? ' under' : ' over') . ' so far</span>' : ''?></div></div><?php } ?>
  </div>
  <?=trades_calendar_html($job, $rows)?>
</div>
<?php }
