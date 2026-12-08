<?php
// qb_connect.php (pack v3.5) - the QuickBooks link's four doors, owner only:
//   POST act=setup       save the Intuit app's client id + secret to wallaby-secure/qb-app.php (0600)   [csrf]
//   POST act=start       send Winston to Intuit's approval screen                                     [csrf]
//   GET  ?code&realmId   Intuit sends him back here; the code becomes tokens (state checked)
//   POST act=disconnect  forget the link                                                              [csrf]
//   POST act=pull        pull now                                                                     [csrf]
//   GET  ?act=disconnected  where Intuit sends a user who disconnects from their side
// Every page it lands on is Setup > Job costs (costs.php?screen=costs).
require_once __DIR__ . '/lib.php';
require_admin();
if (!function_exists('costs_enabled') || !costs_enabled() || !function_exists('qb_app')){ http_response_code(404); exit('Not found.'); }
if (!wc_can()){ http_response_code(403); exit('Owner only.'); }
if (function_exists('portal_session')) portal_session(); elseif (session_status() !== PHP_SESSION_ACTIVE) session_start();
$back = 'costs.php?screen=costs';
$go = function($q) use ($back){ header('Location: ' . $back . ($q ? '&' . $q : '')); exit; };
$act = (string)($_POST['act'] ?? $_GET['act'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST'){
  csrf_check();
  if ($act === 'setup'){
    [$ok, $err] = qb_app_save((string)($_POST['client_id'] ?? ''), (string)($_POST['client_secret'] ?? ''), (string)($_POST['env'] ?? 'production'));
    $go($ok ? 'qb=setup' : 'qb=error&msg=' . rawurlencode($err));
  }
  if ($act === 'start'){
    if (!qb_app()) $go('qb=error&msg=' . rawurlencode('Set up the app first.'));
    $state = bin2hex(random_bytes(16)); $_SESSION['qb_state'] = $state; $_SESSION['qb_state_ts'] = time();
    header('Location: ' . qb_auth_url($state)); exit;
  }
  if ($act === 'disconnect'){ $gone = (int)qb_disconnect(); $go('qb=disconnected' . ($gone ? '&n=' . $gone : '')); }
  if ($act === 'pull'){ [$n, $err] = qb_pull((string)($_POST['since'] ?? '')); $go($n ? 'qb=pulled&n=' . (int)($n['new'] ?? 0) : 'qb=error&msg=' . rawurlencode($err)); }
  $go('');
}

// Intuit's return trip
if (isset($_GET['code']) && isset($_GET['realmId'])){
  $state = (string)($_GET['state'] ?? '');
  if ($state === '' || $state !== (string)($_SESSION['qb_state'] ?? '') || time() - (int)($_SESSION['qb_state_ts'] ?? 0) > 900) $go('qb=error&msg=' . rawurlencode('That approval link was stale. Press Connect again.'));
  unset($_SESSION['qb_state'], $_SESSION['qb_state_ts']);
  [$ok, $err] = qb_exchange((string)$_GET['code'], (string)$_GET['realmId']);
  if (!$ok) $go('qb=error&msg=' . rawurlencode($err));
  // first pull straight away, so the screen has numbers
  [$n, $perr] = qb_pull();
  $go('qb=connected' . ($n ? '&n=' . (int)($n['new'] ?? 0) : '') . ($perr ? '&msg=' . rawurlencode($perr) : ''));
}
if (isset($_GET['error'])) $go('qb=error&msg=' . rawurlencode('Intuit said: ' . (string)$_GET['error']));
if ($act === 'disconnected'){ qb_tokens_save(null); wc_settings_save(['qb' => ['connected' => false]]); $go('qb=disconnected'); }
$go('');
