<?php
// roof.php - the roofing tab on a job: locate the house, measure the roof from
// Google, price the tiers and options, write the quote, publish it.
// v1, 2026-09-07. Sales can measure and save a draft; only Owner publishes.
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/quote_lib.php';
require_once __DIR__ . '/roof_lib.php';
require_admin();

$slug = $_REQUEST['job'] ?? '';
$job = load_job($slug);
if (!$job){ header('Location: admin.php'); exit; }
if (function_exists('user_can_open_job') && !user_can_open_job($job)) { http_response_code(403); exit('This job is not yours to open.'); }
$b = job_brand($job);
$cat = roof_catalog();
$csrf = csrf_token();
$flash = $_SESSION['wp_flash'] ?? ''; unset($_SESSION['wp_flash']);
$ok = function($m){ $_SESSION['wp_flash'] = $m; };
$self = 'roof.php?job=' . urlencode($job['slug']);
$who = function_exists('portal_actor_name') ? portal_actor_name() : 'Owner';

$act = $_POST['act'] ?? '';
if ($act !== ''){
  csrf_check();

  if ($act === 'r_measure'){
    $addr = trim((string)($_POST['address'] ?? ($job['address'] ?? '')));
    if ($addr === '') $ok('Type the property address first.');
    else {
      $g = roof_geocode($addr);
      if (empty($g['ok'])) $ok($g['error']);
      else {
        $job['address'] = $g['formatted'];
        $pc = roof_property_check_build($job, $g); $pc['checked_by'] = $who;
        $job['property_check'] = $pc;
        $s = roof_solar($g['lat'], $g['lng'], 'MEDIUM');
        if (empty($s['ok'])) { $job['roof']['solar_error'] = $s['error']; unset($job['roof']['sheet']); $ok('Located the house, but ' . $s['error']); }
        else {
          $sheet = roof_sheet_from_solar($s['raw'], (float)($_POST['waste'] ?? $cat['waste_pct']));
          $sheet['layers'] = max(1, (int)($_POST['layers'] ?? 1)); $sheet['storeys'] = max(1, (int)($_POST['storeys'] ?? 1));
          $job['roof']['sheet'] = $sheet; $job['roof']['solar_raw_planes'] = count($sheet['planes']); unset($job['roof']['solar_error']);
          $ok('Measured: ' . count($sheet['planes']) . ' roof planes, ' . $sheet['squares'] . ' squares (' . $sheet['squares_order'] . ' to order with waste). Imagery ' . $sheet['imagery_quality'] . ', ' . $sheet['imagery_date'] . '. Check the linear feet and penetrations below.');
        }
        log_activity($job, 'quote', 'Roof measured from the aerial for ' . $g['formatted'], $who);
        save_job($job);
      }
    }
  }

  if ($act === 'r_sheet'){
    $sheet = $job['roof']['sheet'] ?? ['source' => 'manual', 'planes' => []];
    foreach (['ridge_lf','hip_lf','valley_lf','eave_lf','rake_lf','penetrations','layers','storeys'] as $k) $sheet[$k] = max(0, (int)($_POST[$k] ?? 0));
    $sheet['waste_pct'] = max(0, min(30, (float)($_POST['waste_pct'] ?? 12)));
    if (isset($_POST['squares_manual']) && (float)$_POST['squares_manual'] > 0) { $sheet['squares'] = round((float)$_POST['squares_manual'], 1); $sheet['surface_sqft'] = round($sheet['squares'] * 100); $sheet['source'] = ($sheet['source'] ?? '') === 'solar' ? 'solar, adjusted' : 'manual'; }
    if (isset($_POST['pitch_main']) && (float)$_POST['pitch_main'] > 0) $sheet['pitch_main'] = (float)$_POST['pitch_main'];
    $sheet['squares_order'] = round(($sheet['squares'] ?? 0) * (1 + $sheet['waste_pct'] / 100), 1);
    $job['roof']['sheet'] = $sheet;
    $job['property_check']['parcel'] = trim((string)($_POST['parcel'] ?? ''));
    $job['property_check']['owner_of_record'] = trim((string)($_POST['owner_of_record'] ?? ''));
    $job['roof']['sold_by'] = trim((string)($_POST['sold_by'] ?? ''));
    if (user_can('manage_users') && isset($_POST['sales_uid'])){
      // Owner assigns (or clears) the salesperson whose login may open this job.
      $su = (string)$_POST['sales_uid']; $found = null;
      foreach (users_sales() as $cand) if ($cand['id'] === $su) $found = $cand;
      if ($found){ $job['sales_uid'] = $found['id']; $job['sales_email'] = user_norm_email($found['email'] ?? ''); $job['sales_name'] = $found['name'] ?? ''; if ($job['roof']['sold_by'] === '') $job['roof']['sold_by'] = $found['name'] ?? ''; }
      elseif ($su === '') unset($job['sales_uid'], $job['sales_email'], $job['sales_name']);
    }
    if (function_exists('user_claim_job')) user_claim_job($job);
    save_job($job); $ok('Measurement sheet saved. ' . $sheet['squares_order'] . ' squares to order.');
  }

  if ($act === 'r_sections'){
    $secs = [];
    foreach ((array)($_POST['sec_L'] ?? []) as $i => $L){ $L = (float)$L; $W = (float)($_POST['sec_W'][$i] ?? 0); if ($L <= 0 || $W <= 0) continue;
      $secs[] = ['name' => trim((string)($_POST['sec_name'][$i] ?? '')), 'L' => $L, 'W' => $W, 'rise' => (float)($_POST['sec_rise'][$i] ?? 6), 'shape' => in_array($_POST['sec_shape'][$i] ?? '', ['gable','hip','shed'], true) ? $_POST['sec_shape'][$i] : 'gable', 'oh' => (float)($_POST['sec_oh'][$i] ?? 1)]; }
    if (!$secs) $ok('Enter at least one section with a length and a width.');
    else { $keep = $job['roof']['sheet'] ?? []; $sheet = roof_sheet_from_sections($secs, (float)($keep['waste_pct'] ?? $cat['waste_pct'])); foreach (['penetrations','layers','storeys','valley_lf'] as $k) if (isset($keep[$k])) $sheet[$k] = $keep[$k]; $sheet['pitch_main'] = $secs[0]['rise'];
      $job['roof']['sheet'] = $sheet; save_job($job); $ok('Measured from dimensions: ' . $sheet['squares'] . ' squares, ' . $sheet['squares_order'] . ' to order.'); }
  }

  if ($act === 'r_trace'){
    $facets = json_decode((string)($_POST['facets'] ?? '[]'), true); $lines = json_decode((string)($_POST['lines'] ?? '[]'), true); $fpp = (float)($_POST['ft_per_px'] ?? 0);
    if (!is_array($facets) || !$facets || $fpp <= 0) $ok('Trace at least one facet first.');
    else { $keep = $job['roof']['sheet'] ?? []; $sheet = roof_sheet_from_trace($facets, $fpp, is_array($lines) ? $lines : [], (float)($keep['waste_pct'] ?? $cat['waste_pct'])); foreach (['penetrations','layers','storeys','imagery_date','imagery_quality'] as $k) if (isset($keep[$k])) $sheet[$k] = $keep[$k]; $sheet['pitch_main'] = $facets[0]['rise'] ?? 6;
      $job['roof']['sheet'] = $sheet; save_job($job); $ok('Measured from your trace: ' . $sheet['squares'] . ' squares, ' . $sheet['squares_order'] . ' to order.'); }
  }

  if ($act === 'r_quote'){
    $sheet = $job['roof']['sheet'] ?? null;
    if (!$sheet || empty($sheet['squares'])) $ok('Measure the roof first.');
    else {
      $sel = ['tier' => (string)($_POST['tier'] ?? 'better'), 'colour' => (string)($_POST['colour'] ?? ''), 'included' => [], 'optional' => [], 'menu' => [],
        'deck_rate' => money_num($_POST['deck_rate'] ?? $cat['deck_sheet_rate']), 'sq_rate' => money_num($_POST['sq_rate'] ?? $cat['sq_rate']), 'sold_by' => trim((string)($_POST['sold_by'] ?? ($job['roof']['sold_by'] ?? ''))), 'note' => trim(mb_substr((string)($_POST['note'] ?? ''), 0, 1500))];
      foreach ($cat['options'] as $o) { $p = $_POST['place'][$o['id']] ?? 'off'; if ($p === 'included') $sel['included'][] = $o['id']; elseif ($p === 'optional') $sel['optional'][] = $o['id']; elseif ($p === 'menu') $sel['menu'][] = $o['id']; }
      if (trim((string)($_POST['ins_insurer'] ?? '')) !== '') $sel['insurance'] = ['insurer' => trim((string)$_POST['ins_insurer']), 'claim' => trim((string)($_POST['ins_claim'] ?? '')), 'rcv' => money_num($_POST['ins_rcv'] ?? '0'), 'deductible' => money_num($_POST['ins_deductible'] ?? '0')];
      if ($sel['sold_by'] === '' && user_role() === 'sales') $sel['sold_by'] = user_display_name();   // a salesperson's quote is theirs
      if (function_exists('user_claim_job')) user_claim_job($job);
      $err = roof_quote_write($job, $sheet, $sel);
      if ($err) $ok($err); else { log_activity($job, 'quote', 'Roofing quote written from the measurement (' . $cat['tiers'][$sel['tier']]['label'] . ' tier recommended)', $who); save_job($job); $ok('Quote saved as a draft. Preview it, then publish.'); }
    }
  }

  if ($act === 'r_publish'){
    if (!user_can('publish_quote')) { $ok('Only the Owner can publish a quote. It is saved as a draft and ' . ($who) . ' has been noted as the seller.'); }
    else {
      $q = $job['quote'] ?? null;
      $warn = roof_property_warnings($job);
      if (!$q || ($q['line'] ?? '') !== 'roof') $ok('Write the roofing quote first.');
      elseif (($q['status'] ?? '') === 'approved') $ok('Already approved and locked.');
      elseif ($warn && empty($_POST['override'])) $ok('Not published: ' . implode(' ', $warn) . ' Tick "publish anyway" if you have checked these.');
      else {
        $q['status'] = 'published'; $q['published'] = date('M j, Y'); $q['published_ts'] = date('Y-m-d'); $q['expires'] = date('Y-m-d', strtotime('+' . (int)($q['validity_days'] ?? 30) . ' days'));
        $job['quote'] = $q;
        log_activity($job, 'send', 'You published the roofing quote', $who); save_job($job);
        $mailed = false;
        if (!empty($_POST['email_client'])){
          [$job, $ch] = ensure_job_links($job); if ($ch) save_job($job);
          $url = short_url($job['links']['client'] ?? '');
          $mailed = portal_notify_client($job, 'Your roof quote is ready - ' . $job['name'], "Your roof quote is ready on your project page.\n\nFirst, please confirm the house in the two pictures is yours. Then choose your shingle and any extras, and sign on the page.\n\nOpen your quote: $url",
            ['heading' => $b['name'], 'sub' => 'Your roof quote is ready', 'rows' => ['Project' => $job['name'], 'Roof' => $q['model_label']], 'cta' => [$url, 'Open your quote'], 'note' => 'Pricing is held for ' . (int)($q['validity_days'] ?? 30) . ' days.']);
        }
        $ok('Quote published - live on the client page.' . ($mailed ? ' The client got an email with their link.' : ''));
      }
    }
  }

  if ($act === 'r_unpublish'){ if (!empty($job['quote']) && ($job['quote']['status'] ?? '') === 'published'){ $job['quote']['status'] = 'draft'; save_job($job); $ok('Quote taken off the client page.'); } }

  if ($act === 'r_catalog' && user_can('edit_catalog')){
    $c = $cat;
    foreach ($c['tiers'] as $tid => &$t){ $t['per_sq'] = money_num($_POST['tier_per_sq'][$tid] ?? $t['per_sq']); $t['warranty_years'] = (int)($_POST['tier_wy'][$tid] ?? $t['warranty_years']); } unset($t);
    foreach (['tearoff_per_sq','tearoff_extra_layer_per_sq','steep_per_sq','two_storey_per_sq','permit_fee','deck_sheet_rate','sq_rate'] as $k) $c[$k] = money_num($_POST['cat'][$k] ?? $c[$k]);
    $c['waste_pct'] = (float)($_POST['cat']['waste_pct'] ?? $c['waste_pct']); $c['steep_from_rise'] = (float)($_POST['cat']['steep_from_rise'] ?? $c['steep_from_rise']);
    foreach ($c['options'] as &$o){ if (isset($_POST['opt_rate'][$o['id']])) $o['rate'] = money_num($_POST['opt_rate'][$o['id']]); } unset($o);
    $c['colours'] = array_values(array_filter(array_map('trim', explode(',', (string)($_POST['colours'] ?? implode(',', $c['colours']))))));
    roof_catalog_save($c); $ok('Roofing rates saved.');
  }
  header("Location: $self"); exit;
}

