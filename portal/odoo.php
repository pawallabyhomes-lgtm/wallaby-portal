<?php
// ============================================================================
// WALLABY JOB PORTAL - "Ready to Quote" from Odoo
//
// One screen, one button. Odoo owns the pipeline up to Ready to Quote; this
// brings that one opportunity across and lands you on its Quote screen.
//
// Hides itself entirely when ODOO_KEY is blank in config.php.
//
// Built 2026-08-03. Hardened 2026-08-05 for the MDD host:
//   - a preflight contract check, so a mismatch with lib.php shows a plain
//     message instead of a white page
//   - ?selftest=1, a read-only page that proves the connection without
//     creating anything
//   - the job is written to disk BEFORE the activity line is logged, and the
//     activity line can never take the job down with it
// ============================================================================

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/odoo_lib.php';

// -------------------------------------------------------------- preflight --
// Everything this screen borrows from lib.php, and how many arguments we pass.
// If the portal has moved on and something no longer matches, say so in plain
// English rather than dying with a blank page.
function odoo_contract() {
    return [
        'portal_session'   => 0,
        'require_admin'    => 0,
        'csrf_check'       => 0,
        'csrf_token'       => 0,
        'jobs_index'       => 0,
        'load_job'         => 1,
        'save_job'         => 1,
        'save_jobs_index'  => 1,
        'slugify'          => 1,
        'valid_slug'       => 1,
        'esc'              => 1,
        'log_activity'     => 4,
        'ensure_job_links' => 1,
    ];
}

function odoo_contract_problems() {
    $bad = [];
    foreach (odoo_contract() as $fn => $arity) {
        if (!function_exists($fn)) { $bad[] = $fn . '() is missing from lib.php'; continue; }
        try {
            $r = new ReflectionFunction($fn);
            if ($r->getNumberOfRequiredParameters() > $arity) {
                $bad[] = $fn . '() now needs ' . $r->getNumberOfRequiredParameters()
                       . ' arguments, this screen passes ' . $arity;
            }
        } catch (Throwable $e) { /* cannot inspect it, let it be */ }
    }
    foreach (['PORTAL_BRANDS', 'PORTAL_BASE_URL'] as $c) {
        if (!defined($c)) $bad[] = $c . ' is missing from config.php';
    }
    return $bad;
}

$problems = odoo_contract_problems();
if ($problems) {
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><title>Pull from Odoo - not wired up</title>'
       . '<body style="font:15px/1.6 -apple-system,BlinkMacSystemFont,sans-serif;max-width:640px;margin:60px auto;padding:0 18px;color:#1d2b24">'
       . '<h1 style="font-size:22px">This screen is not wired up to the portal correctly</h1>'
       . '<p>Nothing has been changed and the rest of the portal is unaffected. '
       . 'The Pull from Odoo screen expects these things from the portal and did not find them:</p><ul>';
    foreach ($problems as $p) echo '<li>' . htmlspecialchars($p, ENT_QUOTES, 'UTF-8') . '</li>';
    echo '</ul><p>Send this list back and it gets fixed in one edit.</p></body>';
    exit;
}

/**
 * A readable name for a brand.
 *
 * PORTAL_BRANDS is NOT always a plain key => label list. On the live portal each
 * value is itself an array of brand settings, which rendered the whole dropdown
 * as the word "Array" and left no way to tell Pools from Homes. So handle both
 * shapes, and fall back to the key rather than ever printing nothing.
 */
function odoo_brand_label($key, $val) {
    if (is_string($val) && trim($val) !== '') return trim($val);
    if (is_array($val)) {
        foreach (['label', 'name', 'title', 'brand', 'display'] as $k) {
            if (isset($val[$k]) && is_string($val[$k]) && trim($val[$k]) !== '') return trim($val[$k]);
        }
        // No obvious name key. Use the first plain string in there, if any.
        foreach ($val as $v) {
            if (is_string($v) && trim($v) !== '' && strlen($v) < 60) return trim($v);
        }
    }
    return ucwords(str_replace(['-', '_'], ' ', (string)$key));
}

/** Does this function take its first argument by reference? */
function odoo_takes_ref($fn) {
    try {
        $r = new ReflectionFunction($fn);
        $p = $r->getParameters();
        return isset($p[0]) && $p[0]->isPassedByReference();
    } catch (Throwable $e) { return false; }
}

