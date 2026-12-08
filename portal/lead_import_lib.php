<?php
// lead_import_lib.php (pack A2, 2026-10-06) - bring the last 90 days of website leads across from Odoo, once.
//
// Why: before A2 only roofing leads and trade partner applications reached the portal; every other website form
// went to Odoo only, so "Who came through" on the Analytics screen opened those people in Odoo. Winston picked
// "Bring in the last 90 days" on 6 Oct. Odoo is only READ here: nothing in Odoo changes.
//
// Safe to run again: an Odoo lead already brought in, already on a portal job, or already a portal lead on the
// same site (same e-mail or phone) is skipped or simply linked. The owner sees the whole list first (preview),
// then presses one button. Photos stay in Odoo (each lead links to its Odoo record).

require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/lead_lib.php';
if (!function_exists('odoo_call') && is_file(__DIR__ . '/odoo_lib.php')) require_once __DIR__ . '/odoo_lib.php';

// Odoo source name -> our site key. Roofing is left out: roofing leads have gone to the portal since Sep 10.
function lead_import_site_map(){
  $m = [];
  foreach (LEAD_SITES as $k => $s) if ($k !== 'roof') $m[strtolower($s['odoo'])] = $k;
  return $m;
}

// Odoo's stage name -> our stage. Lost leads are archived in Odoo (active = false).
function lead_import_stage($odooStage, $active){
  if (!$active) return 'lost';
  $s = strtolower((string)$odooStage);
  if ($s === '') return 'new';
  if (strpos($s, 'won') !== false) return 'won';
  if (strpos($s, 'lost') !== false) return 'lost';
  if (strpos($s, 'contract') !== false || strpos($s, 'negotiat') !== false) return 'contract_sent';
  if (strpos($s, 'quote') !== false || strpos($s, 'propos') !== false) return 'quoted';
  if (strpos($s, 'visit') !== false || strpos($s, 'meet') !== false || strpos($s, 'consult') !== false || strpos($s, 'measure') !== false) return 'measured';
  if (strpos($s, 'contact') !== false || strpos($s, 'qualif') !== false || strpos($s, 'call') !== false) return 'contacted';
  return 'new';
}

// Odoo keeps the description as HTML. Back to plain lines.
function lead_import_text($html){
  $t = (string)$html;
  if ($t === '' || $t === 'false') return '';
  $t = preg_replace('#<\s*br\s*/?>#i', "\n", $t);
  $t = preg_replace('#</\s*(p|div|li|h[1-6])\s*>#i', "\n", $t);
  $t = html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8');
  $t = preg_replace("/\r\n?/", "\n", $t);
  $t = preg_replace("/\n{3,}/", "\n\n", $t);
  return trim($t);
}

// Pull "Label: value" lines, the page and the Matomo link out of what submit.php sent Odoo.
function lead_import_parse($desc){
  $out = ['fields' => [], 'message' => '', 'page' => '', 'matomo' => '', 'vid' => '', 'sid' => 0];
  foreach (preg_split('/\n/', lead_import_text($desc)) as $line){
    $line = trim($line); if ($line === '') continue;
    if (preg_match('/^Submitted from:\s*(\S+)/i', $line, $m)){ $out['page'] = mb_substr($m[1], 0, 300); continue; }
    if (preg_match('/^Website activity:\s*(\S+)/i', $line, $m)){ $out['matomo'] = mb_substr($m[1], 0, 300); [$out['vid'], $out['sid']] = lead_parse_matomo_url($m[1]); continue; }
    if (preg_match('/^Files attached/i', $line)) continue;
    if (preg_match('/^([A-Za-z][A-Za-z0-9 _\/-]{0,39}):\s*(.+)$/', $line, $m)){
      $k = trim($m[1]); $v = trim($m[2]);
      if ($k === 'Details') $out['message'] = mb_substr($v, 0, 4000);
      elseif (!in_array($k, ['Name', 'Phone', 'Email', 'Address'], true) && count($out['fields']) < 30) $out['fields'][$k] = mb_substr($v, 0, 500);
      continue;
    }
    if ($out['message'] !== '' && count($out['fields']) === 0) $out['message'] .= "\n" . $line;   // a long message that wrapped
  }
  return $out;
}

/**
 * Read the website leads Odoo got in the last $days days and say what would happen to each.
 * Returns ['rows' => [...], 'err' => '', 'counts' => [...]]. Nothing is written.
 */