// ---------- view ----------
$sheet = $job['roof']['sheet'] ?? null;
$pc = $job['property_check'] ?? null;
$q = $job['quote'] ?? null; $isRoofQ = is_array($q) && ($q['line'] ?? '') === 'roof';
$status = $isRoofQ ? ($q['status'] ?? 'draft') : 'none';
$rf = $q['roof'] ?? [];
$warn = roof_property_warnings($job);
$placeSaved = [];
if ($isRoofQ) { foreach (($q['baseadds'] ?? []) as $x) $placeSaved[$x['id']] = 'included'; foreach (($q['items'] ?? []) as $x) if (empty($x['tier'])) $placeSaved[$x['id']] = 'optional'; foreach (($q['client_menu'] ?? []) as $x) $placeSaved[$x['id']] = 'menu'; }
else foreach ($cat['options'] as $o) $placeSaved[$o['id']] = $o['default'] ?? 'off';
?>
<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">
<title>Roof - <?=esc($job['name'])?></title>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500;600&family=Jost:wght@400;500;600&display=swap" rel="stylesheet">
<?php if (is_file(__DIR__ . '/portal_theme.css')) echo '<link rel="stylesheet" href="portal_theme.css?v=' . filemtime(__DIR__ . '/portal_theme.css') . '">'; ?>
<style>
:root{--forest:#2c6437;--ivory:#f6f2ea;--paper:#fbf9f4;--sand:#ece4d6;--ink:#23271f;--muted:#6b6f64;--line:#e0d8c8;--bronze:#b08850;--gold:#d8b878;--red:#a33b2e}
*{box-sizing:border-box}body{margin:0;font-family:Jost,sans-serif;background:var(--ivory);color:var(--ink);font-size:16px;line-height:1.5}
main{max-width:1120px;margin:0 auto;padding:18px 16px 60px}
h2{font-family:'Cormorant Garamond',serif;font-size:22px;font-weight:600;margin:18px 0 8px}
.card{background:var(--paper);border:1px solid var(--line);border-radius:12px;padding:16px;margin-bottom:14px}
label{font-size:12px;color:var(--muted);display:block;margin:8px 0 3px;font-weight:500}
input[type=text],input[type=number],select,textarea{width:100%;padding:0 11px;min-height:44px;border:1px solid var(--line);border-radius:6px;font:inherit;font-size:15px;background:#fff}
textarea{padding:10px 11px;min-height:70px}
button,.btn{display:inline-flex;align-items:center;background:var(--forest);color:#fff;border:1px solid var(--forest);border-radius:12px;padding:0 16px;min-height:44px;font:inherit;font-size:15px;font-weight:500;cursor:pointer;text-decoration:none}
button.ghost,.btn.ghost{background:transparent;color:var(--forest)}button.small{min-height:36px;padding:0 12px;font-size:14px;border-radius:6px}
.flash{position:fixed;top:12px;left:50%;transform:translateX(-50%);z-index:999;max-width:92vw;background:#25502a;color:#fff;border-radius:10px;padding:12px 20px;font-size:15px;box-shadow:0 4px 18px rgba(27,42,34,.35)}
.jobctx{display:flex;align-items:center;gap:12px;flex-wrap:wrap;background:var(--sand);border-bottom:1px solid var(--line);padding:9px 18px;font-size:14px}.jobctx a{color:var(--forest);text-decoration:none}
.cols{display:grid;grid-template-columns:1.1fr .9fr;gap:16px;align-items:start}@media(max-width:900px){.cols{grid-template-columns:1fr}}
.imgs{display:grid;grid-template-columns:1fr 1fr;gap:8px}.imgs img{width:100%;aspect-ratio:4/3;object-fit:cover;border-radius:8px;background:var(--sand)}
.g2{display:grid;grid-template-columns:1fr 1fr;gap:8px}.g3{display:grid;grid-template-columns:1fr 1fr 1fr;gap:8px}.g4{display:grid;grid-template-columns:repeat(4,1fr);gap:8px}
.muted{color:var(--muted);font-size:14px}.chip{display:inline-block;font-size:12px;font-weight:500;letter-spacing:.5px;text-transform:uppercase;padding:3px 9px;border-radius:20px;border:1px solid var(--line);background:#fff;color:var(--muted)}
.chip.ok{border-color:#bcd6bc;color:var(--forest);background:#eef5ee}.chip.warn{border-color:#dfc9a2;color:#7d5b2a;background:#f3ead9}
table.t{width:100%;border-collapse:collapse;font-size:14px}table.t th{text-align:left;font-size:12px;letter-spacing:.5px;text-transform:uppercase;color:var(--muted);padding:6px 8px;border-bottom:1px solid var(--line);font-weight:500}table.t td{padding:7px 8px;border-bottom:1px solid var(--line);vertical-align:middle;font-variant-numeric:tabular-nums}
.warn{background:#f3ead9;border:1px solid #dfc9a2;border-radius:10px;padding:10px 14px;font-size:14px;color:#5a4120;margin-bottom:10px}
.tier{border:1px solid var(--line);border-radius:12px;padding:12px 14px;background:#fff;cursor:pointer}.tier.on{border-color:var(--forest);box-shadow:0 0 0 2px #e9f2ea}.tier .v{font-family:'Cormorant Garamond',serif;font-size:24px;font-weight:600}
.opt{display:grid;grid-template-columns:1fr 100px 260px;gap:10px;align-items:center;padding:8px 0;border-top:1px solid var(--line);font-size:14px}.opt:first-child{border-top:0}
.seg{display:inline-flex;border:1px solid var(--line);border-radius:6px;overflow:hidden}.seg label{margin:0;font-size:13px;color:var(--ink)}.seg label input{display:none}.seg label span{display:inline-block;padding:7px 9px;cursor:pointer}.seg label input:checked+span{background:var(--forest);color:#fff}
.modes{display:flex;gap:6px;margin-bottom:10px}.modes button{border-radius:6px;min-height:38px}.modes button.on{background:var(--forest);color:#fff}
.mode{display:none}.mode.on{display:block}
.trace{position:relative;border-radius:8px;overflow:hidden;background:var(--sand);aspect-ratio:4/3;cursor:crosshair;user-select:none}.trace img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover}.trace svg{position:absolute;inset:0;width:100%;height:100%}
.status{font-size:12px;letter-spacing:.6px;text-transform:uppercase;padding:4px 11px;border-radius:20px;font-weight:600}.st-none{background:var(--sand)}.st-draft{background:#f3e3c3;color:#7a5a25}.st-published{background:#dbe7f5;color:#1d4e89}.st-approved{background:#d9ead9;color:#1d4020}
</style></head><body>
<?php portal_nav('jobs'); ?>
<div class="jobctx"><a href="admin.php?job=<?=urlencode($job['slug'])?>">&larr; Back to the job</a><span style="font-weight:600">&#127968; Roof &mdash; <?=esc($job['name'])?></span><span class="status st-<?=esc($status)?>"><?=$status === 'none' ? 'no quote yet' : esc($status)?></span><?php if (!empty($job['roof']['sold_by'])) echo '<span class="muted">sold by ' . esc($job['roof']['sold_by']) . '</span>'; ?></div>
<?php if ($flash){ ?><div class="flash" id="flash"><?=esc($flash)?></div><script>setTimeout(function(){var f=document.getElementById('flash');if(f)f.remove();},6000);</script><?php } ?>
<main>
<?php if (!roof_ready()){ ?><div class="warn"><b>No Google Maps key in config.php.</b> Add <code>define('GOOGLE_MAPS_KEY', '…');</code> (Geocoding, Solar, Static Maps and Street View enabled on it, restricted to this site) and this screen comes alive. Dimensions and tracing work without it.</div><?php } ?>

<!-- 0 · locate and measure -->
<div class="cols"><div>
<h2>0 &middot; Locate the house</h2>
<div class="card"><form method="post"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="act" value="r_measure">
  <label>Property address</label><input type="text" name="address" value="<?=esc($job['address'] ?? '')?>" placeholder="Street, city, state ZIP">
  <div class="g3"><div><label>Layers to tear off</label><input type="number" name="layers" value="<?=(int)($sheet['layers'] ?? 1)?>" min="1" max="3"></div><div><label>Storeys</label><input type="number" name="storeys" value="<?=(int)($sheet['storeys'] ?? 1)?>" min="1" max="3"></div><div><label>Waste %</label><input type="number" name="waste" value="<?=esc((string)($sheet['waste_pct'] ?? $cat['waste_pct']))?>" min="0" max="30"></div></div>
  <div style="margin-top:10px;display:flex;gap:8px;flex-wrap:wrap"><button <?=roof_ready() ? '' : 'disabled'?>>Locate &amp; measure from Google</button><span class="muted" style="align-self:center">Geocodes the address, pulls every roof plane with its pitch and area, and fetches the two pictures.</span></div>
</form></div>
<?php if ($pc){ ?>
<div class="card"><div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap"><b><?=esc($pc['address'])?></b><span class="chip <?=!empty($pc['precise']) ? 'ok' : 'warn'?>"><?=!empty($pc['precise']) ? 'rooftop match' : 'approximate'?></span></div>
  <div class="imgs" style="margin-top:8px"><img src="<?=esc($pc['aerial'])?>" alt="Aerial"><img src="<?=esc($pc['streetview'])?>" alt="Street view"></div>
  <div class="muted" style="margin-top:6px">Located by <?=esc($pc['checked_by'] ?? '')?> · <?=esc(date('M j, Y g:i A', (int)($pc['checked_ts'] ?? time())))?><?php if (!empty($pc['client_confirmed'])) echo ' · <b style="color:var(--forest)">client confirmed ' . esc($pc['client_confirmed']['date'] ?? '') . '</b>'; ?></div>
  <?php foreach ($warn as $w) echo '<div class="warn" style="margin-top:8px">' . esc($w) . '</div>'; ?>
</div>
<?php } ?>
</div><div>
<h2>Measurement sheet</h2>
<div class="card"><form method="post"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="act" value="r_sheet">
  <?php if ($sheet){ ?>
  <div class="muted">Source: <b><?=esc($sheet['source'] ?? '')?></b><?php if (!empty($sheet['imagery_quality'])) echo ' · imagery ' . esc($sheet['imagery_quality']) . ' · ' . esc($sheet['imagery_date'] ?? ''); ?></div>
  <?php if (!empty($sheet['planes'])){ ?><table class="t" style="margin-top:6px"><thead><tr><th>Plane</th><th>Pitch</th><th>Faces</th><th style="text-align:right">Footprint</th><th style="text-align:right">Surface</th></tr></thead><tbody>
  <?php foreach ($sheet['planes'] as $p){ ?><tr><td><?=esc($p['name'])?></td><td><?=esc((string)$p['rise'])?>/12 · <?=esc((string)$p['pitch_deg'])?>°</td><td><?=esc($p['facing'])?></td><td style="text-align:right"><?=number_format($p['ground'])?></td><td style="text-align:right"><?=number_format($p['surface'])?></td></tr><?php } ?>
  <tr style="font-weight:600"><td colspan="3">Whole roof</td><td style="text-align:right"><?=number_format((float)$sheet['ground_sqft'])?></td><td style="text-align:right"><?=number_format((float)$sheet['surface_sqft'])?> sq ft</td></tr></tbody></table><?php } ?>
  <div class="g3"><div><label>Squares (edit to override)</label><input type="number" step="0.1" name="squares_manual" value="<?=esc((string)$sheet['squares'])?>"></div><div><label>Main pitch, rise/12</label><input type="number" step="0.5" name="pitch_main" value="<?=esc((string)($sheet['pitch_main'] ?? ''))?>"></div><div><label>Waste %</label><input type="number" step="1" name="waste_pct" value="<?=esc((string)$sheet['waste_pct'])?>"></div></div>
  <div class="g4"><div><label>Ridge lf</label><input type="number" name="ridge_lf" value="<?=(int)$sheet['ridge_lf']?>"></div><div><label>Hips lf</label><input type="number" name="hip_lf" value="<?=(int)$sheet['hip_lf']?>"></div><div><label>Valleys lf</label><input type="number" name="valley_lf" value="<?=(int)$sheet['valley_lf']?>"></div><div><label>Eaves lf</label><input type="number" name="eave_lf" value="<?=(int)$sheet['eave_lf']?>"></div></div>
  <div class="g4"><div><label>Rakes lf</label><input type="number" name="rake_lf" value="<?=(int)$sheet['rake_lf']?>"></div><div><label>Penetrations</label><input type="number" name="penetrations" value="<?=(int)$sheet['penetrations']?>"></div><div><label>Layers</label><input type="number" name="layers" value="<?=(int)$sheet['layers']?>"></div><div><label>Storeys</label><input type="number" name="storeys" value="<?=(int)$sheet['storeys']?>"></div></div>
  <div style="font-family:'Cormorant Garamond',serif;font-size:22px;margin-top:10px"><b><?=esc((string)$sheet['squares_order'])?> squares to order</b> <span class="muted" style="font-family:Jost;font-size:14px">= <?=esc((string)$sheet['squares'])?> + <?=esc((string)$sheet['waste_pct'])?>% waste</span></div>
  <?php } else { ?><div class="muted">Nothing measured yet. Use Google above, or the dimensions or trace below.</div><input type="hidden" name="squares_manual" value=""><?php } ?>
  <div class="g2"><div><label>Assessor parcel #</label><input type="text" name="parcel" value="<?=esc($pc['parcel'] ?? '')?>"></div><div><label>Owner of record (assessor)</label><input type="text" name="owner_of_record" value="<?=esc($pc['owner_of_record'] ?? '')?>" placeholder="checked against the client's surname"></div></div>
  <label>Sold by</label><input type="text" name="sold_by" value="<?=esc($job['roof']['sold_by'] ?? (user_role() === 'sales' ? user_display_name() : ''))?>">
  <?php if (user_can('manage_users') && function_exists('users_sales')){ $sl = users_sales(); ?>
  <label>Salesperson login on this job</label>
  <select name="sales_uid"><option value="">&mdash; none (office job) &mdash;</option><?php foreach ($sl as $su) echo '<option value="' . esc($su['id']) . '"' . (($job['sales_uid'] ?? '') === $su['id'] ? ' selected' : '') . '>' . esc($su['name']) . '</option>'; ?></select>
  <div class="muted" style="font-size:12.5px">Only that Sales login (plus the office) can open this job. Add Sales logins under Logins.</div>
  <?php } ?>
  <div style="margin-top:10px"><button class="ghost">Save sheet</button></div>
</form></div>
</div></div>

<!-- other measurement methods -->
<h2>Or measure another way</h2>
<div class="card">
  <div class="modes"><button type="button" class="ghost on" data-m="dims">Type the roof lines</button><button type="button" class="ghost" data-m="trace">Trace over the aerial</button></div>
  <div class="mode on" id="m-dims"><form method="post"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="act" value="r_sections">
    <table class="t" id="secT"><thead><tr><th>Section</th><th>Length ft</th><th>Width ft</th><th>Pitch</th><th>Shape</th><th>Overhang</th><th></th></tr></thead><tbody>
    <?php $secs = $sheet['sections'] ?? [['name'=>'Main','L'=>'','W'=>'','rise'=>6,'shape'=>'gable','oh'=>1]]; foreach ($secs as $s){ ?>
    <tr><td><input type="text" name="sec_name[]" value="<?=esc($s['name'])?>"></td><td><input type="number" step="0.5" name="sec_L[]" value="<?=esc((string)$s['L'])?>"></td><td><input type="number" step="0.5" name="sec_W[]" value="<?=esc((string)$s['W'])?>"></td><td><select name="sec_rise[]"><?php foreach ([3,4,5,6,7,8,9,10,12] as $r) echo '<option value="' . $r . '"' . ((float)$s['rise'] == $r ? ' selected' : '') . '>' . $r . '/12</option>'; ?></select></td><td><select name="sec_shape[]"><option value="gable"<?=$s['shape']==='gable'?' selected':''?>>Gable</option><option value="hip"<?=$s['shape']==='hip'?' selected':''?>>Hip</option><option value="shed"<?=$s['shape']==='shed'?' selected':''?>>Shed</option></select></td><td><input type="number" step="0.5" name="sec_oh[]" value="<?=esc((string)$s['oh'])?>"></td><td><button type="button" class="small ghost" onclick="this.closest('tr').remove()">×</button></td></tr>
    <?php } ?></tbody></table>
    <div style="display:flex;gap:8px;margin-top:8px"><button type="button" class="ghost small" id="addSec">+ Section</button><button class="ghost small">Measure from dimensions</button></div>
    <div class="muted" style="margin-top:6px">Length runs along the ridge; width is the full building width. Hip roofs: same area as a gable of the same size, shorter ridge, hips added. Valleys and penetrations are typed on the sheet.</div>
  </form></div>
  <div class="mode" id="m-trace"><form method="post" id="traceForm"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="act" value="r_trace"><input type="hidden" name="facets" id="tf"><input type="hidden" name="lines" id="tl"><input type="hidden" name="ft_per_px" id="tfpp" value="<?= $pc ? esc((string)(roof_m_per_px($pc['lat'], 20, 2) * 3.28084 * (1280 / 800))) : '' ?>">
    <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:8px"><button type="button" class="ghost small ttool on" data-t="facet">▱ Facet</button><button type="button" class="ghost small ttool" data-t="ridge">— Ridge</button><button type="button" class="ghost small ttool" data-t="valley">— Valley</button><button type="button" class="ghost small ttool" data-t="eave">— Eave</button><button type="button" class="ghost small ttool" data-t="scale">📏 Scale</button><button type="button" class="ghost small" id="tundo">Undo</button><button type="button" class="ghost small" id="tclear">Clear</button><span class="muted" id="thint" style="align-self:center">Click corners; click the first again to close. Pitch per facet in the list.</span></div>
    <div class="trace" id="trace"><?php if ($pc) echo '<img src="' . esc($pc['aerial']) . '" alt="">'; ?><svg id="tsvg" viewBox="0 0 800 600" preserveAspectRatio="none"></svg></div>
    <div id="tlist" style="margin-top:8px;font-size:14px"></div>
    <div style="display:flex;gap:8px;margin-top:8px;align-items:center"><button class="ghost small">Measure from trace</button><span class="muted" id="tsum"></span></div>
    <div class="muted" style="margin-top:6px">Scale comes from the map zoom. If it looks wrong, click Scale, click two points a known distance apart, type the feet.</div>
  </form></div>
</div>

<!-- price and quote -->
<?php if ($sheet && !empty($sheet['squares'])){ ?>
<h2>Price it</h2>
<form method="post"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="act" value="r_quote">
<div class="cols"><div>
<div class="card"><div class="muted" style="margin-bottom:8px">Tier sets the shingle, the price per square and the workmanship warranty. The client picks between all three on their page; the one you tick is recommended.</div>
  <div class="g3">
  <?php foreach ($cat['tiers'] as $tid => $t){ $tot = roof_tier_total($cat, $tid, $sheet); $on = ($rf['tier'] ?? 'better') === $tid; ?>
  <label class="tier <?=$on ? 'on' : ''?>" style="display:block"><input type="radio" name="tier" value="<?=esc($tid)?>" <?=$on ? 'checked' : ''?> style="display:none"><div class="v"><?=money_fmt($tot)?></div><b><?=esc($t['label'])?></b><div class="muted"><?=esc($t['desc'])?> · <?=(int)$t['warranty_years']?>-yr workmanship</div>
    <div class="muted" style="margin-top:6px;font-size:12.5px"><?php foreach (roof_tier_lines($cat, $tid, $sheet) as $l) echo esc($l['label']) . ' <b>' . money_fmt($l['price']) . '</b><br>'; ?></div></label>
  <?php } ?></div>
  <label>Colour</label><select name="colour"><option value="">Chosen later</option><?php foreach ($cat['colours'] as $c) echo '<option' . (($rf['colour'] ?? '') === $c ? ' selected' : '') . '>' . esc($c) . '</option>'; ?></select>
</div>
<div class="card"><b>Options</b><div class="muted" style="margin-bottom:6px">Off · In the price · Optional (client ticks) · Menu (client can self-add)</div>
  <?php foreach ($cat['options'] as $o){ $p = roof_opt_price($o, $sheet); $cur = $placeSaved[$o['id']] ?? 'off'; ?>
  <div class="opt"><div><b><?=esc($o['label'])?></b><?=!empty($o['recommended']) ? ' <span class="chip ok">recommended</span>' : ''?><div class="muted"><?=esc($o['desc'] ?? '')?> · <?=esc((string)$o['rate'])?> per <?=esc(str_replace('_lf', ' lf', $o['unit']))?></div></div><div style="text-align:right;font-weight:600"><?=money_fmt($p)?></div>
    <span class="seg"><?php foreach (['off'=>'Off','included'=>'In price','optional'=>'Optional','menu'=>'Menu'] as $k=>$l){ ?><label><input type="radio" name="place[<?=esc($o['id'])?>]" value="<?=$k?>" <?=$cur === $k ? 'checked' : ''?>><span><?=$l?></span></label><?php } ?></span></div>
  <?php } ?>
</div>
</div><div>
<div class="card"><b>Decking, measurement and warranty</b>
  <div class="g2"><div><label>Deck sheet rate $</label><input type="number" name="deck_rate" value="<?=esc((string)($rf['deck_rate'] ?? $cat['deck_sheet_rate']))?>"></div><div><label>Per-square adjustment $</label><input type="number" name="sq_rate" value="<?=esc((string)($rf['sq_rate'] ?? $cat['sq_rate']))?>"></div></div>
  <div class="muted" style="margin-top:6px">Both print in the agreement: decking priced the same day per sheet; the aerial count adjusted per square beyond one square at tear-off.</div>
  <label>Sold by</label><input type="text" name="sold_by" value="<?=esc($job['roof']['sold_by'] ?? '')?>">
  <label>Note to the client (optional)</label><textarea name="note"><?=esc($q['note'] ?? '')?></textarea>
</div>
<div class="card"><b>Insurance claim</b> <span class="muted">optional · fills Exhibit D of the agreement</span>
  <?php $ins = $rf['insurance'] ?? []; ?>
  <div class="g2"><div><label>Insurer</label><input type="text" name="ins_insurer" value="<?=esc($ins['insurer'] ?? '')?>"></div><div><label>Claim #</label><input type="text" name="ins_claim" value="<?=esc($ins['claim'] ?? '')?>"></div></div>
  <div class="g2"><div><label>Approved RCV for roof items $</label><input type="number" name="ins_rcv" value="<?=esc((string)($ins['rcv'] ?? ''))?>"></div><div><label>Deductible (client pays) $</label><input type="number" name="ins_deductible" value="<?=esc((string)($ins['deductible'] ?? ''))?>"></div></div>
  <div class="muted" style="margin-top:6px">The deductible is never discounted. The agreement says so in bold.</div>
</div>
<div class="card"><button>Save to the quote (draft)</button> <a class="btn ghost" href="quote.php?job=<?=urlencode($job['slug'])?>">Open in the quote builder</a>
  <div class="muted" style="margin-top:8px"><?php if ($isRoofQ) echo 'Quote is <b>' . esc($status) . '</b>' . (!empty($q['published']) ? ', published ' . esc($q['published']) : '') . (!empty($q['approval']) ? ', signed by ' . esc($q['approval']['name']) . ' at ' . money_fmt((float)$q['approval']['total']) : '') . '.'; else echo 'No roofing quote on this job yet.'; ?></div>
</div>
</div></div>
</form>

<?php if ($isRoofQ && $status !== 'approved'){ ?>
<div class="card"><form method="post" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center"><input type="hidden" name="csrf" value="<?=$csrf?>">
  <?php if ($status === 'published'){ ?><input type="hidden" name="act" value="r_unpublish"><button class="ghost">Take off the client page</button><span class="muted">Live on the client page since <?=esc($q['published'] ?? '')?>, held to <?=esc($q['expires'] ?? '')?>.</span>
  <?php } else { ?><input type="hidden" name="act" value="r_publish"><button <?=user_can('publish_quote') ? '' : 'disabled title="Owner publishes"'?>>Publish to the client</button><label style="margin:0;font-size:14px;color:var(--ink)"><input type="checkbox" name="email_client" value="1" checked> email them their link</label>
    <?php if ($warn){ ?><label style="margin:0;font-size:14px;color:#7a5a25"><input type="checkbox" name="override" value="1"> publish anyway (<?=count($warn)?> warning<?=count($warn) > 1 ? 's' : ''?>)</label><?php } ?>
    <?php if (!user_can('publish_quote')) echo '<span class="muted">Saved as a draft. Winston publishes.</span>'; ?>
  <?php } ?>
</form></div>
<?php } ?>
<?php } ?>

<?php if (user_can('edit_catalog')){ ?>
<h2>Roofing rates <span class="muted" style="font-family:Jost;font-size:14px">Owner only · feed every roofing quote</span></h2>
<div class="card"><form method="post"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="act" value="r_catalog">
  <div class="g3"><?php foreach ($cat['tiers'] as $tid => $t){ ?><div><label><?=esc($t['label'])?> · $ per square</label><input type="number" name="tier_per_sq[<?=esc($tid)?>]" value="<?=esc((string)$t['per_sq'])?>"><label>Workmanship years</label><input type="number" name="tier_wy[<?=esc($tid)?>]" value="<?=(int)$t['warranty_years']?>"></div><?php } ?></div>
  <div class="g4"><?php foreach (['tearoff_per_sq'=>'Tear-off $/sq','tearoff_extra_layer_per_sq'=>'Extra layer $/sq','steep_per_sq'=>'Steep $/sq','steep_from_rise'=>'Steep from rise/12','two_storey_per_sq'=>'Two-storey $/sq','permit_fee'=>'Permit fee $','deck_sheet_rate'=>'Deck sheet $','sq_rate'=>'Per-sq adjust $','waste_pct'=>'Waste %'] as $k=>$l){ ?><div><label><?=$l?></label><input type="number" step="0.5" name="cat[<?=$k?>]" value="<?=esc((string)$cat[$k])?>"></div><?php } ?></div>
  <label>Colours (comma separated)</label><input type="text" name="colours" value="<?=esc(implode(', ', $cat['colours']))?>">
  <table class="t" style="margin-top:8px"><thead><tr><th>Option</th><th>Unit</th><th>Rate</th></tr></thead><tbody><?php foreach ($cat['options'] as $o){ ?><tr><td><?=esc($o['label'])?></td><td><?=esc($o['unit'])?></td><td><input type="number" step="0.5" name="opt_rate[<?=esc($o['id'])?>]" value="<?=esc((string)$o['rate'])?>" style="width:110px"></td></tr><?php } ?></tbody></table>
  <div style="margin-top:10px"><button class="ghost">Save rates</button></div>
</form></div>
<?php } ?>
</main>
<script>
(function(){
  document.querySelectorAll('.tier').forEach(function(l){ l.addEventListener('click', function(){ document.querySelectorAll('.tier').forEach(function(x){ x.classList.toggle('on', x===l); }); l.querySelector('input').checked = true; }); });
  document.querySelectorAll('.modes button').forEach(function(b){ b.addEventListener('click', function(){ document.querySelectorAll('.modes button').forEach(function(x){x.classList.toggle('on',x===b)}); document.querySelectorAll('.mode').forEach(function(m){m.classList.toggle('on',m.id==='m-'+b.dataset.m)}); }); });
  var addSec=document.getElementById('addSec'); if(addSec) addSec.addEventListener('click', function(){ var tb=document.querySelector('#secT tbody'); var tr=tb.rows[0].cloneNode(true); tr.querySelectorAll('input').forEach(function(i){ i.value = i.name==='sec_oh[]' ? '1' : ''; }); tb.appendChild(tr); });
  /* trace */
  var svg=document.getElementById('tsvg'), box=document.getElementById('trace'); if(!svg) return;
  var tool='facet', cur=[], facets=[], lines=[], sc=[], fpp=parseFloat(document.getElementById('tfpp').value)||0.1;
  var COL=['#2c6437','#b08850','#5b6f8c','#a33b2e','#7a5c8a','#3a7f7f'];
  function pt(e){ var r=svg.getBoundingClientRect(); return [(e.clientX-r.left)/r.width*800,(e.clientY-r.top)/r.height*600]; }
  function d(a,b){ return Math.hypot(a[0]-b[0],a[1]-b[1]); }
  function area(p){ var a=0; for(var i=0;i<p.length;i++){ var j=(i+1)%p.length; a+=p[i][0]*p[j][1]-p[j][0]*p[i][1]; } return Math.abs(a)/2; }
  function pf(r){ return Math.sqrt(1+Math.pow(r/12,2)); }
  function draw(){ var s=''; facets.forEach(function(f,i){ var c=COL[i%COL.length]; s+='<polygon points="'+f.pts.map(function(p){return p.join(',')}).join(' ')+'" fill="'+c+'" fill-opacity=".35" stroke="'+c+'" stroke-width="3"/>'; }); lines.forEach(function(l){ s+='<line x1="'+l.pts[0][0]+'" y1="'+l.pts[0][1]+'" x2="'+l.pts[1][0]+'" y2="'+l.pts[1][1]+'" stroke="#e8c98f" stroke-width="4" stroke-dasharray="10 6"/>'; }); if(cur.length){ s+='<polyline points="'+cur.map(function(p){return p.join(',')}).join(' ')+'" fill="none" stroke="#fff" stroke-width="3" stroke-dasharray="6 4"/>'; cur.forEach(function(p,i){ s+='<circle cx="'+p[0]+'" cy="'+p[1]+'" r="'+(i===0?9:6)+'" fill="'+(i===0?'#e8c98f':'#fff')+'" stroke="#23271f" stroke-width="2"/>'; }); } sc.forEach(function(p){ s+='<circle cx="'+p[0]+'" cy="'+p[1]+'" r="7" fill="#a33b2e" stroke="#fff" stroke-width="2"/>'; }); svg.innerHTML=s; }
  function list(){ var h='', tot=0; facets.forEach(function(f,i){ var g=area(f.pts)*fpp*fpp, s=g*pf(f.rise); tot+=s; h+='<div style="display:flex;gap:10px;align-items:center;padding:4px 0;border-top:1px solid #e0d8c8"><span style="width:14px;height:14px;background:'+COL[i%COL.length]+';border-radius:3px"></span><span style="flex:1">'+f.name+'</span><select data-i="'+i+'" style="width:110px;min-height:34px">'+[3,4,5,6,7,8,9,10,12].map(function(r){ return '<option value="'+r+'"'+(f.rise==r?' selected':'')+'>'+r+'/12</option>'; }).join('')+'</select><span style="width:90px;text-align:right">'+Math.round(g)+' ft²</span><span style="width:90px;text-align:right;font-weight:600">'+Math.round(s)+' ft²</span><button type="button" data-del="'+i+'" class="ghost small">×</button></div>'; }); document.getElementById('tlist').innerHTML=h; var lf=0; lines.forEach(function(l){ lf+=d(l.pts[0],l.pts[1])*fpp; }); document.getElementById('tsum').textContent = (tot/100).toFixed(1)+' squares · lines '+Math.round(lf)+' ft · scale '+fpp.toFixed(3)+' ft/px'; document.getElementById('tf').value=JSON.stringify(facets); document.getElementById('tl').value=JSON.stringify(lines); document.getElementById('tfpp').value=fpp; }
  document.querySelectorAll('.ttool').forEach(function(b){ b.addEventListener('click', function(){ tool=b.dataset.t; document.querySelectorAll('.ttool').forEach(function(x){x.classList.toggle('on',x===b)}); cur=[]; sc=[]; draw(); }); });
  box.addEventListener('click', function(e){ var p=pt(e); if(tool==='facet'){ if(cur.length>=3&&d(p,cur[0])<14){ facets.push({name:String.fromCharCode(65+facets.length), pts:cur.slice(), rise:6}); cur=[]; list(); } else cur.push(p); } else if(tool==='scale'){ sc.push(p); if(sc.length===2){ var ft=parseFloat(prompt('Distance between those two points, in feet:','20'))||0; if(ft>0) fpp=ft/d(sc[0],sc[1]); sc=[]; list(); } } else { cur.push(p); if(cur.length===2){ lines.push({kind:tool, pts:cur.slice()}); cur=[]; list(); } } draw(); });
  document.getElementById('tlist').addEventListener('change', function(e){ var s=e.target.closest('select'); if(!s) return; facets[+s.dataset.i].rise=+s.value; list(); });
  document.getElementById('tlist').addEventListener('click', function(e){ var b=e.target.closest('[data-del]'); if(!b) return; facets.splice(+b.dataset.del,1); list(); draw(); });
  document.getElementById('tundo').addEventListener('click', function(){ cur.pop(); draw(); });
  document.getElementById('tclear').addEventListener('click', function(){ cur=[]; facets=[]; lines=[]; list(); draw(); });
  list(); draw();
})();
</script>
</body></html>