portal_session();
require_admin();

$self  = 'odoo.php';
$flash = '';
$warn  = '';

// ---------------------------------------------------------------- switched off --
if (!odoo_enabled()) {
    odoo_page_top('Pull from Odoo');
    echo '<div class="card"><h2>Odoo is not connected yet</h2>'
       . '<p>This screen turns itself on as soon as an Odoo API key is in <code>config.php</code>. '
       . 'Until then there is nothing here to go wrong.</p>'
       . '<p class="muted">The four lines it needs are <code>ODOO_URL</code>, <code>ODOO_DB</code>, '
       . '<code>ODOO_USER</code> and <code>ODOO_KEY</code>. Any one of them left blank keeps this '
       . 'screen switched off.</p></div>';
    odoo_page_end();
    exit;
}

// ------------------------------------------------------------------ self test --
// Read-only. Proves the wiring without creating a job or writing to Odoo.
if (($_GET['selftest'] ?? '') === '1') {
    $pingErr = null;
    $alive   = odoo_ping($pingErr);
    $stages  = $alive ? odoo_stages($e2) : [];
    $names   = array_filter(array_map(function ($s) { return trim((string)($s['name'] ?? '')); }, $stages));
    $want    = odoo_stage_name();
    $matched = odoo_stage_id($stages, $want);
    $fe = $fn2 = null;
    $leads   = $alive ? odoo_ready_leads($fe, $fn2) : [];
    $jobs    = jobs_index();

    odoo_page_top('Pull from Odoo - self test');
    echo '<h1>Self test</h1><p class="muted">Read only. Nothing was created here or in Odoo.</p>';
    $row = function ($label, $ok, $detail) {
        echo '<tr><td>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</td>'
           . '<td><b style="color:' . ($ok ? '#2c6e49' : '#a33') . '">' . ($ok ? 'PASS' : 'CHECK') . '</b></td>'
           . '<td>' . $detail . '</td></tr>';
    };
    echo '<table class="odoo"><thead><tr><th>What</th><th>Result</th><th>Detail</th></tr></thead><tbody>';
    $row('Portal contract', true, count(odoo_contract()) . ' portal functions all present and the right shape');
    $row('Activity lines', odoo_takes_ref('log_activity'), odoo_takes_ref('log_activity')
        ? 'log_activity() updates the job in place, so the "Brought across from Odoo" line will appear'
        : 'log_activity() does not update the job in place - the job still gets created, the activity line may not show');
    $row('Odoo settings', true, 'URL ' . esc(odoo_base()) . ' &middot; database ' . esc(odoo_conf('ODOO_DB'))
        . ' &middot; user ' . esc(odoo_conf('ODOO_USER')) . ' &middot; key ' . strlen(odoo_conf('ODOO_KEY')) . ' characters (not shown)');
    $row('Odoo login', (bool)$alive, $alive ? 'The API key was accepted' : esc((string)$pingErr));
    $row('Pipeline stages', (bool)$names, $names ? count($names) . ' stages read back' : 'none read');
    $row('Handover stage', (bool)$matched, $matched
        ? 'Found a stage called "' . esc($want) . '"'
        : 'No stage called "' . esc($want) . '". Stages that exist: ' . esc(implode(', ', $names)));
    // This row must NEVER report a pass off the back of an empty list. An empty
    // list and a failed read look identical from the outside, and reading "0
    // waiting" when the real answer is "the read blew up" is exactly the trap
    // this whole screen was built to avoid.
    $dropped = odoo_lead_fields_dropped();
    $row('Lead fields', true, count(odoo_lead_fields_available()) . ' of ' . count(odoo_lead_fields())
        . ' readable' . ($dropped ? ' &middot; this Odoo does not have: ' . esc(implode(', ', $dropped)) : ''));
    $row('Opportunities waiting', !$fe, $fe
        ? 'Could not read them: ' . esc($fe)
        : ($fn2 ? esc($fn2) : count($leads) . ' sitting at ' . esc($want)));
    $row('Portal jobs', true, count($jobs) . ' jobs in the portal right now');
    $row('Write back link', true, 'Notes posted to Odoo will point at ' . esc(rtrim(odoo_conf('PORTAL_BASE_URL'), '/') . '/quote.php?job=...'));
    echo '</tbody></table><p style="margin-top:18px"><a href="odoo.php">Go to Pull from Odoo</a></p>';
    odoo_page_end();
    exit;
}

