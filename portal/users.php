<?php
// users.php - the portal Logins screen. OWNER ONLY.
//
// Add someone, reset their password, turn a login off. Deliberately small:
// two people today, maybe a salesperson later. There is no role editor here
// beyond Owner / Staff, on purpose.
//
// A user is never DELETED, only turned off, because deleting one would orphan
// every Activity line their name is on.

require_once __DIR__ . '/lib.php';
require_admin();
require_cap('manage_users');   // server-side, before anything else on this screen

$csrf = csrf_token();
$me   = current_user();

$flash = $_SESSION['wp_flash'] ?? ''; unset($_SESSION['wp_flash']);
$err   = $_SESSION['wp_err']   ?? ''; unset($_SESSION['wp_err']);
// The one-time temporary password. Held for exactly one page render, then gone.
$temp  = $_SESSION['wp_temp']  ?? null; unset($_SESSION['wp_temp']);

$act = $_POST['act'] ?? '';
if ($act !== ''){
  csrf_check();
  require_cap('manage_users');

  if (in_array($act, ['mcp_newkey', 'mcp_off', 'mcp_on'], true) && function_exists('mcp_admin_post')){ [$mf, $me2] = mcp_admin_post($act); if ($mf !== '') $_SESSION['wp_flash'] = $mf; if ($me2 !== '') $_SESSION['wp_err'] = $me2; header('Location: users.php#claude-connector'); exit; }   // API1: the Claude connector key
  if (in_array($act, ['u_sendlink', 'u_rmreset'], true) && function_exists('si_admin_post')){ si_admin_post($_POST); header('Location: users.php#people'); exit; }   // SIGNIN: send someone on a job their sign-in link, or sign them out everywhere

  if ($act === 'u_add'){
    $extra = [];
    if (($_POST['role'] ?? '') === 'sales'){
      $extra = ['brand'=>$_POST['brand'] ?? '', 'commission_pct'=>$_POST['commission_pct'] ?? 0, 'commission_basis'=>$_POST['commission_basis'] ?? 'contract'];
    }
    [$u, $pw, $e] = user_create($_POST['name'] ?? '', $_POST['email'] ?? '', $_POST['role'] ?? 'staff', $extra);
    if ($e) $_SESSION['wp_err'] = $e;
    else {
      $_SESSION['wp_temp']  = ['name'=>$u['name'], 'email'=>$u['email'], 'pw'=>$pw, 'new'=>true];
      $_SESSION['wp_flash'] = 'Login created for ' . $u['name'] . '.';
    }
  }

  if ($act === 'u_reset'){
    [$u, $pw, $e] = user_reset_password($_POST['id'] ?? '');
    if ($e) $_SESSION['wp_err'] = $e;
    else {
      $_SESSION['wp_temp']  = ['name'=>$u['name'], 'email'=>$u['email'], 'pw'=>$pw, 'new'=>false];
      $_SESSION['wp_flash'] = 'New temporary password set for ' . $u['name'] . '.';
    }
  }

  if ($act === 'u_off' || $act === 'u_on'){
    $e = user_set_active($_POST['id'] ?? '', $act === 'u_on');
    if ($e) $_SESSION['wp_err'] = $e;
    else $_SESSION['wp_flash'] = $act === 'u_on' ? 'Login turned back on.' : 'Login turned off. Their name stays readable in the Activity log.';
  }

  if ($act === 'u_role'){
    $e = user_set_role($_POST['id'] ?? '', $_POST['role'] ?? 'staff');
    if ($e) $_SESSION['wp_err'] = $e;
    else $_SESSION['wp_flash'] = 'Role changed.';
  }

  if ($act === 'u_name' && is_file(__DIR__ . '/today2_lib.php')){   // TD1: change a person's name (Joanna becomes Celine); the email and old Activity lines stay
    require_once __DIR__ . '/today2_lib.php';
    $e = td2_user_rename($_POST['id'] ?? '', $_POST['name'] ?? '');
    if ($e) $_SESSION['wp_err'] = $e;
    else $_SESSION['wp_flash'] = 'Name changed.';
  }

  if ($act === 'u_sales'){
    $e = user_set_sales_fields($_POST['id'] ?? '', ['brand'=>$_POST['brand'] ?? '', 'commission_pct'=>$_POST['commission_pct'] ?? 0, 'commission_basis'=>$_POST['commission_basis'] ?? 'contract']);
    if ($e) $_SESSION['wp_err'] = $e;
    else $_SESSION['wp_flash'] = 'Sales details saved.';
  }

  header('Location: users.php'); exit;
}

$users = users_all();
usort($users, function($a, $b){
  $r = ($a['role'] ?? '') === 'owner' ? 0 : 1;
  $s = ($b['role'] ?? '') === 'owner' ? 0 : 1;
  return $r === $s ? strcasecmp($a['name'] ?? '', $b['name'] ?? '') : $r - $s;
});

