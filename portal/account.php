<?php
// account.php - "your account". Change your own password.
//
// Also the screen a temporary password lands on: user_gate_password_change()
// sends anybody still on a temporary password here and nowhere else, until
// they pick their own.
// 2026-08-31: HTTPS one-time reset/set-password links (token in the URL, not email).

require_once __DIR__ . '/lib.php';
portal_session();

$csrf  = csrf_token();
$flash = $_SESSION['wp_flash'] ?? ''; unset($_SESSION['wp_flash']);
$err   = '';
$token = preg_replace('/[^a-f0-9]/', '', strtolower((string)($_GET['reset'] ?? $_POST['reset'] ?? '')));
$resetUser = $token !== '' ? user_by_reset_token($token) : null;

if (($_POST['act'] ?? '') === 'forgot'){
  csrf_check();
  $flash = user_forgot_password($_POST['email'] ?? '');
}

if (($_POST['act'] ?? '') === 'setpw_token'){
  csrf_check();
  $n1 = (string)($_POST['new1'] ?? '');
  $n2 = (string)($_POST['new2'] ?? '');
  if (!$resetUser){
    $err = 'That link is not valid any more. Call the office if you need a new one.';
  } elseif ($n1 !== $n2){
    $err = 'The two new passwords do not match.';
  } else {
    $e = user_set_own_password($resetUser['id'], $n1);
    if ($e) $err = $e;
    else {
      user_clear_reset($resetUser['id']);
      $fresh = user_by_id($resetUser['id']);
      portal_login_user($fresh);
      $_SESSION['wp_mustpw'] = 0;
      $go = $_SESSION['wp_return'] ?? (!empty($_SESSION['wp_admin']) ? 'admin.php' : 'index.php');
      header('Location: ' . $go); exit;
    }
  }
}

if ($resetUser || $token !== '' || ($_POST['act'] ?? '') === 'forgot' || isset($_GET['forgot'])){
  portal_simple_head($resetUser ? 'Choose your password' : 'Reset your password');
  ?>
<main>
  <h2><?= $resetUser ? 'Choose your password' : 'Reset your password' ?></h2>
  <?php if ($flash) echo '<div class="flash">' . esc($flash) . '</div>'; ?>
  <?php if ($err)   echo '<div class="err">' . esc($err) . '</div>'; ?>
  <?php if ($resetUser){ ?>
  <p class="intro">At least <?=USER_MIN_PW?> characters. We will never email this password. The link you used dies after you save.</p>
  <div class="card">
    <form method="post" autocomplete="off">
      <input type="hidden" name="act" value="setpw_token">
      <input type="hidden" name="csrf" value="<?=esc($csrf)?>">
      <input type="hidden" name="reset" value="<?=esc($token)?>">
      <div style="max-width:420px">
        <label>New password (at least <?=USER_MIN_PW?> characters)</label>
        <input type="password" name="new1" autocomplete="new-password" autofocus>
        <label style="margin-top:14px">Type the new one again</label>
        <input type="password" name="new2" autocomplete="new-password">
      </div>
      <div style="margin-top:16px"><button>Save my password</button></div>
    </form>
  </div>
  <?php } else { ?>
  <p class="intro">Type the email we have on file. If that email has an account, we send a one-time link. Same message either way. If you do not remember the email, call the office.</p>
  <div class="card">
    <form method="post">
      <input type="hidden" name="act" value="forgot">
      <input type="hidden" name="csrf" value="<?=esc($csrf)?>">
      <label>Email</label>
      <input type="email" name="email" autocomplete="username" required>
      <div style="margin-top:14px"><button>Email me a reset link</button></div>
    </form>
  </div>
  <?php } ?>
</main>
</body></html>
<?php
  exit;
}

$me = current_user();
if ($me && empty($me['passcode']) && in_array($me['role'] ?? '', PORTAL_JOB_ROLES, true)){
  $first = !empty($_GET['first']) || !empty($_SESSION['wp_mustpw']) || !empty($me['must_change']);
  if (($_POST['act'] ?? '') === 'pw_change'){
    csrf_check();
    $n1 = (string)($_POST['new1'] ?? '');
    $n2 = (string)($_POST['new2'] ?? '');
    if ($n1 !== $n2) $err = 'The two new passwords do not match.';
    else {
      $e = user_set_own_password($me['id'], $n1);
      if ($e) $err = $e;
      else {
        $_SESSION['wp_mustpw'] = 0;
        session_regenerate_id(true);
        $go = $_SESSION['wp_return'] ?? 'index.php';
        header('Location: ' . $go); exit;
      }
    }
  }
  portal_simple_head('Choose your password');
  ?>
<main>
  <h2>Choose your password</h2>
  <?php if ($err) echo '<div class="err">' . esc($err) . '</div>'; ?>
  <p class="intro">At least <?=USER_MIN_PW?> characters. Nobody here can see what you choose.</p>
  <div class="card">
    <form method="post" autocomplete="off">
      <input type="hidden" name="act" value="pw_change">
      <input type="hidden" name="csrf" value="<?=esc($csrf)?>">
      <div style="max-width:420px">
        <label>New password (at least <?=USER_MIN_PW?> characters)</label>
        <input type="password" name="new1" autocomplete="new-password" autofocus>
        <label style="margin-top:14px">Type the new one again</label>
        <input type="password" name="new2" autocomplete="new-password">
      </div>
      <div style="margin-top:16px"><button>Save my password</button></div>
    </form>
  </div>
</main>
</body></html>
<?php
  exit;
}

