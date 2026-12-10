<?php
// roles.php - Setup > Team roles (RL1, 10 Dec 2026). The one list of roles a person on a job's Team tab can have.
// A role sets which page they open (team page or inspector page), whether they upload and whether they get the
// team emails. Owner only: a role decides what people outside the company can see.
require_once __DIR__ . '/lib.php';
require_admin();
require_cap('portal_settings');

$csrf = csrf_token();
$flash = $_SESSION['wp_flash'] ?? ''; unset($_SESSION['wp_flash']);
$ok = function($m){ $_SESSION['wp_flash'] = $m; };
$self = 'roles.php';
$str = fn($a, $k) => is_string($a[$k] ?? null) ? $a[$k] : '';   // a crafted id[]= is just empty, never a PHP warning

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'){
  csrf_check();
  $act = $str($_POST, 'act');
  if ($act === 'save'){
    [$r, $m] = rl1_upsert(['id' => $str($_POST, 'id'), 'name' => $str($_POST, 'name'), 'page' => $str($_POST, 'page') ?: 'team',
                           'upload' => !empty($_POST['upload']), 'mail' => !empty($_POST['mail'])]);
    $ok($m);
    if (!$r){ header('Location: ' . $self . ($str($_POST, 'id') !== '' ? '?edit=' . rawurlencode($str($_POST, 'id')) : '') . '#form'); exit; }
  } elseif ($act === 'off' || $act === 'on'){
    $ok(rl1_set_off($str($_POST, 'id'), $act === 'off'));
  } elseif ($act === 'move'){
    $up = ($str($_POST, 'dir') === 'up'); $r = rl1_get($str($_POST, 'id'));
    if (rl1_damaged()) $ok('The roles list file is damaged, so nothing was saved. Ask Web Developer to look at data/roles.json.');
    else $ok(rl1_move($str($_POST, 'id'), $up) ? ('Moved ' . ($r['name'] ?? 'the role') . ($up ? ' up.' : ' down.')) : ('Already at the ' . ($up ? 'top' : 'bottom') . ' of the list.'));
  }
  header('Location: ' . $self); exit;
}

$roles = rl1_roles(true);
$counts = rl1_counts();
$edit = $str($_GET, 'edit') !== '' ? rl1_get($str($_GET, 'edit')) : null;

