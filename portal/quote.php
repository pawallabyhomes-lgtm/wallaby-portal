<?php
// quote.php - owner-side interactive quote builder (one quote per job).
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/quote_lib.php';
require_admin();

$slug = $_REQUEST['job'] ?? '';
$job = load_job($slug);
if (!$job){ header('Location: admin.php'); exit; }
if (function_exists('user_can_open_job') && !user_can_open_job($job)){ http_response_code(403); exit('This job is not yours to open.'); }   // Sales: own jobs only (2026-09-07)
$b = job_brand($job);
$cat = quote_catalog();
$csrf = csrf_token();
$flash = $_SESSION['wp_flash'] ?? ''; unset($_SESSION['wp_flash']);
$ok = function($m){ $_SESSION['wp_flash'] = $m; };
$self = 'quote.php?job=' . urlencode($job['slug']);

// resolve a base item's auto price for a model (or null)
function q_auto_price($bi, $model){ return (!empty($bi['auto']) && isset($bi['prices'][$model])) ? (float)$bi['prices'][$model] : null; }
function q_base_label($bi, $modelLabel){ return !empty($bi['model_label']) ? ($bi['label'] . ' - ' . $modelLabel) : $bi['label']; }

// ---------- actions ----------
$act = $_POST['act'] ?? '';
if ($act !== ''){
  csrf_check();

  // start this quote from one already built on another job
  if ($act === 'q_copy'){
    $src  = trim($_POST['src'] ?? '');
    $from = $src !== '' ? load_job($src) : null;
    if ($from && function_exists('user_can_open_job') && !user_can_open_job($from)) $from = null;   // ARC1: never copy from a job this login may not open (an archived job, or not Sales' own)
    $sq   = $from['quote'] ?? null;
    $cur  = quote_get($job) ?: [];
    if (($cur['status'] ?? '') === 'approved'){ $ok('This quote is approved and locked. Unlock it first to change it.'); }
    elseif ($src === ($job['slug'] ?? '')){ $ok('That is this job. Pick a different one.'); }
    elseif (!$sq || !is_array($sq)){ $ok('That job has no quote to copy.'); }
    else {
      // WHITELIST, deliberately. A signature, a publish stamp or an expiry from someone
      // else's quote must never ride along into a new one.
      $keep = ['line','line_label','model','model_label','note','validity_days',
               'dp','base','items','client_menu','margin','baseadds'];
      $new = ['status' => 'draft'];
      foreach ($keep as $kk) if (isset($sq[$kk])) $new[$kk] = $sq[$kk];
      $had = !empty($job['quote']);
      $job['quote'] = $new;
      log_activity($job, 'quote', 'Quote started from ' . ($from['name'] ?? $src), 'You');
      save_job($job);
      $ok(($had ? 'Quote replaced with a copy from ' : 'Quote copied from ')
          . ($from['name'] ?? $src)
          . '. It is a draft, so your client cannot see it yet. Check the note and the prices, then publish.');
    }
  }

  if ($act === 'q_save'){
    $line = isset($cat[$_POST['line'] ?? '']) ? $_POST['line'] : array_key_first($cat);
    $models = $cat[$line]['models'] ?? [];
    $model = isset($models[$_POST['model'] ?? '']) ? $_POST['model'] : (string)array_key_first($models);
    $modelChanged = ($_POST['prevmodel'] ?? '') !== $model || ($_POST['prevline'] ?? '') !== $line;
    $q = quote_get($job) ?: ['status'=>'draft'];
    if (($q['status'] ?? '') === 'approved'){ $ok('This quote is approved and locked. Unlock it first to change it.'); header("Location: $self"); exit; }
    $q['line'] = $line;
    $q['line_label'] = $cat[$line]['label'] ?? $line;
    $q['model'] = $model;
    $q['model_label'] = ($models[$model]['label'] ?? $model) . (isset($models[$model]['dim']) ? ' - ' . $models[$model]['dim'] : '');
    $q['note'] = trim(mb_substr($_POST['note'] ?? '', 0, 1500));
    $q['validity_days'] = max(1, min(120, (int)($_POST['validity_days'] ?? 30)));
    $q['dp'] = [
      'amount' => money_num($_POST['dp_amount'] ?? '4500'),
      'mode' => (($_POST['dp_mode'] ?? 'separate') === 'included') ? 'included' : 'separate',
    ];

    // base: rebuild from catalog; auto items seed from retail (Notion). Owner enters RAW COST for the rest, tagged labor/material.
    $kindMap = ['crane'=>'labor','transport'=>'material','storage'=>'labor','dumpster'=>'material','toilet'=>'material','excavation'=>'labor','plumbing'=>'labor','electrical'=>'labor','labour'=>'labor','equipment'=>'material'];
    $base = [];
    foreach (($cat[$line]['base'] ?? []) as $bi){
      $ap = q_auto_price($bi, $model);
      $posted = isset($_POST['base'][$bi['id']]) ? money_num($_POST['base'][$bi['id']]) : null;
      if ($modelChanged && $ap !== null){ $cost = $ap; }
      elseif ($posted !== null){ $cost = $posted; }
      elseif ($ap !== null){ $cost = $ap; }
      else { $cost = 0.0; }
      $isAuto = !empty($bi['auto']);
      $kind = $isAuto ? 'auto' : (($_POST['kind'][$bi['id']] ?? '') ?: ($kindMap[$bi['id']] ?? 'material'));
      if (!in_array($kind, ['labor','material','auto'], true)) $kind = 'material';
      $base[] = ['id'=>$bi['id'], 'label'=>q_base_label($bi, $models[$model]['label'] ?? $model), 'cost'=>$cost, 'price'=>$cost, 'kind'=>$kind, 'auto'=>$isAuto];
    }
    $q['base'] = $base;
    $q['margin'] = [
      'mgmt_hours'=>money_num($_POST['mgmt_hours'] ?? '0'),
      'mgmt_rate'=>money_num($_POST['mgmt_rate'] ?? '150'),
      'oh_pct'=>money_num($_POST['oh_pct'] ?? '15'),
      'pm_pct'=>money_num($_POST['pm_pct'] ?? '25'),
      'profit_pct'=>money_num($_POST['profit_pct'] ?? '25'),
    ];

    // add-ons: each has a placement - off / optional (client ticks) / base (folded into the price)
    $items = [];
    $baseadds = [];
    foreach (($cat[$line]['addons'] ?? []) as $ad){
      if (in_array($model, (array)($ad['na'] ?? []), true)) continue;
      $place = $_POST['place'][$ad['id']] ?? 'off';
      // back-compat: an old form that still posts offer[]/pre[] lands as "optional"
      if ($place === 'off' && (!empty($_POST['offer'][$ad['id']]) || !empty($_POST['pre'][$ad['id']]))) $place = 'optional';
      if ($place !== 'base' && $place !== 'optional') continue;
      $lbl = trim(mb_substr($_POST['label'][$ad['id']] ?? $ad['label'], 0, 140)) ?: $ad['label'];
      $price = money_num($_POST['price'][$ad['id']] ?? '');
      if ($place === 'base'){
        $baseadds[] = ['id'=>$ad['id'], 'label'=>$lbl, 'desc'=>$ad['desc'] ?? '', 'price'=>$price];
        continue;
      }
      $items[] = [
        'id'=>$ad['id'],
        'label'=>$lbl,
        'desc'=>$ad['desc'] ?? '',
        'price'=>$price,
        'pre'=>!empty($_POST['pre'][$ad['id']]),
        'excludes'=>array_values((array)($ad['excludes'] ?? [])),
        'autoadd'=>array_values((array)($ad['autoadd'] ?? [])),
      ];
    }
    $q['baseadds'] = $baseadds;
    // if a heater is offered, make sure the Extended PEP pad is offered too (auto-added when the client picks a heater)
    $heaterIds = ['heat','heat50','heat70','heatgas','heatgaslp'];
    $offeredIds = array_column($items, 'id');
    if (array_intersect($heaterIds, $offeredIds) && !in_array('heaterpad', $offeredIds, true)){
      foreach (($cat[$line]['addons'] ?? []) as $ad){
        if (($ad['id'] ?? '') === 'heaterpad'){
          $items[] = ['id'=>'heaterpad','label'=>$ad['label'],'desc'=>$ad['desc'] ?? '','price'=>(float)($ad['price'] ?? 0),'pre'=>false,'excludes'=>array_values((array)($ad['excludes'] ?? [])),'autoadd'=>[]];
          break;
        }
      }
    }
    // custom lines
    foreach ((array)($_POST['keepcust'] ?? []) as $cid=>$one){
      foreach (($q['items'] ?? ($job['quote']['items'] ?? [])) as $prev){
        if (($prev['id'] ?? '') === $cid && str_starts_with($cid, 'cust-')){
          $prev['price'] = money_num($_POST['custprice'][$cid] ?? (string)$prev['price']);
          $items[] = $prev;
        }
      }
    }
    $nl = (array)($_POST['cust_label'] ?? []);
    foreach ($nl as $i=>$cl){
      $cl = trim(mb_substr($cl, 0, 140)); if ($cl === '') continue;
      $items[] = ['id'=>'cust-' . bin2hex(random_bytes(3)), 'label'=>$cl, 'desc'=>trim(mb_substr($_POST['cust_desc'][$i] ?? '', 0, 240)), 'price'=>money_num($_POST['cust_price'][$i] ?? ''), 'pre'=>false, 'excludes'=>[]];
    }
    // "Save as a default add-on": promote a ticked custom option into the catalog so it
    // appears (with full Off/Optional/In-the-price flexibility) on every future quote, both brands.
    // Pre-priced at what was entered. The custom line above still stays welded to THIS client.
    $catFileP = DATA_DIR . '/catalog.json';
    $rawCat = null; $catDirty = false;
    foreach ($nl as $i=>$cl){
      if (empty($_POST['cust_default'][$i])) continue;
      $cl = trim(mb_substr($cl, 0, 140)); if ($cl === '') continue;
      if ($rawCat === null){ $rawCat = is_file($catFileP) ? (json_decode(file_get_contents($catFileP), true) ?: []) : []; }
      $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '_', $cl)); $slug = trim($slug, '_');
      if ($slug === '') $slug = 'opt_' . bin2hex(random_bytes(2));
      $aid = 'def_' . $slug;
      $desc = trim(mb_substr($_POST['cust_desc'][$i] ?? '', 0, 240));
      $price = (float)money_num($_POST['cust_price'][$i] ?? '');
      foreach ($rawCat as $lk => &$lv){
        if ($lk === '' || $lk[0] === '_' || !is_array($lv) || !isset($lv['addons']) || !is_array($lv['addons'])) continue;
        $found = false;
        foreach ($lv['addons'] as &$ad){ if (($ad['id'] ?? '') === $aid){ $ad['label'] = $cl; $ad['desc'] = $desc; $ad['price'] = $price; $found = true; break; } }
        unset($ad);
        if (!$found) $lv['addons'][] = ['id'=>$aid, 'label'=>$cl, 'desc'=>$desc, 'price'=>$price, 'excludes'=>[]];
        $catDirty = true;
      }
      unset($lv);
    }
    if ($catDirty && is_array($rawCat)){
      $jj = json_encode($rawCat, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
      if ($jj !== false){ $tmpC = $catFileP . '.tmp'; if (file_put_contents($tmpC, $jj) !== false) @rename($tmpC, $catFileP); }
    }
    // additional-service lines (deck / refurb / paving) - keep existing
    foreach ((array)($_POST['keepsvc'] ?? []) as $sid=>$one){
      foreach (($q['items'] ?? ($job['quote']['items'] ?? [])) as $prev){
        if (($prev['id'] ?? '') === $sid && str_starts_with($sid, 'svc-')){
          $prev['price'] = money_num($_POST['svcprice'][$sid] ?? (string)$prev['price']);
          $prev['svc'] = true;
          $items[] = $prev;
        }
      }
    }
    // additional-service lines - new from the calculator
    foreach ((array)($_POST['svc_label'] ?? []) as $i=>$sl){
      $sl = trim(mb_substr($sl, 0, 160)); if ($sl === '') continue;
      $items[] = ['id'=>'svc-' . bin2hex(random_bytes(3)), 'label'=>$sl, 'desc'=>trim(mb_substr($_POST['svc_desc'][$i] ?? '', 0, 240)), 'price'=>money_num($_POST['svc_price'][$i] ?? ''), 'pre'=>!empty($_POST['svc_pre'][$i]), 'excludes'=>[], 'autoadd'=>[], 'svc'=>true];
    }
    $q['items'] = $items;
    $q['r18'] = !empty($_POST['cx6_q18']) ? 1 : 0;   // CX6: the price and every option rounded to a multiple of 18
    if ($q['r18']) foreach ($q['items'] as $cx6i => $cx6it) { $cx6p = (float)($cx6it['price'] ?? 0); $cx6r = round($cx6p / 18) * 18; if ($cx6r == 0 && $cx6p != 0) $cx6r = $cx6p > 0 ? 18 : -18; $q['items'][$cx6i]['price'] = $cx6r; }   // CX6: a priced line never rounds to nothing
    // curated self-serve menu: which catalog add-ons the client may add themselves
    $cm = [];
    foreach (($cat[$line]['addons'] ?? []) as $ad){ $aid = $ad['id'] ?? ''; if ($aid !== '' && !empty($_POST['clientadd'][$aid]) && (($_POST['place'][$aid] ?? '') === 'optional')) $cm[] = $aid; }
    $q['client_menu'] = $cm;
    if (($q['status'] ?? 'draft') === 'published'){
      $q['expires'] = date('Y-m-d', strtotime('+' . $q['validity_days'] . ' days', strtotime($q['published_ts'] ?? 'now')));
    }
    $job['quote'] = $q;
    save_job($job);
    $ok('Quote saved.' . (($q['status'] ?? 'draft') === 'draft' ? ' Still a draft - the client cannot see it until you publish.' : ' The live quote on the client page is updated.'));
  }

  if ($act === 'q_publish'){
    // The moment a price becomes a promise. Owner only, refused server-side.
    require_cap('publish_quote');
    $q = quote_get($job);
    if (!$q){ $ok('Build the quote first, then publish.'); }
    elseif (($q['status'] ?? '') === 'approved'){ $ok('Already approved and locked.'); }
    else {
      $q['status'] = 'published';
      $q['published'] = date('M j, Y');
      $q['published_ts'] = date('Y-m-d');
      $q['expires'] = date('Y-m-d', strtotime('+' . (int)($q['validity_days'] ?? 30) . ' days'));
      $job['quote'] = $q;
      log_activity($job, 'send', 'You published the interactive quote (' . money_fmt(quote_client_base($q)) . ' base)', 'You');
      save_job($job);
      $mailed = false;
      if (!empty($_POST['email_client'])){
        [$job, $ch] = ensure_job_links($job); if ($ch) save_job($job);
        $url = short_url($job['links']['client'] ?? '');
        $mailed = portal_notify_client($job, 'Your quote is ready - ' . $job['name'],
          "Your quote is ready on your project page.\n\nProject: {$job['name']}\nPool: {$q['model_label']}\n\nOpen your page, tick the options you would like, and the total updates as you go. When you are happy, sign right on the page.\n\nOpen your quote: $url",
          ['heading'=>$b['name'], 'sub'=>'Your quote is ready', 'rows'=>['Project'=>$job['name'], 'Pool'=>$q['model_label']], 'cta'=>[$url, 'Open your quote'], 'note'=>'Tick the options you want - the total updates as you go. Pricing is held for ' . (int)($q['validity_days'] ?? 30) . ' days.', 'sig'=>true]);   // v1.7: signature
      }
      $ok('Quote published - live on the client page now.' . ($mailed ? ' The client got an email with their link.' : ''));
    }
  }
  if ($act === 'q_unpublish'){
    if (!empty($job['quote']) && ($job['quote']['status'] ?? '') === 'published'){ $job['quote']['status']='draft'; save_job($job); $ok('Quote taken off the client page. It is a draft again.'); }
  }
  if ($act === 'q_unlock' && ($_POST['sure'] ?? '') === 'yes'){
    if (!empty($job['quote']['approval'])){
      $sf = $job['quote']['approval']['sig'] ?? '';
      if ($sf !== '') portal_trash(DATA_DIR . '/' . $job['slug'] . '/files/' . $sf);
      unset($job['quote']['approval']); $job['quote']['status']='published';
      log_activity($job, 'approval', 'You cleared the quote approval (quote reopened)', 'You');
      save_job($job); $ok('Approval cleared - the quote is open for the client again. The old signature went to the holding area.');
    }
  }
  if ($act === 'q_delete' && ($_POST['sure'] ?? '') === 'yes'){ unset($job['quote']); save_job($job); $ok('Quote removed from this job.'); }
  if ($act === 'q_add_dp'){
    $amt = money_num($_POST['dp_amount'] ?? '4500'); if ($amt <= 0) $amt = 4500.0;
    $job['money']['payments'][] = ['label'=>'Design + Permitting (one-time fee)', 'amount'=>$amt, 'due'=>'On signing the design agreement', 'status'=>'due'];
    save_job($job); $ok('Added ' . money_fmt($amt) . ' Design + Permitting to the payment schedule.');
    header('Location: admin.php?job=' . urlencode($job['slug']) . '&tab=money'); exit;
  }
  header("Location: $self"); exit;
}

