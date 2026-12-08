<?php
// services.php - owner-only editor for the Additional-Services calculator list (_services in catalog.json).
// Add / rename / re-price / remove services and set whether they're priced by area (sq ft) or linear ft.
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/quote_lib.php';
require_admin();

$csrf = csrf_token();
$flash = $_SESSION['wp_flash'] ?? ''; unset($_SESSION['wp_flash']);
$ok = function($m){ $_SESSION['wp_flash'] = $m; };
$self = 'services.php';
$catFile = DATA_DIR . '/catalog.json';

function sv_slug($s){ $s = strtolower(preg_replace('/[^a-z0-9]+/i', '_', (string)$s)); $s = trim($s, '_'); return $s !== '' ? $s : ('svc_' . bin2hex(random_bytes(2))); }
function sv_num($s){ $s = trim((string)$s); return $s === '' ? 0.0 : (float)money_num($s); }
function sv_fmt($v){ return rtrim(rtrim(number_format((float)$v, 2), '0'), '.'); }

if (($_POST['act'] ?? '') === 'savesvcs'){
  csrf_check();
  // Services sit under every future quote, so a change here is silent and wide.
  require_cap('edit_catalog');
  $raw = is_file($catFile) ? (json_decode(file_get_contents($catFile), true) ?: []) : [];
  $labels = (array)($_POST['svc_label'] ?? []);
  $ids    = (array)($_POST['svc_id'] ?? []);
  $rates  = (array)($_POST['svc_rate'] ?? []);
  $units  = (array)($_POST['svc_unit'] ?? []);
  $gLabels= (array)($_POST['svc_gate_label'] ?? []);
  $gPrices= (array)($_POST['svc_gate_price'] ?? []);
  $gDescs = (array)($_POST['svc_gate_desc'] ?? []);
  $seen = []; $out = [];
  foreach ($labels as $i => $lb){
    $lb = trim(mb_substr((string)$lb, 0, 160));
    if ($lb === '') continue;                                  // blank label = skip (also the delete mechanism)
    if (!empty($_POST['svc_del'][$i])) continue;               // explicit remove
    $id = trim((string)($ids[$i] ?? '')); if ($id === '') $id = sv_slug($lb);
    while (isset($seen[$id])) $id .= '_2';                      // guard against a duplicate id
    $seen[$id] = true;
    $unit = (($units[$i] ?? 'area') === 'linear') ? 'linear' : 'area';
    $svc = ['id'=>$id, 'label'=>$lb, 'rate'=>sv_num($rates[$i] ?? ''), 'unit'=>$unit];
    $gl = trim(mb_substr((string)($gLabels[$i] ?? ''), 0, 120));
    $gp = trim((string)($gPrices[$i] ?? ''));
    if ($gl !== '' && $gp !== ''){
      $gd = trim(mb_substr((string)($gDescs[$i] ?? ''), 0, 200));
      if ($gd === '') $gd = 'Code-compliant self-closing, self-latching pool gate.';
      $svc['gate'] = ['label'=>$gl, 'desc'=>$gd, 'price'=>sv_num($gp)];
    }
    $out[] = $svc;
  }
  $raw['_services'] = $out;
  $json = json_encode($raw, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  if ($json === false){ $ok('Could not save - the data would not encode. Nothing was changed.'); }
  else {
    $tmp = $catFile . '.tmp';
    if (file_put_contents($tmp, $json) !== false && rename($tmp, $catFile)){ $ok(count($out) . ' service' . (count($out) === 1 ? '' : 's') . ' saved. New quotes pick them up straight away.'); }
    else { @unlink($tmp); $ok('Could not write the catalog file. Check that catalog.json is writable, then try again.'); }
  }
  header("Location: $self"); exit;
}

$svcs = quote_services();
// three blank rows at the end for adding new services
$blankRows = 3;
?>
<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">
<title>Services &amp; rates - calculator</title>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500;600&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
<style>
:root{--forest:#1b2a22;--ivory:#f6f2ea;--paper:#fbf9f4;--sand:#ece4d6;--ink:#23271f;--muted:#6b6f64;--line:#e0d8c8;--bronze:#b08850;--gold:#d8b878;--red:#a33b2e;--green:#2c6437}
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:'Jost',sans-serif;background:var(--paper);color:var(--ink)}
header.bar{background:var(--forest);color:var(--ivory);padding:14px 18px;display:flex;align-items:center;justify-content:space-between;gap:10px}
header.bar .t{font-family:'Cormorant Garamond',serif;font-size:20px;font-weight:600}
header.bar a{color:var(--gold);text-decoration:none;font-size:14px}
main{max-width:920px;margin:0 auto;padding:18px 16px 90px}
h2{font-family:'Cormorant Garamond',serif;color:var(--forest);font-size:22px;margin:20px 0 4px}
.intro{font-size:14px;color:var(--muted);line-height:1.6;max-width:740px}
.card{background:#fff;border:1px solid var(--line);border-radius:14px;padding:8px 16px 14px;margin:12px 0 16px;box-shadow:0 1px 3px rgba(27,42,34,.05)}
.thead{display:grid;grid-template-columns:1fr 110px 150px 34px;gap:10px;padding:8px 0 6px;font-size:10.5px;letter-spacing:.5px;text-transform:uppercase;color:var(--muted);border-bottom:2px solid var(--forest)}
.thead span:nth-child(2),.thead span:nth-child(3){text-align:right}
.srow{display:grid;grid-template-columns:1fr 110px 150px 34px;gap:10px;align-items:center;padding:10px 0;border-bottom:1px solid #f0ece2}
.srow input[type=text]{width:100%;border:1px solid var(--line);border-radius:8px;padding:9px 8px;font:inherit;font-size:14px;background:var(--paper)}
.srow .lbl input{font-weight:500;color:var(--forest)}
.dollar{display:flex}.dollar span{background:var(--sand);border:1px solid var(--line);border-right:0;border-radius:8px 0 0 8px;padding:9px 8px;font-weight:600;color:var(--forest);font-size:13px}
.dollar input{border:1px solid var(--line);border-left:0;border-radius:0 8px 8px 0;padding:9px 8px;font:inherit;font-size:14px;background:var(--paper);text-align:right;width:100%}
select{width:100%;border:1px solid var(--line);border-radius:8px;padding:9px 8px;font:inherit;font-size:13px;background:var(--paper)}
.del{width:30px;height:30px;border-radius:8px;border:1px solid var(--line);background:#fff;color:var(--red);font-size:17px;line-height:1;cursor:pointer;font-weight:700}
.del.on{background:var(--red);color:#fff}
.gate{grid-column:1 / -1;margin-top:2px;display:none;gap:10px;grid-template-columns:1fr 130px;align-items:center;background:#faf7f0;border:1px dashed var(--line);border-radius:9px;padding:8px 10px}
.gate.show{display:grid}
.gate label{font-size:11px;color:var(--muted);text-transform:uppercase;letter-spacing:.4px;display:block;margin-bottom:3px}
.gatetog{font-size:12px;color:var(--bronze);font-weight:600;cursor:pointer;grid-column:1 / -1;margin-top:4px;user-select:none}
button.save,.btn{display:inline-block;background:var(--bronze);color:#fff;border:0;border-radius:9px;padding:12px 18px;font:inherit;font-size:15px;font-weight:600;cursor:pointer;text-decoration:none}
.btn.ghost{background:transparent;color:var(--forest);border:1px solid var(--line)}
.savebar{position:sticky;bottom:0;background:linear-gradient(180deg,rgba(251,249,244,0),var(--paper) 30%);padding:16px 0 6px;display:flex;gap:10px;align-items:center}
.flash{position:fixed;top:12px;left:50%;transform:translateX(-50%);z-index:999;max-width:92vw;background:#25502a;color:#fff;border-radius:10px;padding:12px 20px;font-size:15px;font-weight:500;box-shadow:0 4px 18px rgba(27,42,34,.35)}
.note{background:#eef5ee;border:1px solid #bcd6bc;border-left:4px solid var(--green);border-radius:10px;padding:11px 14px;font-size:13px;color:#1d4020;line-height:1.55;margin:8px 0 14px}
.newhead{font-family:'Cormorant Garamond',serif;font-size:18px;font-weight:600;color:var(--bronze);margin:6px 0 2px}
@media(max-width:640px){.thead{display:none}.srow{grid-template-columns:1fr 90px 34px;gap:8px}.srow .lbl{grid-column:1/-1}.srow .unitcol{grid-column:1/2}}
</style></head><body>
<?php portal_nav('services'); ?>
<main>
<?php if ($flash) echo '<div class="flash">'.esc($flash).'</div>'; ?>
<h2>Additional-services calculator</h2>
<p class="intro">These are the services in the quote builder's calculator - decks, paving, railings, fencing, and anything new you take on. Edit a name or rate, switch how it's measured, or add a brand-new service at the bottom. Set a rate <b>per square foot</b> (area) or <b>per linear foot</b> for railings and fencing. To remove one, hit the &times; (or clear its name). Saving updates every new quote; quotes you've already saved keep their own figures.</p>
<div class="note">Most services need nothing here. But a service can automatically bring a second line onto the quote with it &mdash; the way pool fencing always adds a self-latching gate. If yours does, open <b>Extra item added with this service</b> on that row and name it. Leave it closed otherwise.</div>

<form method="post" id="svform">
<input type="hidden" name="act" value="savesvcs"><input type="hidden" name="csrf" value="<?=$csrf?>">
<div class="card">
<div class="thead"><span>Service name</span><span>Rate $</span><span>Measured by</span><span></span></div>
<?php
$render_row = function($sv, $i) {
  $id = $sv['id'] ?? '';
  $lbl = $sv['label'] ?? '';
  $rate = isset($sv['rate']) ? sv_fmt($sv['rate']) : '';
  $unit = (($sv['unit'] ?? 'area') === 'linear') ? 'linear' : 'area';
  $g = (isset($sv['gate']) && is_array($sv['gate'])) ? $sv['gate'] : null;
  ?>
  <div class="srow">
    <div class="lbl"><input type="hidden" name="svc_id[<?=$i?>]" value="<?=esc($id)?>"><input type="text" name="svc_label[<?=$i?>]" value="<?=esc($lbl)?>" placeholder="e.g. Artificial turf install"></div>
    <span class="dollar"><span>$</span><input type="text" name="svc_rate[<?=$i?>]" value="<?=esc($rate)?>" inputmode="decimal" placeholder="0"></span>
    <div class="unitcol"><select name="svc_unit[<?=$i?>]"><option value="area"<?=$unit==='area'?' selected':''?>>per sq ft (area)</option><option value="linear"<?=$unit==='linear'?' selected':''?>>per linear ft</option></select></div>
    <button type="button" class="del" title="Remove this service">&times;</button>
    <input type="hidden" name="svc_del[<?=$i?>]" value="" class="delflag">
    <div class="gatetog">+ Extra item added with this service<?=$g?' &middot; set':''?></div>
    <div class="gate<?=$g?' show':''?>">
      <div><label>Extra item name</label><input type="text" name="svc_gate_label[<?=$i?>]" value="<?=esc($g['label'] ?? '')?>" placeholder="e.g. Self-latching pool gate, or leave blank"></div>
      <div><label>Price $</label><span class="dollar"><span>$</span><input type="text" name="svc_gate_price[<?=$i?>]" value="<?=esc($g?sv_fmt($g['price'] ?? 0):'')?>" inputmode="decimal" placeholder="0"></span></div>
      <input type="hidden" name="svc_gate_desc[<?=$i?>]" value="<?=esc($g['desc'] ?? '')?>">
    </div>
  </div>
  <?php
};
$idx = 0;
foreach ($svcs as $sv){ $render_row($sv, $idx); $idx++; }
?>
</div>
<div class="newhead">Add new services</div>
<div class="card">
<div class="thead"><span>Service name</span><span>Rate $</span><span>Measured by</span><span></span></div>
<?php for ($k = 0; $k < $blankRows; $k++){ $render_row([], $idx); $idx++; } ?>
</div>
<div class="savebar"><button class="save"<?=cap_attr('edit_catalog')?>>Save services</button><a class="btn ghost" href="admin.php">Cancel</a><span><?=cap_note('edit_catalog')?></span></div>
</form>
</main>
<script>
document.querySelectorAll('.del').forEach(function(b){
  b.addEventListener('click',function(){
    var row=b.closest('.srow'); var flag=row.querySelector('.delflag');
    var on=b.classList.toggle('on');
    flag.value=on?'1':'';
    row.style.opacity=on?'.4':'';
  });
});
document.querySelectorAll('.gatetog').forEach(function(t){
  t.addEventListener('click',function(){ t.nextElementSibling.classList.toggle('show'); });
});
var fl=document.querySelector('.flash');if(fl)setTimeout(function(){fl.style.transition='opacity .4s';fl.style.opacity='0';setTimeout(function(){fl.remove()},450)},4500);
</script>
</body></html>