// ------------------------------------------------------------------- the action --
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['act'] ?? '') === 'odoo_create_job') {
    csrf_check();

    $leadId = (int)($_POST['lead_id'] ?? 0);
    $brand  = (string)($_POST['brand'] ?? 'pools');

    $existing = odoo_job_for_lead($leadId);
    if ($existing) {
        // Second click on the same opportunity. Refuse, say why, and send him to
        // the job that already exists rather than making a twin of it.
        header('Location: ' . $self . '?dupe=' . rawurlencode($existing));
        exit;
    }

    $err  = null;
    $lead = odoo_lead_one($leadId, $err);
    if (!$lead) {
        header('Location: ' . $self . '?err=' . rawurlencode($err ?: 'That opportunity could not be read.'));
        exit;
    }

    $job = odoo_create_job_from_lead($lead, $brand, $err);
    if (!$job) {
        header('Location: ' . $self . '?err=' . rawurlencode($err ?: 'The job could not be created.'));
        exit;
    }

    // Courtesy only. A failure here must never undo the job above.
    $noteErr = null;
    $noted   = odoo_post_note($lead['id'], odoo_note_html($job), $noteErr);

    header('Location: quote.php?job=' . rawurlencode($job['slug'])
         . ($noted ? '' : '&odoonote=' . rawurlencode($noteErr ?: 'failed')));
    exit;
}

// -------------------------------------------------------------- create the job --

/** Which portal job, if any, already came from this Odoo opportunity. */
function odoo_job_for_lead($leadId) {
    $leadId = (int)$leadId;
    if ($leadId <= 0) return '';
    foreach (jobs_index() as $slug) {
        $j = load_job($slug);
        if ($j && (int)($j['odoo']['lead_id'] ?? 0) === $leadId) return (string)$slug;
    }
    return '';
}

/** Every Odoo lead id already sitting on a portal job, so the list can badge them. */
function odoo_imported_map() {
    $map = [];
    foreach (jobs_index() as $slug) {
        $j  = load_job($slug);
        $id = (int)($j['odoo']['lead_id'] ?? 0);
        if ($id) $map[$id] = ['slug' => (string)$slug, 'name' => (string)($j['name'] ?? $slug)];
    }
    return $map;
}

function odoo_unique_slug($base) {
    $base = slugify($base);
    if ($base === '' || !valid_slug($base)) $base = 'job';
    $taken = array_flip(array_map('strval', jobs_index()));
    if (!isset($taken[$base])) return $base;
    for ($n = 2; $n < 200; $n++) {
        $try = $base . '-' . $n;
        if (!isset($taken[$try])) return $try;
    }
    return $base . '-' . substr(bin2hex(random_bytes(3)), 0, 4);
}

/**
 * Build the portal job. Blanks stay blank on purpose - a lead with no email or
 * no address still becomes a job, because chasing the detail is the point of
 * having the job.
 *
 * Order matters here. The index and the job file are written FIRST, so the job
 * exists on disk before anything optional runs. The activity line and the link
 * files are courtesies and are each allowed to fail without taking the job down.
 */
function odoo_create_job_from_lead(array $lead, $brand, &$err = null) {
    $err = null;

    $brands = defined('PORTAL_BRANDS') ? (array)PORTAL_BRANDS : ['pools' => 'Wallaby Pools'];
    if (!isset($brands[$brand])) $brand = array_key_first($brands);

    // Name it after the address when there is one - that is what the yard sign
    // and the QR code carry - and fall back to the client, then the Odoo title.
    $nameFrom = $lead['address'] !== '' ? $lead['address']
              : ($lead['client'] !== '' ? $lead['client'] : $lead['title']);

    $slug = odoo_unique_slug($nameFrom);

    $job = [
        'name'           => $nameFrom,
        'slug'           => $slug,
        'brand'          => $brand,
        'created'        => time(),
        'updated'        => time(),
        'stage'          => 'quote',           // lands straight in the quoting list
        'client'         => $lead['client'],
        'client_email'   => $lead['email'],
        'client_phone'   => $lead['phone'],
        'client_address' => $lead['address'],
        'clientkey'      => bin2hex(random_bytes(6)),
        'teamkey'        => bin2hex(random_bytes(6)),
        'permitkey'      => bin2hex(random_bytes(6)),
        'sections'       => [],
        'schedule'       => [],
        'team'           => [],
        'activity'       => [],
        'odoo'           => [
            'lead_id' => (int)$lead['id'],
            'title'   => $lead['title'],
            'value'   => (float)$lead['value'],
            'pulled'  => time(),
        ],
    ];

    // 1. The things that must happen.
    $index = jobs_index();
    if (!in_array($slug, $index, true)) {
        $index[] = $slug;
        save_jobs_index($index);
    }
    if (function_exists('cph_new_job')) $job = cph_new_job($job);   // CP2a: a Pools or Homes job copies its brand's client-home defaults now
    save_job($job);

    // 2. The courtesies. Neither is allowed to undo step 1.
    try {
        $before = count($job['activity']);
        log_activity($job, 'crm', 'Brought across from Odoo: ' . $lead['title'], 'Odoo');
        if (count($job['activity']) > $before) save_job($job);
    } catch (Throwable $e) { /* the job stands */ }

    try { ensure_job_links($job); } catch (Throwable $e) { /* the job stands */ }

    return $job;
}