portal_simple_head('Team roles');
portal_nav('roles');
?>
<style>
main{max-width:1000px}
button:not(.logout),.btn{background:var(--forest)!important;color:var(--ivory)!important}
button.ghost:not(.logout),.btn.ghost{background:transparent!important;color:var(--forest)!important;border:1px solid var(--line)}
button.tiny,.btn.tiny{padding:6px 12px;min-height:44px;min-width:44px;font-size:13px;display:inline-flex;align-items:center;justify-content:center;box-sizing:border-box}
.hero{display:flex;justify-content:space-between;align-items:flex-end;gap:14px;flex-wrap:wrap;margin:18px 0 12px}
.hero h1{font-family:'Cormorant Garamond',serif;font-size:30px;color:var(--forest);margin:0}
.kh{font-family:'Cormorant Garamond',serif;font-size:22px;color:var(--forest);margin:20px 0 2px}
.ks{color:var(--muted);font-size:14px;margin:0 0 8px}
table.list{width:100%;border-collapse:collapse;font-size:14px;background:#fff;border:1px solid var(--line);border-radius:12px;overflow:hidden}
table.list th,table.list td{padding:10px 12px;border-top:1px solid #f0ece2;text-align:left;vertical-align:middle}
table.list th{background:var(--sand);font-size:11px;letter-spacing:.04em;text-transform:uppercase;color:var(--muted);border-top:0}
table.list td.nm{font-weight:600;color:var(--forest)}
table.list tr.off td:not(.ac){opacity:.55}
.yes{color:#2c6437;font-weight:600}.no{color:#8a3a2e;font-weight:600}
.acts{display:flex;gap:4px;align-items:center;flex-wrap:wrap}
.acts form{margin:0}
.twrap{overflow-x:auto}
.pages{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:4px}
@media(max-width:720px){.pages{grid-template-columns:1fr}}
.pagec{display:flex;gap:10px;align-items:flex-start;border:1.5px solid var(--line);border-radius:12px;padding:12px 14px;cursor:pointer;background:#fff;text-transform:none;letter-spacing:0;font-size:15px;color:var(--ink)}
.pagec input{width:auto;margin-top:4px;transform:scale(1.2)}
.pagec b{display:block;color:var(--forest)}
.pagec small{display:block;color:var(--muted);font-size:13px;margin-top:2px}
.pagec.on{border-color:var(--forest);box-shadow:0 0 0 1px var(--forest) inset}
.tick{display:flex;gap:10px;align-items:center;text-transform:none;letter-spacing:0;font-size:15px;color:var(--ink);margin-top:10px}
.tick input{width:auto;transform:scale(1.2)}
.tick.dim{opacity:.45}
@media(max-width:720px){   /* a phone: each role is a small card, its buttons on their own line */
  main{min-width:0}
  table.list thead{display:none}
  table.list,table.list tbody{display:block}
  table.list tr{display:flex;flex-wrap:wrap;align-items:center;gap:6px 16px;padding:12px;border-top:1px solid #f0ece2}
  table.list tr:first-child{border-top:0}
  table.list td{display:block;border:0;padding:0}
  table.list td.nm{flex:1 1 100%;font-size:15px}
  table.list td[data-l]::before{content:attr(data-l) ": ";color:var(--muted);font-weight:400}
  table.list td.ac{flex:1 1 100%}
  .twrap{overflow:visible}
}
</style>
<main>
  <div class="hero">
    <div><h1>Team roles</h1>
      <div class="intro">Pick one of these for each person on a job's Team tab. The role decides the page they open, whether they upload and whether they get the team emails. Their title on the card is yours to change on each job.</div></div>
    <div><a class="btn ghost" href="admin.php">Back to jobs</a></div>
  </div>
  <?php if ($flash) echo '<div class="flash">' . esc($flash) . '</div>'; ?>
  <?php if (rl1_damaged()) echo '<div class="flash" style="background:#fbeae6;color:#7c2d21;border-color:#ecc9c0">The roles list file (data/roles.json) is damaged. Until Web Developer fixes it, nothing here can be saved, and everyone who has a role can open no page.</div>'; ?>

  <?php foreach (['team' => ['Team page', 'They see the folders set to "Everyone" and "Client + team", the team directory and the team notes.'],
                  'inspector' => ['Inspector page', 'They see only the folders set to "Inspector". No uploads, no team notes, no team emails. They sign in with the email on their card.']] as $pg => [$pl, $ps]){
    $rows = array_values(array_filter($roles, fn($r) => $r['page'] === $pg)); ?>
  <div class="kh"><?=esc($pl)?></div>
  <p class="ks"><?=esc($ps)?></p>
  <div class="twrap"><table class="list">
    <thead><tr><th>Role</th><?php if ($pg === 'team'){ ?><th>Uploads</th><th>Team emails</th><?php } ?><th>People</th><th></th></tr></thead>
    <tbody>
    <?php if (!$rows) echo '<tr><td colspan="5" style="color:var(--muted)">None yet.</td></tr>'; ?>
    <?php foreach ($rows as $r){ $off = !empty($r['off']); ?>
      <tr<?=$off ? ' class="off"' : ''?>>
        <td class="nm"><?=esc($r['name'])?><?=$off ? ' <span style="font-weight:400;color:var(--muted)">(turned off)</span>' : ''?></td>
        <?php if ($pg === 'team'){ ?>
        <td data-l="Uploads" class="<?=!empty($r['upload']) ? 'yes' : 'no'?>"><?=!empty($r['upload']) ? 'Yes' : 'No'?></td>
        <td data-l="Team emails" class="<?=!empty($r['mail']) ? 'yes' : 'no'?>"><?=!empty($r['mail']) ? 'Yes' : 'No'?></td>
        <?php } ?>
        <td data-l="People"><?=(int)($counts[$r['id']] ?? 0)?></td>
        <td class="ac"><div class="acts">
          <form method="post"><input type="hidden" name="csrf" value="<?=esc($csrf)?>"><input type="hidden" name="act" value="move"><input type="hidden" name="dir" value="up"><input type="hidden" name="id" value="<?=esc($r['id'])?>"><button class="ghost tiny" title="Move up" aria-label="Move <?=esc($r['name'])?> up">&uarr;</button></form>
          <form method="post"><input type="hidden" name="csrf" value="<?=esc($csrf)?>"><input type="hidden" name="act" value="move"><input type="hidden" name="dir" value="down"><input type="hidden" name="id" value="<?=esc($r['id'])?>"><button class="ghost tiny" title="Move down" aria-label="Move <?=esc($r['name'])?> down">&darr;</button></form>
          <a class="btn ghost tiny" href="<?=$self?>?edit=<?=esc(rawurlencode($r['id']))?>#form">Edit</a>
          <form method="post"><input type="hidden" name="csrf" value="<?=esc($csrf)?>"><input type="hidden" name="act" value="<?=$off ? 'on' : 'off'?>"><input type="hidden" name="id" value="<?=esc($r['id'])?>"><button class="ghost tiny"><?=$off ? 'Turn on' : 'Turn off'?></button></form>
        </div></td>
      </tr>
    <?php } ?>
    </tbody>
  </table></div>
  <?php } ?>

  <div class="card" id="form" style="margin-top:18px">
    <h3><?=$edit ? 'Edit ' . esc($edit['name']) : 'Add a role'?></h3>
    <?php if ($edit && (int)($counts[$edit['id']] ?? 0) > 0) echo '<p class="muted" style="margin:0 0 8px">' . (int)$counts[$edit['id']] . ' ' . ((int)$counts[$edit['id']] === 1 ? 'person has' : 'people have') . ' this role. A change here applies to them on every job at once.</p>'; ?>
    <form method="post">
      <input type="hidden" name="csrf" value="<?=esc($csrf)?>"><input type="hidden" name="act" value="save"><input type="hidden" name="id" value="<?=esc($edit['id'] ?? '')?>">
      <label>Name</label><input type="text" name="name" value="<?=esc($edit['name'] ?? '')?>" required maxlength="60" placeholder="e.g. Pool engineer">
      <label style="margin-top:12px">Page they open</label>
      <?php $pgNow = $edit['page'] ?? 'team'; ?>
      <div class="pages" id="rl1-pages">
        <label class="pagec<?=$pgNow === 'team' ? ' on' : ''?>"><input type="radio" name="page" value="team" <?=$pgNow === 'team' ? 'checked' : ''?>><span><b>Team page</b><small>Folders set to "Everyone" and "Client + team", team notes</small></span></label>
        <label class="pagec<?=$pgNow === 'inspector' ? ' on' : ''?>"><input type="radio" name="page" value="inspector" <?=$pgNow === 'inspector' ? 'checked' : ''?>><span><b>Inspector page</b><small>Only folders set to "Inspector"</small></span></label>
      </div>
      <label class="tick" data-team-only><input type="checkbox" name="upload" value="1" <?=!$edit || !empty($edit['upload']) ? 'checked' : ''?>> They can upload documents</label>
      <label class="tick" data-team-only><input type="checkbox" name="mail" value="1" <?=!$edit || !empty($edit['mail']) ? 'checked' : ''?>> They get the team emails (every team upload and team note)</label>
      <div style="margin-top:14px;display:flex;gap:8px;flex-wrap:wrap"><button type="submit"><?=$edit ? 'Save changes' : 'Add role'?></button><?php if ($edit){ ?><a class="btn ghost" href="<?=$self?>">Cancel</a><?php } ?></div>
    </form>
  </div>
</main>
<script>
(function(){
  var box = document.getElementById('rl1-pages'); if (!box) return;
  function paint(){
    var v = (box.querySelector('input[name=page]:checked') || {}).value;
    box.querySelectorAll('.pagec').forEach(function(l){ l.classList.toggle('on', l.querySelector('input').checked); });
    document.querySelectorAll('[data-team-only]').forEach(function(l){ var i = l.querySelector('input'); l.classList.toggle('dim', v === 'inspector'); i.disabled = (v === 'inspector'); });
  }
  box.addEventListener('change', paint); paint();
})();
</script>
</body></html>
