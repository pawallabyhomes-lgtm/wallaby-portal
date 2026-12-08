<?php
/* ==========================================================================
   roof_lib.php  -  v1, 2026-09-07
   --------------------------------------------------------------------------
   The roofing service line. Measures a roof from Google's Solar API (every
   plane with pitch, direction and area, from the address alone), or from typed
   dimensions, or from a traced polygon; prices it against a roofing catalog of
   tiers and options; writes a quote in the portal's existing quote shape so the
   signing, approval and contract machinery all work unchanged; and renders the
   client's roofing quote page, which starts with "Is this your house?".

   NEEDS IN config.php (Winston's edit, never committed here):
     define('GOOGLE_MAPS_KEY', '...');   // one key: Geocoding, Solar, Static Maps, Street View
     PORTAL_BRANDS['roof'] = ['name' => 'Wallaby Roofing', ...]  (same shape as pools/homes)
     define('ROOF_BRAND', 'Wallaby Roofing'); define('ROOF_EMAIL', '...'); define('ROOF_PHONE', '...');
   Optional: ROOF_SQ_RATE (default 300), ROOF_DECK_RATE (default 95), ROOF_WASTE_PCT (default 12)
   ========================================================================== */

function roof_key(){ return defined('GOOGLE_MAPS_KEY') ? GOOGLE_MAPS_KEY : (defined('SOLAR_API_KEY') ? SOLAR_API_KEY : ''); }
function roof_ready(){ return roof_key() !== ''; }

/* ---------------------------------------------------------------- HTTP */
function roof_http_get($url, $timeout = 12){
  if (function_exists('curl_init')) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_SSL_VERIFYPEER => true]);
    $body = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
    return ['code' => $code, 'body' => (string)$body, 'err' => $err];
  }
  $ctx = stream_context_create(['http' => ['timeout' => $timeout, 'ignore_errors' => true]]);
  $body = @file_get_contents($url, false, $ctx);
  $code = 0; if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) $code = (int)$m[1];
  return ['code' => $code, 'body' => (string)$body, 'err' => $body === false ? 'request failed' : ''];
}

/* ---------------------------------------------------------------- Google */
function roof_geocode($address){
  if (!roof_ready()) return ['ok' => false, 'error' => 'No Google Maps key in config.php.'];
  $u = 'https://maps.googleapis.com/maps/api/geocode/json?address=' . rawurlencode($address) . '&region=us&key=' . rawurlencode(roof_key());
  $r = roof_http_get($u);
  $j = json_decode($r['body'], true);
  if (!is_array($j) || ($j['status'] ?? '') !== 'OK' || empty($j['results'][0])) return ['ok' => false, 'error' => 'Address not found (' . ($j['status'] ?? $r['err'] ?: 'no response') . ').'];
  $g = $j['results'][0];
  $types = $g['types'] ?? [];
  return ['ok' => true, 'lat' => (float)$g['geometry']['location']['lat'], 'lng' => (float)$g['geometry']['location']['lng'],
    'formatted' => (string)$g['formatted_address'], 'place_id' => (string)($g['place_id'] ?? ''),
    'precise' => in_array('street_address', $types, true) || in_array('premise', $types, true) || (($g['geometry']['location_type'] ?? '') === 'ROOFTOP'),
    'components' => $g['address_components'] ?? []];
}

function roof_solar($lat, $lng, $quality = 'MEDIUM'){
  if (!roof_ready()) return ['ok' => false, 'error' => 'No Google Maps key in config.php.'];
  $u = 'https://solar.googleapis.com/v1/buildingInsights:findClosest?location.latitude=' . rawurlencode((string)$lat) . '&location.longitude=' . rawurlencode((string)$lng) . '&requiredQuality=' . rawurlencode($quality) . '&key=' . rawurlencode(roof_key());
  $r = roof_http_get($u, 20);
  $j = json_decode($r['body'], true);
  if (!is_array($j) || $r['code'] !== 200) {
    $msg = $j['error']['message'] ?? ($r['err'] ?: 'HTTP ' . $r['code']);
    if ($r['code'] === 404) $msg = 'Google has no roof data for this address at ' . $quality . ' quality. Trace it instead, or import a report.';
    return ['ok' => false, 'error' => $msg, 'code' => $r['code']];
  }
  return ['ok' => true, 'raw' => $j];
}

/* Static satellite tile centred on the roof, and the street view of the front.
   Fetched server-side by roof_cache_images(); the key is IP-restricted to the server. */
function roof_aerial_url($lat, $lng, $zoom = 20, $w = 640, $h = 480){
  return 'https://maps.googleapis.com/maps/api/staticmap?center=' . $lat . ',' . $lng . '&zoom=' . (int)$zoom . '&size=' . (int)$w . 'x' . (int)$h . '&maptype=satellite&scale=2&markers=color:0xb08850%7C' . $lat . ',' . $lng . '&key=' . rawurlencode(roof_key());
}
function roof_streetview_url($address, $w = 640, $h = 480){
  return 'https://maps.googleapis.com/maps/api/streetview?size=' . (int)$w . 'x' . (int)$h . '&location=' . rawurlencode($address) . '&fov=70&pitch=10&source=outdoor&key=' . rawurlencode(roof_key());
}
/* metres per pixel on a Static Map at this zoom and latitude (for tracing over it) */
function roof_m_per_px($lat, $zoom, $scale = 2){ return 156543.03392 * cos(deg2rad($lat)) / pow(2, $zoom) / $scale; }