// ------------------------------------------------------------------- the screen --

$err = (string)($_GET['err'] ?? '');
if ($err !== '') $warn = $err;

$dupe = (string)($_GET['dupe'] ?? '');
if ($dupe !== '') {
    $d     = load_job($dupe);
    if ($d && function_exists('user_can_open_job') && !user_can_open_job($d)) { $d = null; $dupe = ''; $flash = 'That opportunity is already in the portal, on a job you cannot open (it may be archived). Nothing new was created.'; }   // ARC1
    else $flash = 'That opportunity is already in the portal as "'
           . esc($d['name'] ?? $dupe) . '". Nothing new was created. '
           . '<a href="quote.php?job=' . esc(rawurlencode($dupe)) . '">Open its quote</a>.';
}

$fetchErr = $stageNote = null;
$leads    = odoo_ready_leads($fetchErr, $stageNote);
$imported = odoo_imported_map();

odoo_page_top('Pull from Odoo');
?>
<h1>Pull from Odoo</h1>
<p class="muted">Opportunities sitting at <b><?= esc(odoo_stage_name()) ?></b> in Odoo.
Bringing one across creates the job here and takes you to its quote. Odoo keeps the record;
the portal takes it from the quote onward.</p>

<?php if ($flash): ?><div class="note ok"><?= $flash ?></div><?php endif; ?>
<?php if ($warn):  ?><div class="note bad"><?= esc($warn) ?></div><?php endif; ?>

<?php if ($fetchErr): ?>
  <div class="note bad">
    <b>Could not read Odoo just now.</b><br><?= esc($fetchErr) ?>
    <div class="muted" style="margin-top:6px">The rest of the portal is unaffected. Try again in a minute.</div>
  </div>

<?php elseif ($stageNote): ?>
  <div class="note warn"><b>Nothing to show, and here is why.</b><br><?= esc($stageNote) ?></div>

<?php elseif (!$leads): ?>
  <div class="card"><p>Nothing is sitting at <b><?= esc(odoo_stage_name()) ?></b> right now.</p>
  <p class="muted">Move an opportunity to that stage in Odoo and it appears here.</p></div>

