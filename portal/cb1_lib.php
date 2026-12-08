<?php
/* cb1_lib.php (pack CB1, 11 Nov 2026) - "Client & brief" on the team page, and View on every file.

   Winston, 11 Nov 2026 (screenshot of a team Overview): the project team cannot see who the client is, how to reach
   them or what the job is about, and they can only download files, not look at them. He picked Option B:
     - a "Client & brief" screen in the team page's menu, right under Overview: each client with Call and Email, the
       site address with a map link, the brief he writes (the job, what the client wants, on site) and the key dates;
     - a short client card on the team Overview that opens it;
     - on Job details, a "For the project team" box: the three brief boxes and what the team may see about the client
       (names, phones, emails, address, brief; all on unless he turns one off). Prices, payments and contract amounts
       are never on the team page;
     - every PDF and photo opens in a viewer on the page (cb1.js); Download stays next to it.

   The job record gains two keys, written only when Winston saves Job details:
     brief     = ['scope' => '', 'wants' => '', 'onsite' => '', 'updated' => 'Nov 11, 2026']
     team_sees = ['names' => true, 'phones' => true, 'emails' => true, 'address' => true, 'brief' => true]
   A job without them shows everything (team_sees) and no brief text.
   What the team may not see is never printed into the page.

   Off switch: define('PORTAL_CB1_OFF', true); in config.php. The team page, Job details and the file links are then
   exactly as before CB1; anything saved stays on the job, unused. */

if (PHP_SAPI !== 'cli' && basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === basename(__FILE__)){ http_response_code(404); exit('Not found.'); }   // a library, never a page