function lead_import_preview($days = 90){
  $res = ['rows' => [], 'err' => '', 'counts' => ['import' => 0, 'link' => 0, 'skip' => 0]];
  if (!function_exists('odoo_call') || (function_exists('odoo_enabled') && !odoo_enabled())){ $res['err'] = 'Odoo is not set up in this portal.'; return $res; }
  $map = lead_import_site_map();
  $since = gmdate('Y-m-d H:i:s', time() - max(1, (int)$days) * 86400);
  $names = array_values(array_map(fn($k) => LEAD_SITES[$k]['odoo'], array_values($map)));
  $domain = [['create_date', '>=', $since], ['source_id.name', 'in', $names], '|', ['active', '=', true], ['active', '=', false]];
  $fields = ['id', 'name', 'contact_name', 'partner_name', 'email_from', 'phone', 'street', 'city', 'zip', 'description', 'create_date', 'stage_id', 'active', 'source_id'];
  $rows = odoo_call('crm.lead', 'search_read', [$domain], ['fields' => $fields, 'limit' => 500, 'order' => 'create_date asc', 'context' => ['active_test' => false]], $err);
  if (!is_array($rows)){ $res['err'] = 'Odoo did not answer: ' . ($err ? (is_string($err) ? $err : (function_exists('odoo_error_text') ? odoo_error_text($err) : 'error')) : 'no reply'); return $res; }

  // what the portal already has
  $sum = lead_summary_all();
  $byOdoo = []; foreach ($sum as $r) foreach ((array)($r['odoo_ids'] ?? [$r['odoo']]) as $oid) if ((int)$oid) $byOdoo[(int)$oid] = $r['id'];
  $jobOdoo = [];
  foreach (jobs_index() as $slug){ $j = load_job(is_array($slug) ? (string)($slug['slug'] ?? '') : (string)$slug); if ($j && !empty($j['odoo']['lead_id'])) $jobOdoo[(int)$j['odoo']['lead_id']] = (string)$j['slug']; }
  $tradeEmails = [];
  if (!function_exists('partners_index') && is_file(__DIR__ . '/partner_lib.php')) require_once __DIR__ . '/partner_lib.php';
  if (function_exists('partners_index') && function_exists('load_partner')) foreach (partners_index() as $pid){ $p = load_partner($pid); if ($p && empty($p['deleted'])){ $e = lead_norm_email($p['contact']['email'] ?? ''); if ($e !== '') $tradeEmails[$e] = 'trade partner'; } }
  if (!function_exists('applicants_index') && is_file(__DIR__ . '/applicant_lib.php')) require_once __DIR__ . '/applicant_lib.php';
  if (function_exists('applicants_index') && function_exists('load_applicant')) foreach (applicants_index() as $aid){ $a = load_applicant($aid); if ($a && empty($a['deleted'])){ $e = lead_norm_email($a['contact']['email'] ?? ''); if ($e !== '') $tradeEmails[$e] = 'job applicant'; } }

  $trashOdoo = []; $trashWho = [];
  foreach (lead_trash_list() as $t){
    foreach ((array)($t['odoo_ids'] ?? []) as $oid) $trashOdoo[(int)$oid] = true;
    if (($t['email'] ?? '') !== '') $trashWho[$t['site'] . '|' . $t['email']] = (int)$t['ts'];
    if (strlen((string)($t['phone'] ?? '')) >= 10) $trashWho[$t['site'] . '|' . $t['phone']] = (int)$t['ts'];
  }
  $s = fn($v) => ($v === false || $v === null) ? '' : trim((string)$v);
  $seenInBatch = [];
  foreach ($rows as $o){
    $src = is_array($o['source_id'] ?? null) ? (string)($o['source_id'][1] ?? '') : '';
    $site = $map[strtolower($src)] ?? '';
    $title = $s($o['name'] ?? '');
    $desc = $s($o['description'] ?? '');
    $p = lead_import_parse($desc);
    $name = $s($o['contact_name'] ?? '') ?: $s($o['partner_name'] ?? '');
    if ($name === '' && preg_match('/^.+? - (.+)$/', $title, $m)) $name = trim($m[1]);
    $email = $s($o['email_from'] ?? ''); $phone = $s($o['phone'] ?? '');
    $stageName = is_array($o['stage_id'] ?? null) ? (string)($o['stage_id'][1] ?? '') : '';
    $active = !empty($o['active']);
    $created = strtotime($s($o['create_date'] ?? '') . ' UTC') ?: time();
    $fromWebsite = $src !== '' && (stripos($title, $src . ' - ') === 0 || $p['page'] !== '' || $p['matomo'] !== '');
    $row = ['odoo' => (int)$o['id'], 'site' => $site, 'name' => $name, 'email' => $email, 'phone' => $phone, 'created' => $created,
      'odoo_stage' => $active ? $stageName : 'Lost (archived)', 'stage' => lead_import_stage($stageName, $active), 'title' => $title,
      'group' => lead_group_for($p['fields'], $title . ' ' . ($p['fields']['Role'] ?? '')), 'parsed' => $p,
      'street' => $s($o['street'] ?? ''), 'city' => $s($o['city'] ?? ''), 'zip' => $s($o['zip'] ?? ''), 'action' => 'import', 'why' => '', 'target' => ''];
    $e = lead_norm_email($email); $ph = lead_norm_phone($phone);
    if ($site === ''){ $row['action'] = 'skip'; $row['why'] = 'not one of the five websites'; }
    elseif (!$fromWebsite){ $row['action'] = 'skip'; $row['why'] = 'made by hand in Odoo, not by a website form'; }
    elseif ($name === '' && $e === '' && strlen($ph) < 10){ $row['action'] = 'skip'; $row['why'] = 'no name, e-mail or phone'; }
    elseif (isset($trashOdoo[$row['odoo']]) || ($e !== '' && ($trashWho[$site . '|' . $e] ?? 0) >= $created) || (strlen($ph) >= 10 && ($trashWho[$site . '|' . $ph] ?? 0) >= $created)){ $row['action'] = 'skip'; $row['why'] = 'deleted in the portal'; }
    elseif (isset($byOdoo[$row['odoo']])){ $row['action'] = 'skip'; $row['why'] = 'already in the portal'; $row['target'] = $byOdoo[$row['odoo']]; }
    elseif (isset($jobOdoo[$row['odoo']])){ $row['action'] = 'skip'; $row['why'] = 'already a portal job (' . $jobOdoo[$row['odoo']] . ')'; }
    elseif ($e !== '' && isset($tradeEmails[$e])){ $row['action'] = 'skip'; $row['why'] = 'already a ' . $tradeEmails[$e] . ' in the portal'; }
    else {
      $same = lead_find_same_person($site, $email, $phone);
      $key = $site . '|' . ($e !== '' ? $e : $ph);
      if ($same !== ''){ $row['action'] = 'link'; $row['why'] = 'already a lead in the portal, will just link it to Odoo'; $row['target'] = $same; }
      elseif (($e !== '' || strlen($ph) >= 10) && isset($seenInBatch[$key])){ $row['action'] = 'link'; $row['why'] = 'sent more than one form: joins their first one'; $row['target'] = '@' . $seenInBatch[$key]; }
      else $seenInBatch[$key] = $row['odoo'];
    }
    $res['counts'][$row['action']]++;
    $res['rows'][] = $row;
  }
  return $res;
}

