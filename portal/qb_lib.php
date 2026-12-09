<?php
// qb_lib.php (pack v3.5, v3.5.2) - the portal's own READ-ONLY link to QuickBooks Online.
//
// Rules (Winston, 2026-09-24): nothing is ever written to QuickBooks. Every call in this file is an HTTP GET
// to the QuickBooks API; qb_get() refuses anything else. The app's client id and secret live OUTSIDE every web
// root in /home/wallabyh/wallaby-secure/qb-app.php (0600), the tokens in wallaby-secure/qb-tokens.json (0600).
// Neither is ever printed to a page, a log or the API.
//
// Flow: Winston makes an app on developer.intuit.com (one time), pastes its client id + secret into the Setup >
// Job costs screen, presses "Connect QuickBooks", approves once on Intuit's screen, and the portal keeps the
// tokens fresh from then on (access token 1 hour, refresh token about 100 days and rotated on every refresh).
//
// What it pulls (qb_pull): Purchase, Bill and VendorCredit lines (each with its Customer:Job), Invoices (to refresh
// the payments card the same way the August job did by hand), and the Customer list (for the picker).

function qb_app_file(){ return __DIR__ . '/../../wallaby-secure/qb-app.php'; }
function qb_tokens_file(){ return __DIR__ . '/../../wallaby-secure/qb-tokens.json'; }
function qb_app(){
  $f = qb_app_file(); if (!is_file($f)) return null;
  $a = include $f;
  if (!is_array($a) || empty($a['client_id']) || empty($a['client_secret'])) return null;
  $a += ['env' => 'production'];
  return $a;
}
function qb_app_save($clientId, $clientSecret, $env = 'production'){
  $clientId = trim((string)$clientId); $clientSecret = trim((string)$clientSecret);
  if (!preg_match('/^[A-Za-z0-9_\-]{10,120}$/', $clientId) || strlen($clientSecret) < 10 || strlen($clientSecret) > 200) return [false, 'That does not look like an Intuit client id and secret.'];
  $env = $env === 'sandbox' ? 'sandbox' : 'production';
  $dir = dirname(qb_app_file()); if (!is_dir($dir)) return [false, 'wallaby-secure is missing on the server.'];
  $was = qb_app(); $leavingSandbox = $was && ($was['env'] ?? 'production') === 'sandbox' && $env === 'production';
  $php = "<?php\n// Wallaby portal: the QuickBooks app (read only). Made " . date('Y-m-d H:i') . ". Never copy this file into a web root.\nreturn " . var_export(['client_id' => $clientId, 'client_secret' => $clientSecret, 'env' => $env], true) . ";\n";
  $tmp = qb_app_file() . '.tmp';
  if (file_put_contents($tmp, $php) === false) return [false, 'Could not write the app file.'];
  @chmod($tmp, 0600); rename($tmp, qb_app_file()); @chmod(qb_app_file(), 0600);
  // moving from the sandbox app to the real one: the practice rows go, and any sandbox tokens with them
  if ($leavingSandbox){ qb_tokens_save(null); if (function_exists('wc_ledger_purge_sandbox')) wc_ledger_purge_sandbox(true); if (function_exists('wc_settings_save')) wc_settings_save(['qb' => ['connected' => false]]); }
  return [true, ''];
}
function qb_tokens(){ $f = qb_tokens_file(); if (!is_file($f)) return null; $t = json_decode((string)file_get_contents($f), true); return (is_array($t) && !empty($t['refresh_token']) && !empty($t['realm'])) ? $t : null; }
function qb_tokens_save(?array $t){
  $f = qb_tokens_file();
  if ($t === null){ if (is_file($f)) @unlink($f); return true; }
  $tmp = $f . '.tmp'; file_put_contents($tmp, json_encode($t, JSON_PRETTY_PRINT)); @chmod($tmp, 0600); rename($tmp, $f); @chmod($f, 0600); return true;
}
function qb_connected(){ return qb_app() !== null && qb_tokens() !== null; }
function qb_redirect_uri(){ return rtrim((string)(defined('PORTAL_BASE_URL') ? PORTAL_BASE_URL : ''), '/') . '/qb_connect.php'; }
function qb_api_base($t = null){ $a = qb_app(); $sb = ($a['env'] ?? 'production') === 'sandbox'; return ($sb ? 'https://sandbox-quickbooks.api.intuit.com' : 'https://quickbooks.api.intuit.com') . '/v3/company/' . rawurlencode((string)($t['realm'] ?? '')); }