<?php else: ?>
  <table class="odoo">
    <thead><tr>
      <th>Opportunity</th><th>Contact</th><th>Where</th><th class="r">Value</th><th class="r">Waiting</th><th></th>
    </tr></thead>
    <tbody>
    <?php foreach ($leads as $L):
        $done = $imported[$L['id']] ?? null;
        $days = odoo_days_at_stage($L['since']); ?>
      <tr class="<?= $done ? 'done' : '' ?>">
        <td>
          <b><?= esc($L['title']) ?></b>
          <div class="muted sm"><a href="<?= esc(odoo_lead_url($L['id'])) ?>" target="_blank" rel="noopener">Open in Odoo</a></div>
        </td>
        <td>
          <?= $L['client'] !== '' ? esc($L['client']) : '<span class="muted">no name</span>' ?>
          <div class="sm muted">
            <?= $L['email'] !== '' ? esc($L['email']) : '<i>no email</i>' ?><br>
            <?= $L['phone'] !== '' ? esc($L['phone']) : '<i>no phone</i>' ?>
          </div>
        </td>
        <td><?= $L['address'] !== '' ? esc($L['address']) : '<span class="muted"><i>no address</i></span>' ?></td>
        <td class="r"><?= $L['value'] > 0 ? '$' . number_format($L['value']) : '<span class="muted">-</span>' ?></td>
        <td class="r"><?= $days === null ? '<span class="muted">-</span>'
                          : ($days === 0 ? 'today' : esc($days) . ' day' . ($days === 1 ? '' : 's')) ?></td>
        <td class="r">
          <?php if ($done): ?>
            <span class="badge">Already here</span>
            <div class="sm"><a href="quote.php?job=<?= esc(rawurlencode($done['slug'])) ?>">Open its quote</a></div>
          <?php else: ?>
            <form method="post" class="inline">
              <input type="hidden" name="csrf" value="<?= esc(csrf_token()) ?>">
              <input type="hidden" name="act" value="odoo_create_job">
              <input type="hidden" name="lead_id" value="<?= (int)$L['id'] ?>">
              <select name="brand" aria-label="Brand">
                <?php foreach ((array)PORTAL_BRANDS as $k => $v): ?>
                  <option value="<?= esc($k) ?>"><?= esc(odoo_brand_label($k, $v)) ?></option>
                <?php endforeach; ?>
              </select>
              <button class="btn">Create job</button>
            </form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>

<p class="muted sm" style="margin-top:22px"><a href="odoo.php?selftest=1">Check the Odoo connection</a></p>

<?php
odoo_page_end();

// ------------------------------------------------------------------- page chrome --

function odoo_page_top($title) { ?>
<!doctype html><html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= esc($title) ?> - WallabyPortal</title>
<style>
 :root{--ink:#1d2b24;--mut:#6b7b73;--line:#e2e8e4;--gold:#b8892b;--bg:#f7f9f8}
 *{box-sizing:border-box}
 body{margin:0;font:15px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;color:var(--ink);background:var(--bg)}
 .wrap{max-width:1100px;margin:0 auto;padding:22px 18px 60px}
 h1{font-size:24px;margin:0 0 6px}
 .muted{color:var(--mut)} .sm{font-size:13px}
 .card{background:#fff;border:1px solid var(--line);border-radius:10px;padding:18px;margin:16px 0}
 .note{border-radius:10px;padding:12px 14px;margin:16px 0;border:1px solid var(--line);background:#fff}
 .note.ok{border-color:#bcd8c6;background:#f2f9f4}
 .note.bad{border-color:#e3bcbc;background:#fdf4f4}
 .note.warn{border-color:#e6d3a6;background:#fdf9ef}
 table.odoo{width:100%;border-collapse:collapse;background:#fff;border:1px solid var(--line);border-radius:10px;overflow:hidden}
 table.odoo th,table.odoo td{padding:11px 12px;border-bottom:1px solid var(--line);vertical-align:top;text-align:left}
 table.odoo th{background:#f1f5f3;font-size:12px;letter-spacing:.04em;text-transform:uppercase;color:var(--mut)}
 table.odoo td.r,table.odoo th.r{text-align:right}
 tr.done{background:#fafbfa;color:var(--mut)}
 .badge{display:inline-block;background:#eef2f0;border:1px solid var(--line);color:var(--mut);border-radius:20px;padding:2px 10px;font-size:12px}
 .btn{background:var(--gold);color:#fff;border:0;border-radius:8px;padding:8px 14px;font-size:14px;cursor:pointer}
 .btn:hover{filter:brightness(1.07)}
 form.inline{display:flex;gap:6px;justify-content:flex-end;align-items:center;flex-wrap:wrap}
 select{padding:7px;border:1px solid var(--line);border-radius:8px;background:#fff}
 code{background:#eef2f0;padding:1px 5px;border-radius:4px;font-size:13px}
 @media(max-width:760px){table.odoo,table.odoo tbody,table.odoo tr,table.odoo td{display:block;width:100%}
   table.odoo thead{display:none} table.odoo tr{border-bottom:8px solid var(--bg)}
   table.odoo td{border-bottom:1px solid var(--line);text-align:left!important}
   form.inline{justify-content:flex-start}}
</style></head><body>
<?php portal_nav('odoo'); ?>
<div class="wrap">
<?php }

function odoo_page_end() { echo "</div></body></html>"; }
