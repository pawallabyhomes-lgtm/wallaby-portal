<?php
// quote_lib.php - interactive quote builder for the WallabyPortal.
// Owner side: quote.php. Client side: rendered into job.php on the private client page.
// Quote lives on the job record as $job['quote'].
if (is_file(__DIR__ . '/quote_signed_lib.php')) require_once __DIR__ . '/quote_signed_lib.php';   // v3.6: the signed quote as a document + its PDF

function quote_catalog(){
  static $c = null;
  if ($c !== null) return $c;
  $f = DATA_DIR . '/catalog.json';
  $c = is_file($f) ? (json_decode(file_get_contents($f), true) ?: []) : [];
  // drop any meta keys (e.g. "_source") so only product lines remain
  foreach (array_keys($c) as $k) if ($k === '' || $k[0] === '_' || !is_array($c[$k])) unset($c[$k]);
  return $c;
}
// editable service-calculator list (deck/paving/railings/fence...). Stored under _services in catalog.json; owner edits it on services.php.
function quote_services(){
  static $s = null;
  if ($s !== null) return $s;
  $f = DATA_DIR . '/catalog.json';
  $c = is_file($f) ? (json_decode(file_get_contents($f), true) ?: []) : [];
  $s = (isset($c['_services']) && is_array($c['_services'])) ? $c['_services'] : [];
  if (!$s){ // fallback defaults so the calculator always works even before first edit
    $s = [
      ['id'=>'trex_basic','label'=>'Deck - Trex composite, Basic (Enhance)','rate'=>57,'unit'=>'area'],
      ['id'=>'trex_adv','label'=>'Deck - Trex composite, Advanced (Transcend)','rate'=>80,'unit'=>'area'],
      ['id'=>'timber','label'=>'Deck - Timber / Wood (new)','rate'=>30,'unit'=>'area'],
      ['id'=>'refurb','label'=>'Deck refresh - power wash & stain (timber)','rate'=>5,'unit'=>'area'],
      ['id'=>'paving','label'=>'Paving / pavers (incl. standard base prep)','rate'=>24,'unit'=>'area'],
      ['id'=>'rail_wood','label'=>'Railing - wood','rate'=>45,'unit'=>'linear'],
      ['id'=>'rail_metal','label'=>'Railing - metal / aluminum','rate'=>90,'unit'=>'linear'],
      ['id'=>'fence','label'=>'Pool fencing (adds a self-latching gate)','rate'=>47,'unit'=>'linear','gate'=>['label'=>'Self-latching pool gate','desc'=>'Code-compliant self-closing, self-latching pool gate.','price'=>625]],
    ];
  }
  return $s;
}
// ---- legal contracting entity ----------------------------------------------
// Wallaby Pools / Wallaby Homes are trading names (DBAs). Every binding
// signature is with the LLC, and the client must see that plainly before
// they sign. Override any of these in config.php if the entity details change.
function quote_entity(){
  return [
    'legal'   => defined('PORTAL_LEGAL_ENTITY')  ? PORTAL_LEGAL_ENTITY  : 'FWF Construction, LLC',
    'license' => defined('PORTAL_GC_LICENSE')    ? PORTAL_GC_LICENSE    : 'TN GC License #75052',
    'address' => defined('PORTAL_LEGAL_ADDRESS') ? PORTAL_LEGAL_ADDRESS : '1700 Bondurant St, Old Hickory, TN 37138',
    'signer'  => defined('PORTAL_SIGNER')        ? PORTAL_SIGNER        : 'Farbod Farzan',   // v3.9: his legal name signs; Winston is what he goes by
    'title'   => defined('PORTAL_SIGNER_TITLE')  ? PORTAL_SIGNER_TITLE  : 'Member',
  ];
}
function quote_get($job){ $q = $job['quote'] ?? null; return is_array($q) ? $q : null; }
function quote_expired($q){ $e = $q['expires'] ?? ''; return $e !== '' && strtotime($e) && strtotime($e) < strtotime('today'); }

// the single lump-sum figure the client sees for the pool (base lines + D&P if built in)
// Margin engine (Template A): raw costs -> management + overhead + PM + profit -> client price.
// Auto lines (shell/equipment/coping/cladding) pass at retail with no markup.
function quote_margin_params($q){
  $m = $q['margin'] ?? [];
  return [
    'mgmt_hours'=>(float)($m['mgmt_hours'] ?? 0),
    'mgmt_rate'=>(float)($m['mgmt_rate'] ?? 150),
    'oh_pct'=>(float)($m['oh_pct'] ?? 15),
    'pm_pct'=>(float)($m['pm_pct'] ?? 25),
    'profit_pct'=>(float)($m['profit_pct'] ?? 25),
  ];
}
function quote_cost_breakdown($q){
  $labor=0.0; $material=0.0; $retail=0.0;
  foreach (($q['base'] ?? []) as $bi){
    $c = (float)($bi['cost'] ?? $bi['price'] ?? 0);
    $k = $bi['kind'] ?? (!empty($bi['auto']) ? 'auto' : 'material');
    if (!empty($bi['auto']) || $k==='auto') $retail += $c;
    elseif ($k==='labor') $labor += $c;
    else $material += $c;
  }
  $p = quote_margin_params($q);
  $mgmt = $p['mgmt_hours'] * $p['mgmt_rate'];
  $oh = ($p['oh_pct']/100.0) * ($labor + $mgmt);
  $pm = ($p['pm_pct']/100.0) * ($labor + $mgmt);
  $costSub = $labor + $material + $mgmt + $oh + $pm;
  $profit = ($p['profit_pct']/100.0) * $costSub;
  $client = $costSub + $profit + $retail;
  return ['labor'=>$labor,'material'=>$material,'retail'=>$retail,'mgmt'=>$mgmt,'oh'=>$oh,'pm'=>$pm,'costSub'=>$costSub,'profit'=>$profit,'client'=>$client,'params'=>$p];
}
// add-ons the owner folded INTO the price (placement = "In the price"): passed through at retail, no extra markup
function quote_baseadds_total($q){
  $t = 0.0;
  foreach (($q['baseadds'] ?? []) as $ba) $t += (float)($ba['price'] ?? 0);
  return $t;
}
function quote_client_base($q){
  $b = quote_cost_breakdown($q);
  $t = $b['client'];
  $t += quote_baseadds_total($q); // upgrades moved into the price, at retail
  if (($q['dp']['mode'] ?? 'separate') === 'included') $t += (float)($q['dp']['amount'] ?? 0);
  if (!empty($q['r18'])) $t = round($t / 18) * 18;   // CX6: a quote rounded to 18, the price to the nearest multiple of 18
  return $t;
}
function quote_total($q, $ids){
  $t = quote_client_base($q);
  foreach (($q['items'] ?? []) as $it) if (in_array($it['id'], $ids, true)) $t += (float)($it['price'] ?? 0);
  return $t;
}