/* ---------------------------------------------------------------- geometry */
function roof_pitch_factor($rise12){ return sqrt(1 + pow($rise12 / 12, 2)); }
function roof_deg_to_rise($deg){ return round(tan(deg2rad($deg)) * 12, 1); }
function roof_compass($az){ $d = ['N','NE','E','SE','S','SW','W','NW']; return $d[(int)round((fmod($az, 360) / 45)) % 8]; }
function roof_sqft($m2){ return $m2 * 10.7639; }

/* The measurement sheet from a Solar API response. */
function roof_sheet_from_solar($ins, $wastePct = null){
  $waste = $wastePct === null ? (defined('ROOF_WASTE_PCT') ? (float)ROOF_WASTE_PCT : 12.0) : (float)$wastePct;
  $planes = []; $i = 0; $ground = 0; $surface = 0;
  foreach (($ins['solarPotential']['roofSegmentStats'] ?? []) as $s) {
    $g = roof_sqft((float)($s['stats']['groundAreaMeters2'] ?? 0));
    $a = roof_sqft((float)($s['stats']['areaMeters2'] ?? 0));
    if ($a < 20) continue;   // dormers and vents the model splits off; not worth a row
    $deg = (float)($s['pitchDegrees'] ?? 0);
    $planes[] = ['name' => chr(65 + ($i % 26)), 'pitch_deg' => round($deg, 1), 'rise' => roof_deg_to_rise($deg), 'facing' => roof_compass((float)($s['azimuthDegrees'] ?? 0)),
      'ground' => round($g), 'surface' => round($a), 'center' => $s['center'] ?? null];
    $ground += $g; $surface += $a; $i++;
  }
  $wr = $ins['solarPotential']['wholeRoofStats'] ?? null;
  if ($wr && empty($planes)) { $ground = roof_sqft((float)($wr['groundAreaMeters2'] ?? 0)); $surface = roof_sqft((float)($wr['areaMeters2'] ?? 0)); }
  $sq = $surface / 100;
  return [
    'source' => 'solar', 'imagery_date' => roof_date($ins['imageryDate'] ?? null), 'imagery_quality' => (string)($ins['imageryQuality'] ?? ''),
    'planes' => $planes, 'ground_sqft' => round($ground), 'surface_sqft' => round($surface),
    'squares' => round($sq, 1), 'waste_pct' => $waste, 'squares_order' => round($sq * (1 + $waste / 100), 1),
    'pitch_main' => $planes ? $planes[array_search(max(array_column($planes, 'surface')), array_column($planes, 'surface'))]['rise'] : null,
    'ridge_lf' => 0, 'hip_lf' => 0, 'valley_lf' => 0, 'eave_lf' => 0, 'rake_lf' => 0, 'penetrations' => 0, 'layers' => 1, 'storeys' => 1,
    'center' => $ins['center'] ?? null,
  ];
}
function roof_date($d){ if (!is_array($d)) return ''; return sprintf('%04d-%02d-%02d', (int)($d['year'] ?? 0), (int)($d['month'] ?? 0), (int)($d['day'] ?? 0)); }

/* The measurement sheet from typed sections: [{name, L, W, rise, shape, oh}] */
function roof_sheet_from_sections($secs, $wastePct = 12){
  $tot = 0; $ridge = 0; $hip = 0; $eave = 0; $rake = 0; $planes = [];
  foreach ($secs as $i => $s) {
    $L = (float)$s['L'] + 2 * (float)($s['oh'] ?? 0); $W = (float)$s['W'] + 2 * (float)($s['oh'] ?? 0); $f = roof_pitch_factor((float)$s['rise']); $shape = $s['shape'] ?? 'gable';
    if ($L <= 0 || $W <= 0) continue;
    $surf = $L * $W * $f;
    if ($shape === 'gable') { $ridge += $L; $eave += 2 * $L; $rake += 4 * ($W / 2) * $f; }
    elseif ($shape === 'hip') { $ridge += max($L - $W, 0); $hip += 4 * sqrt(pow($W / 2, 2) + pow($W / 2 * $f, 2)); $eave += 2 * $L + 2 * $W; }
    else { $eave += $L; $rake += 2 * $W * $f; }
    $tot += $surf;
    $planes[] = ['name' => (string)($s['name'] ?? ('Section ' . ($i + 1))), 'rise' => (float)$s['rise'], 'pitch_deg' => round(rad2deg(atan((float)$s['rise'] / 12)), 1), 'facing' => '', 'ground' => round($L * $W), 'surface' => round($surf)];
  }
  $sq = $tot / 100;
  return ['source' => 'dimensions', 'planes' => $planes, 'ground_sqft' => (int)array_sum(array_column($planes, 'ground')), 'surface_sqft' => round($tot), 'squares' => round($sq, 1), 'waste_pct' => $wastePct, 'squares_order' => round($sq * (1 + $wastePct / 100), 1),
    'ridge_lf' => round($ridge), 'hip_lf' => round($hip), 'valley_lf' => 0, 'eave_lf' => round($eave), 'rake_lf' => round($rake), 'penetrations' => 0, 'layers' => 1, 'storeys' => 1, 'sections' => $secs];
}

