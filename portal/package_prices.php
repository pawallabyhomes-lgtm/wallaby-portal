<?php
// package_prices.php - owner-only master price editor for catalog add-ons & packages.
// Writes catalog.json directly on the server. This is your saved default; edit it whenever prices move.
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/quote_lib.php';
require_admin();

$csrf = csrf_token();
$flash = $_SESSION['wp_flash'] ?? ''; unset($_SESSION['wp_flash']);
$ok = function($m){ $_SESSION['wp_flash'] = $m; };
$self = 'package_prices.php';
$catFile = DATA_DIR . '/catalog.json';

// load the RAW catalog (keep _source and every field; quote_catalog() strips meta, so read the file directly)
$raw = is_file($catFile) ? (json_decode(file_get_contents($catFile), true) ?: []) : [];

function pp_is_line($lk, $lv){ return $lk !== '' && $lk[0] !== '_' && is_array($lv) && isset($lv['addons']); }
function pp_num_or_null($s){ $s = trim((string)$s); if ($s === '') return null; return money_num($s); }
function pp_fmt($v){ return ($v === null) ? '' : rtrim(rtrim(number_format((float)$v, 2), '0'), '.'); }

if (($_POST['act'] ?? '') === 'savepkg'){
  csrf_check();
  // Master prices sit under every future quote. Owner only, refused server-side.
  require_cap('edit_catalog');
  $changed = 0;
  foreach ($raw as $lk => &$lv){
    if (!pp_is_line($lk, $lv)) continue;
    foreach ($lv['addons'] as &$ad){
      $aid = $ad['id'] ?? ''; if ($aid === '') continue;
      $hasSplit = isset($_POST['product'][$lk][$aid]) || isset($_POST['install'][$lk][$aid]);
      if ($hasSplit){
        $product = pp_num_or_null($_POST['product'][$lk][$aid] ?? '');
        $install = pp_num_or_null($_POST['install'][$lk][$aid] ?? '');
        $newPrice = ($product === null && $install === null) ? null : (float)$product + (float)$install;
        $before = [$ad['product'] ?? null, $ad['install'] ?? null, $ad['price'] ?? null];
        $ad['product'] = $product;
        $ad['install'] = $install;
        $ad['price'] = $newPrice;
        if ($before !== [$ad['product'], $ad['install'], $ad['price']]) $changed++;
      } elseif (isset($_POST['price'][$lk][$aid])){
        $newPrice = pp_num_or_null($_POST['price'][$lk][$aid] ?? '');
        if (($ad['price'] ?? null) !== $newPrice){ $ad['price'] = $newPrice; $changed++; }
      }
    }
    unset($ad);
  }
  unset($lv);
  if ($changed > 0){
    $json = json_encode($raw, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false){ $ok('Could not save - the catalog data would not encode. Nothing was changed.'); }
    else {
      $tmp = $catFile . '.tmp';
      if (file_put_contents($tmp, $json) !== false && rename($tmp, $catFile)){
        $ok($changed . ' price' . ($changed === 1 ? '' : 's') . ' updated and saved as your new default.');
      } else { @unlink($tmp); $ok('Could not write the catalog file. Check that catalog.json is writable, then try again.'); }
    }
  } else { $ok('No changes to save.'); }
  header("Location: $self"); exit;
}