/** Where Winston is sent to approve. $state is checked on the way back. */
function qb_auth_url($state){
  $a = qb_app(); if (!$a) return '';
  return 'https://appcenter.intuit.com/connect/oauth2?' . http_build_query(['client_id' => $a['client_id'], 'response_type' => 'code', 'scope' => 'com.intuit.quickbooks.accounting', 'redirect_uri' => qb_redirect_uri(), 'state' => $state]);
}
function qb_http($method, $url, array $headers, $body = null, $timeout = 25){
  $ch = curl_init($url);
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_HTTPHEADER => $headers, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_SSL_VERIFYPEER => true]);
  if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
  $out = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $err = curl_error($ch); curl_close($ch);
  return [$code, $out === false ? '' : (string)$out, $err];
}
/** The token endpoint (this is Intuit's sign-in service, not the books). */
function qb_token_call(array $form){
  $a = qb_app(); if (!$a) return [null, 'The QuickBooks app is not set up.'];
  [$code, $body, $err] = qb_http('POST', 'https://oauth.platform.intuit.com/oauth2/v1/tokens/bearer', ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded', 'Authorization: Basic ' . base64_encode($a['client_id'] . ':' . $a['client_secret'])], http_build_query($form));
  if ($code !== 200) return [null, 'Intuit did not accept the sign-in (' . $code . ').' . ($err ? ' ' . $err : '')];
  $j = json_decode($body, true);
  if (!is_array($j) || empty($j['access_token'])) return [null, 'Intuit sent back no token.'];
  return [$j, ''];
}
function qb_exchange($code, $realm){
  [$j, $err] = qb_token_call(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => qb_redirect_uri()]);
  if (!$j) return [false, $err];
  $t = ['access_token' => $j['access_token'], 'refresh_token' => $j['refresh_token'] ?? '', 'expires' => time() + (int)($j['expires_in'] ?? 3600) - 60, 'refresh_expires' => time() + (int)($j['x_refresh_token_expires_in'] ?? 8726400), 'realm' => (string)$realm, 'connected' => time(), 'company' => ''];
  qb_tokens_save($t);
  // the company name, for the screen
  [$ok, $info] = qb_get('/companyinfo/' . rawurlencode((string)$realm));
  if ($ok && !empty($info['CompanyInfo']['CompanyName'])){ $t = qb_tokens(); $t['company'] = (string)$info['CompanyInfo']['CompanyName']; qb_tokens_save($t); }
  if (function_exists('wc_settings_save')) wc_settings_save(['qb' => ['connected' => true, 'company' => $t['company'] ?? '', 'realm' => (string)$realm, 'since' => date('M j, Y'), 'last_pull' => '', 'last_pull_n' => null]]);
  if ((qb_app()['env'] ?? 'production') === 'production' && function_exists('wc_ledger_purge_sandbox')) wc_ledger_purge_sandbox(false);
  return [true, ''];
}
function qb_refresh_if_needed(){
  $t = qb_tokens(); if (!$t) return [false, 'Not connected.'];
  if ((int)$t['expires'] > time() + 30) return [true, ''];
  if (function_exists('dp1_qb_refresh') && ($dp1r = dp1_qb_refresh()) !== null) return $dp1r;   // DP1: one token refresh at a time, under a lock
  [$j, $err] = qb_token_call(['grant_type' => 'refresh_token', 'refresh_token' => $t['refresh_token']]);
  if (!$j) return [false, $err];
  $t['access_token'] = $j['access_token']; if (!empty($j['refresh_token'])) $t['refresh_token'] = $j['refresh_token'];
  $t['expires'] = time() + (int)($j['expires_in'] ?? 3600) - 60; $t['refresh_expires'] = time() + (int)($j['x_refresh_token_expires_in'] ?? 8726400);
  qb_tokens_save($t);
  return [true, ''];
}
/** Forget the link. Tells Intuit to revoke the refresh token (their sign-in service; the books are untouched). */
function qb_disconnect(){
  $t = qb_tokens(); $a = qb_app();
  if ($t && $a) qb_http('POST', 'https://developer.api.intuit.com/v2/oauth2/tokens/revoke', ['Accept: application/json', 'Content-Type: application/json', 'Authorization: Basic ' . base64_encode($a['client_id'] . ':' . $a['client_secret'])], json_encode(['token' => $t['refresh_token']]));
  qb_tokens_save(null);
  if (function_exists('wc_settings_save')) wc_settings_save(['qb' => ['connected' => false]]);
  // leaving the sandbox: its practice rows have no place in the ledger (v3.5.2)
  $gone = 0;
  if ($a && ($a['env'] ?? 'production') === 'sandbox' && function_exists('wc_ledger_purge_sandbox')) $gone = wc_ledger_purge_sandbox(true);
  return $gone;
}
/** The one door to the books: GET only. */
function qb_get($path, array $query = []){
  [$ok, $err] = qb_refresh_if_needed(); if (!$ok) return [false, $err];
  $t = qb_tokens();
  $query['minorversion'] = 75;
  $url = qb_api_base($t) . $path . (str_contains($path, '?') ? '&' : '?') . http_build_query($query);
  [$code, $body, $cerr] = qb_http('GET', $url, ['Accept: application/json', 'Authorization: Bearer ' . $t['access_token']]);
  if ($code === 401){ // one retry after a forced refresh
    $t['expires'] = 0; qb_tokens_save($t); [$ok, $err] = qb_refresh_if_needed(); if (!$ok) return [false, $err]; $t = qb_tokens();
    [$code, $body, $cerr] = qb_http('GET', $url, ['Accept: application/json', 'Authorization: Bearer ' . $t['access_token']]);
  }
  if ($code !== 200) return [false, 'QuickBooks answered ' . $code . ($cerr ? ' (' . $cerr . ')' : '') . '.'];
  $j = json_decode($body, true);
  return is_array($j) ? [true, $j] : [false, 'QuickBooks sent something that was not JSON.'];
}
/** A query, all pages. */
function qb_query($sql, $max = 5000){
  $out = []; $start = 1; $page = 1000;
  while (count($out) < $max){
    [$ok, $j] = qb_get('/query', ['query' => $sql . ' STARTPOSITION ' . $start . ' MAXRESULTS ' . $page]);
    if (!$ok) return [null, $j];
    $qr = $j['QueryResponse'] ?? []; $rows = null;
    foreach ($qr as $k => $v) if (is_array($v) && $k !== 'startPosition' && $k !== 'maxResults' && $k !== 'totalCount'){ $rows = $v; break; }
    if (!$rows) break;
    $out = array_merge($out, $rows);
    if (count($rows) < $page) break;
    $start += $page;
  }
  return [$out, ''];
}
/** Customers, as "Parent:Sub" names with ids. */
function qb_customers(){
  [$rows, $err] = qb_query("select Id, DisplayName, FullyQualifiedName, ParentRef, Active from Customer where Active = true");
  if ($rows === null) return [null, $err];
  $out = []; foreach ($rows as $c) $out[] = ['id' => (string)($c['Id'] ?? ''), 'name' => (string)($c['FullyQualifiedName'] ?? $c['DisplayName'] ?? ''), 'display' => (string)($c['DisplayName'] ?? ''), 'parent' => (string)($c['ParentRef']['value'] ?? '')];
  usort($out, fn($a, $b) => strcasecmp($a['name'], $b['name']));
  return [$out, ''];
}
/** Purchases, bills and vendor credits since a date, one ledger row per line that names a customer (or one per transaction when none does). */
function qb_pull_costs($since){
  $since = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$since) ? $since : date('Y-m-d', strtotime('-120 days'));
  [$custs, $err] = qb_customers(); if ($custs === null) return [null, $err];
  $byId = []; foreach ($custs as $c) $byId[$c['id']] = $c['name'];
  // v3.5.2: ids carry the company (realm) so a sandbox row can never stand in for a real one with the same number
  $tk = qb_tokens(); $realm = (string)($tk['realm'] ?? ''); $env = (qb_app()['env'] ?? 'production') === 'sandbox' ? 'sandbox' : 'production';
  $idp = ($realm !== '' ? $realm . ':' : '');
  $rows = [];
  foreach ([['Purchase', 'cost'], ['Bill', 'cost'], ['VendorCredit', 'credit']] as [$ent, $kind]){
    [$list, $err] = qb_query("select * from $ent where TxnDate >= '$since'");
    if ($list === null) return [null, $err];
    foreach ($list as $tx){
      $type = $ent === 'Purchase' ? (($tx['PaymentType'] ?? '') === 'CreditCard' ? 'Credit Card Expense' : (($tx['PaymentType'] ?? '') === 'Check' ? 'Check' : 'Expense')) : ($ent === 'Bill' ? 'Bill' : 'Vendor Credit');
      if (!empty($tx['Credit']) && $ent === 'Purchase') $type = 'Credit Card Credit';
      $vendor = (string)($tx['EntityRef']['name'] ?? $tx['VendorRef']['name'] ?? '');
      $date = (string)($tx['TxnDate'] ?? ''); $num = (string)($tx['DocNumber'] ?? ''); $memo = (string)($tx['PrivateNote'] ?? '');
      $lines = (array)($tx['Line'] ?? []); $any = false; $i = 0;
      foreach ($lines as $ln){
        $i++;
        $det = $ln['AccountBasedExpenseLineDetail'] ?? $ln['ItemBasedExpenseLineDetail'] ?? null; if (!$det) continue;
        $cid = (string)($det['CustomerRef']['value'] ?? ''); if ($cid === '') continue;
        $any = true;
        $rows[] = ['env' => $env, 'qb_id' => $idp . $ent . ':' . $tx['Id'] . ':' . ($ln['Id'] ?? $i), 'date' => $date, 'type' => $type, 'num' => $num, 'name' => $vendor, 'memo' => trim(($ln['Description'] ?? '') . ' ' . $memo), 'account' => (string)($det['AccountExpenseRef']['name'] ?? $det['ItemRef']['name'] ?? ''), 'amount' => (float)($ln['Amount'] ?? 0), 'customer' => $byId[$cid] ?? (string)($det['CustomerRef']['name'] ?? '')];
      }
      if (!$any){
        $acct = ''; foreach ($lines as $ln){ $det = $ln['AccountBasedExpenseLineDetail'] ?? null; if ($det && !empty($det['AccountExpenseRef']['name'])){ $acct = (string)$det['AccountExpenseRef']['name']; break; } }
        $rows[] = ['env' => $env, 'qb_id' => $idp . $ent . ':' . $tx['Id'], 'date' => $date, 'type' => $type, 'num' => $num, 'name' => $vendor, 'memo' => $memo, 'account' => $acct, 'amount' => (float)($tx['TotalAmt'] ?? 0), 'customer' => ''];
      }
    }
  }
  return [$rows, ''];
}
/** QB2: how much real money each invoice has received, from QuickBooks Payment records (read only).
 *  [invoice id => ['cash' => dollars, 'date' => the newest payment date YYYY-MM-DD]].
 *  A balance of $0 alone can also mean a credit memo or a write-off, and QuickBooks records an applied credit memo as
 *  a $0 Payment that names both the invoice and the credit. So each Payment's own money (TotalAmt) is shared over the
 *  invoices it names, in proportion to the amounts applied; a $0 Payment brings $0. */
