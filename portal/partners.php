<?php
// partners.php - Trade partners / subcontractor applications board + list (v1.2, 2026-09-09).
// Applications from wallabyhomes.com/subcontractors.html land here through intake.php (kind=contractor).
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/partner_lib.php';
if (is_file(__DIR__ . '/bid_lib.php')) require_once __DIR__ . '/bid_lib.php';   // bid history on the partner (v1.3)
if (is_file(__DIR__ . '/psearch_lib.php')) require_once __DIR__ . '/psearch_lib.php';   // PS1: close matches, not just exact spelling
require_admin();
require_cap('partners');

$csrf = csrf_token();
$flash = $_SESSION['wp_flash'] ?? ''; unset($_SESSION['wp_flash']);
$ok = function($m){ $_SESSION['wp_flash'] = $m; };
$self = 'partners.php';
$view = (($_GET['view'] ?? '') === 'list') ? 'list' : 'board';
$id = (string)($_GET['id'] ?? '');
$q = trim((string)($_GET['q'] ?? ''));
$kind = in_array($_GET['kind'] ?? '', ['trade', 'professional', 'supplier'], true) ? $_GET['kind'] : '';   // v1.5, suppliers v1.6
$cat = trim((string)($_GET['cat'] ?? ''));   // v1.6: a category id, or 'none'
$tr = trim((string)($_GET['tr'] ?? ''));     // v1.6: one trade inside the category
$tier = in_array($_GET['tier'] ?? '', ['approved', 'not_approved', 'unapproved'], true) ? $_GET['tier'] : '';   // v1.7: approval tier filter
$qs = function($over = []) use (&$view, &$kind, &$cat, &$tr, &$tier){ $a = array_filter(array_merge(['view' => $view, 'kind' => $kind, 'cat' => $cat, 'tr' => $tr, 'tier' => $tier], $over), fn($v) => $v !== '' && $v !== null); return 'partners.php?' . http_build_query($a); };
if (($_GET['from'] ?? '') === 'roster' && $flash === '') $flash = 'Your People list lives here now. Everyone from it was brought across.';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'){
  csrf_check();
  $act = (string)($_POST['act'] ?? '');

  if ($act === 'partner_create'){
    $P = partner_create([
      'company' => $_POST['company'] ?? '',
      'name' => $_POST['name'] ?? '',
      'email' => $_POST['email'] ?? '',
      'phone' => $_POST['phone'] ?? '',
      'trades' => $_POST['trades'] ?? '',
      'kind' => $_POST['kind'] ?? 'trade',
      'cats' => (array)($_POST['cats'] ?? []),
      'role' => $_POST['role'] ?? '',
      'service_areas' => $_POST['service_areas'] ?? '',
      'message' => $_POST['message'] ?? '',
      'source' => 'Office',
      'source_detail' => 'Manual entry',
    ], ['source_side'=>'office', 'notify'=>false]);
    if ($P){ $ok('Partner ' . $P['id'] . ' added.'); header('Location: ' . $self . '?id=' . rawurlencode($P['id'])); exit; }
    $ok('Could not add the partner.'); header('Location: ' . $self); exit;
  }

  $p = load_partner((string)($_POST['id'] ?? ''));
  if (!$p || !partner_can_see($p)){ $ok('Partner not found.'); header('Location: ' . $self); exit; }

  if ($act === 'partner_save'){
    $p['company'] = trim(mb_substr((string)($_POST['company'] ?? ''), 0, 120));
    $p['contact']['name'] = trim(mb_substr((string)($_POST['name'] ?? ''), 0, 120));
    $p['contact']['email'] = trim(mb_substr((string)($_POST['email'] ?? ''), 0, 160));
    $p['contact']['phone'] = trim(mb_substr((string)($_POST['phone'] ?? ''), 0, 40));
    $p['trades'] = partner_split_list((string)($_POST['trades'] ?? ''));
    if (function_exists('tl_resolve_keep')) $p['trades'] = tl_resolve_keep($p['trades']);   // TX1: a trade's name becomes its id
    if (($p['trade_review'] ?? '') === 'none' && $p['trades']) unset($p['trade_review']);   // TX1: the office gave a trade, nothing left to ask
    $p['kind'] = in_array($_POST['kind'] ?? '', ['trade', 'professional', 'supplier'], true) ? $_POST['kind'] : 'trade';
    $p['cats'] = array_values(array_intersect(array_map('strval', (array)($_POST['cats'] ?? [])), array_column(cat_all(), 'id')));   // v1.6
    if (!$p['cats']) cat_autofill($p);
    $p['supplier'] = ['account' => trim(mb_substr((string)($_POST['sup_account'] ?? ''), 0, 60)), 'rep' => trim(mb_substr((string)($_POST['sup_rep'] ?? ''), 0, 160)), 'branch' => trim(mb_substr((string)($_POST['sup_branch'] ?? ''), 0, 120))];
    $p['contact']['role'] = trim(mb_substr((string)($_POST['role'] ?? ''), 0, 120));
    $p['service_areas'] = trim(mb_substr((string)($_POST['service_areas'] ?? ''), 0, 400));
    $p['crew_size'] = trim(mb_substr((string)($_POST['crew_size'] ?? ''), 0, 60));
    $p['rates'] = trim(mb_substr((string)($_POST['rates'] ?? ''), 0, 200));
    $p['license_number'] = trim(mb_substr((string)($_POST['license_number'] ?? ''), 0, 60));
    $p['work_link'] = trim(mb_substr((string)($_POST['work_link'] ?? ''), 0, 300));
    $p['rating'] = max(0, min(5, (int)($_POST['rating'] ?? 0)));
    $p['assigned_to'] = trim(mb_substr((string)($_POST['assigned_to'] ?? ''), 0, 120));
    $p['notes'] = trim(mb_substr((string)($_POST['notes'] ?? ''), 0, 4000));
    $fu = trim((string)($_POST['follow_up'] ?? ''));
    $p['follow_up'] = $fu !== '' ? strtotime($fu) : null;
    foreach (PARTNER_DOCS as $k => $lb){
      $p['docs'][$k] ??= ['ok'=>false, 'expires'=>null, 'note'=>''];
      $p['docs'][$k]['ok'] = !empty($_POST['doc_ok'][$k]);
      $ex = trim((string)($_POST['doc_exp'][$k] ?? ''));
      $p['docs'][$k]['expires'] = $ex !== '' ? (strtotime($ex) ?: null) : null;
      $p['docs'][$k]['note'] = trim(mb_substr((string)($_POST['doc_note'][$k] ?? ''), 0, 200));
    }
    if (!empty($_POST['note_line'])) partner_log($p, 'note', trim(mb_substr((string)$_POST['note_line'], 0, 500)), 'office');
    save_partner($p);
    $synced = function_exists('sync_roster_member_to_jobs') ? sync_roster_member_to_jobs(dir_roster_shape($p)) : 0;   // v1.5: teams follow the directory
    $ok('Saved.' . ($synced ? ' Updated on ' . $synced . ' job' . ($synced === 1 ? '' : 's') . '.' : ''));
    header('Location: ' . $self . '?id=' . rawurlencode($p['id'])); exit;
  }

  if ($act === 'partner_stage'){
    $stage = (string)($_POST['stage'] ?? '');
    $reason = (string)($_POST['decline_reason'] ?? '');
    if (partner_set_stage($p, $stage, $reason)){ save_partner($p); $ok('Stage updated.'); }
    else $ok('That stage is not valid.');
    header('Location: ' . $self . '?id=' . rawurlencode($p['id'])); exit;
  }

  if ($act === 'partner_unapprove'){   // v1.7: a deliberate block. Reason and note required; logged with who and when.
    [$good, $msg] = partner_unapprove($p, (string)($_POST['reason'] ?? ''), (string)($_POST['note'] ?? ''));
    if ($good) save_partner($p);
    $ok($good ? $msg : 'Not unapproved. ' . $msg);
    header('Location: ' . $self . '?id=' . rawurlencode($p['id'])); exit;
  }

  if ($act === 'partner_reapprove'){   // v1.7: Owner only
    if (user_role() !== 'owner'){ $ok('Only the owner can lift an Unapproved block.'); }
    else { [$good, $msg] = partner_reapprove($p); if ($good) save_partner($p); $ok($msg); }
    header('Location: ' . $self . '?id=' . rawurlencode($p['id'])); exit;
  }

  if ($act === 'partner_upload'){
    $n = 0;
    $tag = in_array($_POST['tag'] ?? '', ['insurance','w9','license','agreement','work','other'], true) ? $_POST['tag'] : 'other';
    if (!empty($_FILES['docs']) && is_array($_FILES['docs']['name'] ?? null)){
      foreach ($_FILES['docs']['name'] as $i => $nm){
        if (($_FILES['docs']['error'][$i] ?? 1) !== UPLOAD_ERR_OK) continue;
        $tmp = $_FILES['docs']['tmp_name'][$i];
        if (!is_uploaded_file($tmp) || (int)$_FILES['docs']['size'][$i] > 15 * 1024 * 1024) continue;
        $mime = function_exists('mime_content_type') ? (string)@mime_content_type($tmp) : 'application/octet-stream';
        if (partner_store_file($p, ['name'=>(string)$nm, 'mime'=>$mime, 'path'=>$tmp, 'tag'=>$tag])) $n++;
      }
    }
    if ($n){ partner_log($p, 'file', 'You added ' . $n . ' file' . ($n === 1 ? '' : 's') . ' (' . $tag . ').', 'office'); save_partner($p); $ok($n . ' file' . ($n === 1 ? '' : 's') . ' added.'); }
    else $ok('No file was added. PDF and images up to 15 MB.');
    header('Location: ' . $self . '?id=' . rawurlencode($p['id'])); exit;
  }

  if ($act === 'partner_request_docs'){   // v1.5
    [$rq, $rm] = dir_request_docs($p, null);
    if ($rq) save_partner($p);
    $ok($rm);
    header('Location: ' . $self . (($_POST['back'] ?? '') === 'list' ? '' : '?id=' . rawurlencode($p['id']))); exit;
  }

  if ($act === 'partner_delete'){
    if (!user_can('delete_job')){ $ok('Only the owner can delete a partner.'); }
    else { partner_soft_delete($p['id']); $ok('Partner moved to trash.'); header('Location: ' . $self); exit; }
    header('Location: ' . $self . '?id=' . rawurlencode($p['id'])); exit;
  }

  header('Location: ' . $self); exit;
}