// ---- client submit (call from job.php prelude when $isClient) ----
function quote_client_post(&$job, $b){
  if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_POST['act'] ?? '') !== 'quote_approve') return '';
  $q = quote_get($job);
  if (!$q || ($q['status'] ?? '') !== 'published') return 'This quote is not open for approval right now.';
  if (quote_expired($q)) return 'This quote has expired. Call or text us and we will refresh the pricing for you.';
  $name = trim(mb_substr($_POST['name'] ?? '', 0, 80));
  $sig = $_POST['sig'] ?? '';
  if ($name === '') return 'Type your name first.';
  if (!preg_match('#^data:image/png;base64,[A-Za-z0-9+/=]+$#', $sig) || strlen($sig) > 400000) return 'Please draw your signature in the box.';
  $png = base64_decode(substr($sig, 22));
  if (substr($png, 0, 8) !== "\x89PNG\r\n\x1a\n") return 'The signature did not come through. Please try again.';

  $offered = [];
  foreach (($q['items'] ?? []) as $it) $offered[$it['id']] = $it;
  $menuById = [];
  foreach (quote_menu($q) as $m) $menuById[$m['id']] = $m;
  $ids = []; $addedItems = [];
  foreach ((array)($_POST['opt'] ?? []) as $id){
    $id = (string)$id;
    $src = $offered[$id] ?? ($menuById[$id] ?? null);
    if (!$src) continue;
    $skip = false;
    foreach ((array)($src['excludes'] ?? []) as $x) if (in_array($x, $ids, true)) $skip = true;
    if ($skip) continue;
    $ids[] = $id;
    if (!isset($offered[$id]) && isset($menuById[$id])) $addedItems[] = $menuById[$id];
  }
  // client-added items from the self-serve menu: fold them into the quote so they persist and show
  foreach ($addedItems as $m){
    $q['items'][] = ['id'=>$m['id'], 'label'=>$m['label'], 'desc'=>$m['desc'], 'price'=>$m['price'], 'pre'=>false, 'excludes'=>$m['excludes'], 'autoadd'=>[], 'svc'=>!empty($m['svc']), 'client_added'=>true];
  }
  $job['quote']['items'] = $q['items'];
  $total = quote_total($q, $ids);
  $dir = DATA_DIR . '/' . $job['slug'] . '/files';
  if (!is_dir($dir)) mkdir($dir, 0755, true);
  $sf = 'sig-quote-' . bin2hex(random_bytes(4)) . '.png';
  file_put_contents("$dir/$sf", $png); @chmod("$dir/$sf", 0644);

  $job['quote']['status'] = 'approved';
  $job['quote']['approval'] = [
    'name'=>$name, 'date'=>date('M j, Y g:i A'), 'sig'=>$sf, 'ids'=>$ids,
    'base_snapshot'=>($q['base'] ?? []), 'dp_amount'=>(float)($q['dp']['amount'] ?? 0),
    'dp_mode'=>($q['dp']['mode'] ?? 'separate'), 'client_base'=>quote_client_base($q), 'total'=>$total,
    // snapshot of the contracting entity as shown to the client at signing time
    'entity'=>quote_entity(), 'entity_shown'=>quote_entity()['legal'] . ' d/b/a ' . $b['name'],
  ];
  log_activity($job, 'approval', $name . ' approved the quote at ' . money_fmt($total), $name);
  save_job($job);
  if (function_exists('qs_on_approve')) qs_on_approve($job);   // v3.6: signed-in account, time, IP, fingerprint + the signed PDF in Signed documents (never throws)

  $picked = [];
  foreach (($q['items'] ?? []) as $it) if (in_array($it['id'], $ids, true)) $picked[] = $it['label'] . ' (' . money_fmt((float)$it['price']) . ')';
  portal_notify(
    'Quote approved - ' . $name . ' - ' . $job['name'],
    "The client approved and signed their quote.\n\nJob: {$job['name']}\nApproved by: $name\nTotal: " . money_fmt($total) . "\nOptions: " . ($picked ? implode(', ', $picked) : 'none') . "\nWhen: " . date('M j, Y g:i A') . "\n\nSignature on file. Next: the build contract, on the job's Contracts tab.",
    [
      'heading'=>$b['name'], 'sub'=>'Quote approved and signed',
      'rows'=>['Job'=>$job['name'], 'Approved by'=>$name, 'Contracting party'=>quote_entity()['legal'] . ' d/b/a ' . $b['name'], 'Total'=>money_fmt($total), 'Options'=>($picked ? implode(', ', $picked) : 'None'), 'When'=>date('M j, Y g:i A')],
      'cta'=>[PORTAL_BASE_URL . '/quote.php?job=' . urlencode($job['slug']), 'Open the quote builder'],
    ]
  );
  header('Location: ' . PORTAL_BASE_URL . '/' . $job['slug'] . '?k=' . urlencode($job['clientkey']) . '&qok=1');
  exit;
}

// the full catalog menu for the quote's line the client can self-add (priced add-ons not already offered)
function quote_menu($q){
  $cat = quote_catalog();
  $line = $q['line'] ?? '';
  $model = $q['model'] ?? '';
  $offered = [];
  foreach (($q['items'] ?? []) as $it) $offered[$it['id']] = true;
  foreach (($q['baseadds'] ?? []) as $ba) $offered[$ba['id']] = true; // already folded into the price
  $allow = array_flip((array)($q['client_menu'] ?? []));
  $out = [];
  foreach (($cat[$line]['addons'] ?? []) as $ad){
    $id = $ad['id'] ?? ''; if ($id === '' || isset($offered[$id]) || !isset($allow[$id])) continue;
    if (in_array($model, (array)($ad['na'] ?? []), true)) continue;
    $price = $ad['price'] ?? (($ad['prices'] ?? [])[$model] ?? null);
    if ($price === null || (float)$price <= 0) continue;
    if (!empty($q['r18'])) { $cx6p = (float)$price; $price = round($cx6p / 18) * 18; if ($price == 0 && $cx6p != 0) $price = $cx6p > 0 ? 18 : -18; }   // CX6: the options the client can add, to 18 too (a priced line never rounds to nothing)
    $out[] = ['id'=>$id, 'label'=>$ad['label'], 'desc'=>$ad['desc'] ?? '', 'price'=>(float)$price, 'svc'=>false, 'excludes'=>array_values((array)($ad['excludes'] ?? []))];
  }
  return $out;
}