// reload after any save
$raw = is_file($catFile) ? (json_decode(file_get_contents($catFile), true) ?: []) : [];
?>
<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">
<title>Master prices - packages &amp; add-ons</title>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500;600&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
<style>
:root{--forest:#1b2a22;--ivory:#f6f2ea;--paper:#fbf9f4;--sand:#ece4d6;--ink:#23271f;--muted:#6b6f64;--line:#e0d8c8;--bronze:#b08850;--gold:#d8b878;--red:#a33b2e;--green:#2c6437}
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:'Jost',sans-serif;background:var(--paper);color:var(--ink)}
header.bar{background:var(--forest);color:var(--ivory);padding:14px 18px;display:flex;align-items:center;justify-content:space-between;gap:10px}
header.bar .t{font-family:'Cormorant Garamond',serif;font-size:20px;font-weight:600}
header.bar a{color:var(--gold);text-decoration:none;font-size:14px}
main{max-width:900px;margin:0 auto;padding:18px 16px 80px}
h2{font-family:'Cormorant Garamond',serif;color:var(--forest);font-size:22px;margin:20px 0 4px}
.intro{font-size:14px;color:var(--muted);line-height:1.6;max-width:720px}
.card{background:#fff;border:1px solid var(--line);border-radius:14px;padding:8px 16px 14px;margin:12px 0 16px;box-shadow:0 1px 3px rgba(27,42,34,.05)}
.linehead{font-family:'Cormorant Garamond',serif;font-size:20px;font-weight:600;color:var(--forest);margin:6px 0 2px}
.thead{display:grid;grid-template-columns:1fr 120px 120px 120px;gap:10px;padding:8px 0 6px;font-size:10.5px;letter-spacing:.5px;text-transform:uppercase;color:var(--muted);border-bottom:2px solid var(--forest)}
.thead span:not(:first-child){text-align:right}
.prow{display:grid;grid-template-columns:1fr 120px 120px 120px;gap:10px;align-items:center;padding:9px 0;border-bottom:1px solid #f0ece2}
.prow .pl{font-size:14px;color:var(--forest);font-weight:500}
.prow .pl .pd{font-size:11.5px;color:var(--muted);font-weight:400;margin-top:2px;line-height:1.4}
.dollar{display:flex}.dollar span{background:var(--sand);border:1px solid var(--line);border-right:0;border-radius:8px 0 0 8px;padding:9px 8px;font-weight:600;color:var(--forest);font-size:13px}
.dollar input{width:100%;border:1px solid var(--line);border-left:0;border-radius:0 8px 8px 0;padding:9px 8px;font:inherit;font-size:14px;background:var(--paper);text-align:right}
.cprice{text-align:right;font-weight:700;color:var(--forest);font-size:15px}
.cprice .cl{display:block;font-size:10px;color:var(--muted);font-weight:400;letter-spacing:.4px;text-transform:uppercase}
.perjob{text-align:right;color:var(--muted);font-size:12.5px;font-style:italic}
.flat span.h{font-size:10px}
button,.btn{display:inline-block;background:var(--bronze);color:#fff;border:0;border-radius:9px;padding:12px 18px;font:inherit;font-size:15px;font-weight:600;cursor:pointer;text-decoration:none}
.btn.ghost{background:transparent;color:var(--forest);border:1px solid var(--line)}
.savebar{position:sticky;bottom:0;background:linear-gradient(180deg,rgba(251,249,244,0),var(--paper) 30%);padding:16px 0 6px;display:flex;gap:10px;align-items:center}
.flash{position:fixed;top:12px;left:50%;transform:translateX(-50%);z-index:999;max-width:92vw;background:#25502a;color:#fff;border-radius:10px;padding:12px 20px;font-size:15px;font-weight:500;box-shadow:0 4px 18px rgba(27,42,34,.35)}
.note{background:#eef5ee;border:1px solid #bcd6bc;border-left:4px solid var(--green);border-radius:10px;padding:11px 14px;font-size:13px;color:#1d4020;line-height:1.55;margin:8px 0 14px}
@media(max-width:640px){.thead{display:none}.prow{grid-template-columns:1fr 1fr;gap:8px 10px}.prow .pl{grid-column:1/-1}.cprice{grid-column:1/-1;text-align:left}.cprice .cl{display:inline;margin-right:6px}}
</style></head><body>
<?php portal_nav('prices'); ?>
<main>
<?php if ($flash) echo '<div class="flash">'.esc($flash).'</div>'; ?>
<h2>Packages &amp; add-on prices</h2>
<p class="intro">This is your saved default price list. Edit any number and hit Save - it writes straight to the catalog and every new quote picks it up. For items with a <b>product</b> and an <b>install</b> figure, the client price is the two added together. Flat items have a single price. Leave a price blank to keep an item as "priced per job".</p>
<div class="note">The pool shell, coping and the Essentials equipment are not here - those auto-fill from Notion at retail on each quote. Changing a price here does not rewrite quotes you have already saved; re-open and Save a quote to pull the new numbers in.</div>

<form method="post">
<input type="hidden" name="act" value="savepkg"><input type="hidden" name="csrf" value="<?=$csrf?>">
<?php
foreach ($raw as $lk => $lv){
  if (!pp_is_line($lk, $lv)) continue;
  $addons = $lv['addons'] ?? [];
  if (!$addons) continue;
  echo '<div class="linehead">'.esc($lv['label'] ?? $lk).'</div>';
  echo '<div class="card">';
  echo '<div class="thead"><span>Item</span><span>Product $</span><span>Install $</span><span>Client price</span></div>';
  foreach ($addons as $ad){
    $aid = $ad['id'] ?? ''; if ($aid === '') continue;
    $hasSplit = array_key_exists('product', $ad) || array_key_exists('install', $ad);
    // treat as split only if at least one of product/install is a real number OR both keys exist
    $splitMode = $hasSplit && ($ad['product'] !== null || $ad['install'] !== null);
    $priceSet = isset($ad['price']) && $ad['price'] !== null;
    echo '<div class="prow">';
    echo '<div class="pl">'.esc($ad['label'] ?? $aid).($ad['desc'] ?? '' ? '<div class="pd">'.esc(mb_substr($ad['desc'],0,150)).'</div>' : '').'</div>';
    if ($splitMode){
      $p = pp_fmt($ad['product'] ?? null); $i = pp_fmt($ad['install'] ?? null);
      $cp = ($ad['price'] ?? null);
      echo '<span class="dollar"><span>$</span><input type="text" name="product['.esc($lk).']['.esc($aid).']" class="ppin" data-k="'.esc($lk.':'.$aid).'" value="'.esc($p).'" inputmode="decimal" placeholder="0"></span>';
      echo '<span class="dollar"><span>$</span><input type="text" name="install['.esc($lk).']['.esc($aid).']" class="ppin" data-k="'.esc($lk.':'.$aid).'" value="'.esc($i).'" inputmode="decimal" placeholder="0"></span>';
      echo '<span class="cprice"><span class="cl">client</span><span class="cval" data-k="'.esc($lk.':'.$aid).'">'.($cp!==null?esc(money_fmt((float)$cp)):'--').'</span></span>';
    } elseif ($priceSet || array_key_exists('price', $ad)){
      // flat price (single field spanning the two middle columns)
      $pv = pp_fmt($ad['price'] ?? null);
      echo '<span class="dollar flat" style="grid-column:2 / span 2"><span class="h">$</span><input type="text" name="price['.esc($lk).']['.esc($aid).']" value="'.esc($pv).'" inputmode="decimal" placeholder="priced per job"></span>';
      echo '<span class="cprice"><span class="cl">flat</span>'.($priceSet?esc(money_fmt((float)$ad['price'])):'per job').'</span>';
    } else {
      echo '<span class="perjob" style="grid-column:2 / span 3">Priced per job / by the service calculator</span>';
    }
    echo '</div>';
  }
  echo '</div>';
}
?>
<div class="savebar"><button<?=cap_attr('edit_catalog')?>>Save master prices</button><a class="btn ghost" href="admin.php">Cancel</a><span><?=cap_note('edit_catalog')?></span></div>
</form>
</main>
<script>
(function(){
  function num(x){var v=parseFloat(String(x==null?'':x).replace(/[^0-9.\-]/g,''));return isFinite(v)?v:0;}
  function money(v){var s=Math.round(v).toLocaleString('en-US');return '$'+s;}
  function recompute(k){
    var ins=document.querySelectorAll('.ppin[data-k="'+k.replace(/"/g,'')+'"]');
    var sum=0; ins.forEach(function(el){sum+=num(el.value);});
    var out=document.querySelector('.cval[data-k="'+k.replace(/"/g,'')+'"]');
    if(out) out.textContent=money(sum);
  }
  document.querySelectorAll('.ppin').forEach(function(el){
    el.addEventListener('input',function(){recompute(el.getAttribute('data-k'));});
  });
})();
var fl=document.querySelector('.flash');if(fl)setTimeout(function(){fl.style.transition='opacity .4s';fl.style.opacity='0';setTimeout(function(){fl.remove()},450)},4500);
</script>
</body></html>