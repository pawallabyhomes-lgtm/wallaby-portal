<?php
// category_lib.php - categories for the directory (pack v1.6).
//
// A category is one short label the office owns (Roofing, Concrete, Engineering, Equipment rental)
// that groups the free-text trades and disciplines underneath it. A company can sit in several.
// Each category belongs to a kind (trade, professional, supplier), carries the trade words that
// file into it on their own, and says whether it appears in bid-outs (trades) or price requests
// (suppliers). Stored in data/categories.json; seeded on first use; edited under Setup > Categories.

if (!defined('PORTAL_CATEGORY_LIB')){
  define('PORTAL_CATEGORY_LIB', true);

  function cat_file(){ return (defined('DATA_DIR') ? DATA_DIR : (__DIR__ . '/data')) . '/categories.json'; }
  function cat_stamp(){ return (defined('DATA_DIR') ? DATA_DIR : (__DIR__ . '/data')) . '/.categories-v16'; }

  /** The starting list. Winston renames, adds and reorders under Setup. */
  function cat_seed(){
    $S = [
      ['Roofing', 'trade', 'roofing, roofer, shingle, metal roof, gutter, gutters'],
      ['Excavation and site work', 'trade', 'excavation, excavating, grading, site work, sitework, dirt, demolition, demo, clearing, general labor, labour, retaining wall'],
      ['Concrete', 'trade', 'concrete, flatwork, shotcrete, footings, foundation, paving, asphalt, pavers, hardscape, masonry, block'],
      ['Carpentry and framing', 'trade', 'framing, carpentry, carpenter, finish carpentry, trim, decks, deck, windows, doors, window and door, siding, railing, metal fabrication, welding'],
      ['Pool equipment and service', 'trade', 'pool equipment, pool service, pool cover, pool covers, pool, spa, plaster, tile, coping'],
      ['Plumbing, electrical and HVAC', 'trade', 'plumbing, plumber, electrical, electrician, hvac, gas'],
      ['Drywall, paint and finishes', 'trade', 'drywall, paint, painting, painter, stucco, flooring, cabinets, countertops'],
      ['Hauling and cranes', 'trade', 'hauling, haul, dumpster, dumpsters, trucking, dump truck, crane, cranes, rigging'],
      ['Landscaping', 'trade', 'landscaping, landscape, turf, sod, irrigation, fence, fencing, tree'],
      ['Engineering', 'professional', 'civil, structural, geotechnical, geotech, engineer, engineering, mep, stormwater, drainage'],
      ['Design', 'professional', 'architecture, architect, landscape architecture, designer, design, drafting, planner'],
      ['Survey', 'professional', 'survey, surveyor, surveying'],
      ['Inspection and permitting', 'professional', 'inspector, inspection, permit, expediter, codes'],
      ['Building materials', 'supplier', 'lumber, aggregate, gravel, stone, block, steel, rebar, materials, building supply, contractor supply, roofing supply'],
      ['Pool equipment', 'supplier', 'pumps, filters, chemicals, pool supply, irrigation supply, ewing'],
      ['Equipment rental', 'supplier', 'rental, rentals, rent, lifts, scissor lift, boom lift, trench, compaction'],
    ];
    $out = []; $n = 0;
    foreach ($S as [$name, $kind, $keys]) $out[] = ['id' => cat_slug($name), 'name' => $name, 'kind' => $kind, 'keys' => cat_split($keys), 'bid' => true, 'order' => ++$n];
    return $out;
  }

  function cat_slug($name){
    $s = strtolower(trim((string)$name)); $s = preg_replace('/[^a-z0-9]+/', '-', $s); $s = trim($s, '-');
    return $s !== '' ? substr($s, 0, 40) : 'cat';
  }
  function cat_split($s){
    $out = [];
    foreach (preg_split('/\s*[,;\n]+\s*/', (string)$s) as $k){ $k = strtolower(trim($k)); if ($k !== '' && !in_array($k, $out, true)) $out[] = mb_substr($k, 0, 40); }
    return array_slice($out, 0, 60);
  }

  /** Every category in order. Seeds the file the first time. $kind narrows to one kind. */
  function cat_all($kind = null){
    $cache = $GLOBALS['__wp_cats'] ?? null;
    if ($cache === null){
      $f = cat_file();
      $j = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
      if (!is_array($j) || !is_array($j['cats'] ?? null)){ $cache = cat_seed(); cat_save($cache); }
      else $cache = array_values($j['cats']);
      usort($cache, fn($a, $b) => ((int)($a['order'] ?? 0)) <=> ((int)($b['order'] ?? 0)));
      $GLOBALS['__wp_cats'] = $cache;
    }
    if ($kind === null) return $cache;
    return array_values(array_filter($cache, fn($c) => ($c['kind'] ?? 'trade') === $kind));
  }
  function cat_save($list){
    $list = array_values($list);
    $n = 0; foreach ($list as &$c){ $c['order'] = ++$n; } unset($c);
    $dir = dirname(cat_file()); if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $ok = function_exists('portal_write_json') ? portal_write_json(cat_file(), ['cats' => $list, 'updated' => time()])
                                                : (bool)file_put_contents(cat_file(), json_encode(['cats' => $list, 'updated' => time()], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
    $GLOBALS['__wp_cats'] = null;
    return $ok;
  }
  function cat_get($id){ foreach (cat_all() as $c) if ($c['id'] === $id) return $c; return null; }
  function cat_name($id){ $c = cat_get($id); return $c ? $c['name'] : ''; }
  function cat_kind_label($kind){ return ['trade' => 'Trade', 'professional' => 'Professional', 'supplier' => 'Supplier'][$kind] ?? $kind; }

  /** Create or update one category. $in: id (blank for new), name, kind, keys (text), bid (bool). Returns [ok, message]. */
  function cat_upsert(array $in){
    $list = cat_all();
    $name = trim(mb_substr((string)($in['name'] ?? ''), 0, 60));
    if ($name === '') return [false, 'Give the category a name.'];
    $kind = in_array($in['kind'] ?? '', ['trade', 'professional', 'supplier'], true) ? $in['kind'] : 'trade';
    $id = trim((string)($in['id'] ?? ''));
    $keys = cat_split($in['keys'] ?? '');
    $bid = !empty($in['bid']);
    if ($id === ''){
      $id = cat_slug($name); $base = $id; $n = 2;
      while (cat_get($id)) $id = $base . '-' . $n++;
      $list[] = ['id' => $id, 'name' => $name, 'kind' => $kind, 'keys' => $keys, 'bid' => $bid, 'order' => count($list) + 1];
    } else {
      $found = false;
      foreach ($list as &$c){ if ($c['id'] === $id){ $c['name'] = $name; $c['kind'] = $kind; $c['keys'] = $keys; $c['bid'] = $bid; $found = true; } } unset($c);
      if (!$found) return [false, 'That category is gone.'];
    }
    cat_save($list);
    return [true, 'Saved ' . $name . '.'];
  }
  /** Move one category up or down. */
  function cat_move($id, $dir){
    // v2.0: the Categories screen shows Trades, Professionals and Suppliers as three lists, so a
    // move swaps with the nearest category OF THE SAME KIND. (It used to swap with the neighbour in
    // the combined list, which is invisible when that neighbour is a different kind - the arrows
    // looked dead.)
    $list = cat_all(); $i = null;
    foreach ($list as $k => $c) if ($c['id'] === $id) $i = $k;
    if ($i === null) return false;
    $kind = $list[$i]['kind'] ?? 'trade';
    $j = null;
    if ($dir === 'up'){ for ($k = $i - 1; $k >= 0; $k--) if (($list[$k]['kind'] ?? 'trade') === $kind){ $j = $k; break; } }
    else { for ($k = $i + 1; $k < count($list); $k++) if (($list[$k]['kind'] ?? 'trade') === $kind){ $j = $k; break; } }
    if ($j === null) return false;
    [$list[$i], $list[$j]] = [$list[$j], $list[$i]];
    return cat_save($list);
  }
  /** Remove a category and take it off every card that carried it. Returns how many cards were touched. */
  function cat_delete($id){
    $list = array_values(array_filter(cat_all(), fn($c) => $c['id'] !== $id));
    cat_save($list);
    $n = 0;
    if (function_exists('partners_index')) foreach (partners_index() as $pid){
      $P = load_partner($pid); if (!$P || !in_array($id, (array)($P['cats'] ?? []), true)) continue;
      $P['cats'] = array_values(array_filter((array)$P['cats'], fn($x) => $x !== $id)); save_partner($P); $n++;
    }
    return $n;
  }

  // ------------------------------------------------------------------ on a partner

  /** The category ids on a card, validated against the list. */
  function cat_of($P){
    $ids = []; $valid = array_column(cat_all(), 'id');
    foreach ((array)($P['cats'] ?? []) as $c) if (in_array($c, $valid, true) && !in_array($c, $ids, true)) $ids[] = $c;
    return $ids;
  }
  function cat_labels($P){ return array_map('cat_name', cat_of($P)); }

  /** Which categories the words on a card point at. Only categories of the card's kind. */
  function cat_suggest($P){
    $kind = function_exists('dir_kind') ? dir_kind($P) : (($P['kind'] ?? 'trade'));
    $hay = strtolower(implode(' ', array_merge((array)($P['trades'] ?? []), function_exists('tl_show_all') ? tl_show_all($P['trades'] ?? []) : [], [(string)($P['contact']['role'] ?? ''), (string)($P['company'] ?? ''), (string)($P['supplier']['carries'] ?? '')])));
    $hay = ' ' . preg_replace('/[^a-z0-9]+/', ' ', $hay) . ' ';
    $hits = [];
    foreach (cat_all($kind) as $c){
      foreach ((array)($c['keys'] ?? []) as $k){
        $k = ' ' . preg_replace('/[^a-z0-9]+/', ' ', $k) . ' ';
        if ($k !== '  ' && strpos($hay, $k) !== false){ $hits[] = $c['id']; break; }
      }
    }
    return $hits;
  }
  /** Fill in categories on a card that has none. Returns true when it changed the card. */
  function cat_autofill(&$P){
    if (cat_of($P)) return false;
    $s = cat_suggest($P);
    if (!$s) return false;
    $P['cats'] = $s;
    return true;
  }

  /** id => count for a list of partners. */
  function cat_counts($partners){
    $n = [];
    foreach ($partners as $P) foreach (cat_of($P) as $c) $n[$c] = ($n[$c] ?? 0) + 1;
    return $n;
  }
  /** Distinct trade or discipline words on the partners in one category, sorted. */
  function cat_trades_in($partners, $catId){
    $set = [];
    foreach ($partners as $P){
      if ($catId !== '' && !in_array($catId, cat_of($P), true)) continue;
      foreach ((array)($P['trades'] ?? []) as $t){ $t = function_exists('tl_canon') ? tl_canon($t) : trim((string)$t); if ($t !== '' && !in_array($t, $set, true)) $set[] = $t; }   // TX1: an old name and its id are one option
    }
    if (function_exists('tl_show')) usort($set, fn($a, $b) => strnatcasecmp(tl_show($a), tl_show($b)));   // sorted as people read them
    else natcasesort($set);
    return array_values($set);
  }
  function partner_has_trade($P, $trade){
    $c = fn($v) => strtolower(function_exists('tl_canon') ? tl_canon($v) : trim((string)$v));
    $t = $c($trade);
    foreach ((array)($P['trades'] ?? []) as $x) if ($c($x) === $t) return true;
    return false;
  }

  /** One-time pass after install: every card without a category gets the ones its words suggest. */
  function cat_migrate(){
    $stamp = cat_stamp();
    if (is_file($stamp)) return 0;
    cat_all();   // seeds the list
    $n = 0;
    if (function_exists('partners_index')) foreach (partners_index() as $pid){
      $P = load_partner($pid); if (!$P) continue;
      if (cat_autofill($P)){ save_partner($P); $n++; }
    }
    @file_put_contents($stamp, json_encode(['when' => date('c'), 'filled' => $n]));
    return $n;
  }
}