$partners = partners_visible();
// PS1 (10 Dec 2026): the search finds close matches too. Exact matches first, then close ones; nothing at all gives
// "Did you mean...?" with the 3 closest names. One matcher for every partner search: psearch_lib.php.
$psExact = []; $psSuggest = []; $psFound = 0;
if ($q !== '' && function_exists('ps_query_words') && !ps_query_words($q)) $q = '';   // only punctuation: no search
if ($q !== '' && function_exists('ps_search')){
  $byId = []; foreach ($partners as $P) $byId[(string)$P['id']] = $P;
  $psRes = ps_search(array_map('ps_partner_doc', $partners), $q);
  $psExact = array_flip($psRes['exact']); $psSuggest = $psRes['suggest']; $psFound = count($psRes['exact']) + count($psRes['close']);
  $partners = [];
  foreach (array_merge($psRes['exact'], $psRes['close']) as $pid) if (isset($byId[$pid])) $partners[] = $byId[$pid];
} elseif ($q !== ''){
  $ql = mb_strtolower($q);
  $partners = array_values(array_filter($partners, function($P) use ($ql){
    $hay = mb_strtolower(implode(' ', [$P['company'] ?? '', $P['contact']['name'] ?? '', $P['contact']['email'] ?? '', $P['contact']['phone'] ?? '', (function_exists('tl_words') ? tl_words($P['trades'] ?? []) : implode(' ', $P['trades'] ?? [])), $P['service_areas'] ?? '', $P['contact']['role'] ?? '', dir_kind_label($P), implode(' ', cat_labels($P))]));
    return strpos($hay, $ql) !== false;
  }));
}
if ($kind !== '') $partners = array_values(array_filter($partners, fn($P) => dir_kind($P) === $kind));
$kindCounts = ['trade' => 0, 'professional' => 0, 'supplier' => 0]; foreach (partners_visible() as $P) $kindCounts[dir_kind($P)]++;
// v1.6: category chips count within the current kind; the trade drop-down lists what is in the chosen category
$catPool = $partners;
$catCounts = cat_counts($catPool);
$catNone = count(array_filter($catPool, fn($P) => !cat_of($P)));
$catList = $kind !== '' ? cat_all($kind) : cat_all();
if ($cat === 'none') $partners = array_values(array_filter($partners, fn($P) => !cat_of($P)));
elseif ($cat !== '') $partners = array_values(array_filter($partners, fn($P) => in_array($cat, cat_of($P), true)));
$tradeOpts = cat_trades_in($partners, '');
if ($tr !== '') $partners = array_values(array_filter($partners, fn($P) => partner_has_trade($P, $tr)));
$tierCounts = partner_counts_by_tier($partners);   // v1.7: counted before the tier filter so every chip shows its number
if ($tier !== '') $partners = array_values(array_filter($partners, fn($P) => partner_tier($P) === $tier));
$counts = partner_counts_by_stage(array_values(array_filter($partners, fn($P) => !partner_is_unapproved($P))));
$open = null;
if ($id !== ''){
  $open = load_partner($id);
  if (!$open || !partner_can_see($open)) $open = null;
}

