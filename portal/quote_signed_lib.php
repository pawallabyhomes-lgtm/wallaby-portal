<?php
/* quote_signed_lib.php - pack v3.6 (2026-09-28)
   The signed quote as a real document.

   Before v3.6 a signed quote left nothing behind but a green line on the quote screen, one lump-sum
   row and a PNG of the signature. Winston could not tell what a client had actually agreed to (the
   Sample Rd "was the Flagstone in it?" question), and there was nothing to download or file.

   Now, the moment a client signs:
     - the approval record gains what the portal KNOWS about the signing (the account they were
       signed in as, the time to the second, the IP and device, and a fingerprint of the document)
     - a PDF of the proposal exactly as signed, plus a signature page, is written and filed in the
       job's "Signed documents" folder (Client only), so the client can download it too
   And the owner's quote screen shows the full signed document, with what was chosen and what was
   not, what is inside the price, and a Download PDF button. A quote signed before v3.6 gets its PDF
   the first time Download PDF is pressed.

   Self-contained. The proposal wording below mirrors docHtml() in quote_lib.php's quote_doc_js();
   if that wording changes, change it here too (search for "MIRRORS docHtml").
   The PDF engine is the one the contracts already use (Dompdf in wallaby-contracts, Carlito). */

if (!defined('CONTRACT_HOME')) define('CONTRACT_HOME', '/home/wallabyh/wallaby-contracts');
const QS_FOLDER = 'Signed documents';