$fmtWhen = function($ts){
  if (empty($ts)) return 'never';
  $d = (int)((time() - $ts) / 86400);
  if ($d === 0) return 'today, ' . date('g:i A', $ts);
  if ($d === 1) return 'yesterday';
  if ($d < 30)  return $d . ' days ago';
  return date('M j, Y', $ts);
};

portal_simple_head('Portal logins');
portal_nav('users');
?>
<main>
  <h2>Who can sign in</h2>
  <p class="intro">Three office roles. <b>Owner</b> can do everything. <b>Staff</b> can do all the day-to-day
  work but cannot delete a job, delete a file, publish a quote, change Services or Prices, or open
  this screen. <b>Sales</b> sees only the jobs they created or were put on, in their brand, with
  retail prices and no costs; they can measure a roof and build a draft quote, and you publish it.
  Nobody is ever deleted here, only turned off, so their name stays readable on every
  Activity line they wrote.</p>

  <?php if ($flash) echo '<div class="flash">' . esc($flash) . '</div>'; ?>
  <?php if ($err)   echo '<div class="err">' . esc($err) . '</div>'; ?>

  <?php if ($temp){ ?>
  <div class="tempbox">
    <h3><?= $temp['new'] ? 'Temporary password for ' : 'New temporary password for ' ?><?=esc($temp['name'])?></h3>
    <div class="pw"><?=esc($temp['pw'])?></div>
    <p style="font-size:14px;line-height:1.6;color:var(--ink)">
      <b>Read this to them on the phone. Do not email or text it.</b><br>
      They sign in at this portal with <b><?=esc($temp['email'])?></b> and the password above, and the
      portal makes them choose their own password before it lets them do anything else.
    </p>
    <p style="font-size:13.5px;color:var(--muted);line-height:1.6;margin-top:8px">
      This is the only time it will ever be on screen. Leave this page and it is gone for good, even
      from the server. If they never get it, it stops working after 7 days and you just reset it again.
    </p>
  </div>
  <?php } ?>

  <div class="card">
    <?php if (!$users) echo '<p class="intro">Nobody yet. Add yourself first, as Owner.</p>'; ?>
    <?php foreach ($users as $u){
      $role = $u['role'] ?? 'staff';
      if (!in_array($role, PORTAL_ADMIN_ROLES, true)) continue;   // client/crew/team/inspector logins are managed from their jobs, not here
      $isMe = ($me['id'] ?? '') === ($u['id'] ?? ''); ?>
    <div class="urow">
      <div class="uwho">
        <div class="n"><?=esc($u['name'] ?? '')?>
          <span class="tag <?=esc($role)?>"><?=esc(PORTAL_ROLES[$role] ?? $role)?></span>
          <?php if (empty($u['active'])) echo '<span class="tag off">turned off</span>'; ?>
          <?php if (!empty($u['must_change'])) echo '<span class="tag off">temporary password</span>'; ?>
        </div>
        <div class="e"><?=esc($u['email'] ?? '')?></div>
        <div class="e">Last signed in: <?=esc($fmtWhen($u['last_login'] ?? 0))?><?= $isMe ? ' &middot; this is you' : '' ?></div>
      </div>
      <div class="uacts">
        <form method="post" style="margin:0" onsubmit="return confirm('Set a new temporary password for <?=esc($u['name'] ?? '')?>? Their current password stops working straight away.')">
          <input type="hidden" name="act" value="u_reset">
          <input type="hidden" name="csrf" value="<?=$csrf?>">
          <input type="hidden" name="id" value="<?=esc($u['id'] ?? '')?>">
          <button class="ghost small">Reset password</button>
        </form>
        <?php if (!empty($u['active'])){ ?>
        <form method="post" style="margin:0" onsubmit="return confirm('Turn off the login for <?=esc($u['name'] ?? '')?>?')">
          <input type="hidden" name="act" value="u_off">
          <input type="hidden" name="csrf" value="<?=$csrf?>">
          <input type="hidden" name="id" value="<?=esc($u['id'] ?? '')?>">
          <button class="danger small">Turn off</button>
        </form>
        <?php } else { ?>
        <form method="post" style="margin:0">
          <input type="hidden" name="act" value="u_on">
          <input type="hidden" name="csrf" value="<?=$csrf?>">
          <input type="hidden" name="id" value="<?=esc($u['id'] ?? '')?>">
          <button class="ghost small">Turn back on</button>
        </form>
        <?php } ?>
        <?php if (is_file(__DIR__ . '/today2_lib.php')){ ?><form method="post" style="margin:0;display:flex;gap:6px;align-items:center"><!-- TD1: Change name -->
          <input type="hidden" name="act" value="u_name">
          <input type="hidden" name="csrf" value="<?=$csrf?>">
          <input type="hidden" name="id" value="<?=esc($u['id'] ?? '')?>">
          <input type="text" name="name" value="<?=esc($u['name'] ?? '')?>" maxlength="80" required style="width:auto;min-width:150px" aria-label="Name for <?=esc($u['name'] ?? '')?>">
          <button class="ghost small">Change name</button>
        </form><?php } ?>
        <form method="post" style="margin:0;display:flex;gap:6px;align-items:center">
          <input type="hidden" name="act" value="u_role">
          <input type="hidden" name="csrf" value="<?=$csrf?>">
          <input type="hidden" name="id" value="<?=esc($u['id'] ?? '')?>">
          <select name="role" style="width:auto;min-width:110px">
            <?php foreach (PORTAL_ROLES as $k => $lbl){ if (!in_array($k, PORTAL_ADMIN_ROLES, true)) continue; ?>
            <option value="<?=esc($k)?>"<?=$role === $k ? ' selected' : ''?>><?=esc($lbl)?></option>
            <?php } ?>
          </select>
          <button class="ghost small">Set role</button>
        </form>
        <?php if ($role === 'sales'){ ?>
        <form method="post" style="margin:0;display:flex;gap:6px;align-items:center;flex-wrap:wrap;flex-basis:100%">
          <input type="hidden" name="act" value="u_sales">
          <input type="hidden" name="csrf" value="<?=$csrf?>">
          <input type="hidden" name="id" value="<?=esc($u['id'] ?? '')?>">
          <select name="brand" style="width:auto;min-width:130px" title="Brand they sell">
            <?php foreach (PORTAL_BRANDS as $k => $bb){ ?>
            <option value="<?=esc($k)?>"<?=user_brand($u) === $k ? ' selected' : ''?>><?=esc($bb['name'])?></option>
            <?php } ?>
          </select>
          <input type="text" name="commission_pct" value="<?=esc((string)($u['commission_pct'] ?? 0))?>" style="width:72px" inputmode="decimal" title="Commission %"><span style="font-size:13px;color:var(--muted)">%</span>
          <select name="commission_basis" style="width:auto">
            <?php foreach (USER_COMMISSION_BASES as $k => $lbl){ ?>
            <option value="<?=esc($k)?>"<?=($u['commission_basis'] ?? 'contract') === $k ? ' selected' : ''?>><?=esc($lbl)?></option>
            <?php } ?>
          </select>
          <button class="ghost small">Save sales details</button>
        </form>
        <?php } ?>
      </div>
    </div>
    <?php } ?>
  </div>

  <h2>Add someone</h2>
  <p class="intro">The portal makes a temporary password and shows it once, here on screen. Read it
  to them on the phone. It never goes in an email, a text or a chat, and it cannot be looked up
  again afterwards.</p>
  <div class="card">
    <form method="post">
      <input type="hidden" name="act" value="u_add">
      <input type="hidden" name="csrf" value="<?=$csrf?>">
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
        <div style="grid-column:1/-1"><label>Their name</label><input type="text" name="name" placeholder="Joanna" maxlength="80"></div>
        <div><label>Email address (this is their login)</label><input type="email" name="email" placeholder="office@wallabyhomes.com"></div>
        <div><label>Role</label>
          <select name="role" id="addRole">
            <option value="staff">Staff</option>
            <option value="owner">Owner</option>
            <option value="sales">Sales</option>
          </select>
        </div>
        <div id="salesFields" style="grid-column:1/-1;display:none;gap:12px;grid-template-columns:1fr 1fr 1fr">
          <div><label>Brand they sell</label>
            <select name="brand"><?php foreach (PORTAL_BRANDS as $k => $bb) echo '<option value="' . esc($k) . '"' . ($k === 'roof' ? ' selected' : '') . '>' . esc($bb['name']) . '</option>'; ?></select></div>
          <div><label>Commission %</label><input type="text" name="commission_pct" value="0" inputmode="decimal"></div>
          <div><label>Commission is</label>
            <select name="commission_basis"><?php foreach (USER_COMMISSION_BASES as $k => $lbl) echo '<option value="' . esc($k) . '">' . esc($lbl) . '</option>'; ?></select></div>
          <div style="grid-column:1/-1;font-size:13px;color:var(--muted)">The commission is a note for your own books. The portal never pays anyone; it prints "Sold by" on the roofing agreement and keeps their jobs to themselves.</div>
        </div>
      </div>
      <script>(function(){var r=document.getElementById('addRole'),f=document.getElementById('salesFields');function t(){f.style.display=r.value==='sales'?'grid':'none';}r.addEventListener('change',t);t();})();</script>
      <div style="margin-top:14px"><button>Create the login</button></div>
    </form>
  </div>

  <?php if (function_exists('si_admin_card')) echo si_admin_card($csrf);   // SIGNIN: people on jobs, last signed in, send a link ?>

  <?php if (function_exists('wk_crew_card')) echo wk_crew_card($csrf);   // v3.8: the Wallaby Crew app ?>

  <?php if (function_exists('mcp_admin_card')) echo mcp_admin_card($csrf);   // API1: the Claude connector ?>

  <div class="note">
    <b>If you are ever locked out.</b> The owner passcode in <code>config.php</code> still works as a
    way back in, from the "Locked out?" link on the sign-in screen. You can change it in cPanel any
    time. That is the safety net, so do not remove it.
  </div>
</main>
</body></html>