function qb_paid_map(array $payments){
  $m = [];
  foreach ($payments as $p){
    $d = (string)($p['TxnDate'] ?? ''); $total = max(0.0, (float)($p['TotalAmt'] ?? 0));
    $inv = []; $applied = 0.0;
    foreach ((array)($p['Line'] ?? []) as $ln){
      $amt = max(0.0, (float)($ln['Amount'] ?? 0));
      foreach ((array)($ln['LinkedTxn'] ?? []) as $lt){
        if ((string)($lt['TxnType'] ?? '') !== 'Invoice') continue;
        $id = (string)($lt['TxnId'] ?? ''); if (!preg_match('/^\d{1,12}$/', $id)) continue;
        $inv[$id] = ($inv[$id] ?? 0.0) + $amt; $applied += $amt;
      }
    }
    if (!$inv || $applied <= 0.004) continue;
    $share = min(1.0, $total / $applied);   // the part of what was applied that was real money
    foreach ($inv as $id => $amt){
      $m[$id] = ['cash' => round(($m[$id]['cash'] ?? 0.0) + $amt * $share, 2), 'date' => (isset($m[$id]) && strcmp($m[$id]['date'], $d) > 0) ? $m[$id]['date'] : $d];
    }
  }
  return $m;
}

/** Invoices for the jobs that have a QuickBooks customer, written as data/<slug>/payments.json (the shape the payments card reads). */
function qb_pull_invoices(){
  if (!function_exists('wc_job_index')) return [0, ''];
  [$custs, $err] = qb_customers(); if ($custs === null) return [0, $err];
  [$inv, $err] = qb_query("select Id, DocNumber, TxnDate, DueDate, TotalAmt, Balance, CustomerRef, Line from Invoice");
  if ($inv === null) return [0, $err];
  $byId = []; foreach ($custs as $c) $byId[$c['id']] = $c['name'];
  // QB2: the payments, so a paid invoice is told apart from one cleared by a credit (a failed read: QB2 marks nothing)
  $paid = null;
  if (function_exists('qb2_on') && qb2_on()){ [$pr, $perr] = qb_query("select Id, TxnDate, TotalAmt, Line from Payment"); if ($pr !== null) $paid = qb_paid_map($pr); }
  $n = 0;
  foreach (wc_job_index() as $slug => $j){
    $qc = strtolower(trim($j['qb_customer'])); if ($qc === '') continue;
    $list = [];
    foreach ($inv as $x){
      $cn = strtolower($byId[(string)($x['CustomerRef']['value'] ?? '')] ?? (string)($x['CustomerRef']['name'] ?? ''));
      if ($cn !== $qc && !str_starts_with($cn, $qc . ':')) continue;
      $label = ''; foreach ((array)($x['Line'] ?? []) as $ln){ if (!empty($ln['Description'])){ $label = (string)$ln['Description']; break; } }
      $list[] = (function_exists('dp1_qid') ? dp1_qid($x) : []) + ['doc' => (string)($x['DocNumber'] ?? ''), 'label' => mb_substr(str_replace(["\r", "\n"], ' ', $label), 0, 80), 'date' => (string)($x['TxnDate'] ?? ''), 'due' => (string)($x['DueDate'] ?? ''), 'amount' => round((float)($x['TotalAmt'] ?? 0), 2), 'balance' => round((float)($x['Balance'] ?? 0), 2), 'payments' => [], 'cust' => (string)($byId[(string)($x['CustomerRef']['value'] ?? '')] ?? (string)($x['CustomerRef']['name'] ?? ''))] + ($paid === null ? [] : (function($pd, $total){ $cash = (float)($pd['cash'] ?? 0); return ['paid_cash' => round($cash, 2), 'paid_in' => $total > 0.004 && $cash >= round($total, 2) - 0.005, 'paid_on' => (string)($pd['date'] ?? '')]; })($paid[(string)($x['Id'] ?? '')] ?? null, (float)($x['TotalAmt'] ?? 0)));   // QB2: the exact customer, and whether real money covers it
    }
    if (!$list) continue;
    usort($list, fn($a, $b) => strcmp($a['date'], $b['date']));
    if (function_exists('dp1_qb_links')) $list = dp1_qb_links($list, $slug);   // DP1: each open invoice's customer pay link (a read, include=invoiceLink)
    $dir = DATA_DIR . '/' . $slug; if (!is_dir($dir)) continue;
    $data = ['customer' => $j['qb_customer'], 'source' => 'QuickBooks Online, read only (portal link)', 'updated' => date('Y-m-d H:i T'), 'invoices' => $list];
    if (function_exists('portal_write_json')) portal_write_json($dir . '/payments.json', $data); else file_put_contents($dir . '/payments.json', json_encode($data, JSON_PRETTY_PRINT));
    if (function_exists('qb2_sync')) { try { qb2_sync($slug, $list); } catch (Throwable $e) { /* QB2: never stop the pull */ } }   // QB2
    $n++;
  }
  return [$n, ''];
}
/** Everything, once: costs since the earliest active job's start (or 120 days), then invoices. */
function qb_pull($since = ''){
  if (!qb_connected()) return [null, 'QuickBooks is not connected.'];
  $lock = DATA_DIR . '/costs/.qb-pull.lock'; if (!is_dir(dirname($lock))) @mkdir(dirname($lock), 0755, true);
  $h = fopen($lock, 'c'); if (!$h || !flock($h, LOCK_EX | LOCK_NB)) return [null, 'A pull is already running.'];
  if ($since === ''){ $since = date('Y-m-d', strtotime('-120 days')); foreach (wc_job_index() as $j) if ($j['start'] !== '' && $j['start'] < $since && $j['active']) $since = $j['start']; }
  [$rows, $err] = qb_pull_costs($since);
  if ($rows === null){ flock($h, LOCK_UN); fclose($h); wc_settings_save(['qb' => (wc_settings()['qb'] ?? []) + ['connected' => true] + ['last_error' => $err]]); return [null, $err]; }
  $n = wc_ledger_add($rows, 'qb');
  [$nInv, $ierr] = qb_pull_invoices();
  $n['invoices_jobs'] = $nInv; $n['since'] = $since; if ($ierr) $n['invoice_error'] = $ierr;
  $qb = wc_settings()['qb'] ?? []; $qb['connected'] = true; $qb['last_pull'] = date('M j, g:i a'); $qb['last_pull_ts'] = time(); $qb['last_pull_n'] = $n; unset($qb['last_error']);
  wc_settings_save(['qb' => $qb]);
  flock($h, LOCK_UN); fclose($h);
  return [$n, ''];
}
/** Called when the owner opens a Costs screen: pull if the last one is older than 6 hours. Cheap when it is not. */
function qb_pull_maybe(){
  if (!qb_connected()) return false;
  $qb = wc_settings()['qb'] ?? []; if (!empty($qb['last_pull_ts']) && time() - (int)$qb['last_pull_ts'] < 6 * 3600) return false;
  try { qb_pull(); } catch (Throwable $e){ return false; }
  return true;
}