function qs_e($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
/* same as the proposal's own money(): two decimals, ".00" dropped */
function qs_money($v){ $s = number_format((float)$v, 2); if (substr($s, -3) === '.00') $s = substr($s, 0, -3); return '$' . $s; }

/* The approved quote and its approval record, or null. */
function qs_approved($job){
  $q = $job['quote'] ?? null;
  if (!is_array($q) || ($q['status'] ?? '') !== 'approved' || empty($q['approval']) || !is_array($q['approval'])) return null;
  return [$q, $q['approval']];
}

function qs_signed_ts($a){
  $t = !empty($a['iso']) ? strtotime((string)$a['iso']) : false;
  if (!$t && !empty($a['date'])) $t = strtotime((string)$a['date']);
  return $t ?: time();
}

/* Everything the document needs, worked out once. */
function qs_model($job, $q, $a){
  $b = function_exists('job_brand') ? job_brand($job) : ['name' => 'Wallaby', 'phone' => ''];
  $ids = array_values(array_map('strval', (array)($a['ids'] ?? [])));
  $items = [];
  foreach (($q['items'] ?? []) as $it) {
    if (!is_array($it) || !isset($it['id'])) continue;
    $items[] = [
      'id' => (string)$it['id'], 'label' => (string)($it['label'] ?? ''), 'desc' => (string)($it['desc'] ?? ''),
      'price' => (float)($it['price'] ?? 0), 'svc' => !empty($it['svc']), 'client_added' => !empty($it['client_added']),
      'chosen' => in_array((string)$it['id'], $ids, true),
    ];
  }
  $line = (string)($q['line_label'] ?? '');
  $ent = (isset($a['entity']) && is_array($a['entity']) && !empty($a['entity']['legal'])) ? $a['entity'] : (function_exists('quote_entity') ? quote_entity() : []);
  return [
    'brand' => (string)($b['name'] ?? ''),
    'phone' => (string)($b['phone'] ?? ''),
    'line' => $line,
    'fiber' => (stripos($line . ' ' . ($q['line'] ?? ''), 'fiber') !== false || ($q['line'] ?? '') === 'tlpc'),
    'model' => (string)($q['model_label'] ?? ''),
    'client' => (string)($job['client'] ?? ''),
    'address' => (string)($job['client_address'] ?? ($job['name'] ?? '')),
    'note' => (string)($q['note'] ?? ''),
    'expires' => (string)($q['expires'] ?? ''),
    'client_base' => (float)($a['client_base'] ?? 0),
    'total' => (float)($a['total'] ?? 0),
    'dp_amount' => (float)($a['dp_amount'] ?? ($q['dp']['amount'] ?? 0)),
    'dp_inc' => (($a['dp_mode'] ?? ($q['dp']['mode'] ?? 'separate')) === 'included'),
    'items' => $items,
    'baseadds' => array_values(array_filter((array)($q['baseadds'] ?? []), 'is_array')),
    'base' => array_values(array_filter((array)($a['base_snapshot'] ?? ($q['base'] ?? [])), 'is_array')),
    'entity' => $ent,
    'job' => (string)($job['name'] ?? ''),
  ];
}

/* ------------------------------------------------------------------ the document
   MIRRORS docHtml() in quote_lib.php, in the state the client signed it: the options they could tick
   are shown as Chosen / Not chosen instead of tick boxes. Two-column blocks are tables so the PDF
   engine (no grid, little flex) lays them out the same as the screen. */
function qs_doc_html($m){
  $e = 'qs_e'; $mo = 'qs_money';
  $who = $m['client'] !== '' ? $m['client'] : 'you';
  $inc = $m['dp_inc'];
  $li = function($arr){ $h = '<ul class="qsd-list">'; foreach ($arr as $x) $h .= '<li>' . $x . '</li>'; return $h . '</ul>'; };
  $two = function($a, $b){ return '<table class="qsd-two"><tr><td>' . $a . '</td><td>' . $b . '</td></tr></table>'; };
  $sub = function($t){ return '<div class="qsd-sub">' . $t . '</div>'; };

  // the price rows
  $rows = '<tr><td>Your pool, delivered, set and installed<span class="qsd-g">' . $e($m['model']) . ' &middot; complete installation' . ($inc ? ' &middot; design + permitting included' : '') . '</span></td><td class="qsd-amt">' . $mo($m['client_base']) . '</td></tr>';
  $svcRows = '';
  foreach ($m['items'] as $it) {
    if (!$it['chosen']) continue;
    $r = '<tr><td>' . $e($it['label']) . '</td><td class="qsd-amt">' . ($it['price'] > 0 ? $mo($it['price']) : 'Included') . '</td></tr>';
    if ($it['svc']) $svcRows .= $r; else $rows .= $r;
  }
  if ($svcRows !== '') $rows .= '<tr class="qsd-rowhead"><td colspan="2">Additional services</td></tr>' . $svcRows;
  $rows .= '<tr class="qsd-total"><td>Your total</td><td class="qsd-amt">' . $mo($m['total']) . '</td></tr>';
  if (!$inc && $m['dp_amount'] > 0) $rows .= '<tr><td class="qsd-muted">Plus one-time design &amp; permitting fee <span class="qsd-g">billed separately</span></td><td class="qsd-amt">' . $mo($m['dp_amount']) . '</td></tr>';

  // the options the client could tick, as signed
  $opts = '';
  if ($m['items']) {
    $norm = array_filter($m['items'], fn($x) => !$x['svc']);
    $svc  = array_filter($m['items'], fn($x) => $x['svc']);
    $optTable = function($list) use ($e, $mo){
      $h = '<table class="qsd-opts">';
      foreach ($list as $it) {
        $h .= '<tr class="' . ($it['chosen'] ? 'qsd-on' : 'qsd-off') . '"><td class="qsd-mark">' . ($it['chosen'] ? '&#10003;' : '&ndash;') . '</td>'
          . '<td>' . $e($it['label']) . ($it['desc'] !== '' ? '<span class="qsd-g">' . $e($it['desc']) . '</span>' : '') . '</td>'
          . '<td class="qsd-state">' . ($it['chosen'] ? 'Chosen' : 'Not chosen') . '</td>'
          . '<td class="qsd-amt">' . ($it['price'] > 0 ? '+' . $mo($it['price']) : 'no charge') . '</td></tr>';
      }
      return $h . '</table>';
    };
    if ($norm) $opts .= $optTable($norm);
    if ($svc) $opts .= '<div class="qsd-sec qsd-sec-in">Additional services</div>' . $optTable($svc);
  }

  // what is included (MIRRORS inclusionsHtml)
  if ($m['fiber']) {
    $incl = $two(
        $sub('Structure &amp; shell') . $li(['Precision-moulded fibreglass shell with a colour-matched gelcoat finish and ceramic-core construction - strong, smooth and naturally algae-resistant', 'Non-corrosive composite fibreglass exoskeleton that reinforces the shell and lets it be installed in-ground, semi in-ground or fully above ground', 'On above-ground installs your equipment mounts neatly underneath the pool - saving yard space and keeping the plumbing hidden', '25-year structural warranty on the shell, plus a 7-year interior surface warranty']),
        $sub('Plumbing &amp; circulation') . $li(['AquaStar 7&quot; fibreglass skimmer box, flush-fitted to the shell', 'Two AquaStar directional return jets for even circulation and fast water turnover', 'AquaStar 2&quot; 3-way and 2-way valves for full control of flow and any future add-ons']))
      . $two(
        $sub('Equipment - Essentials package, included') . $li(['1HP 230V variable-speed high-efficiency pump', 'Hayward SwimClear C100S cartridge filter', 'Spa Electrics Atom colour LED light with colour controller', 'Flippin Frog mineral sanitiser']),
        $sub('Start-up &amp; chemicals') . $li(['Salt / mineral start-up charge', 'Chlorine, stabiliser and full water-balancing chemicals (pH, alkalinity, calcium)', 'Complete first fill and water start-up - swim-ready at handover']));
  } else {
    $incl = $two(
        $sub('Structure &amp; shell') . $li(['Engineered pre-cast concrete shell, cast in a controlled factory and delivered and set complete by crane - no liner and no on-site joints to fail', 'Monolithic single-piece concrete construction with built-in bench seating', 'ecoFINISH interior coating in your choice of colour - Kona Coast, Sahara Sand, Mediterranean Blue, Blue Lagoon, Grey Reef or French Grey', '10-year structural warranty, built for a 30-year service life with normal care']),
        $sub('Plumbing &amp; circulation') . $li(['Skimmer box set in the best position for your pool - Plungie allows flexible skimmer locations', 'Directional return jets for even circulation and fast water turnover', '3-way and 2-way valves for full control of flow and any future add-ons', 'Built-in hydrostatic relief valve to protect the shell against ground water']))
      . $two(
        $sub('Equipment - standard package, included') . $li(['High-efficiency circulation pump, sized to your pool', 'Hayward SwimClear C150S 150 sq ft cartridge filter', 'SP150 multi-colour LED light', 'In-line chlorinator / sanitiser to keep the water clean and clear']),
        $sub('Start-up &amp; chemicals') . $li(['Salt / mineral start-up charge', 'Chlorine, stabiliser and full water-balancing chemicals (pH, alkalinity, calcium)', 'Complete first fill and water start-up - swim-ready at handover']));
  }
  $incl .= $two(
      $sub('Your care kit') . $li(['Telescopic pole with wall &amp; floor brush', 'Leaf skimmer net and vacuum head with hose', 'Water test kit']),
      $sub('Delivery, install &amp; handover') . $li(['Delivery, crane set and full installation - excavation, set, plumbing and equipment connection', 'Pool bonding and pad-to-pool electrical', 'On-site handover with a full demonstration of your equipment', 'A simple pool-care guide so you know exactly how to run your pool']));
  if ($m['baseadds']) {
    $ba = [];
    foreach ($m['baseadds'] as $x) $ba[] = '<b>' . $e($x['label'] ?? '') . '</b>' . (($x['desc'] ?? '') !== '' ? ' - <span class="qsd-muted">' . $e($x['desc']) . '</span>' : '');
    $incl .= '<div class="qsd-sub qsd-sub-gap">Upgrades included in your price</div><p class="qsd-p">Extras we have built straight into your price - yours at no extra cost on top of the total below.</p>' . $li($ba);
  }

  $warrMain = $m['fiber'] ? '25 yr' : '10 yr';
  $warrLbl  = $m['fiber'] ? 'structural shell warranty, plus 7-yr interior surface' : 'structural warranty on every install';
  $stats = '<table class="qsd-stats"><tr>'
    . '<td><b>74%</b><span>faster to install than a traditional gunite pool</span></td>'
    . '<td><b>' . $warrMain . '</b><span>' . $warrLbl . '</span></td>'
    . '<td><b>Weeks</b><span>from feasibility go to swim-ready, not months</span></td></tr></table>';

  $gate = '<p class="qsd-p">The shell is set by crane over the home. Before any design fee is collected, our crane partner walks the site and returns a written go or no-go on reach, swing path, ground bearing and overhead clearance. If it is a no-go, the project pauses with no fee owed.</p>'
    . '<table class="qsd-cards"><tr>'
    . '<td><i>01</i><b>Crane site walk</b>We coordinate the visit. Our crane partner assesses access, reach and overhead clearance over the home.</td>'
    . '<td><i>02</i><b>Feasibility report</b>A written go or no-go, with crane size, set position and any mitigation.</td>'
    . '<td><i>03</i><b>Decision point</b>If go, we move to Design and Permitting. If no-go, the project pauses with no fee owed.</td></tr></table>';

  $dpBox = $inc
    ? '<div class="qsd-box"><div class="qsd-k">Design + Permitting</div><div class="qsd-big">Included</div><div class="qsd-s">Built into your pool price above.</div></div>'
    : '<div class="qsd-box"><div class="qsd-k">Design + Permitting &middot; one-time fee</div><div class="qsd-big">' . $mo($m['dp_amount']) . '</div><div class="qsd-s">A separate one-time fee, billed on its own. Not part of the pool price above.</div></div>';
  $sig2t = $inc ? 'Authorize Design + Permitting' : 'Sign Design + Permitting &middot; ' . $mo($m['dp_amount']);
  $sig2d = ($inc ? 'Design + permitting is included in your price above. ' : 'A separate one-time fee. ') . 'Released after the crane walk comes back go; it covers organizing and working the permit only. Third-party professional documents, the survey and the permit fees are separate and remain yours.';

  $designCovers = $li(['Organizing and working your permit application package through to submission', 'Coordinating the survey, engineering, a landscape architect and any stamped drawings with the right professionals (their work is billed separately)', 'An in-house concept layout if you would rather not engage a landscape architect; any stamped or engineered drawings are still billed separately', 'Managing the process through to scope freeze, the final line-item install proposal with locked numbers']);
  $permitsSep = $li(['The land survey', 'Landscape architect, if used', 'Designer fees', 'Engineer-stamped and any professionally stamped drawings', 'County or municipal permit fees and any stormwater plan']);
  $drivers = '<table class="qsd-cards qsd-cards2"><tr><td><b>Crane plan</b>Boom size, swing path over the home, ground bearing.</td><td><b>Site work</b>Excavation, soil or rock, retaining walls, grading.</td></tr>'
    . '<tr><td><b>Decking and finishes</b>Pavers, travertine, coping and waterline tile.</td><td><b>Equipment</b>Eco, salt or smart automation; heater and chiller.</td></tr></table>';

  $E = $m['entity'];
  $ent = '';
  if (!empty($E['legal'])) {
    $ent = '<div class="qsd-ent"><div class="qsd-k">Who you are contracting with</div>'
      . '<p class="qsd-p">' . $e($m['brand']) . ' is a trading name of <b>' . $e($E['legal']) . '</b>. Both signatures above form an agreement with ' . $e($E['legal']) . ', not with ' . $e($m['brand']) . ', and ' . $e($E['legal']) . ' is the party responsible for performing the work.</p>'
      . '<div class="qsd-entb"><b>' . $e($E['legal']) . '</b><span>d/b/a ' . $e($m['brand']) . '</span>'
      . (!empty($E['license']) ? '<span>' . $e($E['license']) . '</span>' : '')
      . (!empty($E['address']) ? '<span>' . $e($E['address']) . '</span>' : '')
      . (!empty($E['signer']) ? '<span>By: ' . $e($E['signer']) . (!empty($E['title']) ? ', ' . $e($E['title']) : '') . '</span>' : '')
      . '</div></div>';
  }
  $exp = '';
  if ($m['expires'] !== '' && ($t = strtotime($m['expires']))) $exp = '<p class="qsd-p qsd-muted qsd-small">Pricing on this quote is held until ' . date('F j, Y', $t) . '.</p>';

  $h = '<div class="qsd">'
    . '<div class="qsd-hd"><div class="qsd-k">Proposal &middot; 2026</div><div class="qsd-brand">' . $e($m['brand']) . '</div></div>'
    . '<div class="qsd-body">'
    . '<div class="qsd-sec">' . $e($m['line']) . '</div><div class="qsd-h2">A pool is a permanent decision.</div>'
    . '<div class="qsd-meta">Prepared for <b>' . $e($who) . '</b> &middot; ' . $e($m['address']) . ' &middot; <b>' . $e($m['model']) . '</b></div>'
    . ($m['note'] !== '' ? '<p class="qsd-p">' . nl2br($e($m['note'])) . '</p>' : '')
    . '<div class="qsd-sec">Welcome</div>'
    . '<p class="qsd-p">' . $e($who) . ', thank you for having us walk the property. Based on what we saw and what you are imagining, the ' . $e($m['model']) . ' is the right fit. This proposal lays out how we get there, what it includes, and the two short steps to start.</p>'
    . '<p class="qsd-p">There is one thing we confirm before any design work begins. The shell is set by crane, and until our crane partner has walked the site and verified reach, swing path and clearance, we hold off on the design fee. Crane feasibility is a hard gate. Once it clears, the project moves quickly through design, permitting and install.</p>'
    . '<div class="qsd-teamsig">The ' . $e($m['brand']) . ' team</div>'
    . $stats
    . '<div class="qsd-incl"><div class="qsd-k">Included in your price</div><div class="qsd-h3">Everything you get with your ' . $e($m['model']) . '</div>'
    . '<p class="qsd-p">Your pool arrives complete and swim-ready. Every item below is included - the upgrades come later, and they are optional.</p>' . $incl . '</div>'
    . '<div class="qsd-sec">Step one &middot; the gate</div>' . $gate
    . '<div class="qsd-sec">Step two &middot; design + permitting</div><p class="qsd-p">After crane feasibility clears, we sign Design and Permitting. This is a coordination fee. We organize and work the permit through to submission, and coordinate the survey, engineering, a landscape architect and any stamped drawings with the right professionals. Their work, the survey and the permit fees are billed separately and are not part of this fee.</p>'
    . $dpBox
    . $two($sub('What this coordination fee covers') . $designCovers, $sub('Billed separately') . $permitsSep)
    . ($opts !== '' ? '<div class="qsd-sec">Options on this proposal</div><p class="qsd-p">What was offered, and what was chosen when this proposal was signed.</p>' . $opts : '')
    . '<div class="qsd-sec">Your investment</div><p class="qsd-p">Your pool and everything included above, plus anything you add.</p>'
    . '<table class="qsd-rows">' . $rows . '</table>'
    . '<p class="qsd-p qsd-muted qsd-small"><b>Electrical note:</b> this quote covers the pool bonding and the electrical run from the equipment pad to the pool. The power supply to the pad itself, the house electrical, any increase in amperage to the home, and the sub-panel or switchboard are not included. That is assessed on site, may need its own permit, and is quoted separately.</p>'
    . '<div class="qsd-sec">What drives the final scope</div>' . $drivers
    . '<div class="qsd-sec">The next step &middot; two signatures</div>'
    . '<div class="qsd-sig"><i>01</i><b>Agree to this proposal &middot; authorize crane feasibility</b><p>You agree to the configuration and total above, and authorize the no-cost crane feasibility walk. Nothing is due at this signature.</p></div>'
    . '<div class="qsd-sig"><i>02</i><b>' . $sig2t . '</b><p>' . $sig2d . '</p></div>'
    . $ent . $exp
    . '</div></div>';
  return $h;
}

/* The fingerprint of the document as signed: the text of the proposal, so a restyle of the page
   does not change it but any change to what it says does. */
function qs_doc_sha($m){
  $t = preg_replace('/\s+/', ' ', trim(html_entity_decode(strip_tags(str_replace('<', ' <', qs_doc_html($m))), ENT_QUOTES, 'UTF-8')));
  return hash('sha256', $t);
}

/* ------------------------------------------------------------------ the signature record */
function qs_sig_datauri($job, $a){
  $f = basename((string)($a['sig'] ?? ''));
  if ($f === '' || !defined('DATA_DIR')) return '';
  $p = DATA_DIR . '/' . $job['slug'] . '/files/' . $f;
  if (!is_file($p)) return '';
  $b = (string)@file_get_contents($p);
  return substr($b, 0, 8) === "\x89PNG\r\n\x1a\n" ? 'data:image/png;base64,' . base64_encode($b) : '';
}

function qs_record_html($job, $a, $m){
  $e = 'qs_e';
  $img = qs_sig_datauri($job, $a);
  $row = function($k, $v){ return '<tr><th>' . $k . '</th><td>' . $v . '</td></tr>'; };
  $h = '<table class="qsd-rec">'
    . $row('Signed by', '<b>' . $e($a['name'] ?? '') . '</b>')
    . $row('Signed', $e($a['date'] ?? '') . (!empty($a['iso']) ? ' <span class="qsd-muted">(' . $e($a['iso']) . ')</span>' : ''))
    . $row('Total agreed', '<b>' . qs_money($m['total']) . '</b>' . ($m['dp_inc'] ? ' <span class="qsd-muted">design + permitting included</span>' : ($m['dp_amount'] > 0 ? ' <span class="qsd-muted">plus ' . qs_money($m['dp_amount']) . ' design + permitting, billed separately</span>' : '')))
    . $row('Contracting party', $e($a['entity_shown'] ?? (($m['entity']['legal'] ?? '') . ' d/b/a ' . $m['brand'])));
  if (!empty($a['email']) || !empty($a['uname'])) $h .= $row('Signed in as', $e(trim(($a['uname'] ?? '') . (!empty($a['email']) ? ' <' . $a['email'] . '>' : ''))));
  if (!empty($a['ip'])) $h .= $row('From', $e($a['ip']));
  if (!empty($a['doc'])) $h .= $row('Document fingerprint', '<span class="qsd-fp">' . $e($a['doc']) . '</span>');
  $h .= $row('Signature', $img ? '<img src="' . $img . '" alt="Signature" class="qsd-sigimg">' : '<i>no signature image on file</i>');
  $h .= '</table>';
  if (empty($a['iso'])) $h .= '<p class="qsd-p qsd-muted qsd-small">This quote was signed before the portal recorded the signer\'s account, IP address and document fingerprint (added 28 September 2026). The name, time and signature above are as the portal saved them at signing.</p>';
  return $h;
}

/* ------------------------------------------------------------------ styles */
function qs_css_pdf(){
  return '@page{margin:54pt 54pt 60pt 54pt}
body{font-family:carlito,sans-serif;font-size:10pt;color:#23271f;line-height:1.45}
.qsd-hd{border-bottom:2pt solid #2c6437;padding-bottom:8pt;margin-bottom:6pt}
.qsd-k{font-size:7.5pt;letter-spacing:1.5pt;text-transform:uppercase;color:#b08850;font-weight:bold}
.qsd-brand{font-family:times;font-size:20pt;font-weight:bold;color:#1b2a22;margin-top:2pt}
.qsd-sec{font-size:8pt;letter-spacing:1.2pt;text-transform:uppercase;color:#b08850;font-weight:bold;margin:14pt 0 5pt}
.qsd-sec-in{margin-top:8pt}
.qsd-h2{font-family:times;font-style:italic;font-size:19pt;color:#1b2a22;margin:0 0 5pt}
.qsd-h3{font-family:times;font-size:14pt;color:#1b2a22;margin:2pt 0 3pt}
.qsd-meta{font-size:10pt;color:#6b6f64;border-bottom:1.5pt solid #1b2a22;padding-bottom:6pt;margin-bottom:6pt}
.qsd-meta b{color:#1b2a22}
.qsd-p{margin:0 0 6pt}
.qsd-muted{color:#6b6f64}.qsd-small{font-size:8.5pt}
.qsd-g{display:block;font-size:8.5pt;color:#6b6f64}
.qsd-teamsig{font-size:8pt;letter-spacing:1.2pt;text-transform:uppercase;color:#b08850;margin:2pt 0 8pt}
.qsd-list{margin:2pt 0 6pt 0;padding-left:12pt}.qsd-list li{margin:0 0 2pt}
.qsd-sub{font-size:8pt;letter-spacing:.6pt;text-transform:uppercase;color:#1b2a22;font-weight:bold;margin:6pt 0 2pt}
.qsd-sub-gap{margin-top:10pt}
table{border-collapse:collapse;width:100%}
.qsd-two td{width:50%;vertical-align:top;padding:0 8pt 0 0}
.qsd-stats td{width:33%;border:0.75pt solid #e0d8c8;padding:7pt;text-align:center;vertical-align:top}
.qsd-stats b{display:block;font-family:times;font-size:15pt;color:#1b2a22}
.qsd-stats span{font-size:8pt;color:#6b6f64}
.qsd-incl{border:0.75pt solid #e0d8c8;border-left:3pt solid #b08850;padding:9pt 11pt;margin:10pt 0}
.qsd-cards td{border:0.75pt solid #e0d8c8;padding:7pt;vertical-align:top;font-size:9pt;width:33%}
.qsd-cards2 td{width:50%}
.qsd-cards i{display:block;font-family:times;font-style:normal;color:#b08850;font-weight:bold;font-size:12pt}
.qsd-cards b{display:block;font-size:8pt;text-transform:uppercase;letter-spacing:.5pt;color:#1b2a22;margin:2pt 0}
.qsd-box{border:0.75pt solid #d7e2ee;background:#eef3f8;padding:8pt 10pt;margin:6pt 0 8pt}
.qsd-big{font-family:times;font-size:18pt;font-weight:bold;color:#1d3a5f}
.qsd-s{font-size:9pt;color:#3a4a5c}
.qsd-opts td{padding:4pt 4pt;border-bottom:0.5pt solid #e0d8c8;vertical-align:top}
.qsd-mark{width:14pt;color:#2c6437;font-weight:bold}.qsd-off .qsd-mark{color:#6b6f64}
.qsd-state{width:62pt;font-size:8.5pt;color:#6b6f64}.qsd-on .qsd-state{color:#2c6437;font-weight:bold}
.qsd-amt{text-align:right;white-space:nowrap;width:80pt;color:#1b2a22;font-weight:bold}
.qsd-rows td{padding:5pt 0;border-bottom:0.5pt solid #e0d8c8;vertical-align:top}
.qsd-rowhead td{font-size:8pt;letter-spacing:1.2pt;text-transform:uppercase;color:#b08850;border-bottom:0;padding-top:8pt}
.qsd-total td{border-top:1.5pt solid #1b2a22;border-bottom:0;font-weight:bold;font-size:11.5pt}
.qsd-sig{border:0.75pt solid #e0d8c8;background:#fbf9f4;padding:7pt 9pt;margin:5pt 0}
.qsd-sig i{font-family:times;font-style:normal;color:#b08850;font-weight:bold;font-size:14pt;margin-right:6pt}
.qsd-sig b{font-size:8.5pt;text-transform:uppercase;letter-spacing:.8pt;color:#1b2a22}
.qsd-sig p{margin:3pt 0 0;font-size:9pt;color:#6b6f64}
.qsd-ent{border:0.75pt solid #e0d8c8;border-left:3pt solid #1b2a22;padding:8pt 10pt;margin:10pt 0 6pt}
.qsd-entb b,.qsd-entb span{display:block}.qsd-entb span{color:#6b6f64;font-size:9pt}
.qsd-page{page-break-before:always}
.qsd-rec th{text-align:left;width:120pt;background:#f6f2ea;padding:6pt;border:0.5pt solid #e0d8c8;font-weight:normal;color:#6b6f64;vertical-align:top}
.qsd-rec td{padding:6pt;border:0.5pt solid #e0d8c8;vertical-align:top}
.qsd-fp{font-size:7.5pt;word-break:break-all}
.qsd-sigimg{height:54pt}';
}

function qs_css_screen(){
  return '<style>
.qs-wrap{--qs-forest:#1b2a22;--qs-green:#2c6437;--qs-ivory:#f6f2ea;--qs-paper:#fbf9f4;--qs-sand:#ece4d6;--qs-ink:#23271f;--qs-muted:#6b6f64;--qs-bronze:#b08850;--qs-line:#e0d8c8;font-family:Jost,system-ui,sans-serif;color:var(--qs-ink)}
.qs-top{display:flex;align-items:flex-start;gap:14px;flex-wrap:wrap;background:#eef4ee;border:1px solid #cfe0cf;border-radius:12px;padding:14px 16px}
.qs-top .qs-tl{flex:1 1 320px;min-width:0}
.qs-top .qs-t1{font-size:16px;line-height:1.5}
.qs-top .qs-t2{font-size:14px;color:var(--qs-muted);margin-top:2px}
.qs-btns{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
.qs-wrap .qs-btn,.qs-wrap a.qs-btn{display:inline-flex;align-items:center;justify-content:center;min-height:44px;padding:0 18px;border-radius:12px;background:var(--qs-green);color:#fff;border:1px solid var(--qs-green);font:inherit;font-size:15px;font-weight:500;text-decoration:none;cursor:pointer;text-transform:none;letter-spacing:0}
.qs-wrap .qs-btn2,.qs-wrap a.qs-btn2{background:#fff;color:var(--qs-ink);border:1px solid var(--qs-line)}
.qs-wrap .qs-btn:focus-visible{outline:2px solid var(--qs-green);outline-offset:2px}
.qs-wrap form{margin:0;display:inline}
.qs-note{font-size:14px;color:var(--qs-muted);margin:8px 2px 0}
.qs-card{background:#fff;border:1px solid var(--qs-line);border-radius:12px;padding:16px 18px;margin-top:16px}
.qs-h{font-family:"Cormorant Garamond",Georgia,serif;font-weight:600;font-size:22px;color:var(--qs-ink);margin:0 0 4px}
.qs-lbl{font-size:12px;font-weight:500;letter-spacing:.06em;text-transform:uppercase;color:var(--qs-muted);margin:14px 0 6px}
.qs-list{list-style:none;margin:0;padding:0}
.qs-list li{display:flex;gap:10px;align-items:baseline;padding:8px 0;border-bottom:1px solid #efe9dc;font-size:15px}
.qs-list li:last-child{border-bottom:0}
.qs-list .qs-nm{flex:1;min-width:0}
.qs-list .qs-nm small{display:block;font-size:14px;color:var(--qs-muted)}
.qs-list .qs-v{white-space:nowrap;font-weight:500}
.qs-tag{display:inline-block;font-size:12px;font-weight:500;letter-spacing:.04em;text-transform:uppercase;border-radius:6px;padding:3px 8px;white-space:nowrap}
.qs-tag.on{background:#e6efe6;color:#2c6437}.qs-tag.off{background:var(--qs-sand);color:var(--qs-muted)}.qs-tag.in{background:#f3e3c3;color:#7a5a25}
.qs-empty{font-size:15px;color:var(--qs-muted);margin:4px 0}
.qs-sum{display:flex;gap:10px;flex-wrap:wrap;margin-top:12px}
.qs-sum div{flex:1 1 160px;border:1px solid var(--qs-line);border-radius:12px;padding:10px 12px}
.qs-sum small{display:block;font-size:12px;letter-spacing:.06em;text-transform:uppercase;color:var(--qs-muted)}
.qs-sum b{font-family:"Cormorant Garamond",Georgia,serif;font-size:24px;font-weight:600}
.qs-docwrap{margin-top:16px;border:1px solid var(--qs-line);border-radius:12px;background:var(--qs-paper);padding:18px}
.qs-docwrap .qs-h{margin-bottom:12px}
/* the document itself: paper, not a screen */
.qsd{background:#fff;border:1px solid var(--qs-line);border-radius:6px;max-width:820px;margin:0 auto;padding:28px 32px;font-size:15px;line-height:1.55;color:#23271f}
.qsd table{border-collapse:collapse;width:100%}
.qsd-hd{border-bottom:2px solid #2c6437;padding-bottom:10px;margin-bottom:8px}
.qsd-k{font-size:12px;letter-spacing:.12em;text-transform:uppercase;color:#8a6a3a;font-weight:500}
.qsd-brand{font-family:"Cormorant Garamond",Georgia,serif;font-size:30px;font-weight:600;color:#1b2a22}
.qsd-sec{font-size:12px;letter-spacing:.12em;text-transform:uppercase;color:#8a6a3a;font-weight:500;margin:22px 0 8px}
.qsd-sec-in{margin-top:12px}
.qsd-h2{font-family:"Cormorant Garamond",Georgia,serif;font-style:italic;font-size:30px;color:#1b2a22;line-height:1.15;margin:0 0 6px}
.qsd-h3{font-family:"Cormorant Garamond",Georgia,serif;font-size:22px;color:#1b2a22;margin:2px 0 4px}
.qsd-meta{font-size:15px;color:#6b6f64;border-bottom:2px solid #1b2a22;padding-bottom:8px;margin-bottom:8px}.qsd-meta b{color:#1b2a22}
.qsd-p{margin:0 0 8px}.qsd-muted{color:#6b6f64}.qsd-small{font-size:14px}
.qsd-g{display:block;font-size:14px;color:#6b6f64}
.qsd-teamsig{font-size:12px;letter-spacing:.12em;text-transform:uppercase;color:#8a6a3a;margin:2px 0 12px}
.qsd-list{margin:4px 0 8px;padding-left:18px}.qsd-list li{margin:0 0 3px}
.qsd-sub{font-size:12px;letter-spacing:.06em;text-transform:uppercase;color:#1b2a22;font-weight:600;margin:10px 0 3px}
.qsd-sub-gap{margin-top:14px}
.qsd-two td{width:50%;vertical-align:top;padding:0 14px 0 0}
.qsd-stats{border-spacing:8px;border-collapse:separate!important}
.qsd-stats td{width:33%;border:1px solid #e0d8c8;border-radius:6px;padding:10px;text-align:center;vertical-align:top}
.qsd-stats b{display:block;font-family:"Cormorant Garamond",Georgia,serif;font-size:24px;color:#1b2a22}
.qsd-stats span{font-size:14px;color:#6b6f64}
.qsd-incl{border:1px solid #e0d8c8;border-left:4px solid #b08850;border-radius:12px;padding:14px 16px;margin:12px 0;background:#fbf9f4}
.qsd-cards td{border:1px solid #e0d8c8;padding:10px;vertical-align:top;font-size:14px;width:33%}
.qsd-cards2 td{width:50%}
.qsd-cards i{display:block;font-family:"Cormorant Garamond",Georgia,serif;font-style:normal;color:#8a6a3a;font-weight:600;font-size:18px}
.qsd-cards b{display:block;font-size:12px;text-transform:uppercase;letter-spacing:.05em;color:#1b2a22;margin:3px 0}
.qsd-box{border:1px solid #d7e2ee;background:#eef3f8;border-radius:12px;padding:12px 14px;margin:8px 0 10px}
.qsd-big{font-family:"Cormorant Garamond",Georgia,serif;font-size:28px;font-weight:600;color:#1d3a5f}
.qsd-s{font-size:14px;color:#3a4a5c}
.qsd-opts td{padding:8px 6px;border-bottom:1px solid #efe9dc;vertical-align:top}
.qsd-mark{width:22px;color:#2c6437;font-weight:600}.qsd-off .qsd-mark{color:#6b6f64}
.qsd-state{width:110px;font-size:14px;color:#6b6f64}.qsd-on .qsd-state{color:#2c6437;font-weight:500}
.qsd-off td{color:#6b6f64}
.qsd-amt{text-align:right;white-space:nowrap;width:120px;color:#1b2a22;font-weight:600}
.qsd-rows td{padding:8px 0;border-bottom:1px solid #efe9dc;vertical-align:top}
.qsd-rowhead td{font-size:12px;letter-spacing:.12em;text-transform:uppercase;color:#8a6a3a;border-bottom:0;padding-top:12px}
.qsd-total td{border-top:2px solid #1b2a22;border-bottom:0;font-weight:600;font-size:17px}
.qsd-sig{border:1px solid #e0d8c8;background:#fbf9f4;border-radius:12px;padding:10px 12px;margin:6px 0}
.qsd-sig i{font-family:"Cormorant Garamond",Georgia,serif;font-style:normal;color:#8a6a3a;font-weight:600;font-size:22px;margin-right:8px}
.qsd-sig b{font-size:12px;text-transform:uppercase;letter-spacing:.06em;color:#1b2a22}
.qsd-sig p{margin:4px 0 0;font-size:14px;color:#6b6f64}
.qsd-ent{border:1px solid #e0d8c8;border-left:4px solid #1b2a22;border-radius:12px;padding:12px 14px;margin:14px 0 8px}
.qsd-entb b,.qsd-entb span{display:block}.qsd-entb span{color:#6b6f64;font-size:14px}
.qsd-rec{margin-top:4px}
.qsd-rec th{text-align:left;width:190px;background:#f6f2ea;padding:8px 10px;border:1px solid #e0d8c8;font-weight:400;color:#6b6f64;vertical-align:top;font-size:14px}
.qsd-rec td{padding:8px 10px;border:1px solid #e0d8c8;vertical-align:top}
.qsd-fp{font-size:12px;word-break:break-all;font-family:ui-monospace,Menlo,monospace}
.qsd-sigimg{height:70px;max-width:100%}
@media (max-width:640px){.qsd{padding:18px 16px}.qsd-two td,.qsd-cards td,.qsd-stats td{display:block;width:auto!important;padding-right:0;margin-bottom:8px}.qsd-rec th{width:auto}.qs-docwrap{padding:10px}}
</style>';
}

/* ------------------------------------------------------------------ the PDF */
function qs_font_fix(){
  if (function_exists('contract_font_fix')) return contract_font_fix();
  $dir = CONTRACT_HOME . '/fonts'; $idx = $dir . '/installed-fonts.json';
  if (!is_file($idx) || !is_writable($idx)) return false;
  $fam = json_decode((string)file_get_contents($idx), true);
  if (!is_array($fam)) return false;
  $changed = false;
  foreach ($fam as $family => $styles) {
    if (!is_array($styles)) continue;
    foreach ($styles as $style => $path) {
      $path = (string)$path;
      if (is_file($path . '.ttf') || is_file($path . '.ufm')) continue;
      $local = $dir . '/' . basename($path);
      if (is_file($local . '.ttf') || is_file($local . '.ufm')) { $fam[$family][$style] = $local; $changed = true; }
    }
  }
  if ($changed) @file_put_contents($idx, json_encode($fam, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
  return $changed;
}

function qs_now_central(){
  try { return (new DateTime('now', new DateTimeZone('America/Chicago')))->format('F j, Y, g:i A T'); }
  catch (\Throwable $e) { return date('F j, Y, g:i A T'); }
}

function qs_pdf_html($job, $q, $a){
  $m = qs_model($job, $q, $a);
  return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Signed proposal</title><style>' . qs_css_pdf() . '</style></head><body>'
    . qs_doc_html($m)
    . '<div class="qsd-page"><div class="qsd-hd"><div class="qsd-k">Signature record</div><div class="qsd-brand">' . qs_e($m['brand']) . '</div></div>'
    . '<p class="qsd-p">This page records the signature on the proposal above for <b>' . qs_e($m['job']) . '</b>, made on the client\'s private page of the ' . qs_e($m['entity']['legal'] ?? 'FWF Construction LLC') . ' client portal. The client typed their name and drew their signature under the proposal as shown.</p>'
    . qs_record_html($job, $a, $m)
    . '<p class="qsd-p qsd-muted qsd-small">PDF produced ' . qs_now_central() . '.</p></div>'
    . '</body></html>';
}

/* Writes the PDF to $path. ['ok'=>true,'bytes'=>n,'sha256'=>..,'pages'=>n] or ['ok'=>false,'error'=>..] */
function qs_pdf_write($job, $q, $a, $path){
  if (!is_file(CONTRACT_HOME . '/vendor/autoload.php')) return ['ok' => false, 'error' => 'The PDF engine is not installed on the server (wallaby-contracts/vendor).'];
  $html = qs_pdf_html($job, $q, $a);
  qs_font_fix();
  require_once CONTRACT_HOME . '/vendor/autoload.php';
  $o = new \Dompdf\Options();
  $o->set('fontDir',   CONTRACT_HOME . '/fonts');
  $o->set('fontCache', CONTRACT_HOME . '/fonts');
  $o->set('tempDir',   sys_get_temp_dir());
  $o->set('chroot',    [CONTRACT_HOME]);
  $o->set('isRemoteEnabled', false);
  $o->set('isPhpEnabled', false);
  $o->set('isHtml5ParserEnabled', true);
  $o->set('defaultFont', 'carlito');
  $o->set('defaultPaperSize', 'letter');
  $d = new \Dompdf\Dompdf($o);
  $d->loadHtml($html, 'UTF-8');
  $d->setPaper('letter', 'portrait');
  $d->render();
  $m = qs_model($job, $q, $a);
  $canvas = $d->getCanvas();
  $font = $d->getFontMetrics()->getFont('carlito');
  $foot = ($m['entity']['legal'] ?? 'FWF Construction LLC') . '  -  Signed proposal  -  ' . $m['job'] . '  -  page {PAGE_NUM} of {PAGE_COUNT}';
  $canvas->page_text(54, $canvas->get_height() - 36, $foot, $font, 7.5, [0.42, 0.44, 0.39]);
  $bytes = $d->output();
  if (strlen($bytes) < 1000 || substr($bytes, 0, 4) !== '%PDF') return ['ok' => false, 'error' => 'The PDF engine returned nothing usable.'];
  $tmp = $path . '.part';
  if (@file_put_contents($tmp, $bytes) === false) return ['ok' => false, 'error' => 'Could not write the PDF.'];
  if (!@rename($tmp, $path)) { @unlink($tmp); return ['ok' => false, 'error' => 'Could not place the PDF.']; }
  @chmod($path, 0644);
  return ['ok' => true, 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'pages' => $canvas->get_page_count()];
}

/* The "Signed documents" folder (Client only), made if the job has none. Returns its index. */
function qs_folder_index(&$job){
  foreach (($job['sections'] ?? []) as $i => $s) {
    if (is_array($s) && strcasecmp(trim((string)($s['name'] ?? '')), QS_FOLDER) === 0 && ($s['vis'] ?? 'all') !== 'owner') return $i;
  }
  $job['sections'] ??= [];
  $job['sections'][] = ['id' => bin2hex(random_bytes(4)), 'name' => QS_FOLDER, 'vis' => 'client', 'items' => []];
  return count($job['sections']) - 1;
}

/* The PDF on file for this approval, if it is still there. */
function qs_pdf_file($job){
  $st = qs_approved($job); if (!$st) return '';
  $f = basename((string)($st[1]['pdf'] ?? ''));
  if ($f === '' || !defined('DATA_DIR')) return '';
  return is_file(DATA_DIR . '/' . $job['slug'] . '/files/' . $f) ? $f : '';
}

/* Makes the signed-quote PDF and files it. Changes $job; the caller saves it.
   Returns ['ok'=>true,'file'=>..,'made'=>bool] or ['ok'=>false,'error'=>..]. */
function qs_make_pdf(&$job, $who = ''){
  $st = qs_approved($job);
  if (!$st) return ['ok' => false, 'error' => 'This quote has not been signed.'];
  [$q, $a] = $st;
  $have = qs_pdf_file($job);
  if ($have !== '') return ['ok' => true, 'file' => $have, 'made' => false];
  if (!defined('DATA_DIR') || !valid_slug($job['slug'] ?? '')) return ['ok' => false, 'error' => 'The job folder could not be found.'];
  $dir = DATA_DIR . '/' . $job['slug'] . '/files';
  if (!is_dir($dir)) @mkdir($dir, 0755, true);
  $ts = qs_signed_ts($a);
  $want = 'signed-quote-' . date('Y-m-d', $ts) . '.pdf';
  $fn = function_exists('stored_filename') ? stored_filename($dir, $want) : $want;
  if (is_file($dir . '/' . $fn)) $fn = 'signed-quote-' . date('Y-m-d', $ts) . '-' . bin2hex(random_bytes(2)) . '.pdf';
  $r = qs_pdf_write($job, $q, $a, $dir . '/' . $fn);
  if (empty($r['ok'])) return $r;

  $si = qs_folder_index($job);
  $item = ['file' => $fn, 'label' => 'Signed quote (' . date('M j, Y', $ts) . ')', 'rev' => '', 'date' => date('M j, Y'),
           'size' => (int)$r['bytes'], 'type' => function_exists('item_kind') ? item_kind('pdf') : 'pdf',
           'quote_signed' => true, 'sha256' => $r['sha256']];
  $job['sections'][$si]['items'][] = $item;
  $job['quote']['approval']['pdf'] = $fn;
  $job['quote']['approval']['pdf_sha256'] = $r['sha256'];
  $job['quote']['approval']['pdf_at'] = date('c');
  if (function_exists('log_activity')) log_activity($job, 'upload', 'Signed quote PDF filed in ' . QS_FOLDER, $who);
  return ['ok' => true, 'file' => $fn, 'made' => true, 'pages' => $r['pages'] ?? 0];
}

/* Called from quote_client_post() the moment a client signs (after the portal has saved the
   approval). Adds what the portal knows about the signing, then files the PDF. Never throws. */
function qs_on_approve(&$job){
  try {
    $st = qs_approved($job); if (!$st) return;
    $u = function_exists('current_user') ? current_user() : null;
    $ap =& $job['quote']['approval'];
    $ap['iso']   = $ap['iso']   ?? date('c');
    $ap['ip']    = $ap['ip']    ?? (preg_match('/^[0-9a-fA-F:.]+$/', (string)($_SERVER['REMOTE_ADDR'] ?? '')) ? $_SERVER['REMOTE_ADDR'] : '');
    $ap['ua']    = $ap['ua']    ?? mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200);
    if (is_array($u)) {
      $ap['uid']   = $ap['uid']   ?? (string)($u['id'] ?? '');
      $ap['email'] = $ap['email'] ?? (string)($u['email'] ?? '');
      $ap['uname'] = $ap['uname'] ?? (string)($u['name'] ?? '');
    }
    unset($ap);
    [$q, $a] = qs_approved($job);
    $job['quote']['approval']['doc'] = qs_doc_sha(qs_model($job, $q, $a));
    save_job($job);                               // the signing facts are kept even if the PDF fails
    $r = qs_make_pdf($job, 'Portal');
    if (!empty($r['ok'])) save_job($job);
    elseif (function_exists('error_log')) error_log('qs_on_approve: ' . ($r['error'] ?? 'pdf failed') . ' on ' . ($job['slug'] ?? ''));
  } catch (\Throwable $e) {
    if (function_exists('error_log')) error_log('qs_on_approve: ' . $e->getMessage());
  }
}

/* ------------------------------------------------------------------ the owner's quote screen
   Printed by quote.php in place of the old one-line summary. Returns true when it printed. */
function qs_owner_view($job, $csrf){
  $st = qs_approved($job); if (!$st) return false;
  [$q, $a] = $st;
  $m = qs_model($job, $q, $a);
  $e = 'qs_e'; $mo = 'qs_money';
  $slug = (string)$job['slug'];
  $pdf = qs_pdf_file($job);
  $seeCost = !function_exists('user_can') || user_can('see_cost');

  echo qs_css_screen();
  echo '<div class="qs-wrap">';
  echo '<div class="qs-top"><div class="qs-tl"><div class="qs-t1">&#10003; Signed by <b>' . $e($a['name'] ?? '') . '</b> on ' . $e($a['date'] ?? '') . ' at <b>' . $mo($m['total']) . '</b></div>'
    . '<div class="qs-t2">' . ($pdf !== '' ? 'The signed PDF is also filed in Documents &rsaquo; ' . QS_FOLDER . ', where the client can download it too.' : 'Download PDF makes the signed copy and files it in Documents &rsaquo; ' . QS_FOLDER . ' (the client can download it there too).') . '</div></div>';
  echo '<div class="qs-btns">';
  if ($pdf !== '') {
    echo '<a class="qs-btn" href="quote_signed.php?job=' . rawurlencode($slug) . '&amp;dl=1">Download PDF</a>';
    echo '<a class="qs-btn qs-btn2" href="quote_signed.php?job=' . rawurlencode($slug) . '&amp;view=1" target="_blank" rel="noopener">Open PDF</a>';
  } else {
    echo '<form method="post" action="quote_signed.php"><input type="hidden" name="act" value="make"><input type="hidden" name="csrf" value="' . $e($csrf) . '"><input type="hidden" name="job" value="' . $e($slug) . '"><button class="qs-btn" type="submit">Download PDF</button></form>';
  }
  echo '</div></div>';

  // what was signed for, at a glance
  echo '<div class="qs-card"><h2 class="qs-h">What ' . $e($m['client'] !== '' ? strtok($m['client'], ' ') : 'the client') . ' signed for</h2>';
  echo '<div class="qs-sum"><div><small>Total signed</small><b>' . $mo($m['total']) . '</b></div>'
    . '<div><small>Design + permitting</small><b>' . ($m['dp_inc'] ? 'Included' : $mo($m['dp_amount'])) . '</b></div>'
    . '<div><small>Options chosen</small><b>' . ($m['items'] ? count(array_filter($m['items'], fn($x) => $x['chosen'])) . ' of ' . count($m['items']) : 'None offered') . '</b></div></div>';

  echo '<div class="qs-lbl">Options on the quote</div>';
  if (!$m['items']) echo '<p class="qs-empty">Nothing on this quote was optional, so there was nothing to tick. Everything is in the one price.</p>';
  else {
    echo '<ul class="qs-list">';
    foreach ($m['items'] as $it) echo '<li><span class="qs-tag ' . ($it['chosen'] ? 'on">Chosen' : 'off">Not chosen') . '</span><span class="qs-nm">' . $e($it['label']) . ($it['svc'] ? ' <small>Additional service</small>' : '') . ($it['client_added'] ? ' <small>Added by the client</small>' : '') . '</span><span class="qs-v">' . ($it['price'] > 0 ? $mo($it['price']) : 'no charge') . '</span></li>';
    echo '</ul>';
  }

  echo '<div class="qs-lbl">Upgrades built into the price</div>';
  if (!$m['baseadds']) echo '<p class="qs-empty">None.</p>';
  else {
    echo '<ul class="qs-list">';
    foreach ($m['baseadds'] as $x) echo '<li><span class="qs-tag in">In the price</span><span class="qs-nm">' . $e($x['label'] ?? '') . '</span><span class="qs-v">' . $mo($x['price'] ?? 0) . '</span></li>';
    echo '</ul>';
  }

  echo '<div class="qs-lbl">Your scope lines inside the price' . ($seeCost ? ' (your cost, only you see this)' : '') . '</div>';
  if (!$m['base']) echo '<p class="qs-empty">No scope lines were saved with this quote.</p>';
  else {
    echo '<ul class="qs-list">';
    foreach ($m['base'] as $bl) {
      $k = !empty($bl['auto']) || ($bl['kind'] ?? '') === 'auto' ? 'at retail' : (($bl['kind'] ?? '') === 'labor' ? 'labor' : 'material');
      echo '<li><span class="qs-nm">' . $e($bl['label'] ?? '') . ' <small>' . $k . '</small></span>' . ($seeCost ? '<span class="qs-v">' . $mo($bl['cost'] ?? ($bl['price'] ?? 0)) . '</span>' : '') . '</li>';
    }
    echo '</ul>';
  }
  echo '<p class="qs-note">If something the client agreed to is not in these three lists, it is not in the signed price. Add it through the contract or a change order; do not unlock the signed quote.</p>';
  echo '</div>';

  // the document itself
  echo '<div class="qs-docwrap"><h2 class="qs-h">The document ' . $e($m['client'] !== '' ? strtok($m['client'], ' ') : 'the client') . ' signed</h2>';
  echo qs_doc_html($m);
  echo '<div class="qsd" style="margin-top:14px"><div class="qsd-sec" style="margin-top:0">Signature record</div>' . qs_record_html($job, $a, $m) . '</div>';
  echo '</div>';
  echo '</div>';
  return true;
}
