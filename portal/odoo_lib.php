<?php
// ============================================================================
// WALLABY JOB PORTAL - ODOO BRIDGE
// Reads "Ready to Quote" opportunities out of Odoo, and posts a note back onto
// the Odoo record when a portal job is created from one.
//
// Odoo owns the early pipeline. The portal owns everything from the quote on.
// "Ready to Quote" is the only thing that crosses. Nothing else.
//
// Turn the whole feature off by leaving ODOO_KEY blank in config.php.
// ============================================================================

if (!defined('ODOO_TIMEOUT'))      define('ODOO_TIMEOUT', 12);   // seconds per call
if (!defined('ODOO_STAGE_NAME'))   define('ODOO_STAGE_NAME', 'Ready to Quote');

// ---------------------------------------------------------------- on / off --

function odoo_conf($name, $default = '') {
    return defined($name) ? (string)constant($name) : $default;
}

/** The feature is on only when every piece is present. Blank key = off. */
function odoo_enabled() {
    foreach (['ODOO_URL', 'ODOO_DB', 'ODOO_USER', 'ODOO_KEY'] as $c) {
        if (odoo_conf($c) === '') return false;
    }
    return true;
}

function odoo_base() {
    return rtrim(odoo_conf('ODOO_URL'), '/');
}

/** The stage we hand over at. Overridable in config.php without touching code. */
function odoo_stage_name() {
    $s = trim(odoo_conf('ODOO_STAGE', ''));
    return $s !== '' ? $s : ODOO_STAGE_NAME;
}

// ------------------------------------------------------------------ JSON-RPC --

/**
 * One JSON-RPC call to /jsonrpc.
 * Returns the "result" value, or null on failure with $err set to something
 * a human can act on. Never throws, never echoes, never dies.
 */
function odoo_rpc($service, $method, array $args, &$err = null) {
    $err = null;

    if (!function_exists('curl_init')) {
        $err = 'This server cannot make outgoing requests (PHP curl is missing).';
        return null;
    }

    $payload = json_encode([
        'jsonrpc' => '2.0',
        'method'  => 'call',
        'params'  => ['service' => $service, 'method' => $method, 'args' => $args],
        'id'      => mt_rand(1, 0x7FFFFFFF),
    ]);

    $ch = curl_init(odoo_base() . '/jsonrpc');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => ODOO_TIMEOUT,
        CURLOPT_CONNECTTIMEOUT => 6,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 3,
    ]);
    $raw  = curl_exec($ch);
    $cerr = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($raw === false) {
        $err = 'Could not reach Odoo at ' . odoo_base() . ($cerr ? ' (' . $cerr . ')' : '');
        return null;
    }
    if ($code >= 400) {
        $err = 'Odoo answered with HTTP ' . $code . '.';
        return null;
    }

    $j = json_decode($raw, true);
    if (!is_array($j)) {
        $err = 'Odoo sent something that was not JSON. Check that ' . odoo_base() . ' is the Odoo address.';
        return null;
    }
    if (isset($j['error'])) {
        $err = odoo_error_text($j['error']);
        return null;
    }
    return $j['result'] ?? null;
}

/** Odoo buries the useful sentence a few levels down. Dig it out. */
function odoo_error_text($e) {
    if (!is_array($e)) return 'Odoo refused the request.';
    $d = $e['data'] ?? [];
    foreach ([$d['message'] ?? '', $e['message'] ?? '', $d['name'] ?? ''] as $m) {
        $m = trim((string)$m);
        if ($m !== '') return $m;
    }
    return 'Odoo refused the request.';
}

/** Log in once per request and remember the uid. */
function odoo_uid(&$err = null) {
    static $uid = null, $cachedErr = null;
    if ($uid !== null)       return $uid;
    if ($cachedErr !== null) { $err = $cachedErr; return 0; }

    $r = odoo_rpc('common', 'authenticate',
        [odoo_conf('ODOO_DB'), odoo_conf('ODOO_USER'), odoo_conf('ODOO_KEY'), new stdClass()], $err);

    if (!$r) {
        if (!$err) $err = 'Odoo would not accept the login. Check the database name, the user and the API key in config.php.';
        $cachedErr = $err;
        return 0;
    }
    $uid = (int)$r;
    return $uid;
}