/* The measurement sheet from traced polygons: [{name, pts:[[x,y],...], rise}] with feet per pixel */
function roof_sheet_from_trace($facets, $ftPerPx, $lines = [], $wastePct = 12){
  $planes = []; $tot = 0; $ground = 0;
  foreach ($facets as $i => $f) {
    $pts = $f['pts'] ?? []; if (count($pts) < 3) continue;
    $a = 0; $n = count($pts);
    for ($k = 0; $k < $n; $k++) { $j = ($k + 1) % $n; $a += $pts[$k][0] * $pts[$j][1] - $pts[$j][0] * $pts[$k][1]; }
    $g = abs($a) / 2 * $ftPerPx * $ftPerPx; $s = $g * roof_pitch_factor((float)($f['rise'] ?? 6));
    $planes[] = ['name' => (string)($f['name'] ?? chr(65 + $i)), 'rise' => (float)($f['rise'] ?? 6), 'pitch_deg' => round(rad2deg(atan((float)($f['rise'] ?? 6) / 12)), 1), 'facing' => '', 'ground' => round($g), 'surface' => round($s)];
    $ground += $g; $tot += $s;
  }
  $lf = ['ridge' => 0, 'hip' => 0, 'valley' => 0, 'eave' => 0, 'rake' => 0];
  foreach ($lines as $l) { $k = $l['kind'] ?? 'ridge'; if (!isset($lf[$k])) continue; $lf[$k] += hypot($l['pts'][0][0] - $l['pts'][1][0], $l['pts'][0][1] - $l['pts'][1][1]) * $ftPerPx; }
  $sq = $tot / 100;
  return ['source' => 'trace', 'planes' => $planes, 'ground_sqft' => round($ground), 'surface_sqft' => round($tot), 'squares' => round($sq, 1), 'waste_pct' => $wastePct, 'squares_order' => round($sq * (1 + $wastePct / 100), 1),
    'ridge_lf' => round($lf['ridge']), 'hip_lf' => round($lf['hip']), 'valley_lf' => round($lf['valley']), 'eave_lf' => round($lf['eave']), 'rake_lf' => round($lf['rake']), 'penetrations' => 0, 'layers' => 1, 'storeys' => 1, 'ft_per_px' => $ftPerPx, 'facets' => $facets, 'lines' => $lines];
}