portal_simple_head('Trade partners');
portal_nav('partners');
?>
<style>
main{max-width:1180px}
button:not(.logout),.btn{background:var(--forest)!important;color:var(--ivory)!important}   /* v2.0: leave the nav's Log out alone */
button.ghost:not(.logout),.btn.ghost{background:transparent!important;color:var(--forest)!important;border:1px solid var(--line)}
button.danger{background:#fff!important;color:var(--red)!important;border:1px solid #dcb4ac}
.hero{display:flex;justify-content:space-between;align-items:flex-end;gap:14px;flex-wrap:wrap;margin:18px 0 12px}
.hero h1{font-family:'Cormorant Garamond',serif;font-size:30px;color:var(--forest);margin:0}
.tabs a{display:inline-flex;align-items:center;gap:6px;padding:8px 14px;border-radius:999px;border:1px solid var(--line);background:#fff;text-decoration:none;color:var(--ink);font-size:14px;min-height:40px}
.tabs a.on{background:var(--forest);color:var(--ivory);border-color:var(--forest)}
.tabs a .n{font-size:11px;background:rgba(0,0,0,.08);border-radius:999px;padding:1px 7px}
.catrow{display:flex;gap:6px;flex-wrap:wrap;align-items:center;margin:0 0 8px}
.catrow .lbl{font-size:11px;letter-spacing:.08em;text-transform:uppercase;color:var(--muted);font-weight:600;margin-right:2px}
.catrow .chip{background:var(--sand);border:1px solid transparent;border-radius:999px;padding:5px 12px;font-size:13px;color:var(--ink);text-decoration:none;display:inline-flex;gap:6px;align-items:center;min-height:32px}
.catrow .chip .n{color:var(--muted);font-size:11.5px}
.catrow .chip:hover{border-color:var(--bronze)}
.catrow .chip.on{background:var(--forest);color:var(--ivory)}
.catrow .chip.on .n{color:inherit;opacity:.8}
.catrow .chip.ghost{background:transparent;border:1px dashed var(--line);color:var(--muted)}
.trrow{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin:0 0 10px;font-size:13px}
.trrow label{margin:0;font-size:11px;letter-spacing:.06em;text-transform:uppercase;color:var(--muted)}
.trrow select{border:1px solid var(--line);border-radius:9px;padding:6px 10px;font:inherit;font-size:13.5px;background:#fff;min-width:220px;width:auto;max-width:380px}
.catpick{display:flex;gap:6px;flex-wrap:wrap;border:1px solid var(--line);border-radius:9px;padding:8px;background:var(--paper)}
.catpick label{display:inline-flex;gap:6px;align-items:center;margin:0;text-transform:none;letter-spacing:0;font-size:13px;background:#fff;border:1px solid var(--line);border-radius:999px;padding:4px 10px;cursor:pointer}
.catpick label.on{background:var(--forest);color:var(--ivory);border-color:var(--forest)}
.catpick input{width:auto;min-height:0;margin:0}
.tabs a.on .n{background:rgba(255,255,255,.18)}
.counts{display:flex;gap:8px;flex-wrap:wrap;margin:0 0 14px;align-items:center}
.counts span{display:inline-flex;gap:6px;align-items:center;background:#fff;border:1px solid var(--line);border-radius:999px;padding:6px 12px;font-size:13px}
.counts b{font-family:'Cormorant Garamond',serif;font-size:18px;color:var(--forest)}
.counts form{margin:0 0 0 auto}
.counts input[type=search]{border:1px solid var(--line);border-radius:999px;padding:7px 12px;font:inherit;font-size:13px;background:#fff;min-width:200px}
.board{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px;align-items:start}
.col{background:#fff;border:1px solid var(--line);border-radius:12px;padding:10px;min-height:120px}
.col h3{font-size:14px;margin:0 0 8px;display:flex;justify-content:space-between;gap:8px}
.col h3 .n{font-family:Jost,sans-serif;font-size:12px;background:var(--sand);border-radius:999px;padding:2px 8px;color:var(--muted)}
.tile{display:block;text-decoration:none;color:var(--ink);border:1px solid #f0ece2;border-radius:10px;padding:10px;margin:0 0 8px;background:var(--paper)}
.tile:hover{border-color:var(--forest)}
.tile .nm{font-weight:600;color:var(--forest);font-size:14.5px}
.tile .m{color:var(--muted);font-size:12.5px;margin-top:3px}
.tile.warn{border-left:4px solid #b08850}
.tile.dupe{opacity:.85}
table.list{width:100%;border-collapse:collapse;font-size:14px;background:#fff;border:1px solid var(--line);border-radius:12px;overflow:hidden}
table.list th,table.list td{padding:10px 12px;border-top:1px solid #f0ece2;text-align:left;vertical-align:top}
table.list th{background:var(--sand);font-size:11px;letter-spacing:.04em;text-transform:uppercase;color:var(--muted);border-top:0}
table.list a{color:var(--forest);font-weight:600;text-decoration:none}
/* PS1: search results, exact first, then close matches, or "Did you mean" */
.psbar{display:flex;gap:6px;align-items:baseline;flex-wrap:wrap;margin:0 0 10px;font-size:14px;color:var(--muted)}
.psbar b{color:var(--ink)}
.psbar a{color:var(--bronze)}
.psh{font-family:'Cormorant Garamond',serif;font-size:22px;color:var(--forest);margin:22px 0 8px;font-weight:600}
.psh .n{font-family:Jost,sans-serif;font-size:12px;background:var(--sand);color:var(--muted);border-radius:999px;padding:2px 8px;vertical-align:middle;font-weight:500}
table.list.ps-close{background:var(--paper)}
.psnone b{font-size:16px;color:var(--ink)}
.pssug{display:flex;gap:8px;flex-wrap:wrap;margin-top:10px}
.pssug a{display:inline-flex;align-items:center;min-height:44px;padding:0 16px;border:1px solid var(--line);border-radius:12px;background:#fff;color:var(--forest);font-weight:600;text-decoration:none}
.pssug a:hover{border-color:var(--bronze)}
.grid2{display:grid;grid-template-columns:1fr 1fr;gap:10px}
.grid3{display:grid;grid-template-columns:1fr 1fr 1fr;gap:10px}
@media(max-width:720px){.grid2,.grid3{grid-template-columns:1fr}}
.pill{display:inline-block;border-radius:999px;font-size:11px;padding:2px 8px;background:var(--sand);color:var(--muted);margin-left:6px}
.pill.red{background:#f8ecea;color:#7c2d21}
.pill.gold{background:#f3e3c3;color:#7a5a25}
.pill.green{background:#e6efe6;color:#2c6437}
.side{display:inline-block;font-size:10.5px;letter-spacing:.06em;text-transform:uppercase;border-radius:4px;padding:1px 6px;margin-right:6px}
.side.client{background:#f3e3c3;color:#7a5a25}.side.office{background:#e6efe6;color:#2c6437}.side.system{background:#f2efe8;color:#6b6f64}
.actrow{padding:8px 0;border-top:1px solid #f0ece2;font-size:14px}
.photo{display:inline-block;margin:4px 8px 4px 0}
.photo img{max-width:140px;max-height:100px;border-radius:8px;border:1px solid var(--line)}
table.docs{width:100%;border-collapse:collapse;font-size:13.5px;margin-top:6px}
table.docs td{padding:6px 8px 6px 0;border-top:1px solid #f0ece2;vertical-align:middle}
table.docs input[type=text]{width:100%;border:1px solid var(--line);border-radius:8px;padding:6px 8px;font:inherit;font-size:13px;background:var(--paper)}
table.docs input.exp{max-width:130px}
.chips span{display:inline-block;background:var(--sand);border-radius:999px;padding:3px 10px;font-size:12.5px;margin:2px 4px 2px 0}
.stars{color:#b08850;letter-spacing:2px}
/* v1.7: approval tiers */
.counts a.tchip{display:inline-flex;gap:6px;align-items:center;border-radius:999px;padding:6px 12px;font-size:13px;text-decoration:none;color:var(--ink);border:1px solid var(--line);background:#fff}
.counts a.tchip.t-approved{background:#e6efe6;color:#2c6437}
.counts a.tchip.t-not_approved{background:#f3e3c3;color:#7a5a25}
.counts a.tchip.t-unapproved{background:#efede8;color:#6b6f64}
.counts a.tchip.on{border-color:var(--forest);box-shadow:0 0 0 1px var(--forest)}
.counts a.tchip .n{font-size:11.5px;opacity:.8}
.pill.un{background:#8a2b1f;color:#fff;font-weight:600}
.pill.un::before,.unbanner b::before,.unlane h3::before{content:"\26D4  "}
.unbanner{background:#7c2d21;color:#fff;border-radius:10px;padding:10px 14px;margin:0 0 12px;font-size:14px}
.unbanner .s{font-size:12.5px;opacity:.9;margin-top:3px}
.approval{display:grid;grid-template-columns:1fr 1fr;gap:10px}
@media(max-width:720px){.approval{grid-template-columns:1fr}}
.approval .opt{border:1px solid var(--line);border-radius:10px;padding:10px 12px;background:#fff;font-size:13.5px}
.approval .opt.cur{border-color:var(--forest)}
.approval .opt.un.cur{border-color:#a33a2b;background:#fdf6f5}
.approval .opt .d{color:var(--muted);font-size:12.5px;margin-top:4px}
.unlane{margin-top:14px;background:#efede8;border:1px solid var(--line);border-left:6px solid #a33a2b;border-radius:12px;padding:10px 12px}
.unlane h3{font-size:15px;margin:0 0 8px;color:#6b6f64;display:flex;gap:8px;align-items:center}
.unlane h3 .s{font-family:Jost,sans-serif;font-size:12px;color:var(--muted);font-weight:400}
.unlane .tiles{display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:8px}
.unlane .tile{background:#f6f5f1;opacity:.85;margin:0}
.unlane .tile .nm{color:#6b6f64}
.rchip{display:inline-block;background:#f8ecea;color:#7c2d21;border-radius:999px;font-size:11.5px;padding:2px 9px;margin-top:6px}
table.list tr.un td{background:#f2f0eb;color:#8a8d84}
table.list tr.un a{color:#6b6f64}
.tier{display:inline-block;border-radius:999px;font-size:11px;padding:2px 8px}
.tier.approved{background:#e6efe6;color:#2c6437}.tier.not_approved{background:#f3e3c3;color:#7a5a25}.tier.unapproved{background:#8a2b1f;color:#fff;font-weight:600}
dialog.undlg{position:fixed;inset:0;margin:auto;height:fit-content;border:1px solid var(--line);border-radius:14px;padding:18px 20px;max-width:440px;width:92vw;box-shadow:0 12px 40px rgba(0,0,0,.18)}
dialog.undlg::backdrop{background:rgba(20,30,25,.35)}
dialog.undlg h3{font-family:'Cormorant Garamond',serif;font-size:24px;color:var(--forest);margin:0 0 4px}
dialog.undlg .opts{color:var(--muted);font-size:12px;margin-top:4px}
button.unbtn{background:#8a2b1f!important;color:#fff!important}
</style>
<main>
  <div class="hero">
    <div>
      <h1>Trade partners</h1>
      <div class="intro">Everyone you work with, in one place: trades (subs), professionals (engineers, surveyors, architects) and suppliers (yards, rental desks, retailers). Website applications land here. Add anyone to a job from its Team tab.</div>
    </div>
    <div class="tabs">
      <a href="<?=esc($qs(['view' => 'board']))?>" class="<?=$view==='board'?'on':''?>">Board</a>
      <a href="<?=esc($qs(['view' => 'list']))?>" class="<?=$view==='list'?'on':''?>">List</a>
      <a href="<?=esc($qs(['kind' => '', 'cat' => '', 'tr' => '']))?>" class="<?=$kind===''?'on':''?>">All</a>
      <a href="<?=esc($qs(['kind' => 'trade', 'cat' => '', 'tr' => '']))?>" class="<?=$kind==='trade'?'on':''?>">Trades <span class="n"><?=$kindCounts['trade']?></span></a>
      <a href="<?=esc($qs(['kind' => 'professional', 'cat' => '', 'tr' => '']))?>" class="<?=$kind==='professional'?'on':''?>">Professionals <span class="n"><?=$kindCounts['professional']?></span></a>
      <a href="<?=esc($qs(['kind' => 'supplier', 'cat' => '', 'tr' => '']))?>" class="<?=$kind==='supplier'?'on':''?>">Suppliers <span class="n"><?=$kindCounts['supplier']?></span></a>
      <a href="<?=$self?>#new">Add someone</a>
    </div>
  </div>

  <?php if ($flash) echo '<div class="flash">'.esc($flash).'</div>'; ?>

  <?php if (!$open){ ?>
  <div class="catrow">
    <span class="lbl">Category</span>
    <a class="chip<?=$cat===''?' on':''?>" href="<?=esc($qs(['cat' => '', 'tr' => '']))?>">All</a>
    <?php foreach ($catList as $c){ $n = (int)($catCounts[$c['id']] ?? 0); if (!$n && $cat !== $c['id']) continue; ?>
    <a class="chip<?=$cat===$c['id']?' on':''?>" href="<?=esc($qs(['cat' => $c['id'], 'tr' => '']))?>"><?=esc($c['name'])?> <span class="n"><?=$n?></span></a>
    <?php } ?>
    <?php if ($catNone){ ?><a class="chip<?=$cat==='none'?' on':''?>" href="<?=esc($qs(['cat' => 'none', 'tr' => '']))?>">No category <span class="n"><?=$catNone?></span></a><?php } ?>
    <a class="chip ghost" href="categories.php" title="Rename, add or reorder">Edit list</a>
  </div>
  <?php if (count($tradeOpts) > 1 || $tr !== ''){ ?>
  <form method="get" class="trrow"><input type="hidden" name="view" value="<?=esc($view)?>"><?php if ($kind !== '') echo '<input type="hidden" name="kind" value="' . esc($kind) . '">'; if ($cat !== '') echo '<input type="hidden" name="cat" value="' . esc($cat) . '">'; ?>
    <label for="trsel">Narrow to one trade</label><select id="trsel" name="tr" onchange="this.form.submit()"><option value=""><?=$cat !== '' && $cat !== 'none' ? 'Any trade in ' . esc(cat_name($cat)) : 'Any trade or discipline'?></option><?php foreach ($tradeOpts as $t) echo '<option value="' . esc($t) . '"' . ($tr === $t ? ' selected' : '') . '>' . esc(function_exists('tl_show') ? tl_show($t) : $t) . '</option>';   /* TX1: an id shows as its trade */ ?></select>
  </form>
  <?php } ?>
  <?php } ?>

  <div class="counts">
    <?php foreach (PARTNER_STAGES as $st){ if (!$counts[$st] && in_array($st, ['declined','inactive'], true)) continue; ?>
      <span><b><?=$counts[$st]?></b> <?=esc(partner_stage_label($st))?></span>
    <?php } ?>
    <?php if (!$open){ foreach (['approved', 'not_approved', 'unapproved'] as $tk){ ?>
      <a class="tchip t-<?=$tk?><?=$tier === $tk ? ' on' : ''?>" href="<?=esc($qs(['tier' => $tier === $tk ? '' : $tk]))?>"><?=esc(partner_tier_label($tk))?> <span class="n"><?=(int)$tierCounts[$tk]?></span></a>
    <?php } } ?>
    <form method="get"><input type="hidden" name="view" value="<?=esc($view)?>"><?php if ($kind !== '') echo '<input type="hidden" name="kind" value="' . esc($kind) . '">'; ?><input type="search" name="q" value="<?=esc($q)?>" placeholder="Search trade, name, area"></form>
  </div>

<?php if ($open){
  $dupes = partner_find_dupes($open);
  [$dDone, $dTotal, $dWarn] = partner_docs_status($open);
?>
  <div class="card">
    <h3><?=esc($open['company'] !== '' ? $open['company'] : ($open['contact']['name'] !== '' ? $open['contact']['name'] : 'Partner'))?>
      <?php if (partner_is_unapproved($open)){ ?><span class="pill un">Unapproved</span><?php } else { ?><span class="pill"><?=esc(partner_stage_label($open['stage'] ?? 'applied'))?></span><?php } ?>
      <span class="pill"><?=esc(dir_kind_label($open))?><?php if (trim((string)($open['contact']['role'] ?? '')) !== '') echo ' &middot; ' . esc($open['contact']['role']); ?></span>
      <?php if (dir_needs_docs($open)){ ?><span class="pill <?=$dDone===$dTotal?'green':'gold'?>">paperwork <?=$dDone?>/<?=$dTotal?></span><?php } ?>
      <?php foreach (cat_labels($open) as $cl) echo '<span class="pill" style="background:#fff;border:1px solid var(--line)">' . esc($cl) . '</span>'; ?>
      <?php foreach ($dWarn as $w) echo '<span class="pill red">'.esc($w).'</span>'; ?>
      <?php if (!empty($open['dupe_of'])) echo '<span class="pill red">dupe of '.esc($open['dupe_of']).'</span>'; ?>
      <?php if ((int)($open['rating'] ?? 0) > 0) echo '<span class="stars">'.str_repeat('&#9733;', (int)$open['rating']).'</span>'; ?>
    </h3>
    <div class="m" style="color:var(--muted);font-size:13px;margin:-4px 0 12px"><?=esc($open['id'])?>
      &middot; applied <?=esc(date('M j, Y g:i A', (int)$open['created']))?>
      &middot; source <?=esc($open['source'] ?: '-')?>
    </div>

    <?php if (partner_is_unapproved($open)){ $un = $open['unapproved']; ?>
    <div class="unbanner"><b>UNAPPROVED: do not use</b> &middot; <?=esc(partner_unapproved_reason_label($open))?>
      <div class="s">"<?=esc($un['note'] ?? '')?>" &middot; <?=esc(date('M j, Y g:i A', (int)($un['ts'] ?? 0)))?> &middot; <?=esc($un['by'] ?? '')?> &middot; Blocked from bid requests<?=user_role() === 'owner' ? '' : '. Only the owner can lift this.'?></div></div>
    <?php } ?>
    <?php if ($open['trades']){ ?><div class="chips" style="margin-bottom:10px"><?php foreach ($open['trades'] as $t) echo '<span>'.esc(function_exists('tl_show') ? tl_show($t) : $t).'</span>'; ?></div><?php } ?>
    <?php $trv = (string)($open['trade_review'] ?? ''); if ($trv !== ''){ ?><p class="muted" style="margin:0 0 10px"><strong>To sort:</strong> <?=$trv === 'other' ? 'other trade words, not on the trade list: ' . esc((string)($open['trade_other'] ?? '')) : ($trv === 'not-partner' ? 'this may not be a trade partner. Your call. Nothing was deleted.' : 'no trade given. Ask on the first call.')?></p><?php } ?>

    <form method="post">
      <input type="hidden" name="csrf" value="<?=esc($csrf)?>">
      <input type="hidden" name="act" value="partner_save">
      <input type="hidden" name="id" value="<?=esc($open['id'])?>">
      <div class="grid2">
        <div><label>Kind</label><select name="kind"><?php foreach (DIR_KINDS as $kk => $kl) echo '<option value="' . $kk . '"' . (dir_kind($open) === $kk ? ' selected' : '') . '>' . esc($kl) . (['trade' => ' (a sub: bid-outs, paperwork)', 'professional' => ' (engineer, surveyor, architect)', 'supplier' => ' (retailer, yard, rental: no paperwork)'][$kk] ?? '') . '</option>'; ?></select></div>
        <div><label>Title or role</label><input type="text" name="role" value="<?=esc($open['contact']['role'] ?? '')?>" placeholder="e.g. Civil engineer, Owner, Estimator"></div>
        <div><label>Company</label><input type="text" name="company" value="<?=esc($open['company'] ?? '')?>"></div>
        <div><label>Contact name</label><input type="text" name="name" value="<?=esc($open['contact']['name'] ?? '')?>"></div>
        <div><label>Phone</label><input type="text" name="phone" value="<?=esc($open['contact']['phone'] ?? '')?>"></div>
        <div><label>Email</label><input type="email" name="email" value="<?=esc($open['contact']['email'] ?? '')?>"></div>
        <div style="grid-column:1/-1"><label>Categories <span style="font-weight:400;text-transform:none;letter-spacing:0;color:var(--muted)">(tick any that fit; <a href="categories.php" style="color:var(--bronze)">edit the list</a>)</span></label>
          <div class="catpick"><?php $cur = cat_of($open); $sug = cat_suggest($open); foreach (cat_all(dir_kind($open)) as $c){ $on = in_array($c['id'], $cur, true); ?><label class="<?=$on ? 'on' : ''?>" onclick="setTimeout(()=>this.classList.toggle('on',this.querySelector('input').checked),0)"><input type="checkbox" name="cats[]" value="<?=esc($c['id'])?>" <?=$on ? 'checked' : ''?>> <?=esc($c['name'])?><?php if (!$on && in_array($c['id'], $sug, true)) echo ' <span style="opacity:.7;font-size:11px">suggested</span>'; ?></label><?php } ?></div></div>
        <div style="grid-column:1/-1"><label><?=['trade' => 'Trades (comma separated)', 'professional' => 'Discipline (comma separated)', 'supplier' => 'What they carry (comma separated)'][dir_kind($open)]?></label><input type="text" name="trades" list="dirwhat" value="<?=esc(implode(', ', array_map((function_exists('tl_show') ? 'tl_show' : 'strval'), $open['trades'] ?? [])))?>" placeholder="<?=dir_is_professional($open) ? 'Civil engineering, Survey, Architecture' : 'Excavation, Concrete / flatwork, Pavers'?>">
          <datalist id="dirwhat"><?php foreach (dir_is_professional($open) ? DIR_DISCIPLINES : (function_exists('bid_trades') ? bid_trades() : []) as $dw) echo '<option value="' . esc($dw) . '">'; ?></datalist></div>
        <div style="grid-column:1/-1"><label>Service areas</label><input type="text" name="service_areas" value="<?=esc($open['service_areas'] ?? '')?>"></div>
        <div><label>Crew size</label><input type="text" name="crew_size" value="<?=esc($open['crew_size'] ?? '')?>"></div>
        <div><label>Rates</label><input type="text" name="rates" value="<?=esc($open['rates'] ?? '')?>"></div>
        <div><label>Licence number</label><input type="text" name="license_number" value="<?=esc($open['license_number'] ?? '')?>"></div>
        <div><label>Work link</label><input type="text" name="work_link" value="<?=esc($open['work_link'] ?? '')?>"></div>
        <div><label>Rating (0 to 5)</label><input type="text" name="rating" value="<?=(int)($open['rating'] ?? 0)?>"></div>
        <div><label>Assigned to</label><input type="text" name="assigned_to" value="<?=esc($open['assigned_to'] ?? '')?>" placeholder="user id or email"></div>
        <div><label>Follow up</label><input type="text" name="follow_up" value="<?= !empty($open['follow_up']) ? esc(date('Y-m-d', (int)$open['follow_up'])) : '' ?>" placeholder="YYYY-MM-DD"></div>
        <div><label>Add a note</label><input type="text" name="note_line" value="" placeholder="Optional activity line"></div>
        <div style="grid-column:1/-1"><label>Notes</label><textarea name="notes" rows="3" style="width:100%;border:1px solid var(--line);border-radius:9px;padding:11px 10px;font:inherit;background:var(--paper)"><?=esc($open['notes'] ?? '')?></textarea></div>
      </div>

      <?php if (dir_is_supplier($open)){ $sp = (array)($open['supplier'] ?? []); ?>
      <div class="note" style="margin-top:12px"><b>Supplier account</b>
        <div class="grid3" style="margin-top:8px">
          <div><label>Account number</label><input type="text" name="sup_account" value="<?=esc($sp['account'] ?? '')?>"></div>
          <div><label>Your rep</label><input type="text" name="sup_rep" value="<?=esc($sp['rep'] ?? '')?>" placeholder="Name, direct line"></div>
          <div><label>Branch</label><input type="text" name="sup_branch" value="<?=esc($sp['branch'] ?? '')?>" placeholder="e.g. Nashville, Cockrill Bend"></div>
        </div>
        <div class="muted" style="font-size:12.5px;margin-top:6px">Suppliers are never chased for insurance and never go in the audit pack. Ask them for prices from Bid requests.</div>
      </div>
      <?php } else { ?>
      <div class="note" style="margin-top:12px"><b>Paperwork checklist</b><?php if (dir_is_professional($open)) echo ' <span class="pill">optional for a professional</span>'; elseif (($miss = dir_docs_missing($open))) echo ' <span class="pill red">missing: ' . esc(implode(', ', array_map(fn($x) => preg_replace('/ \(.*$/', '', $x), $miss))) . '</span>'; ?>
        <table class="docs">
          <?php foreach (PARTNER_DOCS as $k => $lb){ $d = $open['docs'][$k] ?? ['ok'=>false,'expires'=>null,'note'=>'']; ?>
          <tr>
            <td style="white-space:nowrap"><label style="display:inline-flex;gap:6px;align-items:center;margin:0"><input type="checkbox" name="doc_ok[<?=esc($k)?>]" value="1"<?= !empty($d['ok']) ? ' checked' : '' ?>> <?=esc($lb)?></label></td>
            <td><input class="exp" type="text" name="doc_exp[<?=esc($k)?>]" value="<?= !empty($d['expires']) ? esc(date('Y-m-d', (int)$d['expires'])) : '' ?>" placeholder="Expires YYYY-MM-DD"></td>
            <td><input type="text" name="doc_note[<?=esc($k)?>]" value="<?=esc($d['note'] ?? '')?>" placeholder="Note"></td>
          </tr>
          <?php } ?>
        </table>
      </div>
      <?php } ?>

      <?php
        $told = [];
        foreach (['experience'=>'Years in the trade','equipment'=>'Equipment','licensed_insured'=>'Licensed / insured','workers_comp'=>'Workers comp','w9'=>'W-9 ready','start'=>'Can start','source_detail'=>'Came in via'] as $fk => $fl){
          if (!empty($open[$fk])) $told[$fl] = $open[$fk];
        }
        if (!empty($open['sms_opt_in'])) $told['Texts OK'] = 'Yes';
        foreach (($open['fields'] ?? []) as $fk => $fv){
          if (in_array($fk, ['Name','Phone','Email','Address','Details','Company','Trades','TradesOther','ServiceAreas','Experience','CrewSize','Equipment','EquipmentOther','Rates','LicensedInsured','LicenseNumber','WorkersComp','W9','WorkLink','StartAvailability','Consent','Role','Wants'], true)) continue;
          $told[$fk] = $fv;
        }
      ?>
      <?php if ($told){ ?>
        <div class="note" style="margin-top:10px"><b>What they told us</b><br>
        <?php foreach ($told as $fk => $fv){ ?>
          <span style="display:inline-block;margin:3px 8px 3px 0"><span style="color:var(--muted)"><?=esc($fk)?>:</span> <?=esc($fv)?></span>
        <?php } ?></div>
      <?php } ?>
      <?php if (!empty($open['message'])){ ?>
        <div class="note" style="margin-top:10px"><b>Their message</b><br><?=nl2br(esc($open['message']))?></div>
      <?php } ?>
      <div style="margin-top:12px;display:flex;gap:8px;flex-wrap:wrap">
        <button type="submit">Save partner</button>
        <a class="btn ghost" href="<?=$self?>?view=<?=esc($view)?>">Back</a>
      </div>
    </form>

    <div style="margin-top:16px;display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end">
      <form method="post" style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end">
        <input type="hidden" name="csrf" value="<?=esc($csrf)?>">
        <input type="hidden" name="act" value="partner_stage">
        <input type="hidden" name="id" value="<?=esc($open['id'])?>">
        <div><label>Stage</label>
          <select name="stage"><?php foreach (PARTNER_STAGES as $st) echo '<option value="'.esc($st).'"'.(($open['stage']??'')===$st?' selected':'').'>'.esc(partner_stage_label($st)).'</option>'; ?></select>
        </div>
        <div><label>Decline reason</label>
          <select name="decline_reason"><option value="">-</option>
            <?php foreach (PARTNER_DECLINE_REASONS as $k=>$lb) echo '<option value="'.esc($k).'"'.(($open['decline_reason']??'')===$k?' selected':'').'>'.esc($lb).'</option>'; ?>
          </select>
        </div>
        <button type="submit">Update stage</button>
      </form>
      <form method="post" enctype="multipart/form-data" style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end">
        <input type="hidden" name="csrf" value="<?=esc($csrf)?>">
        <input type="hidden" name="act" value="partner_upload">
        <input type="hidden" name="id" value="<?=esc($open['id'])?>">
        <div><label>Add paperwork</label>
          <select name="tag"><option value="insurance">Insurance / COI</option><option value="w9">W-9</option><option value="license">Licence</option><option value="agreement">Signed agreement</option><option value="work">Work sample</option><option value="other">Other</option></select>
        </div>
        <div><input type="file" name="docs[]" multiple accept=".pdf,image/*"></div>
        <button type="submit">Upload</button>
      </form>
      <?php if (user_can('delete_job')){ ?>
      <form method="post" onsubmit="return confirm('Move this partner to trash?');">
        <input type="hidden" name="csrf" value="<?=esc($csrf)?>">
        <input type="hidden" name="act" value="partner_delete">
        <input type="hidden" name="id" value="<?=esc($open['id'])?>">
        <button type="submit" class="danger">Delete</button>
      </form>
      <?php } ?>
    </div>

    <?php if ($dupes){ ?>
      <div class="err" style="margin-top:12px">Possible duplicates:
        <?php foreach ($dupes as $d) echo ' <a href="'.$self.'?id='.esc(urlencode($d['id'])).'">'.esc($d['id']).'</a> ('.esc(implode(', ',$d['why'])).')'; ?>
      </div>
    <?php } ?>

    <?php if (!empty($open['files'])){ ?>
      <div class="card" style="margin-top:12px"><h3>Files</h3>
        <?php foreach ($open['files'] as $fl){
          $u = 'partner_file.php?id='.rawurlencode($open['id']).'&f='.rawurlencode($fl['file'] ?? '');
          $isImg = preg_match('/\.(jpe?g|png|webp|gif)$/i', (string)($fl['file'] ?? ''));
          $tag = (string)($fl['tag'] ?? 'other');
          if ($isImg) echo '<div class="photo"><a href="'.esc($u).'"><img src="'.esc($u).'" alt=""></a><div style="font-size:12px;color:var(--muted)">'.esc($tag).'</div></div>';
          else echo '<div><a href="'.esc($u).'">'.esc($fl['name'] ?? $fl['file']).'</a> <span class="pill">'.esc($tag).'</span> <span style="color:var(--muted);font-size:12.5px">'.esc(function_exists('human_size') ? human_size((int)($fl['bytes'] ?? 0)) : (int)($fl['bytes'] ?? 0) . ' B').' &middot; '.esc(date('M j, Y g:i A', (int)($fl['ts'] ?? 0))).(!empty($fl['source']) ? ' &middot; '.esc($fl['source']) : '').'</span></div>';
        } ?>
      </div>
    <?php } ?>

    <?php $curTier = partner_tier($open); $isUn = $curTier === 'unapproved'; ?>
    <div class="card" style="margin-top:12px" id="approval"><h3>Approval</h3>
      <div class="approval">
        <div class="opt<?=$isUn ? '' : ' cur'?>"><b><?=$isUn ? '&#9675;' : '&#9679;'?> <?=esc(partner_tier_label($isUn ? (in_array($open['stage'] ?? '', ['approved', 'active'], true) ? 'approved' : 'not_approved') : $curTier))?></b> <span class="pill <?=$curTier === 'approved' ? 'green' : 'gold'?>"><?=$curTier === 'approved' ? 'pre-ticked on bids' : 'can still bid'?></span>
          <div class="d"><?=$curTier === 'approved' ? 'Approved or Active. Ticked for you on bid requests in their trade.' : 'Set by the stage above. Not approved partners show in bid requests with an amber tag; you can tick them.'?></div></div>
        <div class="opt un<?=$isUn ? ' cur' : ''?>"><b><?=$isUn ? '&#9679;' : '&#9675;'?> Unapproved</b> <span class="pill red">blocked</span>
          <div class="d">You chose not to use them. Greyed out; they can never be sent a bid or price request.</div>
          <div style="margin-top:8px">
          <?php if (!$isUn){ ?><button type="button" class="unbtn" onclick="document.getElementById('undlg').showModal()">Unapprove...</button>
          <?php } elseif (user_role() === 'owner'){ ?><form method="post" style="margin:0" onsubmit="return confirm('Lift the Unapproved block? They go back to <?=esc(partner_tier_label(in_array($open['stage'] ?? '', ['approved', 'active'], true) ? 'approved' : 'not_approved'))?>.');"><input type="hidden" name="csrf" value="<?=esc($csrf)?>"><input type="hidden" name="act" value="partner_reapprove"><input type="hidden" name="id" value="<?=esc($open['id'])?>"><button type="submit" class="ghost">Lift the block (owner)</button></form>
          <?php } else { ?><span class="muted" style="font-size:12.5px">Only the owner can lift this.</span><?php } ?>
          </div></div>
      </div>
    </div>
    <?php if (!$isUn){ $onm = $open['company'] !== '' ? $open['company'] : ($open['contact']['name'] ?: 'this partner'); ?>
    <dialog class="undlg" id="undlg"><form method="post" style="margin:0">
      <input type="hidden" name="csrf" value="<?=esc($csrf)?>"><input type="hidden" name="act" value="partner_unapprove"><input type="hidden" name="id" value="<?=esc($open['id'])?>">
      <h3>&#9940; Unapprove <?=esc($onm)?>?</h3>
      <p class="muted" style="margin:0 0 10px;font-size:13px">They will be greyed out and cannot be ticked in any bid request.</p>
      <label for="unreason">Reason (required)</label>
      <select id="unreason" name="reason" required><option value="">Pick a reason</option><?php foreach (PARTNER_UNAPPROVE_REASONS as $rk => $rl) echo '<option value="' . esc($rk) . '">' . esc($rl) . '</option>'; ?></select>
      <label for="unnote" style="margin-top:10px">Note (required)</label>
      <textarea id="unnote" name="note" rows="3" required maxlength="500" style="width:100%;border:1px solid var(--line);border-radius:9px;padding:9px 10px;font:inherit;background:var(--paper)" placeholder="What happened, in a sentence"></textarea>
      <div style="margin-top:12px;display:flex;gap:8px"><button type="submit" class="unbtn">&#9940; Unapprove</button><button type="button" class="ghost" onclick="this.closest('dialog').close()">Cancel</button></div>
    </form></dialog>
    <?php } ?>

    <?php $onJobs = dir_partner_jobs($open); if (function_exists('acc_archive_ok') && !acc_archive_ok(current_user())) $onJobs = array_values(array_filter($onJobs, fn($jb) => empty($jb['archived'])));   /* ARC1: archived jobs are the owner's only */ ?>
    <div class="card" style="margin-top:12px"><h3>Jobs they are on <span class="pill"><?=count($onJobs)?></span></h3>
      <?php if (!$onJobs) echo '<div class="empty" style="color:var(--muted)">Not on any job team yet. Add them from a job\'s Team tab.</div>'; ?>
      <?php foreach (array_slice($onJobs, 0, 12) as $jb){ ?><div class="actrow"><a href="admin.php?job=<?=esc(urlencode($jb['slug']))?>" style="color:var(--forest);font-weight:600;text-decoration:none"><?=esc($jb['name'])?></a><?php if ($jb['archived']) echo ' <span class="pill">archived</span>'; ?></div><?php } ?>
      <?php if (dir_needs_docs($open) && dir_docs_missing($open) && trim((string)($open['contact']['email'] ?? '')) !== ''){ ?>
      <form method="post" style="margin-top:10px"><input type="hidden" name="csrf" value="<?=esc($csrf)?>"><input type="hidden" name="act" value="partner_request_docs"><input type="hidden" name="id" value="<?=esc($open['id'])?>"><button type="submit" class="ghost">Email them for the missing paperwork</button><?php if (!empty($open['docs_requested'])) echo ' <span style="color:var(--muted);font-size:12.5px">last asked ' . esc(date('M j', (int)$open['docs_requested'])) . '</span>'; ?></form>
      <?php } ?>
    </div>

    <?php if (function_exists('bid_partner_history') && user_can('bid_send') && !dir_is_professional($open)){ $bh = bid_partner_history($open['id']); $bs = bid_partner_stats($open['id']); ?>
    <div class="card" style="margin-top:12px"><h3><?=dir_is_supplier($open) ? 'Price requests sent to them' : 'Bids sent to them'?> <span class="pill"><?=$bs['sent']?> sent &middot; <?=$bs['replied']?> answered &middot; <?=$bs['won']?> won<?=$bs['avg_hours'] !== null ? ' &middot; replies in about ' . ($bs['avg_hours'] < 48 ? round($bs['avg_hours']) . ' h' : round($bs['avg_hours'] / 24) . ' days') : ''?></span></h3>
      <?php if (!$bh) echo '<div class="empty" style="color:var(--muted)">Never bid anything to them yet.</div>'; ?>
      <?php foreach (array_slice($bh, 0, 12) as $b){ ?><div class="actrow"><a href="bids.php?id=<?=esc($b['id'])?>" style="color:var(--forest);font-weight:600;text-decoration:none"><?=esc($b['title'])?></a> <span style="color:var(--muted)">&middot; <?=esc($b['status'])?> &middot; <?=date('j M Y', $b['ts'])?></span></div><?php } ?>
      <?php if (!partner_is_unapproved($open) && in_array($open['stage'] ?? '', ['approved','active'], true) && (dir_is_supplier($open) ? cat_of($open) : $open['trades'])){ ?><div style="margin-top:10px"><?php if (dir_is_supplier($open)){ ?><a class="btn" href="bids.php?view=new&mode=price&cat=<?=rawurlencode(cat_of($open)[0])?>">Request a price from them</a><?php } else { ?><a class="btn" href="bids.php?view=new&trade=<?=rawurlencode(function_exists('tl_show') ? tl_show($open['trades'][0]) : $open['trades'][0])?>">Bid a job to them</a><?php } ?></div><?php } ?>
    </div>
    <?php } ?>
    <div class="card" style="margin-top:12px"><h3>Activity</h3>
      <?php if (empty($open['activity'])) echo '<div class="empty" style="color:var(--muted)">Nothing logged yet.</div>'; ?>
      <?php foreach (array_reverse($open['activity'] ?? []) as $a){
        $side = $a['side'] ?? 'office';
        $sl = $side === 'client' ? 'Applicant' : ($side === 'system' ? 'System' : 'Office');
        ?>
        <div class="actrow"><span class="side <?=esc($side)?>"><?=$sl?></span><?=esc($a['text'] ?? '')?>
          <span style="color:var(--muted);font-size:12.5px"> &middot; <?=esc($a['date'] ?? '')?><?php if (trim((string)($a['who']??''))!=='') echo ' &middot; '.esc($a['who']); ?></span></div>
      <?php } ?>
    </div>
  </div>
<?php } ?>

<?php if ($view === 'board' && !$open && $q === ''){ ?>
  <div class="board">
    <?php foreach (PARTNER_STAGES as $st){
      if (in_array($st, ['declined','inactive'], true) && !$counts[$st]) continue;
      $col = array_values(array_filter($partners, fn($P) => ($P['stage'] ?? '') === $st && !partner_is_unapproved($P)));
      ?>
      <div class="col"><h3><?=esc(partner_stage_label($st))?> <span class="n"><?=count($col)?></span></h3>
        <?php if (!$col) echo '<div style="color:var(--muted);font-size:13px;padding:6px 0">Empty</div>'; ?>
        <?php foreach ($col as $P){
          [, , $w] = partner_docs_status($P);
          $cls = 'tile'.($w && in_array($st, ['approved','active'], true) ? ' warn' : '').(!empty($P['dupe_of'])?' dupe':'');
          $nm = $P['company'] !== '' ? $P['company'] : ($P['contact']['name'] !== '' ? $P['contact']['name'] : $P['id']);
          ?>
          <a class="<?=$cls?>" href="<?=$self?>?id=<?=esc(urlencode($P['id']))?>">
            <div class="nm"><?=esc($nm)?><?php if (!dir_needs_docs($P)) echo ' <span class="pill">' . (dir_is_supplier($P) ? 'supplier' : 'pro') . '</span>'; ?></div>
            <div class="m"><?=esc(implode(', ', array_map((function_exists('tl_show') ? 'tl_show' : 'strval'), array_slice($P['trades'] ?? [], 0, 3))) ?: ($P['contact']['phone'] ?: $P['id']))?>
              <?php if ($P['company'] !== '' && $P['contact']['name'] !== '') echo ' &middot; '.esc($P['contact']['name']); ?>
              <?php if ($w) echo ' &middot; paperwork'; ?>
            </div>
          </a>
        <?php } ?>
      </div>
    <?php } ?>
  </div>
  <?php $unList = array_values(array_filter($partners, 'partner_is_unapproved')); if ($unList){ ?>
  <div class="unlane"><h3>Unapproved: do not use <span class="n pill"><?=count($unList)?></span> <span class="s">cannot be added to bid requests</span></h3>
    <div class="tiles"><?php foreach ($unList as $P){ $nm = $P['company'] !== '' ? $P['company'] : ($P['contact']['name'] !== '' ? $P['contact']['name'] : $P['id']); ?>
      <a class="tile" href="<?=$self?>?id=<?=esc(urlencode($P['id']))?>" title="<?=esc(partner_unapproved_summary($P))?>">
        <div class="nm"><?=esc($nm)?></div>
        <div class="m"><?=esc(implode(', ', array_map((function_exists('tl_show') ? 'tl_show' : 'strval'), array_slice($P['trades'] ?? [], 0, 3))) ?: $P['id'])?></div>
        <span class="rchip"><?=esc(partner_unapproved_reason_label($P))?></span>
        <div class="m"><?=esc(date('M j', (int)($P['unapproved']['ts'] ?? 0)))?> &middot; <?=esc(preg_split('/\s+/', (string)($P['unapproved']['by'] ?? ''))[0])?></div>
      </a>
    <?php } ?></div>
  </div>
  <?php } ?>
<?php } ?>

<?php
// one row of the list table: the List view and the search results (PS1) share it
$listRow = function($P) use ($self){
      $nm = $P['company'] !== '' ? $P['company'] : ($P['contact']['name'] !== '' ? $P['contact']['name'] : $P['id']);
      [$dd, $dt, $w] = partner_docs_status($P);
      ?>
      <?php $pt = partner_tier($P); ?>
      <tr class="<?=$pt === 'unapproved' ? 'un' : ''?>"<?=$pt === 'unapproved' ? ' title="' . esc(partner_unapproved_summary($P)) . '"' : ''?>>
        <td><a href="<?=$self?>?id=<?=esc(urlencode($P['id']))?>"><?=esc($nm)?></a>
          <div style="color:var(--muted);font-size:12px"><?=esc($P['contact']['name'] ?: $P['contact']['phone'] ?: $P['contact']['email'] ?: $P['id'])?></div></td>
        <td><?=esc(dir_kind_label($P))?></td>
        <td><?php $cls = cat_labels($P); echo $cls ? esc(implode(', ', $cls)) : '<span style="color:var(--muted)">-</span>'; ?></td>
        <td><?=$pt === 'unapproved' ? 'Unapproved' : esc(partner_stage_label($P['stage'] ?? 'applied'))?></td>
        <td><span class="tier <?=$pt?>"><?=esc(partner_tier_label($pt))?></span><?php if ($pt === 'unapproved') echo ' <span style="color:#7c2d21;font-size:12px">' . esc(partner_unapproved_reason_label($P)) . '</span>'; ?></td>
        <td><?=esc(implode(', ', array_map((function_exists('tl_show') ? 'tl_show' : 'strval'), $P['trades'] ?? [])) ?: '-')?></td>
        <td><?=esc($P['service_areas'] ?: '-')?></td>
        <td><?php if (!dir_needs_docs($P)) echo '<span style="color:var(--muted)">n/a</span>'; else { echo $dd . '/' . $dt; if ($w) echo ' <span class="pill red">'.esc($w[0]).'</span>'; } ?></td>
        <td><?=esc(date('M j, Y', (int)$P['created']))?></td>
      </tr>
<?php
};
?>
<?php if ($q !== '' && !$open){   // PS1: a search shows its results as a list, exact matches first
  $rEx = array_values(array_filter($partners, fn($P) => isset($psExact[(string)$P['id']])));
  $rCl = array_values(array_filter($partners, fn($P) => !isset($psExact[(string)$P['id']])));
  $thead = '<thead><tr><th>Name</th><th>Kind</th><th>Category</th><th>Stage</th><th>Approval</th><th>Trades or discipline</th><th>Areas</th><th>Paperwork</th><th>Since</th></tr></thead>';
?>
  <div class="psbar">Search: <b><?=esc($q)?></b><?php $nf = count($rEx) + count($rCl); if ($nf) echo ' &middot; ' . $nf . ' found'; ?> &middot; <a href="<?=esc($qs())?>">Clear the search</a></div>
  <?php if ($rEx){ ?>
  <table class="list ps-exact"><?=$thead?><tbody><?php foreach ($rEx as $P) $listRow($P); ?></tbody></table>
  <?php } ?>
  <?php if ($rCl){ ?>
  <h3 class="psh"><?=$rEx ? 'Close matches' : 'No exact match. Close matches'?> <span class="n"><?=count($rCl)?></span></h3>
  <table class="list ps-close"><?=$thead?><tbody><?php foreach ($rCl as $P) $listRow($P); ?></tbody></table>
  <?php } ?>
  <?php if (!$rEx && !$rCl && $psFound){   // found, but the tab or a filter above hides them all ?>
  <div class="card psnone"><b>Nothing here matches.</b>
    <p class="muted" style="margin:6px 0 0;font-size:14px"><?=$psFound?> found with the tabs and filters cleared. <a href="partners.php?<?=esc(http_build_query(['view' => $view, 'q' => $q]))?>" style="color:var(--bronze)">Show them</a></p>
  </div>
  <?php } elseif (!$rEx && !$rCl){ ?>
  <div class="card psnone"><b>No exact match. Did you mean...?</b>
    <?php if ($psSuggest){ ?><div class="pssug"><?php foreach ($psSuggest as $sg) echo '<a href="' . $self . '?id=' . esc(urlencode($sg['key'])) . '">' . esc($sg['label']) . '</a>'; ?></div>
    <?php } else { ?><p class="muted" style="margin:6px 0 0">Nobody in the directory yet.</p><?php } ?>
    <p class="muted" style="margin:10px 0 0;font-size:14px">Not them? <a href="<?=esc($qs())?>" style="color:var(--bronze)">Clear the search</a>, or add someone below.</p>
  </div>
  <?php } ?>
<?php } elseif ($view === 'list' && !$open){ ?>
  <table class="list">
    <thead><tr><th>Name</th><th>Kind</th><th>Category</th><th>Stage</th><th>Approval</th><th>Trades or discipline</th><th>Areas</th><th>Paperwork</th><th>Since</th></tr></thead>
    <tbody>
    <?php if (!$partners) echo '<tr><td colspan="9" style="color:var(--muted)">Nobody in that group yet. Clear the filter, or add someone below.</td></tr>'; ?>
    <?php foreach ($partners as $P) $listRow($P); ?>
    </tbody>
  </table>
<?php } ?>

<?php if (!$open && $view === 'list' && $q === '' && ($kind === '' || $kind === 'trade')){ $gaps = dir_missing_paperwork(); ?>
  <div class="card" id="audit" style="margin-top:18px">
    <h3>Paperwork for the audit <span class="pill <?=$gaps ? 'red' : 'green'?>"><?=count($gaps)?> with gaps</span></h3>
    <p class="muted" style="margin:0 0 8px">Every approved or active trade should have a current GL certificate, workers comp certificate or exemption, and a W-9 on file. Their files stay on their card, outside the website. When the auditor calls, download the pack for the policy year: one spreadsheet plus a folder of certificates per sub.</p>
    <?php foreach (array_slice($gaps, 0, 25) as $g){ $gp = $g['partner']; ?>
      <div class="actrow" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><a href="<?=$self?>?id=<?=esc(urlencode($gp['id']))?>" style="color:var(--forest);font-weight:600;text-decoration:none"><?=esc(dir_display_name($gp))?></a>
        <span style="color:var(--muted);font-size:13px">missing <?=esc(implode(', ', array_map(fn($x) => preg_replace('/ \(.*$/', '', $x), $g['missing'])))?></span>
        <?php if (trim((string)($gp['contact']['email'] ?? '')) !== ''){ ?><form method="post" style="margin:0 0 0 auto"><input type="hidden" name="csrf" value="<?=esc($csrf)?>"><input type="hidden" name="act" value="partner_request_docs"><input type="hidden" name="id" value="<?=esc($gp['id'])?>"><input type="hidden" name="back" value="list"><button type="submit" class="ghost" style="padding:6px 12px;min-height:0">Ask for it<?php if (!empty($gp['docs_requested'])) echo ' again'; ?></button></form><?php } else { ?><span class="pill" style="margin-left:auto">no email</span><?php } ?>
      </div>
    <?php } ?>
    <form method="get" action="audit.php" style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end;margin-top:12px">
      <div><label>From</label><input type="date" name="from" value="<?=esc(date('Y-m-d', strtotime('first day of january this year')))?>"></div>
      <div><label>To</label><input type="date" name="to" value="<?=esc(date('Y-m-d'))?>"></div>
      <button type="submit" name="what" value="zip">Download the audit pack (zip)</button>
      <button type="submit" name="what" value="csv" class="ghost">Spreadsheet only</button>
    </form>
  </div>
<?php } ?>

<?php if (!$open){ ?>
  <div class="card" id="new" style="margin-top:18px">
    <h3>Add someone by hand</h3>
    <form method="post">
      <input type="hidden" name="csrf" value="<?=esc($csrf)?>">
      <input type="hidden" name="act" value="partner_create">
      <div class="grid3">
        <div><label>Kind</label><select name="kind"><option value="trade">Trade (a sub: bid-outs, paperwork)</option><option value="professional">Professional (engineer, surveyor, architect)</option><option value="supplier">Supplier (retailer, yard, rental: no paperwork)</option></select></div>
        <div><label>Title or role</label><input type="text" name="role" value="" placeholder="e.g. Civil engineer, Owner"></div>
        <div><label>Company</label><input type="text" name="company" value=""></div>
        <div><label>Contact name</label><input type="text" name="name" value="" required></div>
        <div><label>Phone</label><input type="text" name="phone" value=""></div>
        <div><label>Email</label><input type="email" name="email" value=""></div>
        <div><label>Trades, discipline, or what a supplier carries</label><input type="text" name="trades" value="" placeholder="Roofing, Framing / Civil engineering / Lumber, aggregate"></div>
        <div style="grid-column:1/-1"><label>Categories <span style="font-weight:400;text-transform:none;letter-spacing:0;color:var(--muted)">(optional: left blank, the portal files them by their trade words)</span></label><div class="catpick"><?php foreach (cat_all() as $c){ ?><label onclick="setTimeout(()=>this.classList.toggle('on',this.querySelector('input').checked),0)"><input type="checkbox" name="cats[]" value="<?=esc($c['id'])?>"> <?=esc($c['name'])?> <span style="opacity:.6;font-size:11px"><?=esc(cat_kind_label($c['kind'] ?? 'trade'))?></span></label><?php } ?></div></div>
        <div><label>Service areas</label><input type="text" name="service_areas" value="" placeholder="Nashville, Franklin"></div>
        <div style="grid-column:1/-1"><label>Notes</label><input type="text" name="message" value=""></div>
      </div>
      <div style="margin-top:10px"><button type="submit">Add to the directory</button></div>
    </form>
  </div>
<?php } ?>
</main>
</body></html>