/** Do it. Returns ['made' => n, 'linked' => n, 'skipped' => n, 'web' => n, 'err' => '']. */
function lead_import_run($days = 90){
  @set_time_limit(240);
  $pv = lead_import_preview($days);
  $out = ['made' => 0, 'linked' => 0, 'skipped' => 0, 'web' => 0, 'err' => $pv['err']];
  if ($pv['err'] !== '') return $out;
  $odooUrl = fn($id) => function_exists('odoo_lead_url') ? (string)odoo_lead_url((int)$id) : '';
  $madeFor = []; $newIds = [];
  foreach ($pv['rows'] as $r){
    if ($r['action'] === 'skip'){ $out['skipped']++; continue; }
    $p = $r['parsed'];
    $pageName = lead_import_page_name($p['page']);
    $form = (!empty($p['fields']['Wants']) ? $p['fields']['Wants'] . ' inquiry' : ($pageName !== '' ? 'Form on the ' . $pageName : 'Website form'))
          . (!empty($p['fields']['Requested']) ? ' (asked for ' . $p['fields']['Requested'] . ')' : '');
    $entry = ['ts' => $r['created'], 'site' => $r['site'], 'form' => mb_substr($form, 0, 120), 'page' => $p['page'], 'message' => mb_substr($p['message'], 0, 600), 'fields' => $p['fields'], 'referer' => '', 'vid' => $p['vid'], 'odoo' => $r['odoo']];
    $target = $r['target'];
    if ($target !== '' && $target[0] === '@') $target = $madeFor[(int)substr($target, 1)] ?? '';
    if ($r['action'] === 'link' && $target !== '' && ($L = load_lead($target))){
      if (empty($L['odoo']['lead_id'])) $L['odoo'] = ['lead_id' => $r['odoo'], 'title' => $r['title'], 'url' => $odooUrl($r['odoo'])];
      // The same form the portal already has (since A2 every form goes to both): just note the Odoo id on it.
      $have = false;
      foreach ((array)($L['forms'] ?? []) as $fi => $f){
        if ((int)($f['odoo'] ?? 0) === $r['odoo']){ $have = true; break; }
        if (empty($f['odoo']) && abs((int)($f['ts'] ?? 0) - $r['created']) <= 900){ $L['forms'][$fi]['odoo'] = $r['odoo']; $have = true; break; }
      }
      if (!$have){ $L['forms'][] = $entry; usort($L['forms'], fn($a, $b) => (int)$a['ts'] <=> (int)$b['ts']); }
      if ($p['vid'] !== '' && empty($L['web']['vid'])){ $L['web']['vid'] = $p['vid']; $L['web']['site_id'] = $p['sid'] ?: (int)LEAD_SITES[$r['site']]['mtm']; }
      lead_log($L, 'import', 'Linked to Odoo lead #' . $r['odoo'] . ' (' . $r['odoo_stage'] . ').', 'system', 'Odoo import');
      if (save_lead($L)){ $out['linked']++; $newIds[$L['id']] = true; }
      continue;
    }
    $L = lead_blank(lead_new_id($r['created'], 'lead'), $r['site']);
    $L['created'] = $r['created'];
    $L['brand'] = (string)LEAD_SITES[$r['site']]['brand'];
    $L['group'] = $r['group'];
    $L['stage'] = $r['stage'];
    $L['replied'] = time();   // brought in from Odoo: Joana has been working these there, so none counts as waiting
    $L['source'] = 'Website (from Odoo)';
    $L['source_detail'] = LEAD_SITES[$r['site']]['host'];
    $L['contact'] = ['name' => mb_substr($r['name'], 0, 120), 'email' => mb_substr($r['email'], 0, 160), 'phone' => mb_substr($r['phone'], 0, 40)];
    $L['property']['address'] = mb_substr(trim($r['street'] . ($r['city'] !== '' && stripos($r['street'], $r['city']) === false ? ', ' . $r['city'] : '')), 0, 200);
    $L['property']['city'] = mb_substr($r['city'], 0, 80); $L['property']['zip'] = mb_substr($r['zip'], 0, 20);
    $L['enquiry'] = ['message' => $p['message'], 'page' => $p['page'], 'matomo' => $p['matomo'], 'fields' => $p['fields']];
    $L['quote_due'] = 0;
    $L['forms'] = [$entry];
    $L['web'] = ['vid' => $p['vid'], 'site_id' => $p['sid'] ?: (int)LEAD_SITES[$r['site']]['mtm'], 'checked' => 0, 'via' => '', 'via_key' => '', 'visits' => []];
    $L['odoo'] = ['lead_id' => $r['odoo'], 'title' => $r['title'], 'url' => $odooUrl($r['odoo']), 'stage' => $r['odoo_stage']];
    $L['activity'] = [];
    $L['activity'][] = ['ts' => $r['created'], 'date' => date('M j, Y g:i A', $r['created']), 'type' => 'created', 'text' => 'Form came in from ' . LEAD_SITES[$r['site']]['host'] . ' (it went to Odoo).', 'who' => 'Website', 'side' => 'client'];
    lead_log($L, 'import', 'Brought in from Odoo lead #' . $r['odoo'] . ' (Odoo stage: ' . $r['odoo_stage'] . '). Odoo keeps it too.', 'system', 'Odoo import');
    if (save_lead($L)){ $out['made']++; $madeFor[$r['odoo']] = $L['id']; $newIds[$L['id']] = true; }
  }
  // the pages each of them looked at, from Matomo, 40 people per request
  if ($newIds && function_exists('lead_web_refresh_many')){
    foreach (array_chunk(array_keys($newIds), 40) as $chunk) $out['web'] += lead_web_refresh_many($chunk, 40);
  }
  return $out;
}

// "https://wallabypools.com/sloped-lot-pool/" -> "Sloped lot pool page"; the home page -> "home page".
function lead_import_page_name($url){
  if ((string)$url === '') return '';
  $path = trim((string)parse_url((string)$url, PHP_URL_PATH), '/');
  $path = preg_replace('/(?:^|\/)index\.(?:html?|php)$/i', '', $path);
  if ($path === '') return 'home page';
  $seg = basename($path);
  $seg = preg_replace('/\.(?:html?|php)$/i', '', $seg);
  $seg = trim(preg_replace('/[-_]+/', ' ', $seg));
  if ($seg === '') return '';
  $seg = preg_replace('/\bdadu\b/i', 'DADU', $seg);
  return mb_strtoupper(mb_substr($seg, 0, 1)) . mb_substr($seg, 1) . ' page';
}