/* ---------------------------------------------------------------- catalog */
function roof_catalog_default(){
  return [
    'label' => 'Roof replacement',
    'tiers' => [
      'good'   => ['label' => 'Good', 'desc' => '3-tab shingle · 25-year manufacturer warranty · synthetic underlayment', 'per_sq' => 300, 'warranty_years' => 5, 'iw' => 'eaves and valleys', 'shingle' => '3-tab, 25-year'],
      'better' => ['label' => 'Better', 'desc' => 'Architectural shingle · limited lifetime · ice & water at eaves and valleys', 'per_sq' => 400, 'warranty_years' => 10, 'iw' => 'eaves and valleys', 'shingle' => 'Architectural, limited lifetime', 'recommended' => true],
      'best'   => ['label' => 'Best', 'desc' => 'Class 4 impact-rated shingle · full ice & water · new flashing throughout', 'per_sq' => 550, 'warranty_years' => 15, 'iw' => 'full coverage', 'shingle' => 'Class 4 impact-rated'],
    ],
    'tearoff_per_sq' => 70, 'tearoff_extra_layer_per_sq' => 35, 'steep_per_sq' => 40, 'steep_from_rise' => 8, 'two_storey_per_sq' => 15,
    'permit_fee' => 185, 'deck_sheet_rate' => 95, 'sq_rate' => 300, 'waste_pct' => 12,
    'colours' => ['Charcoal', 'Weathered Wood', 'Pewter Grey', 'Slate', 'Hickory', 'Driftwood', 'Hunter Green', 'Barn Red'],
    'included' => [
      ['id' => 'underlay', 'label' => 'Synthetic underlayment'],
      ['id' => 'iw', 'label' => 'Ice & water membrane where the code and the tier require it'],
      ['id' => 'drip', 'label' => 'Drip edge, starter course, hip and ridge cap'],
      ['id' => 'boots', 'label' => 'New pipe boots and roof vents'],
      ['id' => 'step', 'label' => 'New step flashing at walls; counter flashing re-used'],
      ['id' => 'clean', 'label' => 'Clean-up, magnet sweep and haul-away'],
    ],
    'options' => [
      ['id' => 'ridgevent', 'label' => 'Ridge vent', 'desc' => 'replaces box vents', 'unit' => 'ridge_lf', 'rate' => 13, 'min' => 400, 'default' => 'optional', 'recommended' => true],
      ['id' => 'iwfull', 'label' => 'Full ice & water coverage', 'desc' => 'the whole deck, not just eaves and valleys', 'unit' => 'sq', 'rate' => 36, 'default' => 'optional', 'na' => ['best']],
      ['id' => 'chimney', 'label' => 'Replace counter flashing at chimney', 'desc' => 'new metal, cut and sealed into masonry', 'unit' => 'each', 'rate' => 480, 'default' => 'optional'],
      ['id' => 'dish', 'label' => 'Detach & reset satellite dish', 'desc' => 're-mounted, not re-aimed', 'unit' => 'each', 'rate' => 95, 'default' => 'menu'],
      ['id' => 'gutter_repair', 'label' => 'Gutter repair', 'desc' => 're-hang and re-seal what is there, up to 30 ft', 'unit' => 'each', 'rate' => 340, 'default' => 'optional'],
      ['id' => 'gutter_new', 'label' => 'New seamless gutters, 6"', 'desc' => 'aluminium, with downspouts, colour to match', 'unit' => 'eave_lf', 'rate' => 16, 'default' => 'optional'],
      ['id' => 'guards', 'label' => 'Gutter guards', 'desc' => '', 'unit' => 'eave_lf', 'rate' => 10, 'default' => 'menu'],
      ['id' => 'skylight', 'label' => 'Skylight replacement', 'desc' => 'same-size deck-mount, flashing kit included', 'unit' => 'each', 'rate' => 1150, 'default' => 'optional'],
      ['id' => 'atticfan', 'label' => 'Attic fan', 'desc' => 'solar or hard-wired', 'unit' => 'each', 'rate' => 690, 'default' => 'menu'],
      ['id' => 'syswarranty', 'label' => 'Enhanced manufacturer system warranty', 'desc' => 'full component system, registered by us', 'unit' => 'each', 'rate' => 390, 'default' => 'optional'],
    ],
  ];
}
function roof_catalog(){
  static $c = null;
  if ($c !== null) return $c;
  $f = DATA_DIR . '/catalog.json';
  $all = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
  $c = (isset($all['_roof']) && is_array($all['_roof'])) ? array_replace(roof_catalog_default(), $all['_roof']) : roof_catalog_default();
  return $c;
}
function roof_catalog_save($cat){
  $f = DATA_DIR . '/catalog.json';
  $all = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
  $all['_roof'] = $cat;   // underscore: quote_lib's catalog loader skips it, so pool lines are untouched
  return (bool)file_put_contents($f, json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
}

/* ---------------------------------------------------------------- pricing */
function roof_qty($opt, $sheet){
  switch ($opt['unit'] ?? 'each') {
    case 'sq': return (float)($sheet['squares_order'] ?? 0);
    case 'ridge_lf': return (float)($sheet['ridge_lf'] ?? 0);
    case 'eave_lf': return (float)($sheet['eave_lf'] ?? 0);
    default: return (float)($opt['qty'] ?? 1);
  }
}
function roof_opt_price($opt, $sheet){
  $q = roof_qty($opt, $sheet); $p = $q * (float)($opt['rate'] ?? 0);
  if (!empty($opt['min'])) $p = max($p, (float)$opt['min']);
  return round($p);
}
/* The base price of a tier for this roof: tear-off + install per square, with
   the surcharges the sheet justifies. Returns the lines so the client can see them. */
function roof_tier_lines($cat, $tierId, $sheet){
  $t = $cat['tiers'][$tierId] ?? null; if (!$t) return [];
  $sq = (float)($sheet['squares_order'] ?? 0); $lines = [];
  $layers = max(1, (int)($sheet['layers'] ?? 1));
  $tear = $sq * (float)$cat['tearoff_per_sq'] + ($layers > 1 ? $sq * (float)$cat['tearoff_extra_layer_per_sq'] * ($layers - 1) : 0);
  $lines[] = ['id' => 'tearoff', 'label' => 'Tear-off and disposal · ' . $layers . ' layer' . ($layers > 1 ? 's' : '') . ' · ' . number_format($sq, 1) . ' sq', 'price' => round($tear)];
  $lines[] = ['id' => 'install_' . $tierId, 'label' => $t['label'] . ' · ' . $t['shingle'] . ', installed · ' . number_format($sq, 1) . ' sq', 'price' => round($sq * (float)$t['per_sq'])];
  if ((float)($sheet['pitch_main'] ?? 0) >= (float)$cat['steep_from_rise']) $lines[] = ['id' => 'steep', 'label' => 'Steep-pitch labour · ' . $sheet['pitch_main'] . '/12', 'price' => round($sq * (float)$cat['steep_per_sq'])];
  if ((int)($sheet['storeys'] ?? 1) >= 2) $lines[] = ['id' => 'storey', 'label' => 'Two-storey access', 'price' => round($sq * (float)$cat['two_storey_per_sq'])];
  if (!empty($cat['permit_fee'])) $lines[] = ['id' => 'permit', 'label' => 'Roofing permit (pass-through)', 'price' => round((float)$cat['permit_fee'])];
  return $lines;
}
function roof_tier_total($cat, $tierId, $sheet){ return array_sum(array_column(roof_tier_lines($cat, $tierId, $sheet), 'price')); }

/* ---------------------------------------------------------------- the quote */
/* Writes $job['quote'] in the shape quote_lib.php already understands:
   - base = the common lines every tier shares (tear-off, permit) at retail ('auto' kind, no markup)
   - items = the three tiers as mutually-exclusive options (excludes), one pre-ticked (recommended),
             plus the optional add-ons
   - baseadds = options folded into the price
   - client_menu = ids the client can self-add
   Tier install price is an item, so the client's radio choice IS an item choice and
   quote_total() adds it up with nothing new. */
function roof_quote_write(&$job, $sheet, $sel){
  $cat = roof_catalog();
  $q = is_array($job['quote'] ?? null) ? $job['quote'] : [];
  if (($q['status'] ?? '') === 'approved') return 'This quote is approved and locked. Unlock it first.';
  $tiers = array_keys($cat['tiers']);
  $tierSel = in_array($sel['tier'] ?? '', $tiers, true) ? $sel['tier'] : 'better';
  $colour  = trim((string)($sel['colour'] ?? ''));
  $incl    = (array)($sel['included'] ?? []);   // option ids folded into the price
  $opt     = (array)($sel['optional'] ?? []);   // option ids offered as add-ons
  $menu    = (array)($sel['menu'] ?? []);       // option ids on the self-serve menu

  // common lines: everything in the tier lines that is not the tier install itself
  $common = []; $tierPrices = [];
  foreach ($tiers as $tid) { $lines = roof_tier_lines($cat, $tid, $sheet); foreach ($lines as $l) { if (strpos($l['id'], 'install_') === 0) $tierPrices[$tid] = $l; elseif (!isset($common[$l['id']])) $common[$l['id']] = $l; } }
  $base = [];
  foreach ($common as $l) $base[] = ['id' => $l['id'], 'label' => $l['label'], 'cost' => (float)$l['price'], 'price' => (float)$l['price'], 'kind' => 'auto', 'auto' => true];

  $items = [];
  foreach ($tiers as $tid) {
    $t = $cat['tiers'][$tid];
    $items[] = ['id' => 'tier_' . $tid, 'label' => $t['label'] . ' · ' . $t['shingle'], 'desc' => $t['desc'] . ' · ' . $t['warranty_years'] . '-year workmanship warranty', 'price' => (float)$tierPrices[$tid]['price'],
      'pre' => ($tid === $tierSel), 'excludes' => array_map(fn($x) => 'tier_' . $x, array_values(array_diff($tiers, [$tid]))), 'autoadd' => [], 'svc' => false, 'tier' => $tid, 'warranty_years' => (int)$t['warranty_years'], 'iw' => $t['iw']];
  }
  $baseadds = []; $menuList = [];
  foreach ($cat['options'] as $o) {
    $price = roof_opt_price($o, $sheet);
    if (in_array($o['id'], $incl, true)) { $baseadds[] = ['id' => $o['id'], 'label' => $o['label'], 'desc' => $o['desc'] ?? '', 'price' => $price]; continue; }
    if (in_array($o['id'], $opt, true)) { $items[] = ['id' => $o['id'], 'label' => $o['label'], 'desc' => $o['desc'] ?? '', 'price' => $price, 'pre' => false, 'excludes' => [], 'autoadd' => [], 'svc' => false, 'na' => $o['na'] ?? []]; continue; }
    if (in_array($o['id'], $menu, true)) $menuList[] = ['id' => $o['id'], 'label' => $o['label'], 'desc' => $o['desc'] ?? '', 'price' => $price, 'excludes' => [], 'svc' => false];
  }
  $q = array_merge($q, [
    'status' => (($q['status'] ?? 'draft') === 'published') ? 'published' : 'draft',
    'line' => 'roof', 'line_label' => $cat['label'], 'model' => $tierSel, 'model_label' => $cat['tiers'][$tierSel]['label'] . ' tier' . ($colour !== '' ? ' · ' . $colour : ''),
    'note' => (string)($sel['note'] ?? ($q['note'] ?? '')), 'validity_days' => 30,
    'dp' => ['amount' => 0, 'mode' => 'separate'], 'margin' => ['mgmt_hours' => 0, 'mgmt_rate' => 0, 'oh_pct' => 0, 'pm_pct' => 0, 'profit_pct' => 0],
    'base' => $base, 'baseadds' => $baseadds, 'items' => $items, 'client_menu' => $menuList,
    'roof' => ['sheet' => $sheet, 'colour' => $colour, 'tier' => $tierSel, 'deck_rate' => (float)($sel['deck_rate'] ?? $cat['deck_sheet_rate']), 'sq_rate' => (float)($sel['sq_rate'] ?? $cat['sq_rate']), 'insurance' => $sel['insurance'] ?? null],
  ]);
  $job['quote'] = $q;
  // what the contract reads
  $job['roof'] = array_merge($job['roof'] ?? [], ['sheet' => $sheet, 'colour' => $colour, 'tier' => $tierSel, 'warranty_years' => (int)$cat['tiers'][$tierSel]['warranty_years'],
    'deck_rate' => (float)($sel['deck_rate'] ?? $cat['deck_sheet_rate']), 'sq_rate' => (float)($sel['sq_rate'] ?? $cat['sq_rate']), 'sold_by' => (string)($sel['sold_by'] ?? ($job['roof']['sold_by'] ?? ''))]);
  return '';
}

/* After the client signs, the tier they chose sets the warranty years the contract prints. */
function roof_sync_after_approval(&$job){
  $q = $job['quote'] ?? null; if (!is_array($q) || empty($q['approval'])) return;
  foreach (($q['items'] ?? []) as $it) if (!empty($it['tier']) && in_array($it['id'], $q['approval']['ids'] ?? [], true)) { $job['roof']['tier'] = $it['tier']; $job['roof']['warranty_years'] = (int)$it['warranty_years']; }
}

/* The client's menu for quote_lib's self-add feature */
function roof_client_menu($q){ return $q['client_menu'] ?? []; }

/* ---------------------------------------------------------------- property check */
function roof_property_check_build($job, $geo){
  $addr = (string)($geo['formatted'] ?? ($job['address'] ?? ''));
  $pc = ['address' => $addr, 'lat' => $geo['lat'], 'lng' => $geo['lng'], 'place_id' => $geo['place_id'] ?? '', 'precise' => !empty($geo['precise']),
    'aerial' => roof_aerial_url($geo['lat'], $geo['lng']), 'streetview' => roof_streetview_url($addr), 'checked_by' => '', 'checked_ts' => time(),
    'parcel' => (string)($job['property_check']['parcel'] ?? ''), 'owner_of_record' => (string)($job['property_check']['owner_of_record'] ?? ''), 'client_confirmed' => $job['property_check']['client_confirmed'] ?? null];
  return roof_cache_images((string)($job['slug'] ?? ''), $pc);
}

/* Fetch the two pictures ONCE, server-side, into the job's data folder (outside the
   files/ area, so the gatekeeper .htaccess keeps them private), and point the record
   at roof_img.php, which streams them to the office and to the client with the job's
   key. The Google key never leaves the server (it is IP-restricted to it, so a browser
   could not load the live URLs anyway). Falls back to the live URL if a download fails. */
function roof_cache_images($slug, $pc){
  if ($slug === '' || !defined('DATA_DIR')) return $pc;
  $dir = DATA_DIR . '/' . $slug;
  if (!is_dir($dir)) @mkdir($dir, 0755, true);
  foreach (['aerial' => 'roof-aerial.jpg', 'streetview' => 'roof-street.jpg'] as $k => $fn) {
    $src = (string)($pc[$k] ?? '');
    if ($src === '' || strpos($src, 'https://') !== 0) continue;
    $r = roof_http_get($src, 20);
    if ((int)$r['code'] === 200 && strlen($r['body']) > 2000 && substr($r['body'], 0, 4) !== '<?xm' && stripos(substr($r['body'], 0, 200), '<html') === false) {
      if (@file_put_contents($dir . '/' . $fn, $r['body']) !== false) {
        @chmod($dir . '/' . $fn, 0644);
        $pc[$k] = 'roof_img.php?j=' . rawurlencode($slug) . '&t=' . ($k === 'aerial' ? 'aerial' : 'street') . '&v=' . time();
      }
    }
  }
  return $pc;
}
/* The client page has no admin session: add the job's client key to the image link. */
function roof_img_src($job, $url){
  $url = (string)$url;
  if (strpos($url, 'roof_img.php?') === 0 && !empty($job['clientkey'])) return $url . '&k=' . rawurlencode($job['clientkey']);
  return $url;
}
function roof_property_confirmed($job){ return !empty($job['property_check']['client_confirmed']); }

/* Warnings the owner sees before a roofing quote can be published. */
function roof_property_warnings($job){
  $w = []; $pc = $job['property_check'] ?? null;
  if (!$pc) { $w[] = 'The property has not been located yet. Run the measurement.'; return $w; }
  if (empty($pc['precise'])) $w[] = 'The address geocoded to an area, not a rooftop. Check it.';
  $or = strtolower((string)($pc['owner_of_record'] ?? '')); $cl = strtolower(trim((string)($job['client'] ?? '')));
  if ($or !== '' && $cl !== '') { $parts = array_values(array_filter(preg_split('/\s+/', $cl))); $sur = $parts ? end($parts) : ''; if ($sur && strpos($or, $sur) === false) $w[] = 'The assessor\'s owner of record (' . $pc['owner_of_record'] . ') does not contain the client\'s surname. A tenant, a new owner, or the wrong parcel.'; }
  if (!empty($job['roof']['sheet']['imagery_quality']) && $job['roof']['sheet']['imagery_quality'] !== 'HIGH') $w[] = 'Google\'s imagery grade for this roof is ' . $job['roof']['sheet']['imagery_quality'] . '. Trace it or import a report before relying on the area.';
  return $w;
}

/* ---------------------------------------------------------------- client page */
function roof_render_client($job, $b, $files, $qErr = '', $qOk = false){
  $q = $job['quote'] ?? null;
  if (!is_array($q) || !in_array($q['status'] ?? '', ['published', 'approved'], true)) return;
  $approved = ($q['status'] === 'approved') && !empty($q['approval']);
  $exp = function_exists('quote_expired') ? quote_expired($q) : false;
  $pc = $job['property_check'] ?? [];
  $confirmed = roof_property_confirmed($job);
  $rf = $q['roof'] ?? []; $sheet = $rf['sheet'] ?? [];
  $tiers = array_values(array_filter($q['items'] ?? [], fn($i) => !empty($i['tier'])));
  $adds  = array_values(array_filter($q['items'] ?? [], fn($i) => empty($i['tier'])));
  $menu  = $q['client_menu'] ?? [];
  $base  = 0; foreach (($q['base'] ?? []) as $bl) $base += (float)$bl['price']; foreach (($q['baseadds'] ?? []) as $ba) $base += (float)$ba['price'];
  $picked = []; if ($approved) $picked = $q['approval']['ids'] ?? []; else foreach ($tiers as $t) if (!empty($t['pre'])) $picked[] = $t['id'];
  $ins = $rf['insurance'] ?? null;
  ?>
  <style>
  .rq{background:#fff;border:1px solid var(--line,#e0d8c8);border-radius:12px;padding:16px;margin-bottom:12px}
  .rq h4{margin:0 0 6px;font-family:'Cormorant Garamond',serif;font-size:22px;font-weight:600}
  .rq .s{font-size:14px;color:var(--muted,#6b6f64)}
  .rq .imgs{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin:10px 0}
  .rq .imgs img{width:100%;aspect-ratio:4/3;object-fit:cover;border-radius:8px;background:#ece4d6}
  .rq .imgs .ae{position:relative}.rq .imgs .ae:after{content:"";position:absolute;inset:26% 22%;border:3px solid #e8c98f;border-radius:6px;pointer-events:none}
  .rq label.opt{display:grid;grid-template-columns:24px 1fr auto;gap:10px;align-items:center;padding:10px 0;border-top:1px solid var(--line,#e0d8c8);font-size:15px;cursor:pointer}
  .rq label.opt:first-of-type{border-top:0}
  .rq label.opt input{width:20px;height:20px;accent-color:#2c6437}
  .rq label.opt b{font-variant-numeric:tabular-nums;white-space:nowrap}
  .rq .sw{display:flex;gap:8px;flex-wrap:wrap;margin-top:8px}.rq .sw span{padding:6px 12px;border:1px solid var(--line,#e0d8c8);border-radius:20px;font-size:14px;background:#fbf9f4}
  .rq .sw span.on{border-color:#2c6437;background:#eef5ee;font-weight:600}
  .rq .tot{display:flex;justify-content:space-between;font-family:'Cormorant Garamond',serif;font-size:26px;font-weight:600;margin-top:10px;padding-top:10px;border-top:2px solid #2c6437}
  .rq .deck{background:#f3ead9;border:1px solid #dfc9a2;border-radius:10px;padding:12px 14px;font-size:14px}
  .rq .ack{display:flex;gap:10px;align-items:flex-start;font-size:14.5px;margin-top:10px}.rq .ack input{margin-top:3px;width:20px;height:20px;accent-color:#2c6437}
  .rq .signbtn{width:100%;background:#2c6437;color:#fff;border:0;border-radius:10px;padding:14px;font:inherit;font-size:17px;font-weight:600;margin-top:10px;cursor:pointer}
  .rq .signbtn[disabled]{opacity:.45;cursor:not-allowed}
  .rq .incl li{margin:0 0 4px;font-size:14.5px}
  </style>
  <div class="shead gold" id="quotebox">Your roof quote<span class="spill">Private to you</span></div>
  <div class="sbody qb">
  <?php if ($qOk){ ?><div class="gbanner">Signed and locked - thank you. <?=esc($b['name'])?> will be in touch with your agreement.</div><?php } ?>
  <?php if ($qErr){ ?><div class="gbanner" style="background:#7c2d21"><?=esc($qErr)?></div><?php } ?>

  <div class="rq"><h4>Is this your house?</h4>
    <div class="s">Please check both pictures and the address. The roof outlined in gold is the one this quote covers.</div>
    <div class="imgs"><div class="ae"><img src="<?=esc(roof_img_src($job, $pc['aerial'] ?? ''))?>" alt="Aerial view of the roof"></div><img src="<?=esc(roof_img_src($job, $pc['streetview'] ?? ''))?>" alt="Street view of the house"></div>
    <div style="font-weight:600;font-size:16px"><?=esc($pc['address'] ?? ($job['address'] ?? ''))?></div>
    <?php if ($confirmed){ $cc = $pc['client_confirmed']; ?><div class="apok" style="margin-top:8px">&#10003; Confirmed by <b><?=esc($cc['name'] ?? '')?></b> on <?=esc($cc['date'] ?? '')?>.</div><?php } ?>
    <div class="s" style="margin-top:8px">Not your house? <a href="#msgbox">Tell us</a> and nothing will be signed.</div>
  </div>

  <?php if ($approved){ $a = $q['approval']; ?>
    <div class="apok" style="font-size:15px">&#10003; Approved and signed by <b><?=esc($a['name'])?></b> on <?=esc($a['date'])?> at <b><?=money_fmt((float)$a['total'])?></b>. <?=esc($b['name'])?> will send your Roof Replacement Agreement to this page for signature.</div>
  <?php } ?>

  <form method="post" action="job.php" id="roofq">
    <input type="hidden" name="act" value="quote_approve"><input type="hidden" name="j" value="<?=esc($job['slug'])?>"><input type="hidden" name="k" value="<?=esc($job['clientkey'])?>"><input type="hidden" name="sig" class="sigdata" value="">
    <div class="rq"><h4>Your roof</h4><div class="s"><?=esc(number_format((float)($sheet['squares_order'] ?? 0), 1))?> squares to order · <?=esc((string)($sheet['pitch_main'] ?? '?'))?>/12 pitch · measured from aerial imagery<?=!empty($sheet['imagery_date']) ? ' dated ' . esc($sheet['imagery_date']) : ''?>. We verify the count on the roof at tear-off; the agreement says how a difference is handled.</div></div>

    <div class="rq"><h4>Choose your shingle</h4>
      <?php foreach ($tiers as $t){ $on = in_array($t['id'], $picked, true); ?>
      <label class="opt"><input type="radio" name="opt[]" value="<?=esc($t['id'])?>" <?=$on ? 'checked' : ''?> <?=$approved ? 'disabled' : ''?> data-price="<?=(float)$t['price']?>"><span><?=esc($t['label'])?><?=!empty($t['pre']) && !$approved ? ' <span style="color:#b08850;font-size:12px;font-weight:600;letter-spacing:.4px;text-transform:uppercase">recommended</span>' : ''?><br><span class="s"><?=esc($t['desc'])?></span></span><b><?=money_fmt($base + (float)$t['price'])?></b></label>
      <?php } ?>
      <div class="s" style="margin-top:6px">Each price includes tear-off, disposal, permit and everything in "Included" below.</div>
    </div>

    <?php if (!empty($rf['colour']) || !empty(roof_catalog()['colours'])){ ?>
    <div class="rq"><h4>Colour</h4><div class="s">Your quote is written for <b><?=esc($rf['colour'] ?: 'a colour to be chosen')?></b>. Want a different one? Say so in the message box and we will update the quote.</div>
      <div class="sw"><?php foreach (roof_catalog()['colours'] as $c){ ?><span class="<?=$c === ($rf['colour'] ?? '') ? 'on' : ''?>"><?=esc($c)?></span><?php } ?></div></div>
    <?php } ?>

    <div class="rq"><h4>Included in every tier</h4><ul class="incl" style="margin:6px 0 0;padding-left:18px">
      <?php foreach (($q['base'] ?? []) as $bl){ ?><li><?=esc($bl['label'])?></li><?php } ?>
      <?php foreach (roof_catalog()['included'] as $inc){ ?><li><?=esc($inc['label'])?></li><?php } ?>
      <?php foreach (($q['baseadds'] ?? []) as $ba){ ?><li><b><?=esc($ba['label'])?></b><?=$ba['desc'] ? ' - ' . esc($ba['desc']) : ''?> · built into your price</li><?php } ?>
    </ul></div>

    <?php if ($adds || $menu){ ?>
    <div class="rq"><h4>Add to your roof</h4>
      <?php foreach ($adds as $it){ $on = in_array($it['id'], $picked, true); ?><label class="opt"><input type="checkbox" name="opt[]" value="<?=esc($it['id'])?>" <?=$on ? 'checked' : ''?> <?=$approved ? 'disabled' : ''?> data-price="<?=(float)$it['price']?>"><span><?=esc($it['label'])?><?=$it['desc'] ? '<br><span class="s">' . esc($it['desc']) . '</span>' : ''?></span><b>+ <?=money_fmt((float)$it['price'])?></b></label><?php } ?>
      <?php if ($menu && !$approved){ ?><div class="s" style="margin-top:10px;padding-top:8px;border-top:1px solid var(--line)">More you can add yourself</div><?php foreach ($menu as $it){ ?><label class="opt"><input type="checkbox" name="opt[]" value="<?=esc($it['id'])?>" data-price="<?=(float)$it['price']?>"><span><?=esc($it['label'])?><?=$it['desc'] ? '<br><span class="s">' . esc($it['desc']) . '</span>' : ''?></span><b>+ <?=money_fmt((float)$it['price'])?></b></label><?php } } ?>
    </div>
    <?php } ?>

    <div class="rq deck"><b>If we find bad decking.</b> Repairs under the shingles are not part of this job. If the deck is unsound when the old roof comes off, we stop, photograph it and price it the same day at <b><?=money_fmt((float)($rf['deck_rate'] ?? 95))?> per sheet</b>. You decide before we go on.</div>

    <?php if ($ins && !empty($ins['insurer'])){ ?>
    <div class="rq"><h4>Your insurance claim</h4><div class="s"><?=esc($ins['insurer'])?> · claim <?=esc($ins['claim'] ?? '')?>. Your insurer's approved amount for the roof is <b><?=money_fmt((float)($ins['rcv'] ?? 0))?></b>; your deductible of <b><?=money_fmt((float)($ins['deductible'] ?? 0))?></b> is paid by you and is never discounted. Anything you add above the approved scope is at your cost.</div></div>
    <?php } ?>

    <div class="rq"><div class="tot"><span>Your total</span><span id="rqTotal"><?=money_fmt($approved ? (float)$q['approval']['total'] : $base + (float)(($tiers[array_search(true, array_map(fn($t) => !empty($t['pre']), $tiers))]['price'] ?? 0)))?></span></div>
      <div class="s">Materials on delivery · balance when it's done<?php if (!empty($q['expires'])) echo ' · price held until ' . esc(date('M j, Y', strtotime($q['expires']))); ?></div>
      <?php if (!$approved && !$exp){ ?>
      <label class="ack"><input type="checkbox" name="prop_ok" value="1" id="propOk" <?=$confirmed ? 'checked' : ''?>> <span>Yes, this is my house at <b><?=esc($pc['address'] ?? ($job['address'] ?? ''))?></b>, and the outlined roof is the one to be replaced.</span></label>
      <input type="text" name="name" placeholder="Your full name" value="<?=esc($job['client'] ?? '')?>" style="width:100%;padding:11px 12px;border:1px solid var(--line);border-radius:9px;font:inherit;font-size:16px;background:var(--paper);margin-top:10px">
      <div class="sigwrap"><div class="sigrel"><canvas class="sigpad" width="600" height="180"></canvas><div class="sigghost"><span class="x">&#10007;</span> Sign here</div></div><div class="sighint">Sign above with your finger or mouse &nbsp;&middot;&nbsp; <button type="button" class="apclear sigclear">Clear</button></div></div>
      <div class="sigerr" style="display:none;color:#7c2d21;font-size:13.5px;margin-top:6px">Please draw your signature first.</div>
      <button class="signbtn" id="rqSign" <?=$confirmed ? '' : 'disabled'?>>Approve this quote</button>
      <div class="s" style="margin-top:6px">Signing agrees the shingle, the options and the total above. Your Roof Replacement Agreement follows on this page.</div>
      <?php } elseif ($exp && !$approved){ ?><div class="s" style="margin-top:8px">This quote has expired. Message us and we will refresh it.</div><?php } ?>
    </div>
  </form>
  </div>
  <script>
  (function(){
    var f=document.getElementById('roofq'); if(!f) return;
    var base=<?= json_encode($base) ?>, tot=document.getElementById('rqTotal'), ok=document.getElementById('propOk'), btn=document.getElementById('rqSign');
    function money(n){ return '$'+Math.round(n).toLocaleString('en-US'); }
    function calc(){ var t=base; f.querySelectorAll('input[name="opt[]"]:checked').forEach(function(i){ t+=parseFloat(i.dataset.price||0); }); if(tot) tot.textContent=money(t); }
    f.addEventListener('change', function(e){ calc(); if(ok&&btn) btn.disabled=!ok.checked; });
    calc();
  })();
  </script>
  <?php
}