// data the front-end JS needs to build the live document + total
function quote_js_data($job, $q, $signable){
  return [
    'brand' => (job_brand($job))['name'],
    'phone' => (job_brand($job))['phone'],
    'lineLabel' => $q['line_label'] ?? '',
    'fiber' => (stripos(($q['line_label'] ?? '') . ' ' . ($q['line'] ?? ''), 'fiber') !== false || ($q['line'] ?? '') === 'tlpc'),
    'model' => $q['model_label'] ?? '',
    'client' => $job['client'] ?? '',
    'address' => $job['client_address'] ?? $job['name'],
    'clientBase' => quote_client_base($q),
    'dp' => ['amount'=>(float)($q['dp']['amount'] ?? 0), 'mode'=>($q['dp']['mode'] ?? 'separate')],
    'note' => $q['note'] ?? '',
    'expires' => $q['expires'] ?? '',
    'items' => array_map(fn($it)=>[
      'id'=>$it['id'], 'label'=>$it['label'], 'desc'=>$it['desc'] ?? '',
      'price'=>(float)($it['price'] ?? 0), 'pre'=>!empty($it['pre']), 'excludes'=>array_values((array)($it['excludes'] ?? [])), 'autoadd'=>array_values((array)($it['autoadd'] ?? [])), 'svc'=>!empty($it['svc']),
    ], ($q['items'] ?? [])),
    'preIds' => array_values(array_map(fn($it)=>$it['id'], array_filter(($q['items'] ?? []), fn($it)=>!empty($it['pre'])))),
    'baseadds' => array_map(fn($ba)=>[
      'id'=>$ba['id'], 'label'=>$ba['label'], 'desc'=>$ba['desc'] ?? '', 'price'=>(float)($ba['price'] ?? 0),
    ], ($q['baseadds'] ?? [])),
    'menu' => quote_menu($q),
    'signable' => $signable,
    'entity' => (($q['status'] ?? '') === 'approved' && !empty($q['approval']['entity']['legal'])) ? $q['approval']['entity'] : quote_entity(),   // v3.9: a signed quote keeps the names it was signed under
  ];
}

