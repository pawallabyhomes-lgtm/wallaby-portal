<?php
// categories.php - Setup > Categories (pack v1.6). The one list that groups the directory.
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/partner_lib.php';
require_once __DIR__ . '/category_lib.php';
require_admin();
require_cap('partners');

$csrf = csrf_token();
$flash = $_SESSION['wp_flash'] ?? ''; unset($_SESSION['wp_flash']);
$ok = function($m){ $_SESSION['wp_flash'] = $m; };
$self = 'categories.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'){
  csrf_check();
  $act = (string)($_POST['act'] ?? '');
  if ($act === 'save'){
    [$r, $m] = cat_upsert(['id' => $_POST['id'] ?? '', 'name' => $_POST['name'] ?? '', 'kind' => $_POST['kind'] ?? 'trade', 'keys' => $_POST['keys'] ?? '', 'bid' => !empty($_POST['bid'])]);
    $ok($m);
  } elseif ($act === 'move'){
    $mv = cat_move((string)($_POST['id'] ?? ''), ($_POST['dir'] ?? '') === 'up' ? 'up' : 'down');
    $up = (($_POST['dir'] ?? '') === 'up');
    $ok($mv ? ('Moved ' . cat_name((string)($_POST['id'] ?? '')) . ($up ? ' up.' : ' down.')) : ('Already at the ' . ($up ? 'top' : 'bottom') . ' of its list.'));
  } elseif ($act === 'delete'){
    if (!user_can('delete_job')) $ok('Only the owner can remove a category.');
    else { $nm = cat_name((string)($_POST['id'] ?? '')); $n = cat_delete((string)($_POST['id'] ?? '')); $ok('Removed ' . $nm . '.' . ($n ? ' Taken off ' . $n . ' card' . ($n === 1 ? '' : 's') . '.' : '')); }
  } elseif ($act === 'refile'){
    // put every card with no category into the ones its words suggest
    $n = 0;
    foreach (partners_index() as $pid){ $P = load_partner($pid); if ($P && cat_autofill($P)){ save_partner($P); $n++; } }
    $ok($n ? 'Filed ' . $n . ' card' . ($n === 1 ? '' : 's') . ' by their trade words.' : 'Every card already has a category.');
  }
  header('Location: ' . $self); exit;
}

$cats = cat_all();
$counts = cat_counts(partners_visible());
$uncat = 0; foreach (partners_visible() as $P) if (!cat_of($P)) $uncat++;
$edit = ($_GET['edit'] ?? '') !== '' ? cat_get((string)$_GET['edit']) : null;