// ---------- view ----------
$q = quote_get($job);
$line = $q['line'] ?? array_key_first($cat);
$models = $cat[$line]['models'] ?? [];
$model = $q['model'] ?? (string)array_key_first($models);
$status = $q['status'] ?? 'none';
$approved = $status === 'approved' && !empty($q['approval']);
$savedBase = [];
foreach (($q['base'] ?? []) as $bi) $savedBase[$bi['id']] = $bi;
$savedItems = [];
foreach (($q['items'] ?? []) as $it) $savedItems[$it['id']] = $it;
$savedBaseAdds = [];
foreach (($q['baseadds'] ?? []) as $ba) $savedBaseAdds[$ba['id']] = $ba;
[$job, $lch] = ensure_job_links($job); if ($lch) save_job($job);
$clientShort = short_url($job['links']['client'] ?? '');
$dpAmt = $q['dp']['amount'] ?? 4500;
$dpMode = $q['dp']['mode'] ?? 'separate';
?>
<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">
<title>Quote - <?=esc($job['name'])?></title>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500;600&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
<style>
:root{--forest:#1b2a22;--ivory:#f6f2ea;--paper:#fbf9f4;--sand:#ece4d6;--ink:#23271f;--muted:#6b6f64;--line:#e0d8c8;--bronze:#b08850;--gold:#d8b878;--red:#a33b2e}
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:'Jost',sans-serif;background:var(--paper);color:var(--ink)}
header.bar{background:var(--forest);color:var(--ivory);padding:14px 18px;display:flex;align-items:center;justify-content:space-between;gap:10px}
header.bar .t{font-family:'Cormorant Garamond',serif;font-size:20px;font-weight:600}
header.bar a{color:var(--gold);text-decoration:none;font-size:14px}
main{max-width:1080px;margin:0 auto;padding:18px 16px 60px}
.cols{display:grid;grid-template-columns:1.15fr .85fr;gap:18px;align-items:start}
@media(max-width:900px){.cols{grid-template-columns:1fr}}
h2{font-family:'Cormorant Garamond',serif;color:var(--forest);font-size:22px;margin:16px 0 8px}
.card{background:#fff;border:1px solid var(--line);border-radius:14px;padding:16px;margin-bottom:14px;box-shadow:0 1px 3px rgba(27,42,34,.05)}
label{font-size:12px;color:var(--muted);display:block;margin:8px 0 3px}
select,input[type=text],textarea{width:100%;padding:10px 11px;border:1px solid var(--line);border-radius:9px;font:inherit;font-size:15px;background:var(--paper)}
button,.btn{display:inline-block;background:var(--bronze);color:#fff;border:0;border-radius:9px;padding:11px 16px;font:inherit;font-size:15px;font-weight:600;cursor:pointer;text-decoration:none}
button.ghost,.btn.ghost{background:transparent;color:var(--forest);border:1px solid var(--line)}
button.danger{background:var(--red)}button.small,.btn.small{padding:6px 10px;font-size:13px}
.flash{position:fixed;top:12px;left:50%;transform:translateX(-50%);z-index:999;max-width:92vw;background:#25502a;color:#fff;border-radius:10px;padding:12px 20px;font-size:15px;font-weight:500;box-shadow:0 4px 18px rgba(27,42,34,.35)}
.abar{display:flex;align-items:baseline;gap:10px;flex-wrap:wrap;background:#fff;border:1px solid var(--line);border-left:4px solid var(--bronze);font-family:'Cormorant Garamond',serif;font-size:19px;font-weight:600;color:var(--forest);padding:13px 16px 11px;border-radius:14px 14px 0 0;margin:0 0 0}
.abar .sub{font-family:'Jost',sans-serif;font-size:12.5px;font-weight:400;color:var(--muted)}
.abar + .card{border-top-left-radius:0;border-top-right-radius:0;border-top:0;border-left:4px solid var(--bronze);margin-top:0}
.statpill{font-size:11px;letter-spacing:1px;text-transform:uppercase;border-radius:20px;padding:4px 11px;font-weight:600;font-family:'Jost',sans-serif}
.st-none{background:var(--sand);color:var(--forest)}.st-draft{background:#f3e3c3;color:#7a5a25}.st-published{background:#dbe7f5;color:#1d4e89}.st-approved{background:#d9ead9;color:#1d4020}
.g2{display:grid;grid-template-columns:1fr 1fr;gap:8px}.g3{display:grid;grid-template-columns:1.4fr 1fr 1fr;gap:8px}
.dollar{display:flex}.dollar span{background:var(--sand);border:1px solid var(--line);border-right:0;border-radius:9px 0 0 9px;padding:10px 10px;font-weight:600;color:var(--forest)}.dollar input{border-radius:0 9px 9px 0}
.grp{margin-top:14px;border-top:1px solid var(--line);padding-top:12px}
.grp .gh{font-family:'Cormorant Garamond',serif;font-size:18px;font-weight:600;color:var(--forest)}
.grp .gs{font-size:12px;color:var(--muted);margin:2px 0 8px;line-height:1.5}
.brow{display:grid;grid-template-columns:1fr 170px;gap:10px;align-items:center;padding:7px 0;border-top:1px solid #f0ece2}
.brow:first-of-type{border-top:0}
.brow .bl{font-size:14px;color:var(--forest);font-weight:500}.brow .bl .bd{font-size:11.5px;color:var(--muted);font-weight:400}
.autotag{display:inline-block;font-size:9.5px;letter-spacing:.6px;text-transform:uppercase;font-weight:600;color:#2c6437;background:#e6efe6;border-radius:20px;padding:1px 7px;margin-left:6px;vertical-align:middle}
.subtot{display:flex;justify-content:space-between;padding:9px 2px 2px;font-weight:600;color:var(--forest);border-top:2px solid var(--forest);margin-top:6px}
.orow{display:grid;grid-template-columns:auto 1fr 150px;gap:10px;align-items:center;padding:7px 0;border-top:1px solid #f0ece2}
.orow:first-of-type{border-top:0}.orow input[type=checkbox]{width:auto;transform:scale(1.25)}
.orow .on{font-size:14px;color:var(--forest);font-weight:500}.orow .od{font-size:11.5px;color:var(--muted)}
.orow.na{opacity:.4}
.muted{color:var(--muted);font-size:13px}.row{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
.mline{display:flex;justify-content:space-between;gap:12px;padding:8px 0;border-bottom:1px solid var(--line);font-size:15px}
.mline b{color:var(--forest)}.mline.total{font-weight:600;border-bottom:0;border-top:2px solid var(--forest)}
.apok{background:#eef5ee;border:1px solid #bcd6bc;border-radius:12px;padding:12px 16px;margin:10px 0;font-size:14.5px;color:#25502a}
@media(max-width:560px){.g2,.g3{grid-template-columns:1fr}.orow{grid-template-columns:auto 1fr}.orow .dollar{grid-column:2}}
</style>
<?php @include __DIR__ . '/quote_shell_inc.php'; ?>
</head><body>
<?php portal_nav('jobs'); ?>
<div class="jobctx"><a href="admin.php?job=<?=urlencode($job['slug'])?>">&larr; Back to the job</a><span class="jc-name">&#128176; Quote &mdash; <?=esc($job['name'])?></span></div>
<style>.jobctx{display:flex;align-items:center;gap:12px;flex-wrap:wrap;background:var(--sand,#ece4d6);border-bottom:1px solid var(--line,#e0d8c8);padding:9px 18px;font-size:14px}.jobctx a{color:var(--bronze,#b08850);text-decoration:none}.jobctx a:hover{text-decoration:underline}.jobctx .jc-name{font-weight:600;color:var(--ink,#23271f)}</style>
<main>
<?php if ($flash) echo '<div class="flash">'.esc($flash).'</div>'; ?>

<?php
// The first decision on this screen is: build it from scratch, or start from one you have
// already done. Most quotes are the same shape, so that choice belongs here, above everything.
$qSources = [];
foreach ((function_exists('user_job_slugs') ? user_job_slugs(jobs_index()) : jobs_index()) as $qsSlug){
  if ($qsSlug === ($job['slug'] ?? '')) continue;
  $qsJob = load_job($qsSlug);
  if (!$qsJob || empty($qsJob['quote']) || !is_array($qsJob['quote'])) continue;
  $qsB = $qsJob['quote']['base'] ?? []; $qsI = $qsJob['quote']['items'] ?? [];
  $qsN = (is_array($qsB) ? count($qsB) : 0) + (is_array($qsI) ? count($qsI) : 0);
  if ($qsN === 0) continue;
  $qSources[] = ['slug' => $qsSlug, 'name' => $qsJob['name'] ?? $qsSlug,
                 'status' => $qsJob['quote']['status'] ?? 'draft',
                 'model' => $qsJob['quote']['model_label'] ?? '', 'lines' => $qsN];
}
$qFresh = ($status === 'none');
if ($qSources && !$approved){ ?>
<div class="abar"><span>Start this quote</span>
  <span class="sub"><?=$qFresh
    ? 'build it from scratch below, or copy one you have already done and change what differs'
    : 'this job already has a quote, so copying replaces it'?></span></div>
<div class="card">
  <?php if (!$qFresh){ ?><details><summary style="cursor:pointer;color:var(--forest);font-weight:600">Copy a different quote into this job</summary><div style="margin-top:11px"><?php } ?>
  <form method="post" onsubmit="return <?=$qFresh ? 'true' : "confirm('This replaces the quote on this job. Carry on?')"?>;">
    <input type="hidden" name="act" value="q_copy"><input type="hidden" name="csrf" value="<?=$csrf?>">
    <div class="row">
      <select name="src" style="flex:1;min-width:240px">
        <?php foreach ($qSources as $qs){ ?>
        <option value="<?=esc($qs['slug'])?>"><?=esc($qs['name'])?> &middot; <?=$qs['lines']?> lines<?php
          if ($qs['model'] !== '') echo ' &middot; ' . esc($qs['model']);
          echo ' &middot; ' . esc($qs['status']); ?></option>
        <?php } ?>
      </select>
      <button class="small" type="submit">Copy that quote into this job</button>
    </div>
  </form>
  <p class="muted" style="margin:9px 0 0">Every line, price, base cost and margin setting comes
  across, and so does the note, so read it before you send. The copy always arrives as a
  <b>draft</b> and never carries the other client's signature, publish date or expiry.</p>
  <?php if (!$qFresh){ ?></div></details><?php } ?>
</div>
<?php } ?>

<div class="abar"><span>Interactive quote</span>
<span class="statpill st-<?=esc($status)?>"><?=['none'=>'Not started','draft'=>'Draft - client cannot see it','published'=>'Live on the client page','approved'=>'Approved &amp; locked'][$status] ?? $status?></span>
<span class="sub">pool price auto-fills from Notion; the client sees one lump-sum line and signs the proposal</span></div>

<div class="card">
<?php if ($approved){ $a = $q['approval']; ?>
<?php $__qs = function_exists('qs_owner_view') && qs_owner_view($job, $csrf); if ($__qs){ ?><div hidden><?php } ?>   <?php /* v3.6 */ ?>
  <div class="apok">&#10003; Approved &amp; signed by <b><?=esc($a['name'])?></b> on <?=esc($a['date'])?> at <b><?=money_fmt((float)$a['total'])?></b> &middot; <a href="cfile.php?j=<?=esc($job['slug'])?>&f=<?=esc(rawurlencode($a['sig']))?>" target="_blank" style="color:#2c6437">view signature</a></div>
  <div style="max-width:560px">
    <div class="mline"><span>Your pool, delivered, set and installed</span><b><?=money_fmt((float)($a['client_base'] ?? 0))?></b></div>
    <?php foreach (($q['items'] ?? []) as $it){ if (!in_array($it['id'], $a['ids'] ?? [], true)) continue; ?>
    <div class="mline"><span><?=esc($it['label'])?></span><b><?=(float)$it['price'] > 0 ? money_fmt((float)$it['price']) : 'Included'?></b></div>
    <?php } ?>
    <div class="mline total"><span>Approved total</span><b><?=money_fmt((float)$a['total'])?></b></div>
    <?php if (($a['dp_mode'] ?? 'separate') !== 'included'){ ?><div class="mline" style="border-top:0"><span class="muted">Plus one-time design &amp; permitting fee, billed separately</span><b><?=money_fmt((float)($a['dp_amount'] ?? 0))?></b></div><?php } ?>
  </div>
<?php if (!empty($__qs)){ ?></div><?php } ?>
  <h2 style="font-size:19px">Next: the contract</h2>
  <p class="muted" style="max-width:640px;line-height:1.6">Signature 01 is done. The next thing the client signs is a contract: open Contracts on this job, pick the agreement, press Generate, check it, then Release. Anything the client agreed to that is not in the lists above goes into that contract, not into this quote. The button below adds the design fee to the payment schedule.</p>
  <form method="post" class="row" style="margin-top:10px">
    <input type="hidden" name="act" value="q_add_dp"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="job" value="<?=esc($job['slug'])?>">
    <span class="dollar" style="max-width:170px"><span>$</span><input type="text" name="dp_amount" value="<?=esc(rtrim(rtrim(number_format((float)$dpAmt,2),'0'),'.'))?>" inputmode="decimal"></span>
    <button class="small">Add Design + Permitting to Payments</button>
  </form>
  <form method="post" style="margin-top:16px;border-top:1px solid var(--line);padding-top:12px" onsubmit="return confirm('Reopen the quote? The recorded approval and signature move to the holding area and the client can pick again.')">
    <input type="hidden" name="act" value="q_unlock"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="sure" value="yes">
    <button class="ghost small">Unlock - clear this approval and reopen the quote</button>
  </form>
<?php } else { ?>
  <div class="cols">
  <div>
  <form method="post" id="qform">
    <input type="hidden" name="act" value="q_save"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="job" value="<?=esc($job['slug'])?>">
    <input type="hidden" name="prevline" value="<?=esc($line)?>"><input type="hidden" name="prevmodel" value="<?=esc($model)?>">
    <div class="g3">
      <div><label>Product line</label><select name="line" onchange="this.form.submit()"><?php foreach ($cat as $lk=>$lv) echo '<option value="'.esc($lk).'"'.($lk===$line?' selected':'').'>'.esc($lv['label']).'</option>'; ?></select></div>
      <div><label>Model</label><select name="model" onchange="this.form.submit()"><?php foreach ($models as $mk=>$mv) echo '<option value="'.esc($mk).'"'.($mk===$model?' selected':'').'>'.esc($mv['label'].(isset($mv['dim'])?' - '.$mv['dim']:'')).'</option>'; ?></select></div>
      <div><label>Pricing held (days)</label><input type="text" name="validity_days" value="<?=esc((string)($q['validity_days'] ?? 30))?>" inputmode="numeric"></div>
    </div>
    <p class="muted" style="margin-top:4px">Change the line or model and the pool price re-fills from Notion (your other entries save first).</p>

    <div class="grp">
      <div class="gh">Base scope - your raw costs</div>
      <div class="gs">Enter your raw cost for each line. The shell, coping and equipment auto-fill at retail and pass through with no markup <span class="autotag">retail &middot; Notion</span>. Tag everything else Labor or Material; your management, overhead, PM and profit are added below. The client only ever sees the final lump sum.</div>
      <?php
      $kindMapV = ['crane'=>'labor','transport'=>'material','storage'=>'labor','dumpster'=>'material','toilet'=>'material','excavation'=>'labor','plumbing'=>'labor','electrical'=>'labor','labour'=>'labor','equipment'=>'material'];
      foreach (($cat[$line]['base'] ?? []) as $bi){
        $ap = q_auto_price($bi, $model);
        $sv = $savedBase[$bi['id']] ?? null;
        $cost = $sv ? (float)($sv['cost'] ?? $sv['price'] ?? 0) : ($ap !== null ? $ap : 0);
        $isAuto = !empty($bi['auto']);
        $kind = $sv['kind'] ?? ($isAuto ? 'auto' : ($kindMapV[$bi['id']] ?? 'material'));
      ?>
      <div class="brow">
        <span class="bl"><?=esc(q_base_label($bi, $models[$model]['label'] ?? $model))?><?php if($isAuto){ ?> <span class="autotag">retail &middot; Notion</span><?php } else { ?> <select name="kind[<?=esc($bi['id'])?>]" class="kindsel" data-bid="<?=esc($bi['id'])?>" style="font-size:11px;padding:2px 4px;width:auto;display:inline-block;vertical-align:middle;margin-left:4px"><option value="material"<?=$kind==='material'?' selected':''?>>Material</option><option value="labor"<?=$kind==='labor'?' selected':''?>>Labor</option></select><?php } ?><div class="bd"><?=esc($bi['desc'] ?? '')?></div></span>
        <span class="dollar"><span>$</span><input type="text" name="base[<?=esc($bi['id'])?>]" class="costin" data-bid="<?=esc($bi['id'])?>" data-auto="<?=$isAuto?1:0?>" value="<?=$cost?esc(rtrim(rtrim(number_format((float)$cost,2),'0'),'.')):''?>" placeholder="0" inputmode="decimal"></span>
      </div>
      <?php } ?>
    </div>

    <div class="grp">
      <div class="gh">Margin &amp; buildup</div>
      <div class="gs">Your Template A. Editable per quote. Owner-only - the client never sees these numbers, just the final price.</div>
      <?php $mg = $q['margin'] ?? []; ?>
      <div class="g3">
        <div><label>Site supervision hours</label><input type="text" id="mgmt_hours" name="mgmt_hours" value="<?=esc((string)($mg['mgmt_hours'] ?? 0))?>" inputmode="decimal"></div>
        <div><label>Rate ($/hr)</label><span class="dollar"><span>$</span><input type="text" id="mgmt_rate" name="mgmt_rate" value="<?=esc((string)($mg['mgmt_rate'] ?? 150))?>" inputmode="decimal"></span></div>
        <div><label>Profit %</label><input type="text" id="profit_pct" name="profit_pct" value="<?=esc((string)($mg['profit_pct'] ?? 25))?>" inputmode="decimal"></div>
      </div>
      <div class="g3" style="margin-top:8px">
        <div><label>Overhead %</label><input type="text" id="oh_pct" name="oh_pct" value="<?=esc((string)($mg['oh_pct'] ?? 15))?>" inputmode="decimal"></div>
        <div><label>PM %</label><input type="text" id="pm_pct" name="pm_pct" value="<?=esc((string)($mg['pm_pct'] ?? 25))?>" inputmode="decimal"></div>
        <div></div>
      </div>
      <label style="display:flex;align-items:flex-start;gap:8px;margin-top:10px;font-size:14px;line-height:1.45;color:var(--ink);cursor:pointer"><input type="checkbox" id="cx6q18" name="cx6_q18" value="1" <?=(!empty($q['r18']) || (!isset($q['r18']) && (($q['status'] ?? 'draft') === 'draft')))?'checked':''?> style="width:auto;margin-top:3px;transform:scale(1.15)" onchange="var p=document.getElementById('profit_pct');if(p)p.dispatchEvent(new Event('input'))"><span><b>Round to multiples of 18.</b> When you save, the client price and every option price go to the nearest 18 dollars, so any total the client can pick is a multiple of 18. Untick it to keep the prices exactly as typed.</span></label><!-- CX6 -->
      <div id="costBreak" style="margin-top:10px;border:1px solid var(--line);border-radius:10px;padding:12px;background:var(--paper);font-size:13px;line-height:1.7"></div>
    </div>

    <div class="grp">
      <div class="gh">Add-ons &amp; upgrades <a href="package_prices.php" style="font-size:12px;font-weight:400;color:var(--bronze);text-decoration:none;margin-left:8px">&#9998; Edit master prices</a></div>
      <div class="gs"><b>Placement</b> decides where each item sits: <b>Off</b> = not on the quote. <b>Optional</b> = the client sees it and ticks it themselves. <b>In the price</b> = it is folded into the pool price, listed as included, and the client cannot remove it - its price is added to the base total at retail. On "Optional" you can also <b>include by default</b> (starts ticked, client can untick) and <b>let the client add</b> it from their self-serve menu. Blank price shows "set price" until you fill it.</div>
      <?php foreach (($cat[$line]['addons'] ?? []) as $ad){
        $na = in_array($model, (array)($ad['na'] ?? []), true);
        $sv = $savedItems[$ad['id']] ?? null;
        $ba = $savedBaseAdds[$ad['id']] ?? null;
        $defPrice = $ad['price'] ?? (($ad['prices'] ?? [])[$model] ?? null);
        $place = $ba ? 'base' : ($sv ? 'optional' : ($q ? 'off' : ($defPrice !== null ? 'off' : 'off')));
        $price = $ba ? (float)$ba['price'] : ($sv ? (float)$sv['price'] : $defPrice);
        $curLabel = $ba['label'] ?? ($sv['label'] ?? $ad['label']);
      ?>
      <div class="orow<?=$na?' na':''?>">
        <select name="place[<?=esc($ad['id'])?>]" class="placesel" data-aid="<?=esc($ad['id'])?>" <?=$na?'disabled':''?> style="font-size:12px;padding:6px 5px;width:auto;background:var(--paper)">
          <option value="off"<?=$place==='off'?' selected':''?>>Off</option>
          <option value="optional"<?=$place==='optional'?' selected':''?>>Optional</option>
          <option value="base"<?=$place==='base'?' selected':''?>>In the price</option>
        </select>
        <span class="on"><?=esc($curLabel)?><?=$na?' <span class="od">(not for this model)</span>':''?><div class="od"><?=esc($ad['desc'] ?? '')?></div><input type="hidden" name="label[<?=esc($ad['id'])?>]" value="<?=esc($curLabel)?>"><label style="display:inline-flex;align-items:center;gap:5px;font-size:11px;color:var(--muted);margin-top:4px;cursor:pointer"><input type="checkbox" name="clientadd[<?=esc($ad['id'])?>]" value="1" <?=in_array($ad['id'], $q['client_menu'] ?? [], true)?'checked':''?> style="width:auto;transform:scale(1.05)"<?=$na?' disabled':''?>> let the client add this</label><label style="display:inline-flex;align-items:center;gap:5px;font-size:11px;color:var(--forest);font-weight:500;margin-top:4px;margin-left:12px;cursor:pointer"><input type="checkbox" name="pre[<?=esc($ad['id'])?>]" value="1" <?=!empty($sv['pre'])?'checked':''?> style="width:auto;transform:scale(1.05)"<?=$na?' disabled':''?>> include by default</label></span>
        <span class="dollar"><span>$</span><input type="text" name="price[<?=esc($ad['id'])?>]" class="addonprice" data-aid="<?=esc($ad['id'])?>" value="<?=$price!==null&&(float)$price!=0.0?esc(rtrim(rtrim(number_format((float)$price,2),'0'),'.')):''?>" placeholder="<?=$defPrice===null?'set price':'no charge'?>" inputmode="decimal" <?=$na?'disabled':''?>></span>
      </div>
      <?php } ?>
      <?php $customs = array_values(array_filter($q['items'] ?? [], fn($x)=>str_starts_with($x['id'],'cust-'))); ?>
      <?php if ($customs){ ?><div style="font-size:13px;color:var(--forest);font-weight:600;margin-top:10px">Custom lines</div>
      <?php foreach ($customs as $cu){ ?>
      <div class="orow"><input type="checkbox" name="keepcust[<?=esc($cu['id'])?>]" value="1" checked>
        <span class="on"><?=esc($cu['label'])?><div class="od"><?=esc($cu['desc'])?> &middot; <a href="#" class="rmrow" style="color:var(--red);font-weight:600;text-decoration:none">&times; Remove</a></div></span>
        <span class="dollar"><span>$</span><input type="text" name="custprice[<?=esc($cu['id'])?>]" value="<?=esc(rtrim(rtrim(number_format((float)$cu['price'],2),'0'),'.'))?>" inputmode="decimal"></span>
      </div><?php } } ?>
      <details style="margin-top:8px"><summary style="cursor:pointer;color:var(--forest);font-weight:600;font-size:13px">+ Add a custom option</summary>
        <div class="g3" style="margin-top:8px">
          <div><label>Option</label><input type="text" name="cust_label[]" placeholder='e.g. "Glass fence upgrade"'></div>
          <div><label>Price</label><span class="dollar"><span>$</span><input type="text" name="cust_price[]" inputmode="decimal"></span></div>
          <div><label>Description</label><input type="text" name="cust_desc[]"></div>
        </div>
        <label style="display:flex;align-items:flex-start;gap:8px;margin-top:8px;font-size:13px;color:var(--ink);cursor:pointer">
          <input type="checkbox" name="cust_default[0]" value="1" style="width:auto;margin-top:3px;transform:scale(1.15)">
          <span>Also save this as a <b>default add-on</b> &mdash; it will appear on every future quote (both Plungie &amp; TLPC) at this price, with the usual Off / Optional / In-the-price control. This client keeps the exact line and price above. <span class="muted">You can re-price defaults any time under &ldquo;Edit master prices.&rdquo;</span></span>
        </label>
      </details>
    </div>

    <div class="grp">
      <div class="gh">Additional services <span class="muted" style="font-weight:400">- separate from the pool</span></div>
      <div class="gs">Work alongside the pool: decks, deck refurbishment, paving. Use the calculator - pick the service, put in the size and a rate per square foot, and it works out a rough price. Each one shows in its own Additional Services section on the client's quote and they tick the ones they want. Change any figure per job.</div>
      <?php $svcs = array_values(array_filter($q['items'] ?? [], fn($x)=>str_starts_with($x['id'],'svc-'))); ?>
      <?php foreach ($svcs as $sc){ ?>
      <div class="orow"><input type="checkbox" name="keepsvc[<?=esc($sc['id'])?>]" value="1" checked>
        <span class="on"><?=esc($sc['label'])?><div class="od"><?=esc($sc['desc'])?> &middot; <a href="#" class="rmrow" style="color:var(--red);font-weight:600;text-decoration:none">&times; Remove</a></div></span>
        <span class="dollar"><span>$</span><input type="text" name="svcprice[<?=esc($sc['id'])?>]" value="<?=esc(rtrim(rtrim(number_format((float)$sc['price'],2),'0'),'.'))?>" inputmode="decimal"></span>
      </div><?php } ?>
      <div id="svcNew"></div>
      <div style="margin-top:10px;border:1px dashed var(--line);border-radius:10px;padding:12px;background:var(--paper)">
        <div style="font-size:13px;font-weight:600;color:var(--forest);margin-bottom:8px">Service calculator</div>
        <div class="g3">
          <div><label>Service</label><select id="svcType">
            <?php foreach (quote_services() as $sv){
              $g = (isset($sv['gate']) && is_array($sv['gate'])) ? $sv['gate'] : null;
              $gAttr = $g ? ' data-gate="1" data-gate-label="'.esc($g['label'] ?? 'Gate').'" data-gate-desc="'.esc($g['desc'] ?? '').'" data-gate-price="'.esc((string)($g['price'] ?? 0)).'"' : '';
            ?>
            <option value="<?=esc($sv['id'])?>" data-rate="<?=esc((string)($sv['rate'] ?? ''))?>" data-unit="<?=esc(($sv['unit'] ?? 'area')==='linear'?'linear':'area')?>"<?=$gAttr?>><?=esc($sv['label'] ?? $sv['id'])?></option>
            <?php } ?>
          </select><a href="services.php" style="display:inline-block;margin-top:6px;font-size:12px;color:var(--bronze);font-weight:600;text-decoration:none">&#9998; Edit services &amp; rates</a></div>
          <div id="svcLbox"><label id="svcLlab">Length (ft)</label><input type="text" id="svcL" inputmode="decimal" placeholder="e.g. 20"></div>
          <div id="svcWbox"><label>Width (ft)</label><input type="text" id="svcW" inputmode="decimal" placeholder="e.g. 16"></div>
        </div>
        <div class="g3" style="margin-top:8px">
          <div><label id="svcAlab">Area (sq ft)</label><input type="text" id="svcA" inputmode="decimal" placeholder="auto"></div>
          <div><label id="svcRlab">Rate ($ / sq ft)</label><span class="dollar"><span>$</span><input type="text" id="svcR" inputmode="decimal"></span></div>
          <div><label>Rough price</label><span class="dollar"><span>$</span><input type="text" id="svcP" inputmode="decimal" readonly></span></div>
        </div>
        <div class="row" style="margin-top:8px;align-items:center;gap:10px">
          <button type="button" id="svcAdd" class="btn ghost small">Add this service</button>
          <span class="muted" id="svcHint">Enter length x width - the area and rough price fill in. Adjust the rate first, then Add. Adding saves the quote and drops it into the proposal, where the client can tick it on or off.</span>
        </div>
        <div class="muted" style="margin-top:8px;font-size:12.5px;line-height:1.5">Trex styles &amp; colors: <a href="https://www.trex.com/products/decking/colors/" target="_blank" rel="noopener" style="color:var(--forest);font-weight:600">trex.com/colors</a>. Basic = Trex Enhance (e.g. Saddle, Clam Shell, Rocky Harbor). Advanced = Trex Transcend (e.g. Spiced Rum, Havana Gold, Island Mist). Start with a basic build and upsell color/collection later.</div>
        <div class="muted" style="margin-top:4px;font-size:12.5px;line-height:1.5">Paving assumes standard base prep; heavy excavation, grading or premium stone can push it to ~$28-30/sq ft - bump the rate for those. Deck refresh covers power wash, stain &amp; seal on a timber deck; deep sanding or board repairs add.</div>
        <div class="muted" style="margin-top:4px;font-size:12.5px;line-height:1.5">Railing and pool fencing are priced per linear foot (Nashville rates with margin: wood railing $45, metal railing $90, pool fence $47). Pool fencing automatically adds a self-latching gate line at $625 - edit or remove it per job.</div>
      </div>
    </div>

    <div class="grp">
      <div class="gh">Design + Permitting fee</div>
      <div class="gs">A one-time fee, billed on its own and not credited into the pool price. Or build it into the pool price from the start. The document spells out that this fee is the working of the permit only - survey and architect/engineer/surveyor documents and permit fees stay with the client.</div>
      <div class="row" style="gap:16px">
        <span class="dollar" style="max-width:150px"><span>$</span><input type="text" name="dp_amount" value="<?=esc(rtrim(rtrim(number_format((float)$dpAmt,2),'0'),'.'))?>" inputmode="decimal"></span>
        <label style="display:inline-flex;align-items:center;gap:6px;margin:0;font-size:14px;color:var(--ink)"><input type="radio" name="dp_mode" value="separate" <?=$dpMode!=='included'?'checked':''?>> Separate one-time fee</label>
        <label style="display:inline-flex;align-items:center;gap:6px;margin:0;font-size:14px;color:var(--ink)"><input type="radio" name="dp_mode" value="included" <?=$dpMode==='included'?'checked':''?>> Build into the pool price</label>
      </div>
    </div>

    <label>Note at the top of the proposal (optional)</label>
    <textarea name="note" rows="2" placeholder="e.g. Priced from our site walk on the 27th. Crane access confirmed from the street side."><?=esc($q['note'] ?? '')?></textarea>

    <div class="row" style="margin-top:14px;border-top:1px solid var(--line);padding-top:14px">
      <button>Save<?=$status==='published'?' (updates the live quote)':' draft'?></button>
      <?php if ($q){ ?><button type="button" id="qFull" class="btn ghost">Preview the full proposal</button><?php } ?>
      <?php if ($status==='published'){ ?><a class="btn ghost" href="<?=esc($clientShort)?>" target="_blank">View as client</a><?php } ?>
    </div>
  </form>

  <?php if ($q){ ?>
  <div style="border-top:1px solid var(--line);margin-top:16px;padding-top:12px" class="row">
  <?php if ($status!=='published'){ ?>
    <form method="post" class="row" style="margin:0">
      <input type="hidden" name="act" value="q_publish"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="job" value="<?=esc($job['slug'])?>">
      <label style="display:inline-flex;align-items:center;gap:8px;margin:0;font-size:14px;color:var(--ink)"><input type="checkbox" name="email_client" value="1" <?=trim($job['client_email'] ?? '')!==''?'checked':'disabled'?> style="width:auto;transform:scale(1.2)"> Email the client their link<?=trim($job['client_email'] ?? '')===''?' <span class="muted">(no client email in Settings)</span>':''?></label>
      <button<?=cap_attr('publish_quote')?>>Publish to the client page</button>
    </form>
    <?=cap_note('publish_quote')?>
  <?php } else { ?>
    <form method="post" style="margin:0"><input type="hidden" name="act" value="q_unpublish"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="job" value="<?=esc($job['slug'])?>"><button class="ghost small">Take it off the client page (back to draft)</button></form>
    <span class="muted">Live since <?=esc($q['published'] ?? '')?><?=!empty($q['expires'])?' &middot; held until '.esc(date('M j, Y', strtotime($q['expires']))):''?></span>
  <?php } ?>
    <form method="post" style="margin:0;margin-left:auto" onsubmit="return confirm('Remove the whole quote from this job?')"><input type="hidden" name="act" value="q_delete"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="sure" value="yes"><button class="danger small">Remove quote</button></form>
  </div>
  <?php } ?>
  </div><!-- /left col -->

  <div>
    <div class="abar" style="border-left-color:#1d4e89"><span>The document they sign</span><span class="sub">updates as you build</span></div>
    <div class="card" style="border-left-color:#1d4e89">
      <?php if ($q){ echo quote_doc_css(); ?>
        <div class="qb"><div id="qpreview"></div></div>
        <?=quote_doc_js('qpreview', quote_js_data($job, $q, false))?>
      <?php } else { ?><p class="muted">Pick a line and model, set the base price and save - the proposal document appears here exactly as the client will see and sign it.</p><?php } ?>
    </div>
  </div>
  </div><!-- /cols -->
<?php } ?>
</div>

<script>
(function(){var b=document.getElementById('qFull');if(!b)return;b.addEventListener('click',function(){
  var qb=document.querySelector('.qb'); if(!qb){alert('Save the quote first, then preview.');return;}
  var st=''; document.querySelectorAll('style').forEach(function(s){st+=s.outerHTML;});
  var w=window.open('','qprev','width=780,height=960,scrollbars=yes'); if(!w){alert('Allow pop-ups to preview.');return;}
  w.document.write('<!doctype html><html><head><meta char'+'set=utf-8><title>Proposal preview</title>'+st+'<style>body{background:#e9e6df;margin:0;padding:22px}.pvw{max-width:700px;margin:0 auto}.pvbar{max-width:700px;margin:0 auto 14px;font:600 13px system-ui;color:#444}</style></head><body><div class="pvbar">Preview only - this is exactly what your client sees. Close when done.</div><div class="pvw">'+qb.outerHTML+'</div></body></html>');
  w.document.close();
});})();
</script>
<script>
(function(){
  var t=document.getElementById('svcType'); if(!t) return;
  var L=document.getElementById('svcL'),W=document.getElementById('svcW'),A=document.getElementById('svcA'),R=document.getElementById('svcR'),P=document.getElementById('svcP'),form=document.getElementById('qform');
  var Llab=document.getElementById('svcLlab'),Alab=document.getElementById('svcAlab'),Rlab=document.getElementById('svcRlab'),Wbox=document.getElementById('svcWbox');
  function num(x){var v=parseFloat(String(x==null?'':x).replace(/[^0-9.]/g,''));return isFinite(v)?v:0;}
  function unit(){return t.options[t.selectedIndex].getAttribute('data-unit')||'area';}
  function qty(){ if(unit()==='linear'){ var lf=num(L.value); if(lf>0) A.value=lf; return num(A.value); } var a=num(L.value)*num(W.value); if(a>0) A.value=a; return num(A.value); }
  function recompute(){ var q=qty(); var p=Math.round(q*num(R.value)); P.value=p>0?p:''; }
  function applyUnit(){ if(unit()==='linear'){ Llab.textContent='Linear feet'; Wbox.style.display='none'; Alab.textContent='Linear feet (total)'; Rlab.textContent='Rate ($ / linear ft)'; } else { Llab.textContent='Length (ft)'; Wbox.style.display=''; Alab.textContent='Area (sq ft)'; Rlab.textContent='Rate ($ / sq ft)'; } }
  function setRate(){ var o=t.options[t.selectedIndex]; R.value=o.getAttribute('data-rate')||''; applyUnit(); L.value='';W.value='';A.value=''; recompute(); }
  [L,W,A,R].forEach(function(el){el.addEventListener('input',recompute);});
  t.addEventListener('change',setRate);
  setRate();
  document.getElementById('svcAdd').addEventListener('click',function(){
    var o=t.options[t.selectedIndex]; var u=unit(); var q=qty();
    if(q<=0){alert('Enter a size - the length (and width for decks and paving), or the measurement.');return;}
    var rate=num(R.value), price=num(P.value)||Math.round(q*rate);
    var uw=(u==='linear')?'linear ft':'sq ft';
    var dims=(u==='area'&&num(L.value)>0&&num(W.value)>0)?(num(L.value)+' x '+num(W.value)+' ft, '):'';
    var label=o.text+' ('+dims+q+' '+uw+')';
    var desc='Approx '+q+' '+uw+' at $'+rate+' per '+uw+'.';
    var mk=function(n,val){var i=document.createElement('input');i.type='hidden';i.name=n;i.value=val;form.appendChild(i);};
    mk('svc_label[]',label); mk('svc_desc[]',desc); mk('svc_price[]',price);
    if(o.getAttribute('data-gate')==='1'){ mk('svc_label[]',o.getAttribute('data-gate-label')||'Gate'); mk('svc_desc[]',o.getAttribute('data-gate-desc')||''); mk('svc_price[]',o.getAttribute('data-gate-price')||'0'); }
    form.submit();
  });
})();
</script>
<script>
(function(){
  var cb=document.getElementById('costBreak'); if(!cb) return;
  function num(x){var v=parseFloat(String(x==null?'':x).replace(/[^0-9.-]/g,''));return isFinite(v)?v:0;}
  function money(v){return '$'+Math.round(v).toLocaleString('en-US');}
  function g(id){var e=document.getElementById(id);return e?num(e.value):0;}
  function row(label,val,strong){return '<div style="display:flex;justify-content:space-between;gap:10px'+(strong?';border-top:2px solid var(--forest);margin-top:5px;padding-top:6px;font-weight:600;color:var(--forest)':'')+'"><span>'+label+'</span><b>'+money(val)+'</b></div>';}
  function calc(){
    var labor=0,material=0,retail=0;
    document.querySelectorAll('.costin').forEach(function(inp){
      var v=num(inp.value);
      if(inp.getAttribute('data-auto')==='1'){ retail+=v; return; }
      var bid=inp.getAttribute('data-bid');
      var sel=document.querySelector('.kindsel[data-bid="'+bid+'"]');
      var k=sel?sel.value:'material';
      if(k==='labor') labor+=v; else material+=v;
    });
    var mh=g('mgmt_hours'),mr=g('mgmt_rate'),oh=g('oh_pct'),pm=g('pm_pct'),pr=g('profit_pct');
    var mgmt=mh*mr, ohAmt=(oh/100)*(labor+mgmt), pmAmt=(pm/100)*(labor+mgmt);
    var costSub=labor+material+mgmt+ohAmt+pmAmt, profit=(pr/100)*costSub, poolPrice=costSub+profit+retail;
    var inbase=0;
    document.querySelectorAll('.placesel').forEach(function(sel){
      if(sel.value!=='base') return;
      var pr2=document.querySelector('.addonprice[data-aid="'+sel.getAttribute('data-aid')+'"]');
      inbase+=num(pr2?pr2.value:0);
    });
    var client=poolPrice+inbase;
    var cx6r=document.getElementById('cx6q18'); if(cx6r&&cx6r.checked){ var cx6f=cx6r.form, cx6i=cx6f&&cx6f.querySelector('input[name="dp_mode"][value="included"]'), cx6d=(cx6i&&cx6i.checked)?num((cx6f.querySelector('input[name="dp_amount"]')||{}).value):0; client=Math.round((client+cx6d)/18)*18-cx6d; }   // CX6: as the client will see it (the price with the design fee built in goes to 18)
    // --- margin guardrail (owner-only) ---
    var FLOOR=15, warns=[];
    if(pr<FLOOR) warns.push('Profit is set to '+pr+'% — below your '+FLOOR+'% floor. Raise the profit % or trim cost.');
    document.querySelectorAll('.placesel').forEach(function(sel){
      if(sel.value!=='base') return;
      var pr3=document.querySelector('.addonprice[data-aid="'+sel.getAttribute('data-aid')+'"]');
      var pv=num(pr3?pr3.value:0);
      if(pv<=0){ var re=sel.closest('.orow'); var nm=(re&&re.querySelector('.on'))?re.querySelector('.on').childNodes[0].textContent.trim():'An upgrade'; warns.push('“'+nm+'” is folded into the price at $0 — it’s being given away free.'); }
    });
    var h=row('Labor',labor)+row('Material',material)
      +row('Management ('+mh+' hr &times; $'+mr+')',mgmt)
      +row('Overhead '+oh+'%',ohAmt)+row('PM '+pm+'%',pmAmt)
      +'<div style="display:flex;justify-content:space-between;gap:10px;border-top:1px solid var(--line);margin-top:4px;padding-top:4px"><span>Cost subtotal</span><b>'+money(costSub)+'</b></div>'
      +row('Profit '+pr+'%',profit)
      +row('Shell + equipment (retail, pass-through)',retail)
      +(inbase>0?row('Upgrades folded into the price (retail)',inbase):'')
      +row('Client price - the one lump sum they see',client,true);
    if(warns.length){ h='<div style="background:#7c2d21;color:#fff;border-radius:8px;padding:8px 10px;margin-bottom:8px;font-weight:600;line-height:1.5">&#9888; '+warns.join('<br>&#9888; ')+'</div>'+h; }
    cb.innerHTML=h;
    var bl=document.getElementById('baseSubLive'); if(bl) bl.textContent=money(client);
  }
  document.querySelectorAll('.costin,.kindsel,.placesel,.addonprice,#mgmt_hours,#mgmt_rate,#oh_pct,#pm_pct,#profit_pct').forEach(function(el){el.addEventListener('input',calc);el.addEventListener('change',calc);});
  calc();
})();
</script>
<script>
document.querySelectorAll('.rmrow').forEach(function(a){a.addEventListener('click',function(e){e.preventDefault();var row=a.closest('.orow');if(!row)return;var cb=row.querySelector('input[type=checkbox]');var lbl=(row.querySelector('.on')?row.querySelector('.on').childNodes[0].textContent:'this line').trim();if(!confirm('Remove '+lbl+' from the quote? This saves the quote.'))return;if(cb)cb.checked=false;row.style.opacity='.35';var f=a.closest('form');if(f)f.submit();});});
</script>
<style>
.grp>.gh{cursor:pointer;display:flex;align-items:center;gap:8px;user-select:none}
.grp>.gh::before{content:'\25be';font-size:12px;color:var(--bronze);display:inline-block;transition:transform .15s}
.grp.collapsed>.gh::before{transform:rotate(-90deg)}
.grp.collapsed .grpbody{display:none}
#wgBar{margin:8px 0 2px;font-size:12px}
#wgBar a{color:var(--bronze);font-weight:600;text-decoration:none}
</style>
<script>
(function(){
  var grps=[].slice.call(document.querySelectorAll('#qform .grp'));
  if(!grps.length) return;
  grps.forEach(function(g){
    var gh=g.querySelector('.gh'); if(!gh || g.querySelector('.grpbody')) return;
    var body=document.createElement('div'); body.className='grpbody';
    var n=gh.nextSibling;
    while(n){ var next=n.nextSibling; body.appendChild(n); n=next; }
    g.appendChild(body);
    var key='wgrp:'+(gh.textContent||'').trim().slice(0,40);
    try{ if(localStorage.getItem(key)==='1') g.classList.add('collapsed'); }catch(e){}
    gh.addEventListener('click',function(){
      g.classList.toggle('collapsed');
      try{ localStorage.setItem(key, g.classList.contains('collapsed')?'1':'0'); }catch(e){}
    });
  });
  var bar=document.createElement('div'); bar.id='wgBar';
  bar.innerHTML='<a href="#" id="wgAll">Collapse all sections</a>';
  grps[0].parentNode.insertBefore(bar, grps[0]);
  document.getElementById('wgAll').addEventListener('click',function(e){
    e.preventDefault();
    var collapse=grps.some(function(g){return !g.classList.contains('collapsed');});
    grps.forEach(function(g){
      g.classList.toggle('collapsed', collapse);
      var gh=g.querySelector('.gh'); if(gh){ try{ localStorage.setItem('wgrp:'+(gh.textContent||'').trim().slice(0,40), collapse?'1':'0'); }catch(e){} }
    });
    this.textContent=collapse?'Expand all sections':'Collapse all sections';
  });
})();
</script>
<script>var fl=document.querySelector('.flash');if(fl)setTimeout(function(){fl.style.transition='opacity .4s';fl.style.opacity='0';setTimeout(function(){fl.remove()},450)},4500);</script>
</main></body></html>