// shared CSS for the document + configurator (self-contained; safe to include on job.php or quote.php)
function quote_doc_css(){
  return '<style>
  .qb{--qforest:#1b2a22;--qbronze:#b08850;--qgold:#d8b878;--qline:#e0d8c8;--qpaper:#fbf9f4;--qmuted:#6b6f64}
  .qb *{box-sizing:border-box}
  .qopts{border:1px solid var(--qline);border-radius:12px;padding:2px 13px 8px;margin:6px 0 12px;background:#fff}
  .qopt{display:flex;gap:10px;align-items:flex-start;justify-content:space-between;padding:9px 0;border-bottom:1px solid var(--qline);cursor:pointer}
  .qopt:last-child{border-bottom:0}
  .qopt .qol{display:flex;gap:10px;align-items:flex-start;flex:1;min-width:0}
  .qopt input{width:auto;transform:scale(1.3);margin-top:3px}
  .qopt .qn{font-size:14.5px;color:var(--qforest)}
  .qopt .qd{display:block;font-size:11.5px;color:var(--qmuted);margin-top:1px}
  .qopt b{color:var(--qforest);white-space:nowrap}
  .qdoc{background:#fff;border:1px solid var(--qline);border-radius:10px;overflow:hidden;margin-top:6px}
  .qdh{background:#141414;color:#fff;padding:15px 18px}
  .qdh .k{font-size:10px;letter-spacing:2.5px;text-transform:uppercase;color:var(--qgold)}
  .qdh .br{font-family:Georgia,serif;font-weight:700;font-size:21px;margin-top:3px}
  .qdb{padding:15px 18px}
  .qsec{font-size:10.5px;letter-spacing:1.6px;text-transform:uppercase;color:var(--qbronze);margin:14px 0 6px}
  .qh2{font-family:Georgia,serif;font-style:italic;font-size:24px;color:var(--qforest);line-height:1.12;margin:2px 0 6px}
  .qmeta{font-size:13px;color:var(--qmuted);border-bottom:2px solid var(--qforest);padding-bottom:8px}
  .qmeta b{color:var(--qforest)}
  .qr{display:flex;justify-content:space-between;gap:10px;padding:6px 0;border-bottom:1px solid var(--qline);font-size:13.5px}
  .qr .g{display:block;font-size:11.5px;color:var(--qmuted)}
  .qr b{color:var(--qforest)}
  .qr.t{border-bottom:0;border-top:2px solid var(--qforest);font-weight:600;font-size:15px;margin-top:2px}
  .qnar{font-size:12.5px;color:#3a4238;line-height:1.55;margin-top:4px}
  .qbox{background:#1d3a5f;color:#fff;border-radius:10px;padding:13px 15px;margin-top:10px}
  .qbox .k{font-size:10px;letter-spacing:1.5px;text-transform:uppercase;color:#bcd2ec}
  .qbox .big{font-family:Georgia,serif;font-size:29px;font-weight:700;margin:2px 0}
  .qbox .s{font-size:12px;color:#cfe0f2}
  .qscope{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-top:8px}
  .qsc{border:1px solid var(--qline);border-radius:8px;padding:9px 11px;font-size:11.5px;color:#3a4238;line-height:1.5}
  .qsc b{display:block;font-size:10px;letter-spacing:.8px;text-transform:uppercase;margin-bottom:4px}
  .qsc.y{border-left:3px solid #2c6437;background:#f3f7f2}.qsc.y b{color:#2c6437}
  .qsc.n{border-left:3px solid var(--qbronze);background:#fbf7f0}.qsc.n b{color:#8a5a25}
  .qsig{border:1px solid var(--qline);border-radius:10px;padding:11px 13px;margin-top:8px;background:var(--qpaper)}
  .qsig .n{font-family:Georgia,serif;font-size:22px;color:var(--qbronze);font-weight:600;float:left;margin-right:10px;line-height:1}
  .qsig .t{font-size:11px;letter-spacing:1px;text-transform:uppercase;color:var(--qforest);font-weight:600}
  .qsig .d{font-size:12px;color:var(--qmuted);margin-top:3px;line-height:1.5;clear:both;padding-top:4px}
  .qletter{font-size:13px;color:#3a4238;line-height:1.6}
  .qletter .sig{margin-top:8px;font-size:10.5px;letter-spacing:1.4px;text-transform:uppercase;color:var(--qbronze)}
  .qstats{display:grid;grid-template-columns:1fr 1fr 1fr;gap:8px;margin-top:10px}
  .qstat{border:1px solid var(--qline);border-radius:8px;padding:10px;text-align:center;background:#fff}
  .qstat .big{font-family:Georgia,serif;font-size:22px;font-weight:700;color:var(--qforest);line-height:1}
  .qstat .lbl{font-size:10px;color:var(--qmuted);line-height:1.35;margin-top:4px}
  .qgate{display:grid;grid-template-columns:1fr 1fr 1fr;gap:8px;margin-top:8px}
  .qgc{border:1px solid var(--qline);border-radius:8px;padding:9px 11px;font-size:11px;color:#3a4238;line-height:1.45}
  .qgc .n{font-family:Georgia,serif;color:var(--qbronze);font-weight:700;font-size:16px}
  .qgc b{display:block;font-size:9.5px;letter-spacing:.6px;text-transform:uppercase;color:var(--qforest);margin:3px 0}
  .qlist{list-style:none;padding:0;margin:4px 0}
  .qlist li{font-size:11.5px;color:#3a4238;line-height:1.5;padding:3px 0 3px 15px;position:relative}
  .qlist li:before{content:"";position:absolute;left:2px;top:9px;width:5px;height:5px;border-radius:50%;background:var(--qbronze)}
  .qtwo{display:grid;grid-template-columns:1fr 1fr;gap:12px}
  .qincl{background:linear-gradient(180deg,#fbf9f4,#fff);border:1px solid var(--qline);border-left:4px solid var(--qbronze);border-radius:12px;padding:14px 16px;margin:8px 0 10px}
  .qincl .qis{font-size:11px;letter-spacing:1.6px;text-transform:uppercase;color:var(--qbronze);font-weight:600}
  .qincl .qih{font-family:Georgia,serif;font-size:20px;color:var(--qforest);line-height:1.15;margin:2px 0 2px}
  .qincl .qsec{margin-top:13px;color:var(--qforest);font-weight:700}
  .qincl ul.qlist li{font-size:13px;color:#232a24;padding:4px 0 4px 22px}
  .qincl ul.qlist li:before{content:"\2713";background:none;color:#2c6437;font-weight:700;font-size:13px;top:3px;left:0;width:auto;height:auto;border-radius:0}
  .qent{border:1px solid var(--qline);border-left:4px solid var(--qforest);border-radius:10px;padding:12px 14px;margin:12px 0 6px;background:#fbfaf7}
  .qent .qentk{font-size:10px;letter-spacing:1.6px;text-transform:uppercase;color:var(--qbronze);font-weight:600;margin-bottom:4px}
  .qent p{font-size:12.5px;color:#232a24;line-height:1.55;margin:0 0 8px}
  .qentb{font-size:12.5px;color:var(--qforest);line-height:1.5}
  .qentb b{display:block;font-size:13.5px}
  .qentb span{display:block;color:var(--qmuted);font-size:12px}
  @media(max-width:520px){.qscope,.qstats,.qgate,.qtwo,.qincl .qtwo{grid-template-columns:1fr}}
  </style>';
}

// the JS that builds the live options + document. $rootId = element id to fill. $formId = optional sign form to sync opt[] into.
function quote_doc_js($rootId, $data, $formId = ''){
  $json = json_encode($data, JSON_UNESCAPED_SLASHES);
  ob_start(); ?>
<script>
(function(){
  var D = <?=$json?>;
  var root = document.getElementById(<?=json_encode($rootId)?>);
  if (!root) return;
  var formId = <?=json_encode($formId)?>;
  function money(v){ var s=Number(v||0).toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:2}); if(s.slice(-3)==='.00')s=s.slice(0,-3); return '$'+s; }
  var picked = {}; D.preIds.forEach(function(id){ picked[id]=true; });
  var inc = D.dp.mode==='included';
  function allItems(){ return D.items.concat(D.menu||[]); }
  function total(){ var t=D.clientBase; allItems().forEach(function(it){ if(picked[it.id]) t+=Number(it.price||0); }); return t; }
  function optRow(it){
    return '<label class="qopt"><span class="qol"><input type="checkbox" data-opt="'+it.id+'" '+(picked[it.id]?'checked':'')+'><span class="qn">'+it.label+(it.desc?'<span class="qd">'+it.desc+'</span>':'')+'</span></span><b>'+(it.price>0?'+'+money(it.price):'no charge')+'</b></label>';
  }
  function optsHtml(){
    var menu=D.menu||[];
    if(!D.items.length && !menu.length) return '';
    var norm=D.items.filter(function(x){return !x.svc;});
    var svc=D.items.filter(function(x){return x.svc;});
    var h='';
    if(norm.length){ h+='<div class="qopts">'; norm.forEach(function(it){h+=optRow(it);}); h+='</div>'; }
    if(svc.length){ h+='<div class="qsec" style="margin-top:12px">Additional services</div><div class="qopts">'; svc.forEach(function(it){h+=optRow(it);}); h+='</div>'; }
    if(menu.length){ h+='<div class="qsec" style="margin-top:12px">Add more to your project</div><div class="qnar" style="margin:0 0 6px">Optional extras you can add yourself. Tick anything you would like and it joins your total below.</div><div class="qopts">'; menu.forEach(function(it){h+=optRow(it);}); h+='</div>'; }
    return h;
  }
  function baseAddsHtml(){
    if(!D.baseadds || !D.baseadds.length) return '';
    var h='<div class="qsec" style="margin-top:13px">Upgrades included in your price</div>'
      +'<div class="qnar" style="margin:0 0 4px">Extras we have built straight into your price - yours at no extra cost on top of the total below.</div><ul class="qlist">';
    D.baseadds.forEach(function(b){ h+='<li><b style="color:var(--qforest)">'+b.label+'</b>'+(b.desc?' - <span style="color:var(--qmuted)">'+b.desc+'</span>':'')+'</li>'; });
    return h+'</ul>';
  }
  function inclusionsHtml(){
    if(D.fiber){
      return '<div class="qincl"><div class="qis">Included in your price</div><div class="qih">Everything you get with your '+D.model+'</div>'
        +'<div class="qnar" style="margin-bottom:8px">Your pool arrives complete and swim-ready. Every item below is included - the upgrades come later, and they are optional.</div>'
        +'<div class="qtwo">'
        +'<div><div class="qsec" style="margin-top:0">Structure &amp; shell</div><ul class="qlist">'
          +'<li>Precision-moulded fibreglass shell with a colour-matched gelcoat finish and ceramic-core construction - strong, smooth and naturally algae-resistant</li>'
          +'<li>Non-corrosive composite fibreglass exoskeleton that reinforces the shell and lets it be installed in-ground, semi in-ground or fully above ground</li>'
          +'<li>On above-ground installs your equipment mounts neatly underneath the pool - saving yard space and keeping the plumbing hidden</li>'
          +'<li>25-year structural warranty on the shell, plus a 7-year interior surface warranty</li></ul></div>'
        +'<div><div class="qsec" style="margin-top:0">Plumbing &amp; circulation</div><ul class="qlist">'
          +'<li>AquaStar 7&quot; fibreglass skimmer box, flush-fitted to the shell</li>'
          +'<li>Two AquaStar directional return jets for even circulation and fast water turnover</li>'
          +'<li>AquaStar 2&quot; 3-way and 2-way valves for full control of flow and any future add-ons</li></ul></div></div>'
        +'<div class="qtwo" style="margin-top:6px">'
        +'<div><div class="qsec" style="margin-top:0">Equipment - Essentials package, included</div><ul class="qlist">'
          +'<li>1HP 230V variable-speed high-efficiency pump</li>'
          +'<li>Hayward SwimClear C100S cartridge filter</li>'
          +'<li>Spa Electrics Atom colour LED light with colour controller</li>'
          +'<li>Flippin Frog mineral sanitiser</li></ul></div>'
        +'<div><div class="qsec" style="margin-top:0">Start-up &amp; chemicals</div><ul class="qlist">'
          +'<li>Salt / mineral start-up charge</li>'
          +'<li>Chlorine, stabiliser and full water-balancing chemicals (pH, alkalinity, calcium)</li>'
          +'<li>Complete first fill and water start-up - swim-ready at handover</li></ul></div></div>'
        +'<div class="qtwo" style="margin-top:6px">'
        +'<div><div class="qsec" style="margin-top:0">Your care kit</div><ul class="qlist">'
          +'<li>Telescopic pole with wall &amp; floor brush</li>'
          +'<li>Leaf skimmer net and vacuum head with hose</li>'
          +'<li>Water test kit</li></ul></div>'
        +'<div><div class="qsec" style="margin-top:0">Delivery, install &amp; handover</div><ul class="qlist">'
          +'<li>Delivery, crane set and full installation - excavation, set, plumbing and equipment connection</li>'
          +'<li>Pool bonding and pad-to-pool electrical</li>'
          +'<li>On-site handover with a full demonstration of your equipment</li>'
          +'<li>A simple pool-care guide so you know exactly how to run your pool</li></ul></div></div>'
        + baseAddsHtml() + '</div>';
    }
    return '<div class="qincl"><div class="qis">Included in your price</div><div class="qih">Everything you get with your '+D.model+'</div>'
      +'<div class="qnar" style="margin-bottom:8px">Your pool arrives complete and swim-ready. Every item below is included - the upgrades come later, and they are optional.</div>'
      +'<div class="qtwo">'
      +'<div><div class="qsec" style="margin-top:0">Structure &amp; shell</div><ul class="qlist">'
        +'<li>Engineered pre-cast concrete shell, cast in a controlled factory and delivered and set complete by crane - no liner and no on-site joints to fail</li>'
        +'<li>Monolithic single-piece concrete construction with built-in bench seating</li>'
        +'<li>ecoFINISH interior coating in your choice of colour - Kona Coast, Sahara Sand, Mediterranean Blue, Blue Lagoon, Grey Reef or French Grey</li>'
        +'<li>10-year structural warranty, built for a 30-year service life with normal care</li></ul></div>'
      +'<div><div class="qsec" style="margin-top:0">Plumbing &amp; circulation</div><ul class="qlist">'
        +'<li>Skimmer box set in the best position for your pool - Plungie allows flexible skimmer locations</li>'
        +'<li>Directional return jets for even circulation and fast water turnover</li>'
        +'<li>3-way and 2-way valves for full control of flow and any future add-ons</li>'
        +'<li>Built-in hydrostatic relief valve to protect the shell against ground water</li></ul></div></div>'
      +'<div class="qtwo" style="margin-top:6px">'
      +'<div><div class="qsec" style="margin-top:0">Equipment - standard package, included</div><ul class="qlist">'
        +'<li>High-efficiency circulation pump, sized to your pool</li>'
        +'<li>Hayward SwimClear C150S 150 sq ft cartridge filter</li>'
        +'<li>SP150 multi-colour LED light</li>'
        +'<li>In-line chlorinator / sanitiser to keep the water clean and clear</li></ul></div>'
      +'<div><div class="qsec" style="margin-top:0">Start-up &amp; chemicals</div><ul class="qlist">'
        +'<li>Salt / mineral start-up charge</li>'
        +'<li>Chlorine, stabiliser and full water-balancing chemicals (pH, alkalinity, calcium)</li>'
        +'<li>Complete first fill and water start-up - swim-ready at handover</li></ul></div></div>'
      +'<div class="qtwo" style="margin-top:6px">'
      +'<div><div class="qsec" style="margin-top:0">Your care kit</div><ul class="qlist">'
        +'<li>Telescopic pole with wall &amp; floor brush</li>'
        +'<li>Leaf skimmer net and vacuum head with hose</li>'
        +'<li>Water test kit</li></ul></div>'
      +'<div><div class="qsec" style="margin-top:0">Delivery, install &amp; handover</div><ul class="qlist">'
        +'<li>Delivery, crane set and full installation - excavation, set, plumbing and equipment connection</li>'
        +'<li>Pool bonding and pad-to-pool electrical</li>'
        +'<li>On-site handover with a full demonstration of your equipment</li>'
        +'<li>A simple pool-care guide so you know exactly how to run your pool</li></ul></div></div>'
      + baseAddsHtml() + '</div>';
  }
  function entityHtml(){
    var E=D.entity||{}; if(!E.legal) return ''; var brandName=D.brand||'';
    return '<div class="qent">'
      +'<div class="qentk">Who you are contracting with</div>'
      +'<p>'+brandName+' is a trading name of <b>'+E.legal+'</b>. Both signatures above form an agreement with '+E.legal+' &mdash; not with '+brandName+' &mdash; and '+E.legal+' is the party responsible for performing the work.</p>'
      +'<div class="qentb"><b>'+E.legal+'</b>'
        +'<span>d/b/a '+brandName+'</span>'
        +(E.license?'<span>'+E.license+'</span>':'')
        +(E.address?'<span>'+E.address+'</span>':'')
        +(E.signer?'<span style="margin-top:5px">By: '+E.signer+(E.title?', '+E.title:'')+'</span>':'')
      +'</div></div>';
  }
  function docHtml(){
    var rows='<div class="qr"><span>Your pool, delivered, set and installed<span class="g">'+D.model+' &middot; complete installation'+(inc?' &middot; design + permitting included':'')+'</span></span><b>'+money(D.clientBase)+'</b></div>';
    var svcRows='';
    allItems().forEach(function(it){ if(!picked[it.id])return; var r='<div class="qr"><span>'+it.label+'</span><b>'+(it.price>0?money(it.price):'Included')+'</b></div>'; if(it.svc){ svcRows+=r; } else { rows+=r; } });
    if(svcRows) rows+='<div class="qr" style="border-bottom:0;padding-bottom:0;padding-top:8px"><span style="font-size:10px;letter-spacing:1.6px;text-transform:uppercase;color:var(--qbronze)">Additional services</span><b></b></div>'+svcRows;
    rows+='<div class="qr t"><span>Your total</span><b>'+money(total())+'</b></div>';
    if(!inc && D.dp.amount>0) rows+='<div class="qr"><span style="color:var(--qmuted)">Plus one-time design &amp; permitting fee <span class="g">billed separately</span></span><b>'+money(D.dp.amount)+'</b></div>';
    var optsBlock = optsHtml();
    var dpBox = inc
      ? '<div class="qbox"><div class="k">Design + Permitting</div><div class="big">Included</div><div class="s">Built into your pool price above.</div></div>'
      : '<div class="qbox"><div class="k">Design + Permitting &middot; one-time fee</div><div class="big">'+money(D.dp.amount)+'</div><div class="s">A separate one-time fee, billed on its own. Not part of the pool price above.</div></div>';
    var sig2 = inc
      ? {t:'Authorize Design + Permitting', d:'Design + permitting is included in your price above. Released after the crane walk comes back go; it covers organizing and working the permit only. Third-party professional documents, the survey and the permit fees are separate and remain yours.'}
      : {t:'Sign Design + Permitting &middot; '+money(D.dp.amount), d:'A separate one-time fee. Released after the crane walk comes back go; it covers organizing and working the permit only. Third-party professional documents, the survey and the permit fees are separate and remain yours.'};
    var noteHtml = D.note ? '<div class="qnar" style="margin-bottom:6px">'+D.note.replace(/</g,'&lt;')+'</div>' : '';
    var expHtml = D.expires ? '<div class="qnar" style="color:var(--qmuted);font-size:11.5px">Pricing on this quote is held until '+new Date(D.expires+'T00:00').toLocaleDateString('en-US',{month:'long',day:'numeric',year:'numeric'})+'.</div>' : '';
    var brandName = D.brand; var who = D.client||'you';
    var letter='<div class="qletter">'
      +'<p>'+who+', thank you for having us walk the property. Based on what we saw and what you are imagining, the '+D.model+' is the right fit. This proposal lays out how we get there, what it includes, and the two short steps to start.</p>'
      +'<p style="margin-top:6px">There is one thing we confirm before any design work begins. The shell is set by crane, and until our crane partner has walked the site and verified reach, swing path and clearance, we hold off on the design fee. Crane feasibility is a hard gate. Once it clears, the project moves quickly through design, permitting and install.</p>'
      +'<div class="sig">The '+brandName+' team</div></div>';
    var warrMain = D.fiber ? '25 yr' : '10 yr';
    var warrLbl = D.fiber ? 'structural shell warranty, plus 7-yr interior surface' : 'structural warranty on every install';
    var stats='<div class="qstats">'
      +'<div class="qstat"><div class="big">74%</div><div class="lbl">faster to install than a traditional gunite pool</div></div>'
      +'<div class="qstat"><div class="big">'+warrMain+'</div><div class="lbl">'+warrLbl+'</div></div>'
      +'<div class="qstat"><div class="big">Weeks</div><div class="lbl">from feasibility go to swim-ready, not months</div></div></div>';
    var gate='<div class="qnar">The shell is set by crane over the home. Before any design fee is collected, our crane partner walks the site and returns a written go or no-go on reach, swing path, ground bearing and overhead clearance. If it is a no-go, the project pauses with no fee owed.</div>'
      +'<div class="qgate">'
      +'<div class="qgc"><span class="n">01</span><b>Crane site walk</b>We coordinate the visit. Our crane partner assesses access, reach and overhead clearance over the home.</div>'
      +'<div class="qgc"><span class="n">02</span><b>Feasibility report</b>A written go or no-go, with crane size, set position and any mitigation.</div>'
      +'<div class="qgc"><span class="n">03</span><b>Decision point</b>If go, we move to Design and Permitting. If no-go, the project pauses with no fee owed.</div></div>';
    var designCovers='<ul class="qlist">'
      +'<li>Organizing and working your permit application package through to submission</li>'
      +'<li>Coordinating the survey, engineering, a landscape architect and any stamped drawings with the right professionals (their work is billed separately)</li>'
      +'<li>An in-house concept layout if you would rather not engage a landscape architect; any stamped or engineered drawings are still billed separately</li>'
      +'<li>Managing the process through to scope freeze, the final line-item install proposal with locked numbers</li></ul>';
    var permitsSep='<ul class="qlist">'
      +'<li>The land survey</li>'
      +'<li>Landscape architect, if used</li>'
      +'<li>Designer fees</li>'
      +'<li>Engineer-stamped and any professionally stamped drawings</li>'
      +'<li>County or municipal permit fees and any stormwater plan</li></ul>';
    var drivers='<div class="qtwo">'
      +'<div class="qsc"><b>Crane plan</b>Boom size, swing path over the home, ground bearing.</div>'
      +'<div class="qsc"><b>Site work</b>Excavation, soil or rock, retaining walls, grading.</div>'
      +'<div class="qsc"><b>Decking and finishes</b>Pavers, travertine, coping and waterline tile.</div>'
      +'<div class="qsc"><b>Equipment</b>Eco, salt or smart automation; heater and chiller.</div></div>';
    return '<div class="qdoc"><div class="qdh"><div class="k">Proposal &middot; 2026</div><div class="br">'+brandName+'</div></div><div class="qdb">'
      +'<div class="qsec">'+D.lineLabel+'</div><div class="qh2">A pool is a permanent decision.</div>'
      +'<div class="qmeta">Prepared for <b>'+who+'</b> &middot; '+D.address+' &middot; <b>'+D.model+'</b></div>'
      + noteHtml
      +'<div class="qsec">Welcome</div>'+letter+stats
      + inclusionsHtml()
      +'<div class="qsec">Step one &middot; the gate</div>'+gate
      +'<div class="qsec">Step two &middot; design + permitting</div><div class="qnar">After crane feasibility clears, we sign Design and Permitting. This is a coordination fee. We organize and work the permit through to submission, and coordinate the survey, engineering, a landscape architect and any stamped drawings with the right professionals. Their work, the survey and the permit fees are billed separately and are not part of this fee.</div>'
      + dpBox
      +'<div class="qtwo" style="margin-top:10px"><div><div class="qsec" style="margin-top:0">What this coordination fee covers</div>'+designCovers+'</div><div><div class="qsec" style="margin-top:0">Billed separately</div>'+permitsSep+'</div></div>'
      + (optsBlock ? '<div class="qsec">Add to your project</div><div class="qnar" style="margin-bottom:4px">Optional upgrades and extras. Tick anything you would like and your total updates below.</div>'+optsBlock : '')
      +'<div class="qsec">Your investment</div><div class="qnar" style="margin-bottom:4px">Your pool and everything included above, plus anything you add.</div>'+rows
      +'<div class="qnar" style="color:var(--qmuted);font-size:11.5px;margin-top:5px"><b style="color:var(--qforest)">Electrical note:</b> this quote covers the pool bonding and the electrical run from the equipment pad to the pool. The power supply to the pad itself, the house electrical, any increase in amperage to the home, and the sub-panel or switchboard are not included. That is assessed on site, may need its own permit, and is quoted separately.</div>'
      +'<div class="qsec">What drives the final scope</div>'+drivers
      +'<div class="qsec">The next step &middot; two signatures</div>'
      +'<div class="qsig"><span class="n">01</span><span class="t">Agree to this proposal &middot; authorize crane feasibility</span><div class="d">You agree to the configuration and total above, and authorize the no-cost crane feasibility walk. Nothing is due at this signature.</div></div>'
      +'<div class="qsig"><span class="n">02</span><span class="t">'+sig2.t+'</span><div class="d">'+sig2.d+'</div></div>'
      + entityHtml()
      + expHtml
      +'</div></div>';
  }
  function syncForm(){
    if(!formId) return; var f=document.getElementById(formId); if(!f) return;
    f.querySelectorAll('input[name="opt[]"]').forEach(function(x){x.remove();});
    Object.keys(picked).forEach(function(id){ if(picked[id]){ var i=document.createElement('input'); i.type='hidden'; i.name='opt[]'; i.value=id; f.appendChild(i);} });
  }
  function paint(){
    root.innerHTML = docHtml();
    root.querySelectorAll('[data-opt]').forEach(function(c){ c.addEventListener('change', function(){
      var id=c.getAttribute('data-opt'); picked[id]=c.checked;
      var it=allItems().find(function(x){return x.id===id;});
      if(c.checked){ (it.excludes||[]).forEach(function(x){ picked[x]=false; }); (it.autoadd||[]).forEach(function(x){ picked[x]=true; }); } else if(it){ (it.autoadd||[]).forEach(function(x){ picked[x]=false; }); }
      paint();
    }); });
    syncForm();
  }
  window.__quoteSync = syncForm;
  paint();
})();
</script>
<?php
  return ob_get_clean();
}

// ---- client render (call from job.php body when $isClient) ----
function quote_render_client($job, $b, $files, $qErr = '', $qOk = false){
  $q = quote_get($job);
  if (!$q || !in_array($q['status'] ?? '', ['published','approved'], true)) return;
  $approved = ($q['status'] === 'approved') && !empty($q['approval']);
  $exp = quote_expired($q);
  echo quote_doc_css();
  ?>
  <div class="shead gold" id="quotebox">Proposal<span class="spill">Private to you</span></div>
  <div class="sbody qb">
  <?php
  // A price with no dates is only half an answer, so the same timeline the client sees
  // on their project page rides along inside the proposal. render_gantt() hands back an
  // empty string when nothing is dated yet, which is the signal to show nothing at all.
  $qGantt = (!empty($job['schedule']) && function_exists('render_gantt')) ? render_gantt($job) : '';
  if ($qGantt !== ''){ ?>
  <style>
  .qgantt{border:1px solid var(--line,#e4e0d8);border-radius:10px;padding:12px 14px 14px;margin:0 0 16px;background:var(--ivory,#faf8f4)}
  .qgh{font-size:12px;letter-spacing:.08em;text-transform:uppercase;color:var(--muted,#857f72);font-weight:700;margin-bottom:9px}
  .qgn{font-size:12.5px;line-height:1.45;color:var(--muted,#857f72);margin-top:11px}
  </style>
  <div class="qgantt">
    <div class="qgh">Your timeline</div>
    <?=$qGantt?>
    <div class="qgn">These are the dates we are working to. They move with weather, inspections and material lead times, and this page updates as they firm up.</div>
  </div>
  <?php } ?>
  <?php if ($qOk){ ?><div class="gbanner">Your selection is signed and locked - thank you! <?=esc($b['name'])?> has been notified and will be in touch with the next step.</div><?php } ?>
  <?php if ($qErr){ ?><div class="gbanner" style="background:#7c2d21"><?=esc($qErr)?></div><?php } ?>

  <?php if ($approved){ $a = $q['approval']; ?>
    <div class="apok" style="font-size:15px">&#10003; Approved and signed by <b><?=esc($a['name'])?></b> on <?=esc($a['date'])?> at <b><?=money_fmt((float)$a['total'])?></b>. <?=esc($b['name'])?> will be in touch with the design + permitting agreement.
      <div style="font-size:12.5px;color:var(--muted);margin-top:6px;line-height:1.5">Agreement with <b><?=esc($a['entity']['legal'] ?? quote_entity()['legal'])?></b>, trading as <?=esc($b['name'])?><?php $al=$a['entity']['license'] ?? quote_entity()['license']; echo $al!=='' ? ' &middot; ' . esc($al) : ''; ?>.</div>
    </div>
    <div class="moneycard" style="border-radius:14px;border-top:1px solid var(--line)">
      <div class="mline"><span>Your pool, delivered, set and installed<span class="md2"><?=esc($q['model_label'] ?? '')?><?= ($a['dp_mode'] ?? 'separate')==='included' ? ' · design + permitting included' : '' ?></span></span><b><?=money_fmt((float)($a['client_base'] ?? 0))?></b></div>
      <?php foreach (($q['items'] ?? []) as $it){ if (!in_array($it['id'], $a['ids'] ?? [], true)) continue; ?>
      <div class="mline"><span><?=esc($it['label'])?></span><b><?=(float)$it['price'] > 0 ? money_fmt((float)$it['price']) : 'Included'?></b></div>
      <?php } ?>
      <div class="mline total" style="border-bottom:0;border-top:2px solid var(--forest)"><span>Your total</span><b><?=money_fmt((float)($a['total'] ?? 0))?></b></div>
      <?php if (($a['dp_mode'] ?? 'separate') !== 'included' && (float)($a['dp_amount'] ?? 0) > 0){ ?>
      <div class="mline" style="border-top:0"><span style="color:var(--muted);font-size:12.5px">Plus a one-time design &amp; permitting fee, billed separately</span><b style="font-size:14px"><?=money_fmt((float)$a['dp_amount'])?></b></div>
      <?php } ?>
    </div>
  <?php } elseif ($exp){ ?>
    <div class="apnote" style="margin-top:4px">This quote has expired. Call or text <?=esc($b['phone'])?> and we will refresh the pricing for you.</div>
  <?php } else { ?>
    <p style="font-size:14.5px;color:var(--muted);margin:0 2px 8px;line-height:1.6">Tick the options you would like - the total and the proposal below update as you go. When you are happy, sign at the bottom to approve. We walk through everything together before any work starts.</p>
    <div id="qroot"></div>
    <?=quote_doc_js('qroot', quote_js_data($job, $q, true), 'quoteform')?>
    <form method="post" action="job.php" class="apform" id="quoteform">
      <input type="hidden" name="act" value="quote_approve">
      <input type="hidden" name="j" value="<?=esc($job['slug'])?>">
      <input type="hidden" name="k" value="<?=esc($job['clientkey'])?>">
      <input type="hidden" name="sig" class="sigdata" value="">
      <div class="apcard" style="margin-top:12px">
        <div class="apt">&#9997;&#65039; Approve &amp; sign</div>
        <div class="aps">Signing here agrees to the proposal above and authorizes the no-cost crane feasibility walk. Nothing is due at this signature.</div>
        <?php $ent = quote_entity(); ?>
        <div class="aps" style="margin-top:6px;padding:9px 11px;background:var(--paper);border:1px solid var(--line);border-left:3px solid var(--forest);border-radius:8px">
          You are entering into this agreement with <b><?=esc($ent['legal'])?></b>, trading as <?=esc($b['name'])?><?=$ent['license']!=='' ? ' &middot; ' . esc($ent['license']) : ''?>. <?=esc($ent['legal'])?> is the contracting party responsible for the work.
        </div>
        <input type="text" name="name" placeholder="Your full name" value="<?=esc(function_exists('tc1_viewer_name') ? tc1_viewer_name($job, (string)($job['client'] ?? '')) : ($job['client'] ?? ''))?>" style="width:100%;padding:11px 12px;border:1px solid var(--line);border-radius:9px;font:inherit;font-size:16px;background:var(--paper);margin-top:10px">
        <div class="sigwrap">
          <div class="sigrel">
            <canvas class="sigpad" width="600" height="180"></canvas>
            <div class="sigghost"><span class="x">&#10007;</span> Sign here</div>
          </div>
          <div class="sighint">Sign above with your finger or mouse &nbsp;&middot;&nbsp; <button type="button" class="apclear sigclear">Clear</button></div>
        </div>
        <div class="sigerr" style="display:none;color:#7c2d21;font-size:13.5px;margin-top:6px">Please draw your signature first.</div>
        <div style="margin-top:10px"><button class="apbtn">I approve and sign this proposal</button></div>
      </div>
    </form>
    <script>
    (function(){
      var f = document.getElementById('quoteform'); if (!f) return;
      var cv = f.querySelector('.sigpad'), ctx = cv.getContext('2d'), drawing=false, strokes=0;
      ctx.lineWidth=2.5; ctx.lineCap='round'; ctx.strokeStyle='#1b2a22';
      var ghost=f.querySelector('.sigghost');
      function pos(e){ var r=cv.getBoundingClientRect(); var t=e.touches?e.touches[0]:e; return [(t.clientX-r.left)*(cv.width/r.width),(t.clientY-r.top)*(cv.height/r.height)]; }
      function start(e){ e.preventDefault(); drawing=true; if(ghost)ghost.style.display='none'; var p=pos(e); ctx.beginPath(); ctx.moveTo(p[0],p[1]); }
      function move(e){ if(!drawing)return; e.preventDefault(); var p=pos(e); ctx.lineTo(p[0],p[1]); ctx.stroke(); strokes++; }
      function end(){ drawing=false; }
      cv.addEventListener('mousedown',start); cv.addEventListener('mousemove',move); window.addEventListener('mouseup',end);
      cv.addEventListener('touchstart',start,{passive:false}); cv.addEventListener('touchmove',move,{passive:false}); cv.addEventListener('touchend',end);
      f.querySelector('.sigclear').addEventListener('click',function(){ ctx.clearRect(0,0,cv.width,cv.height); strokes=0; if(ghost)ghost.style.display='flex'; });
      f.addEventListener('submit',function(e){
        if(window.__quoteSync)window.__quoteSync();
        if(strokes<5){ e.preventDefault(); f.querySelector('.sigerr').style.display='block'; return; }
        f.querySelector('.sigdata').value = cv.toDataURL('image/png');
      });
    })();
    </script>
  <?php } ?>
  </div><!-- /quote sbody -->
  <?php
}