/** A model call: execute_kw. */
function odoo_call($model, $method, array $args, array $kwargs = [], &$err = null) {
    $uid = odoo_uid($err);
    if (!$uid) return null;
    return odoo_rpc('object', 'execute_kw',
        [odoo_conf('ODOO_DB'), $uid, odoo_conf('ODOO_KEY'), $model, $method, $args, (object)$kwargs], $err);
}

/** Cheap "is it alive and is the key good" check. */
function odoo_ping(&$err = null) {
    return (bool)odoo_uid($err);
}

// -------------------------------------------------------------------- stages --

function odoo_stages(&$err = null) {
    $rows = odoo_call('crm.stage', 'search_read', [[]], ['fields' => ['id', 'name'], 'limit' => 200], $err);
    return is_array($rows) ? $rows : [];
}

/** Match the stage by name, loosely (trim + case). Returns 0 when not found. */
function odoo_stage_id(array $stages, $want) {
    $want = strtolower(trim($want));
    foreach ($stages as $s) {
        if (strtolower(trim((string)($s['name'] ?? ''))) === $want) return (int)$s['id'];
    }
    return 0;
}

// --------------------------------------------------------------------- leads --

/** Everything we would like to read. Not every Odoo has all of it. */
function odoo_lead_fields() {
    return ['id', 'name', 'partner_name', 'contact_name', 'email_from', 'phone', 'mobile',
            'street', 'street2', 'city', 'state_id', 'zip', 'expected_revenue',
            'date_last_stage_update', 'create_date', 'user_id', 'stage_id'];
}

/**
 * The wish list above, narrowed to what THIS Odoo actually has.
 *
 * Asking for one field that does not exist fails the ENTIRE read, so this is
 * checked rather than assumed. Odoo 19 dropped `crm.lead.mobile` - it folded
 * into `phone` - and that one field was enough to make a pipeline with an
 * opportunity sitting in it report nothing at all. Asked once per request.
 */
function odoo_lead_fields_available(&$err = null) {
    static $cache = null;
    if ($cache !== null) return $cache;

    $want = odoo_lead_fields();
    $have = odoo_call('crm.lead', 'fields_get', [[], ['type']], [], $err);

    if (!is_array($have) || !$have) {
        // Could not ask. Fall back to the fields every supported Odoo has.
        $cache = array_values(array_diff($want, ['mobile']));
        return $cache;
    }
    $cache = array_values(array_filter($want, function ($f) use ($have) {
        return $f === 'id' || isset($have[$f]);
    }));
    return $cache;
}

/** Which of the wish list this Odoo does not have. Shown in the self test. */
function odoo_lead_fields_dropped() {
    return array_values(array_diff(odoo_lead_fields(), odoo_lead_fields_available()));
}

/**
 * Every opportunity sitting at the handover stage.
 * Returns a list. On trouble the list is empty and $err OR $note explains why -
 * $note is the "your stages are called something else" case, which is not an
 * error but must never look like "no leads".
 */
function odoo_ready_leads(&$err = null, &$note = null) {
    $err = $note = null;
    if (!odoo_enabled()) return [];

    $stages = odoo_stages($err);
    if ($err) return [];
    if (!$stages) { $note = 'Odoo returned no pipeline stages at all.'; return []; }

    $want = odoo_stage_name();
    $id   = odoo_stage_id($stages, $want);
    if (!$id) {
        $names = array_filter(array_map(function ($s) { return trim((string)($s['name'] ?? '')); }, $stages));
        $note  = 'No Odoo stage is called "' . $want . '". The stages that do exist are: '
               . implode(', ', $names) . '. Rename one in Odoo, or set ODOO_STAGE in config.php to the one you use.';
        return [];
    }

    $rows = odoo_call('crm.lead', 'search_read',
        [[['stage_id', '=', $id], ['type', '=', 'opportunity'], ['active', '=', true]]],
        ['fields' => odoo_lead_fields_available(), 'limit' => 100, 'order' => 'date_last_stage_update asc'], $err);

    if (!is_array($rows)) return [];
    return array_map('odoo_lead_tidy', $rows);
}