if (!function_exists('cb1_on')) {

if (!defined('CB1_VERSION')) define('CB1_VERSION', 'CB1.0');

function cb1_on(){ return !(defined('PORTAL_CB1_OFF') && PORTAL_CB1_OFF); }
function cb1_e($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function cb1_keys(){ return ['names' => 'Client names', 'phones' => 'Phone numbers', 'emails' => 'Email addresses', 'address' => 'Site address and map', 'brief' => 'The brief']; }
function cb1_brief_keys(){ return ['scope' => 'The job', 'wants' => 'What the client wants', 'onsite' => 'On site']; }

// What the team may see. Anything not saved counts as on.
function cb1_sees($job){
  $s = (is_array($job) && is_array($job['team_sees'] ?? null)) ? $job['team_sees'] : [];
  $o = []; foreach (array_keys(cb1_keys()) as $k) $o[$k] = !array_key_exists($k, $s) || !empty($s[$k]);
  return $o;
}
function cb1_brief($job){
  $b = (is_array($job) && is_array($job['brief'] ?? null)) ? $job['brief'] : [];
  $o = []; foreach (array_keys(cb1_brief_keys()) as $k) $o[$k] = trim((string)($b[$k] ?? ''));
  $o['updated'] = trim((string)($b['updated'] ?? ''));
  return $o;
}
// Client 1, and Client 2 when TC1 says there is one.
function cb1_people($job){
  if (function_exists('tc1_people')) return array_map(fn($p) => ['name' => $p['name'], 'email' => $p['email'], 'phone' => $p['phone']], tc1_people($job));
  return [['name' => trim((string)($job['client'] ?? '')), 'email' => trim((string)($job['client_email'] ?? '')), 'phone' => trim((string)($job['client_phone'] ?? ''))]];
}
function cb1_tel($p){ $p = preg_split('#\s*(?:/|,|;|\bor\b)\s*#i', (string)$p)[0]; $p = preg_split('/\s*(?:ext\.?|x|#)\s*\d*\s*$/i', (string)$p)[0]; return preg_replace('/[^0-9+]/', '', $p); }   // "615-555-0111 ext 2" dials the main number
function cb1_day($d){ $d = trim((string)$d); if ($d === '') return ''; $ts = preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? strtotime($d . ' 12:00') : false; return $ts ? date('M j', $ts) : $d; }
function cb1_text($s){ return nl2br(cb1_e($s), false); }

/* ------------------------------------------------------------------ the team page */
// The "Client & brief" screen. job.php prints it on the team page only; shell.js puts it in the menu under Overview
// (id="clientbrief") and cb1.js puts its short card (.cb1-ov) on the Overview.
function cb1_section_html($job, $owner = false){
  if (!cb1_on() || !is_array($job)) return '';
  $see = cb1_sees($job); $br = cb1_brief($job); $people = cb1_people($job);
  $addr = trim((string)($job['client_address'] ?? ''));
  $cards = ''; $names = [];
  foreach ($people as $i => $p){
    $name = $see['names'] ? $p['name'] : '';
    $tel = $see['phones'] ? cb1_tel($p['phone']) : ''; $em = ($see['emails'] && filter_var($p['email'], FILTER_VALIDATE_EMAIL)) ? $p['email'] : '';
    if ($name === '' && $tel === '' && $em === '') continue;
    if ($name !== '') $names[] = $name;
    $cards .= '<div class="cb1-card"><div class="cb1-lbl">' . (count($people) > 1 ? 'Client ' . ($i + 1) : 'Client') . '</div>'
      . '<div class="cb1-nm">' . cb1_e($name !== '' ? $name : 'The client') . '</div>'
      . ($tel !== '' ? '<div class="cb1-ln">' . cb1_e($p['phone']) . '</div>' : '') . ($em !== '' ? '<div class="cb1-ln">' . cb1_e($em) . '</div>' : '')
      . '<div class="cb1-acts">' . ($tel !== '' ? '<a class="cb1-btn" href="tel:' . cb1_e($tel) . '">Call</a><a class="cb1-btn cb1-ghost" href="sms:' . cb1_e($tel) . '">Text</a>' : '')
      . ($em !== '' ? '<a class="cb1-btn cb1-ghost" href="mailto:' . cb1_e($em) . '">Email</a>' : '') . '</div></div>';
  }
  if ($see['address'] && $addr !== ''){
    $cards .= '<div class="cb1-card"><div class="cb1-lbl">Site</div><div class="cb1-nm">' . cb1_e($addr) . '</div>'
      . '<div class="cb1-acts"><a class="cb1-btn cb1-ghost" href="https://www.google.com/maps/search/?api=1&amp;query=' . rawurlencode($addr) . '" target="_blank" rel="noopener">Open in Maps</a></div></div>';
  }
  $brief = '';
  if ($see['brief']) foreach (cb1_brief_keys() as $k => $lab) if ($br[$k] !== '') $brief .= '<div class="cb1-bp"><b>' . cb1_e($lab) . '</b><div>' . cb1_text($br[$k]) . '</div></div>';
  $dates = ''; $rows = array_values(array_filter((array)($job['schedule'] ?? []), fn($r) => is_array($r) && trim((string)($r['title'] ?? '')) !== ''));
  $firstOpen = count($rows); foreach ($rows as $i => $r) if (($r['status'] ?? '') !== 'done'){ $firstOpen = $i; break; }
  $from = max(0, min($firstOpen - 1, count($rows) - 6));   // the last finished step, then what is next
  foreach (array_slice($rows, $from, 6) as $row){
    $st = (string)($row['status'] ?? ''); $w = trim((string)($row['when'] ?? ''));
    if ($w === ''){ $s = cb1_day($row['start'] ?? ''); $e = cb1_day($row['end'] ?? ''); $w = $s !== '' && $e !== '' && $e !== $s ? $s . ' to ' . $e : ($s !== '' ? $s : $e); }
    $dates .= '<div class="cb1-dr' . ($st === 'done' ? ' cb1-done' : '') . '"><span>' . cb1_e($row['title']) . '</span><span>' . ($st === 'done' ? 'Done' . ($w !== '' ? ' &middot; ' . cb1_e($w) : '') : cb1_e($w)) . '</span></div>';
  }
  parse_str((string)($_SERVER['QUERY_STRING'] ?? ''), $cb1q); $edit = ($owner && (string)($cb1q['me'] ?? '') === '') ? '<a class="cb1-edit" href="admin.php?job=' . rawurlencode((string)$job['slug']) . '&amp;tab=setup#cb1-box">Edit on Job details &rsaquo;</a>' : '';
  $css = (is_file(__DIR__ . '/cb1.css') && ((defined('PORTAL_SHELL_OFF') && PORTAL_SHELL_OFF) || !empty($_GET['classic']))) ? '<link rel="stylesheet" href="cb1.css?v=' . (int)(@filemtime(__DIR__ . '/cb1.css') ?: 1) . '">' : '';
  $h = $css . '<div class="shead purple" id="clientbrief">Client &amp; brief</div>' . "\n" . '<div class="sbody cb1">'
    . '<div class="cb1-top"><p class="cb1-sub">' . ($br['updated'] !== '' && $brief !== '' ? 'Written by Winston &middot; updated ' . cb1_e($br['updated']) : 'Who the client is and what the job is about.') . '</p>' . $edit . '</div>'
    . ($cards !== '' ? '<div class="cb1-grid">' . $cards . '</div>' : '<p class="cb1-none">' . (($see['names'] || $see['phones'] || $see['emails'] || $see['address']) ? 'No client details on this job yet.' : 'Client details are not shared on this job. Ask Winston.') . '</p>')
    . '<div class="cb1-two"><div class="cb1-box"><h3>The brief</h3>' . ($brief !== '' ? $brief : '<p class="cb1-none">' . ($see['brief'] ? 'Winston has not written the brief yet.' : 'The brief is not shared on this job.') . '</p>') . '</div>'
    . ($dates !== '' ? '<div class="cb1-box"><h3>Key dates</h3>' . $dates . '</div>' : '') . '</div>'
    . '<div class="cb1-files" data-cb1-files hidden><h3>Latest files</h3><div class="cb1-tiles"></div></div>';
  // the short card cb1.js lifts onto the Overview
  $first = $people[0] ?? ['phone' => '', 'email' => '']; $ftel = $see['phones'] ? cb1_tel($first['phone']) : ''; $fem = ($see['emails'] && filter_var($first['email'], FILTER_VALIDATE_EMAIL)) ? $first['email'] : '';
  $h .= '<div class="cb1-ov" data-cb1-ov><div class="cb1-ovt"><span class="cb1-lbl">The client</span><b>' . cb1_e($names ? implode(' & ', $names) : 'Client details') . '</b>'
    . ($see['address'] && $addr !== '' ? '<small>' . cb1_e($addr) . '</small>' : '') . '</div><div class="cb1-acts">'
    . ($ftel !== '' ? '<a class="cb1-btn" href="tel:' . cb1_e($ftel) . '">Call</a>' : '') . ($fem !== '' ? '<a class="cb1-btn cb1-ghost" href="mailto:' . cb1_e($fem) . '">Email</a>' : '')
    . '<a class="cb1-btn cb1-ghost" href="#clientbrief" data-go="brief">Open brief &rsaquo;</a></div></div>';
  return $h . '</div>' . "\n";
}

/* ------------------------------------------------------------------ Job details (owner) */
function cb1_details_html($job){
  if (!cb1_on() || !is_array($job)) return '';
  $see = cb1_sees($job); $br = cb1_brief($job);
  $h = '<div id="cb1-box" style="background:#fbf9f4;border:1px solid #e0d8c8;border-left:4px solid #2c6437;border-radius:12px;padding:14px 16px;margin:14px 0">'
    . '<input type="hidden" name="cb1_form" value="1">'
    . '<div class="ct" style="font-size:17px">For the project team</div>'
    . '<p class="muted" style="margin:2px 0 10px;font-size:14px">Shows on the team page under "Client &amp; brief". Prices, payments and contract amounts are never shown to the team. The job name always shows, so keep a client\'s name out of it if you turn names off.</p>';
  $ph = ['scope' => 'e.g. 850 sq ft DADU, 1 bed 1 bath, plunge pool and deck between house and DADU', 'wants' => 'e.g. rental now, parents later; low upkeep; dark exterior, big windows to the pool', 'onsite' => 'e.g. gate code from Winston; friendly dog; park in the alley; lot slopes to the rear'];
  foreach (cb1_brief_keys() as $k => $lab) $h .= '<label style="font-size:14px">' . cb1_e($lab) . '</label><textarea name="cb1_' . $k . '" rows="2" maxlength="1500" placeholder="' . cb1_e($ph[$k]) . '">' . cb1_e($br[$k]) . '</textarea>';
  $h .= '<label style="margin-top:10px;font-size:14px">What the team can see about the client</label><div style="display:flex;flex-wrap:wrap;gap:8px 18px">';
  foreach (cb1_keys() as $k => $lab) $h .= '<label style="display:inline-flex;align-items:center;gap:8px;min-height:44px;margin:0;font-weight:400;font-size:15px;text-transform:none;letter-spacing:0;color:#23271f"><input type="checkbox" name="cb1_see_' . $k . '" value="1"' . ($see[$k] ? ' checked' : '') . ' style="width:20px;height:20px">' . cb1_e($lab) . '</label>';
  return $h . '</div></div>';
}
// job_update in admin.php: only when the form carried the CB1 box (cb1_form), so other forms that post job_update
// leave the brief and the switches alone.
function cb1_save_post(&$job, $post){
  if (!cb1_on() || !is_array($job) || empty($post['cb1_form'])) return;
  $old = cb1_brief($job); $b = [];
  foreach (array_keys(cb1_brief_keys()) as $k){
    $v = str_replace("\r\n", "\n", (string)($post['cb1_' . $k] ?? ''));
    $b[$k] = trim(function_exists('mb_substr') ? mb_substr($v, 0, 1500) : substr($v, 0, 1500));
  }
  $changed = false; foreach ($b as $k => $v) if ($v !== $old[$k]) $changed = true;
  $b['updated'] = $changed ? date('M j, Y') : $old['updated'];
  if (implode('', array_slice($b, 0, 3)) === '' && empty($job['brief'])) unset($job['brief']); else $job['brief'] = $b;
  $s = []; foreach (array_keys(cb1_keys()) as $k) $s[$k] = !empty($post['cb1_see_' . $k]);
  if (!in_array(false, $s, true) && !isset($job['team_sees'])) return;   // all on and never set: nothing to save
  $job['team_sees'] = $s;
}

/* ------------------------------------------------------------------ page includes */
// shell_inc.php: the viewer (every role the side-menu shell runs for) and the brief's styles.
function cb1_head_html(){
  if (!cb1_on() || !is_file(__DIR__ . '/cb1.js')) return '';
  $v = max((int)(@filemtime(__DIR__ . '/cb1.js') ?: 1), (int)(@filemtime(__DIR__ . '/cb1.css') ?: 1));
  $cfg = ['pdfjs' => 'cp1_pdf.min.js?v=3.11.174', 'worker' => 'cp1_pdf.worker.min.js?v=3.11.174'];
  return '<script>window.WP_CB1=' . json_encode($cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script>'
    . '<link rel="stylesheet" href="cb1.css?v=' . $v . '"><script src="cb1.js?v=' . $v . '" defer></script>' . "\n";
}

}