require_admin();          // note: require_admin() calls the gate, and the gate
                          // lets account.php through, so no loop.

$me    = current_user();
$first = !empty($_GET['first']) || !empty($_SESSION['wp_mustpw']);

if (($_POST['act'] ?? '') === 'pw_change'){
  csrf_check();
  if (empty($me['id'])){
    $err = 'You are signed in with the owner passcode, so there is no password on file to change.';
  } else {
    $cur = (string)($_POST['current'] ?? '');
    $n1  = (string)($_POST['new1'] ?? '');
    $n2  = (string)($_POST['new2'] ?? '');
    $rec = user_by_id($me['id']);
    if (!$rec || empty($rec['hash']) || !password_verify($cur, $rec['hash'])){
      $err = 'That current password is not right.';
    } elseif ($n1 !== $n2){
      $err = 'The two new passwords do not match.';
    } elseif ($n1 === $cur){
      $err = 'Pick something different from the one you have now.';
    } else {
      $e = user_set_own_password($me['id'], $n1);
      if ($e) $err = $e;
      else {
        $_SESSION['wp_mustpw'] = 0;
        portal_session();
        session_regenerate_id(true);
        $_SESSION['wp_flash'] = 'Password changed. That is the one to use from now on.';
        header('Location: admin.php'); exit;
      }
    }
  }
}

portal_simple_head($first ? 'Choose your password' : 'Your account');
if (!$first) portal_nav('account');
?>
<main>
<?php if ($first){ ?>
  <h2>Choose your password</h2>
  <p class="intro">You are signed in with the temporary password Winston read out to you. Pick your
  own now and the portal will stop asking. Nobody, including Winston, can see what you choose.</p>
<?php } else { ?>
  <h2>Your account</h2>
<?php } ?>

  <?php if ($flash) echo '<div class="flash">' . esc($flash) . '</div>'; ?>
  <?php if ($err)   echo '<div class="err">' . esc($err) . '</div>'; ?>

  <div class="card">
    <p class="intro" style="margin-bottom:14px">
      Signed in as <b><?=esc($me['name'] ?? '')?></b><?php
        if (!empty($me['email'])) echo ' &middot; ' . esc($me['email']);
        echo ' &middot; ' . esc(PORTAL_ROLES[$me['role'] ?? ''] ?? '');
      ?>
    </p>

    <?php if (empty($me['id'])){ ?>
      <div class="note">
        You are signed in with the <b>owner passcode</b>, which is the break-glass way in rather
        than a personal login. There is no password on file here to change. To change the passcode
        itself, edit <code>PORTAL_PASSCODE</code> in <code>config.php</code> through cPanel.
      </div>
      <p style="margin-top:12px"><a class="btn ghost" href="admin.php">Back to Jobs</a></p>
    <?php } else { ?>
      <form method="post" autocomplete="off">
        <input type="hidden" name="act" value="pw_change">
        <input type="hidden" name="csrf" value="<?=$csrf?>">
        <div style="max-width:420px">
          <label><?= $first ? 'The temporary password Winston gave you' : 'Your current password' ?></label>
          <input type="password" name="current" autocomplete="current-password" autofocus>
          <label style="margin-top:14px">New password (at least <?=USER_MIN_PW?> characters)</label>
          <input type="password" name="new1" autocomplete="new-password">
          <label style="margin-top:14px">Type the new one again</label>
          <input type="password" name="new2" autocomplete="new-password">
        </div>
        <div style="margin-top:16px"><button>Save my password</button></div>
      </form>
      <div class="note" style="margin-top:16px">
        Use something you can remember but nobody could guess. Three unrelated words run together
        works well and is easier to type on a phone than a jumble of symbols. If you forget it,
        use the reset link from the sign-in screen, or call the office. He cannot look up the
        one you chose, and neither can the portal.
      </div>
    <?php } ?>
  </div>

<?php if ($first){ ?>
  <p class="intro">Nothing else in the portal opens until this is done.
  <form method="post" action="admin.php" style="display:inline">
    <input type="hidden" name="act" value="logout">
    <input type="hidden" name="csrf" value="<?=$csrf?>">
    <button class="ghost small" style="padding:6px 10px;min-height:0;font-size:14px">Sign out instead</button>
  </form></p>
<?php } ?>
</main>
</body></html>