/** Flatten Odoo's many-2-one pairs and assemble the things we actually show. */
function odoo_lead_tidy(array $r) {
    // Odoo sends `false` for every empty field, not null and not ''. `??` will
    // not catch that, so every read goes through here.
    $s   = function ($v) { return ($v === false || $v === null) ? '' : trim((string)$v); };
    $m2o = function ($v) { return (is_array($v) && isset($v[1])) ? (string)$v[1] : ''; };

    $state = $m2o($r['state_id'] ?? null);
    $addr  = array_filter([
        $s($r['street']  ?? ''),
        $s($r['street2'] ?? ''),
        $s($r['city']    ?? ''),
        trim($state . ' ' . $s($r['zip'] ?? '')),
    ], function ($p) { return $p !== ''; });

    $client = $s($r['contact_name'] ?? '');
    if ($client === '') $client = $s($r['partner_name'] ?? '');

    $phone = $s($r['phone'] ?? '');
    if ($phone === '') $phone = $s($r['mobile'] ?? '');

    // A lead that has never moved has no stage-update date. Fall back to when it
    // was created, so "sitting for N days" is never blank.
    $since = $s($r['date_last_stage_update'] ?? '');
    if ($since === '') $since = $s($r['create_date'] ?? '');

    return [
        'id'      => (int)($r['id'] ?? 0),
        'title'   => $s($r['name'] ?? '') ?: 'Untitled opportunity',
        'client'  => $client,
        'email'   => $s($r['email_from'] ?? ''),
        'phone'   => $phone,
        'address' => implode(', ', $addr),
        'value'   => (float)($r['expected_revenue'] ?? 0),
        'owner'   => $m2o($r['user_id'] ?? null),
        'stage'   => $m2o($r['stage_id'] ?? null),
        'since'   => $since,
    ];
}

function odoo_lead_one($id, &$err = null) {
    $id   = (int)$id;
    if ($id <= 0) { $err = 'No opportunity was chosen.'; return null; }
    $rows = odoo_call('crm.lead', 'read', [[$id]], ['fields' => odoo_lead_fields_available()], $err);
    if (!is_array($rows) || !$rows) {
        if (!$err) $err = 'That opportunity no longer exists in Odoo.';
        return null;
    }
    return odoo_lead_tidy($rows[0]);
}

/** Whole days a lead has been sitting at the stage. Null when Odoo gave no date. */
function odoo_days_at_stage($since) {
    $since = trim((string)$since);
    if ($since === '') return null;
    $t = strtotime($since . ' UTC');
    if (!$t) return null;
    return max(0, (int)floor((time() - $t) / 86400));
}

function odoo_lead_url($id) {
    return odoo_base() . '/odoo/crm/' . (int)$id;
}

// --------------------------------------------------------------- write back --

/**
 * Post an internal note on the opportunity carrying the portal link.
 * A courtesy. It must never be allowed to undo a job that was created.
 */
function odoo_post_note($leadId, $html, &$err = null) {
    $leadId = (int)$leadId;
    if ($leadId <= 0) { $err = 'No opportunity id.'; return false; }

    $r = odoo_call('crm.lead', 'message_post', [[$leadId]], [
        'body'          => $html,
        'message_type'  => 'comment',
        'subtype_xmlid' => 'mail.mt_note',
    ], $err);

    return ($err === null);
}

function odoo_note_html($job) {
    $name = htmlspecialchars((string)($job['name'] ?? ''), ENT_QUOTES, 'UTF-8');
    // PORTAL_BASE_URL already ends at .../portal - do not add it again.
    $url  = rtrim(odoo_conf('PORTAL_BASE_URL'), '/') . '/quote.php?job=' . rawurlencode((string)($job['slug'] ?? ''));
    $when = date('j M Y');
    return '<p><b>Moved into the Wallaby job portal</b> on ' . $when . '.</p>'
         . '<p>Quoting, documents, the client page and the signature all live there from here on.</p>'
         . '<p><a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">' . $name . ' - open the quote</a></p>';
}