portal_simple_head('Categories');
portal_nav('categories');
?>
<style>
main{max-width:1000px}
button:not(.logout),.btn{background:var(--forest)!important;color:var(--ivory)!important}   /* v2.0: leave the nav's Log out alone */
button.ghost:not(.logout),.btn.ghost{background:transparent!important;color:var(--forest)!important;border:1px solid var(--line)}
button.danger{background:#fff!important;color:var(--red)!important;border:1px solid #dcb4ac}
button.tiny{padding:4px 9px;min-height:0;font-size:12px}
.hero{display:flex;justify-content:space-between;align-items:flex-end;gap:14px;flex-wrap:wrap;margin:18px 0 12px}
.hero h1{font-family:'Cormorant Garamond',serif;font-size:30px;color:var(--forest);margin:0}
table.list{width:100%;border-collapse:collapse;font-size:14px;background:#fff;border:1px solid var(--line);border-radius:12px;overflow:hidden}
table.list th,table.list td{padding:9px 12px;border-top:1px solid #f0ece2;text-align:left;vertical-align:top}
table.list th{background:var(--sand);font-size:11px;letter-spacing:.04em;text-transform:uppercase;color:var(--muted);border-top:0}
table.list td.nm{font-weight:600;color:var(--forest);white-space:nowrap}
table.list td.keys{color:var(--muted);font-size:13px}
.kh{font-family:'Cormorant Garamond',serif;font-size:20px;color:var(--forest);margin:18px 0 6px}
.acts{display:flex;gap:4px;align-items:center;white-space:nowrap}
.acts form{margin:0}
.grid2{display:grid;grid-template-columns:1fr 1fr;gap:10px}
@media(max-width:720px){.grid2{grid-template-columns:1fr}}
.pill{display:inline-block;border-radius:999px;font-size:11px;padding:2px 8px;background:var(--sand);color:var(--muted);margin-left:6px}
.twrap{overflow-x:auto}
</style>
<main>
  <div class="hero">
    <div><h1>Categories</h1>
      <div class="intro">The short list that groups the directory. A company can sit in several. The trade words under each one file website applications and new cards on their own; you can always change a card by hand.</div></div>
    <div><a class="btn ghost" href="partners.php">Back to the directory</a></div>
  </div>
  <?php if ($flash) echo '<div class="flash">'.esc($flash).'</div>'; ?>

  <?php foreach (['trade' => 'Trades', 'professional' => 'Professionals', 'supplier' => 'Suppliers'] as $k => $kl){ $rows = array_values(array_filter($cats, fn($c) => ($c['kind'] ?? 'trade') === $k)); ?>
  <div class="kh"><?=$kl?> <span class="pill"><?=count($rows)?></span></div>
  <div class="twrap"><table class="list">
    <thead><tr><th>Category</th><th>Cards</th><th>Trade words that file here</th><th><?=$k === 'supplier' ? 'Price requests' : ($k === 'trade' ? 'Bid-outs' : '')?></th><th></th></tr></thead>
    <tbody>
    <?php if (!$rows) echo '<tr><td colspan="5" style="color:var(--muted)">None yet.</td></tr>'; ?>
    <?php foreach ($rows as $c){ ?>
      <tr>
        <td class="nm"><a href="<?=$self?>?edit=<?=esc($c['id'])?>#form" style="color:inherit;text-decoration:none"><?=esc($c['name'])?></a></td>
        <td><a href="partners.php?view=list&cat=<?=esc(urlencode($c['id']))?>" style="color:var(--forest)"><?=(int)($counts[$c['id']] ?? 0)?></a></td>
        <td class="keys"><?=esc(implode(', ', (array)($c['keys'] ?? [])) ?: '-')?></td>
        <td><?=$k === 'professional' ? '' : (!empty($c['bid']) ? 'Yes' : 'No')?></td>
        <td><div class="acts">
          <form method="post"><input type="hidden" name="csrf" value="<?=esc($csrf)?>"><input type="hidden" name="act" value="move"><input type="hidden" name="dir" value="up"><input type="hidden" name="id" value="<?=esc($c['id'])?>"><button class="ghost tiny" title="Move up">&uarr;</button></form>
          <form method="post"><input type="hidden" name="csrf" value="<?=esc($csrf)?>"><input type="hidden" name="act" value="move"><input type="hidden" name="dir" value="down"><input type="hidden" name="id" value="<?=esc($c['id'])?>"><button class="ghost tiny" title="Move down">&darr;</button></form>
          <a class="btn ghost tiny" style="padding:4px 9px;min-height:0;font-size:12px" href="<?=$self?>?edit=<?=esc($c['id'])?>#form">Edit</a>
          <?php if (user_can('delete_job')){ ?><form method="post" onsubmit="return confirm('Remove <?=esc(addslashes($c['name']))?>? Cards keep everything else; they just lose this label.')"><input type="hidden" name="csrf" value="<?=esc($csrf)?>"><input type="hidden" name="act" value="delete"><input type="hidden" name="id" value="<?=esc($c['id'])?>"><button class="danger tiny">Remove</button></form><?php } ?>
        </div></td>
      </tr>
    <?php } ?>
    </tbody>
  </table></div>
  <?php } ?>

  <div class="card" id="form" style="margin-top:18px">
    <h3><?=$edit ? 'Edit ' . esc($edit['name']) : 'Add a category'?></h3>
    <form method="post">
      <input type="hidden" name="csrf" value="<?=esc($csrf)?>"><input type="hidden" name="act" value="save"><input type="hidden" name="id" value="<?=esc($edit['id'] ?? '')?>">
      <div class="grid2">
        <div><label>Name</label><input type="text" name="name" value="<?=esc($edit['name'] ?? '')?>" required maxlength="60" placeholder="e.g. Roofing"></div>
        <div><label>Kind</label><select name="kind"><?php foreach (['trade' => 'Trade', 'professional' => 'Professional', 'supplier' => 'Supplier'] as $k => $kl) echo '<option value="' . $k . '"' . (($edit['kind'] ?? 'trade') === $k ? ' selected' : '') . '>' . $kl . '</option>'; ?></select></div>
        <div style="grid-column:1/-1"><label>Trade words that file here (comma separated)</label><input type="text" name="keys" value="<?=esc(implode(', ', (array)($edit['keys'] ?? [])))?>" placeholder="roofing, shingle, metal roof, gutters">
          <div class="muted" style="font-size:12.5px;margin-top:4px">Matched against a card's trades, title and company name. A card can land in more than one.</div></div>
        <div><label style="display:inline-flex;gap:8px;align-items:center;text-transform:none;letter-spacing:0"><input type="checkbox" name="bid" value="1" <?=!isset($edit) || !empty($edit['bid']) ? 'checked' : ''?> style="width:auto"> Offer this category when bidding a job out or requesting prices</label></div>
      </div>
      <div style="margin-top:12px;display:flex;gap:8px;flex-wrap:wrap"><button type="submit"><?=$edit ? 'Save changes' : 'Add category'?></button><?php if ($edit){ ?><a class="btn ghost" href="<?=$self?>">Cancel</a><?php } ?></div>
    </form>
  </div>

  <div class="card" style="margin-top:14px">
    <h3>Cards with no category <span class="pill"><?=$uncat?></span></h3>
    <p class="muted" style="margin:0 0 8px">Press this after adding trade words and every card without a category gets filed by what its trades say. Cards that already have one are left alone.</p>
    <form method="post"><input type="hidden" name="csrf" value="<?=esc($csrf)?>"><input type="hidden" name="act" value="refile"><button type="submit" class="ghost">File the uncategorised cards</button> <a href="partners.php?view=list&cat=none" style="margin-left:10px;color:var(--forest)">See them</a></form>
  </div>
</main>
</body></html>
