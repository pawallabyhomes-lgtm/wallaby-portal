<?php
// analytics_lib.php (pack A1, 2026-10-06; A2 the same day) - website analytics in the portal.
// A2: the website forms no longer send the person's e-mail to Matomo. Their form hit now joins their own visit,
// so "who came through" is matched to the portal lead by Matomo visitor id (older forms still by e-mail), the
// lead page shows the pages they looked at, and "real visitors" only takes out the old one-hit form visits.
//
// What it is for (Winston, 6 Oct): every number here should help us IMPROVE THE WEBSITES (which pages people
// arrive on, where they were sent from, which pages work and which lose people) and TELL US WHICH CLIENTS CAME
// THROUGH (who sent a form, on which site, how they found us, and the portal or Odoo record they belong to).
//
// Data comes from Matomo (stats.wallabyhomes.com) with ONE bulk API request per refresh, cached in
// data/analytics/ (data/ is denied by .htaccess), and refreshed when older than an hour or on Refresh.
// The Matomo token lives in wallaby-secure/matomo-token.php (outside every docroot, 0600), the same file the
// AI bot feed reads. It is written only by the owner's settings box and never printed back.
//
// Who can see it: the owner always; any other office login only when the owner switches it on, for the sites
// the owner picks (data/analytics/access.json). Checked on the server on every request, never just hidden.
//
// Every function is prefixed an_ and the block is guarded so a second include is harmless. Nothing runs at
// include time except constants, so lib.php can include this file on every screen for the menu entry.

require_once __DIR__ . '/lib.php';

if (!function_exists('an_can_see')) {

if (!defined('AN_VERSION'))     define('AN_VERSION', 'A2');
if (!defined('AN_MATOMO_URL'))  define('AN_MATOMO_URL', 'https://stats.wallabyhomes.com/index.php');
if (!defined('AN_SECURE_DIR'))  define('AN_SECURE_DIR', dirname(__DIR__, 2) . '/wallaby-secure');
if (!defined('AN_CACHE_MINUTES')) define('AN_CACHE_MINUTES', 60);
if (!defined('AN_TZ'))          define('AN_TZ', 'America/Chicago');

// The five sites, in the order Winston thinks of them.
if (!defined('AN_SITES')) define('AN_SITES', [
  1 => ['name' => 'Wallaby Pools',            'short' => 'Pools',          'domain' => 'wallabypools.com',            'what' => 'precast concrete plunge pools'],
  2 => ['name' => 'Wallaby Homes',            'short' => 'Homes',          'domain' => 'wallabyhomes.com',            'what' => 'home building, remodeling, roofing and outdoor living'],
  3 => ['name' => 'Nashville Backyard Homes', 'short' => 'Backyard Homes', 'domain' => 'nashvillebackyardhomes.com',  'what' => 'detached backyard homes (DADUs)'],
  4 => ['name' => 'Deck Builder Nashville',   'short' => 'Deck Builder',   'domain' => 'deckbuildernashvilletn.com',  'what' => 'decks'],
  5 => ['name' => 'Wallaby Land Works',       'short' => 'Land Works',     'domain' => 'wallabylandworks.com',        'what' => 'forestry mulching and land clearing'],
]);

// "Local" = Nashville metro (Winston, 6 Oct): Davidson plus Williamson, Sumner, Wilson, Rutherford, Cheatham,
// Robertson, Dickson and Maury. Matomo reports cities, so this is the city list for those counties.
if (!defined('AN_METRO_CITIES')) define('AN_METRO_CITIES', ['nashville','antioch','hermitage','madison','old hickory','goodlettsville','bellevue','joelton',
  'whites creek','brentwood','franklin','nolensville','thompson\'s station','thompsons station','spring hill','fairview',
  'college grove','arrington','hendersonville','gallatin','white house','portland','westmoreland','millersville',
  'mount juliet','mt. juliet','mt juliet','lebanon','watertown','murfreesboro','smyrna','la vergne','lavergne',
  'christiana','eagleville','rockvale','lascassas','ashland city','kingston springs','pegram','pleasant view',
  'springfield','greenbrier','cedar hill','coopertown','dickson','white bluff','burns','charlotte','columbia',
  'mount pleasant','culleoka','santa fe','lewisburg']);

// Cities that only show up because of cloud servers (bots and scrapers), not people.
if (!defined('AN_BOT_CITIES')) define('AN_BOT_CITIES', ['ashburn','santa clara','boardman','council bluffs','the dalles','north charleston','moses lake',
  'quincy','nanjing','falkenstein','helsinki','san jose','clifton','des moines','columbus','dublin','frankfurt am main',
  'singapore','hillsboro','prineville','forest city','lenoir']);

if (!defined('AN_SOURCES')) define('AN_SOURCES', [   // Matomo referrer type label => [our words, segment value]
  'Direct Entry'    => ['Typed in or bookmarked', 'direct'],
  'Search Engines'  => ['Google and other search', 'search'],
  'AI Assistants'   => ['ChatGPT and other AI', 'ai'],
  'Websites'        => ['Other websites', 'website'],
  'Social Networks' => ['Facebook and social', 'social'],
  'Campaigns'       => ['Ads and email links', 'campaign'],
]);

function an_dir(){ return (defined('DATA_DIR') ? DATA_DIR : (__DIR__ . '/data')) . '/analytics'; }
function an_token_file(){ return AN_SECURE_DIR . '/matomo-token.php'; }

// ---------------------------------------------------------------- who may see it

function an_is_owner($u = null){
  $u = $u ?? (function_exists('current_user') ? current_user() : null);
  if (!$u) return false;
  return ($u['role'] ?? '') === 'owner' || !empty($u['passcode']);
}

function an_access(){
  $f = an_dir() . '/access.json';
  if (!is_file($f)) return ['users' => []];
  $j = json_decode((string)file_get_contents($f), true);
  return (is_array($j) && is_array($j['users'] ?? null)) ? $j : ['users' => []];
}

function an_save_access($a){ return portal_write_json(an_dir() . '/access.json', $a); }

// The site ids this login may see (empty array = none).
function an_sites_for($u = null){
  $u = $u ?? (function_exists('current_user') ? current_user() : null);
  if (!$u) return [];
  if (an_is_owner($u)) return array_keys(AN_SITES);
  if (!in_array($u['role'] ?? '', defined('PORTAL_ADMIN_ROLES') ? PORTAL_ADMIN_ROLES : ['owner','staff','sales'], true)) return [];
  $row = an_access()['users'][(string)($u['id'] ?? '')] ?? null;
  if (!$row || empty($row['on'])) return [];
  $sites = array_values(array_intersect(array_map('intval', (array)($row['sites'] ?? [])), array_keys(AN_SITES)));
  return $sites;
}

function an_can_see($u = null){ return (bool)an_sites_for($u); }

// ---------------------------------------------------------------- the Matomo token

function an_token(){
  $f = an_token_file();
  if (!is_file($f)) return '';
  // read as text, never executed
  return preg_match('/[\'"]([a-zA-Z0-9]{20,})[\'"]/', (string)@file_get_contents($f), $m) ? $m[1] : '';
}

// Checks a token against Matomo before saving it. Returns [ok, message].
function an_token_save($tok){
  $tok = trim((string)$tok);
  if (!preg_match('/^[a-zA-Z0-9]{20,64}$/', $tok)) return [false, 'That does not look like a Matomo token. It is a long run of letters and numbers.'];
  $res = an_api_bulk([['method' => 'API.getMatomoVersion'], ['method' => 'SitesManager.getSitesIdWithAtLeastViewAccess']], $tok, $err);
  if (!$res || !isset($res[0]['value'])) return [false, 'Matomo did not accept that token' . ($err ? " ($err)" : '') . '. Nothing was saved.'];
  $ids = array_map('intval', (array)($res[1] ?? []));
  $missing = array_diff(array_keys(AN_SITES), $ids);
  if (!is_dir(AN_SECURE_DIR)) @mkdir(AN_SECURE_DIR, 0700, true);
  $body = "<?php\n// Matomo token for the portal analytics and the AI bot feed. Written by analytics.php " . date('Y-m-d H:i') . ".\n// Never put this file inside public_html.\nreturn '" . $tok . "';\n";
  $f = an_token_file(); $tmp = $f . '.' . bin2hex(random_bytes(3)) . '.tmp';
  if (@file_put_contents($tmp, $body, LOCK_EX) === false){ @unlink($tmp); return [false, 'Could not write the token file. Nothing was saved.']; }
  @chmod($tmp, 0600);
  if (!@rename($tmp, $f)){ @unlink($tmp); return [false, 'Could not save the token file.']; }
  @unlink(an_dir() . '/cache-7.json'); @unlink(an_dir() . '/cache-30.json'); @unlink(an_dir() . '/cache-90.json');
  return [true, 'Matomo is connected (version ' . $res[0]['value'] . ').' . ($missing ? ' Note: this token cannot see site ' . implode(', ', $missing) . '.' : '')];
}

// ---------------------------------------------------------------- Matomo, one bulk request

// $calls: list of ['method' => 'X.y', ...params]. Returns the decoded array (same order) or null.
function an_api_bulk(array $calls, $token = null, &$err = null, $timeout = 110){
  $token = $token ?? an_token();
  if ($token === ''){ $err = 'no token'; return null; }
  $post = ['module' => 'API', 'method' => 'API.getBulkRequest', 'format' => 'JSON', 'token_auth' => $token];
  foreach (array_values($calls) as $i => $c){ $c['format'] = 'JSON'; $post["urls[$i]"] = http_build_query($c, '', '&', PHP_QUERY_RFC3986); }
  $ch = curl_init(AN_MATOMO_URL);
  curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post, '', '&'), CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => min(10, max(2, (int)$timeout)), CURLOPT_TIMEOUT => max(3, (int)$timeout), CURLOPT_USERAGENT => 'WallabyPortal/' . AN_VERSION]);
  $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $cerr = curl_error($ch); curl_close($ch);
  if ($raw === false || $code !== 200){ $err = $cerr ?: "HTTP $code"; return null; }
  $j = json_decode((string)$raw, true);
  if (!is_array($j)){ $err = 'Matomo sent something that is not JSON'; return null; }
  if (isset($j['result']) && $j['result'] === 'error'){ $err = (string)($j['message'] ?? 'Matomo error'); return null; }
  return $j;
}

// ---------------------------------------------------------------- dates

function an_period_dates($days, $now = null){
  $tz = new DateTimeZone(AN_TZ);
  $today = new DateTime('@' . ($now ?? time())); $today->setTimezone($tz); $today->setTime(0, 0);
  $start = (clone $today)->modify('-' . ($days - 1) . ' days');
  $pEnd = (clone $start)->modify('-1 day'); $pStart = (clone $pEnd)->modify('-' . ($days - 1) . ' days');
  return ['start' => $start->format('Y-m-d'), 'end' => $today->format('Y-m-d'), 'pstart' => $pStart->format('Y-m-d'), 'pend' => $pEnd->format('Y-m-d')];
}

// ---------------------------------------------------------------- refresh: pull, shape, cache

function an_cache_file($days){ return an_dir() . '/cache-' . (int)$days . '.json'; }

function an_cached($days){
  $f = an_cache_file($days);
  if (!is_file($f)) return null;
  $j = json_decode((string)file_get_contents($f), true);
  return is_array($j) ? $j : null;
}

function an_is_stale($c){ return !$c || (int)($c['shape'] ?? 1) < 2 || (time() - (int)($c['built'] ?? 0)) > AN_CACHE_MINUTES * 60; }   // A2: an A1-shaped cache refreshes at once

function an_refresh($days, &$err = null){
  $days = in_array((int)$days, [7, 30, 90], true) ? (int)$days : 30;
  @mkdir(an_dir(), 0755, true);
  $lock = @fopen(an_dir() . '/.refresh.lock', 'c');
  if ($lock && !flock($lock, LOCK_EX | LOCK_NB)){ $err = 'already updating'; return an_cached($days); }
  @set_time_limit(150);
  $d = an_period_dates($days);
  $range = $d['start'] . ',' . $d['end']; $prev = $d['pstart'] . ',' . $d['pend'];
  $calls = []; $map = [];
  foreach (AN_SITES as $id => $s){
    $base = ['idSite' => $id, 'period' => 'range', 'date' => $range];
    $add = function($key, $c) use (&$calls, &$map, $id){ $map[] = [$id, $key]; $calls[] = $c; };
    $add('sum',    ['method' => 'VisitsSummary.get'] + $base);
    $add('prev',   ['method' => 'VisitsSummary.get', 'idSite' => $id, 'period' => 'range', 'date' => $prev]);
    $add('daily',  ['method' => 'VisitsSummary.getVisits', 'idSite' => $id, 'period' => 'day', 'date' => $range]);
    $add('city',   ['method' => 'UserCountry.getCity', 'filter_limit' => -1] + $base);
    $add('ref',    ['method' => 'Referrers.getReferrerType'] + $base);
    $add('ai',     ['method' => 'Referrers.getAIAssistants'] + $base);
    $add('engine', ['method' => 'Referrers.getSearchEngines', 'filter_limit' => 5] + $base);
    $add('pages',  ['method' => 'Actions.getPageUrls', 'flat' => 1, 'filter_limit' => 40, 'filter_sort_column' => 'nb_visits'] + $base);
    $add('entry',  ['method' => 'Actions.getEntryPageUrls', 'flat' => 1, 'filter_limit' => 40, 'filter_sort_column' => 'entry_nb_visits'] + $base);
    foreach (AN_SOURCES as $lab => [$words, $seg]){
      $add('entry_' . $seg, ['method' => 'Actions.getEntryPageUrls', 'flat' => 1, 'filter_limit' => 40, 'segment' => 'referrerType==' . $seg] + $base);
    }
    $add('events', ['method' => 'Events.getCategory'] + $base);
    $add('leads',  ['method' => 'Live.getLastVisitsDetails', 'segment' => 'eventCategory==Lead', 'filter_limit' => 100, 'doNotFetchActions' => 1] + $base);
  }
  $res = an_api_bulk($calls, null, $err);
  if (!$res){ if ($lock){ flock($lock, LOCK_UN); fclose($lock); } return an_cached($days); }
  $raw = [];
  foreach ($map as $i => [$id, $key]){
    $v = $res[$i] ?? null;
    if (is_array($v) && ($v['result'] ?? '') === 'error') $v = null;   // one failed report does not sink the rest
    $raw[$id][$key] = $v;
  }
  $data = ['built' => time(), 'shape' => 2, 'days' => $days, 'dates' => $d, 'sites' => [], 'people' => []];
  foreach (AN_SITES as $id => $s) $data['sites'][$id] = an_shape_site($id, $raw[$id] ?? [], $days);
  $data['people'] = an_people($data['sites']);
  $data['ai_reads'] = an_ai_reads($days);
  portal_write_json(an_cache_file($days), $data);
  if ($lock){ flock($lock, LOCK_UN); fclose($lock); }
  return $data;
}

function an_city_parts($label){
  $p = array_map('trim', explode(',', (string)$label));
  return ['city' => strtolower($p[0] ?? ''), 'region' => strtolower($p[1] ?? ''), 'country' => strtolower($p[count($p) - 1] ?? '')];
}

function an_shape_site($id, array $r, $days){
  $sum = is_array($r['sum'] ?? null) ? $r['sum'] : [];
  $visits = (int)($sum['nb_visits'] ?? 0);
  $prevVisits = (int)(($r['prev'] ?? [])['nb_visits'] ?? 0);
  // form hits: before A2 the server-side "Lead" event arrived as a visit of its own (from our server, one action,
  // so it geolocates to the server's city). Those are form senders, not extra visitors, so they come out of the
  // visitor counts. Since A2 the form hit joins the person's real visit, which stays counted.
  $leadEvents = 0; $leadVisits = 0;
  foreach ((array)($r['events'] ?? []) as $row){ if (($row['label'] ?? '') === 'Lead'){ $leadEvents = (int)($row['nb_events'] ?? 0); } }
  foreach ((array)($r['leads'] ?? []) as $v){ if (is_array($v) && (int)($v['actions'] ?? 0) <= 1) $leadVisits++; }
  $metro = 0; $restTn = 0; $bots = 0;
  foreach ((array)($r['city'] ?? []) as $row){
    $c = an_city_parts($row['label'] ?? ''); $n = (int)($row['nb_visits'] ?? 0);
    if (in_array($c['city'], AN_BOT_CITIES, true)) $bots += $n;
    elseif ($c['region'] === 'tennessee' && in_array($c['city'], AN_METRO_CITIES, true)) $metro += $n;
    elseif ($c['region'] === 'tennessee') $restTn += $n;
  }
  $people = max(0, $visits - $bots - $leadVisits);
  $elsewhere = max(0, $people - $metro - $restTn);
  $daily = [];
  foreach ((array)($r['daily'] ?? []) as $date => $n) $daily[] = ['d' => (string)$date, 'n' => is_numeric($n) ? (int)$n : 0];
  $sources = [];
  foreach ((array)($r['ref'] ?? []) as $row){
    $lab = (string)($row['label'] ?? ''); $n = (int)($row['nb_visits'] ?? 0); if (!$n) continue;
    $sources[] = ['key' => AN_SOURCES[$lab][1] ?? 'other', 'label' => AN_SOURCES[$lab][0] ?? $lab, 'n' => $n];
  }
  $ai = []; foreach ((array)($r['ai'] ?? []) as $row){ if ((int)($row['nb_visits'] ?? 0)) $ai[] = ['name' => (string)$row['label'], 'n' => (int)$row['nb_visits']]; }
  $engines = []; foreach ((array)($r['engine'] ?? []) as $row){ if ((int)($row['nb_visits'] ?? 0)) $engines[] = ['name' => (string)$row['label'], 'n' => (int)$row['nb_visits']]; }
  $keywordsHidden = true;   // Google hides search words; Search Console fills this in later

  // pages people read
  $pages = [];
  foreach ((array)($r['pages'] ?? []) as $row){
    $path = an_path($row['label'] ?? '', $row['url'] ?? '');
    if ($path === '' || (int)($row['nb_visits'] ?? 0) < 1 || an_skip_path($path, $row['label'] ?? '')) continue;
    if (isset($pages[$path])){ $pages[$path]['visits'] += (int)$row['nb_visits']; continue; }
    $pages[$path] = ['path' => $path, 'visits' => (int)$row['nb_visits'], 'time' => (int)($row['avg_time_on_page'] ?? 0),
      'exit' => (int)rtrim((string)($row['exit_rate'] ?? '0'), '%'), 'bounce' => (int)rtrim((string)($row['bounce_rate'] ?? '0'), '%')];
  }
  // where people arrive, and where they came from
  $entry = [];
  foreach ((array)($r['entry'] ?? []) as $row){
    $path = an_path($row['label'] ?? '', $row['url'] ?? ''); $n = (int)($row['entry_nb_visits'] ?? 0);
    if ($path === '' || !$n || an_skip_path($path, $row['label'] ?? '')) continue;
    $b = (int)($row['entry_bounce_count'] ?? 0);
    $entry[$path] = ['path' => $path, 'n' => ($entry[$path]['n'] ?? 0) + $n, 'bounce' => ($entry[$path]['bounce'] ?? 0) + $b, 'from' => []];
  }
  foreach (AN_SOURCES as $lab => [$words, $seg]){
    foreach ((array)($r['entry_' . $seg] ?? []) as $row){
      $path = an_path($row['label'] ?? '', $row['url'] ?? ''); $n = (int)($row['entry_nb_visits'] ?? 0);
      if ($path === '' || !$n || !isset($entry[$path])) continue;
      $entry[$path]['from'][$seg] = ($entry[$path]['from'][$seg] ?? 0) + $n;
    }
  }
  uasort($entry, fn($a, $b) => $b['n'] <=> $a['n']);
  $landing = [];
  foreach (array_slice($entry, 0, 12, true) as $path => $e){
    $p = $pages[$path] ?? ['time' => 0, 'exit' => 0, 'visits' => $e['n']];
    $e['time'] = $p['time']; $e['exit'] = $p['exit']; $e['visits'] = $p['visits'] ?? $e['n'];
    $e['leave'] = $e['n'] ? (int)round($e['bounce'] / $e['n'] * 100) : 0;
    $e['name'] = an_page_name($path); $e['fix'] = an_page_fix($e, $id);
    $landing[] = $e;
  }
  // best page: people stay longest (at least 5 visits)
  $best = null;
  foreach ($pages as $p){ if ($p['visits'] >= 5 && (!$best || $p['time'] > $best['time'])) $best = $p; }
  // form senders, newest first. Older forms carry the e-mail as Matomo user id (their own one-hit visit, so the
  // "via" is unknown); since A2 the form hit sits in the person's real visit and the visitor id finds the lead.
  $senders = [];
  foreach ((array)($r['leads'] ?? []) as $v){
    if (!is_array($v)) continue;
    $email = strtolower(trim((string)($v['userId'] ?? '')));
    $email = filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
    $vid = strtolower((string)($v['visitorId'] ?? ''));
    $old = (int)($v['actions'] ?? 0) <= 1;
    $senders[] = ['email' => $email, 'vid' => preg_match('/^[0-9a-f]{16}$/', $vid) ? $vid : '', 'key' => $email !== '' ? $email : ($vid !== '' ? 'v:' . $vid : ''),
      'ts' => (int)($v['firstActionTimestamp'] ?? ($v['serverTimestamp'] ?? 0)),
      'via' => $old ? '' : an_via($v), 'via_key' => $old ? '' : (string)($v['referrerType'] ?? ''), 'site' => $id];
  }
  $site = AN_SITES[$id];
  $out = ['id' => $id, 'name' => $site['name'], 'short' => $site['short'], 'domain' => $site['domain'],
    'visits' => $visits, 'prev' => $prevVisits, 'people' => $people, 'bots' => $bots, 'form_hits' => $leadVisits,
    'metro' => $metro, 'rest_tn' => $restTn, 'elsewhere' => $elsewhere, 'leads' => $leadEvents,
    'avg' => (int)($sum['avg_time_on_site'] ?? 0), 'daily' => $daily, 'sources' => $sources, 'ai' => $ai, 'engines' => $engines,
    'ai_visits' => array_sum(array_column($ai, 'n')), 'landing' => $landing, 'best' => $best ? ['path' => $best['path'], 'name' => an_page_name($best['path']), 'time' => $best['time']] : null,
    'senders' => $senders, 'keywords_hidden' => $keywordsHidden];
  $out['flags'] = an_flags($out, $pages);
  return $out;
}

function an_via($v){
  $t = (string)($v['referrerType'] ?? ''); $n = (string)($v['referrerName'] ?? '');
  if ($t === 'ai') return $n !== '' ? $n : 'An AI assistant';
  if ($t === 'search') return $n !== '' ? $n . ' search' : 'Search';
  if ($t === 'website') return $n !== '' ? $n : 'Another website';
  if ($t === 'social') return $n !== '' ? $n : 'Social media';
  if ($t === 'campaign') return $n !== '' ? 'Ad or email: ' . $n : 'Ad or email link';
  return 'Typed in or a saved link';
}

// A2 polish: never list the portal itself, and skip junk labels Matomo stored with commas in them.
function an_skip_path($path, $label = ''){
  $path = (string)$path;
  return $path === '/portal' || str_starts_with($path, '/portal/') || strpos((string)$label, ',') !== false || strpos($path, ',') !== false;
}

function an_path($label, $url){
  $u = (string)$url !== '' ? (string)$url : (string)$label;
  $p = parse_url(str_starts_with($u, 'http') ? $u : ('https://x' . (str_starts_with($u, '/') ? '' : '/') . $u), PHP_URL_PATH);
  $p = (string)$p; if ($p === '') $p = '/';
  if (preg_match('#/index\.html?$#i', $p) && $p !== '/index.html') $p = preg_replace('#index\.html?$#i', '', $p);
  return $p;
}

function an_page_name($path){
  if ($path === '/' ) return 'Home page';
  if ($path === '/index.html') return 'Home page (second address)';
  $known = ['/subcontractors.html' => 'Trade partners', '/contact.html' => 'Contact', '/gallery.html' => 'Gallery', '/faq.html' => 'FAQ', '/about.html' => 'About', '/blog/' => 'Blog'];
  if (isset($known[$path])) return $known[$path];
  $last = trim((string)preg_replace('#\.(html?|php)$#i', '', basename(rtrim($path, '/'))));
  $words = ucfirst(str_replace(['-', '_'], ' ', $last));
  return $words !== '' ? $words : $path;
}

// One practical thing to improve on a landing page, or ''.
function an_page_fix($e, $siteId){
  $n = (int)$e['n']; $leave = (int)$e['leave']; $time = (int)$e['time'];
  $ai = (int)($e['from']['ai'] ?? 0); $search = (int)($e['from']['search'] ?? 0);
  if ($e['path'] === '/index.html') return 'Same page as the home page under a second address. Point it at / so Google and the numbers treat it as one page.';
  if ($n >= 8 && $ai >= max(3, $n * 0.3)) return 'ChatGPT sends people here. Make sure the page answers what they asked, with a clear next step.';
  if ($n >= 10 && $leave >= 80) return 'Most people leave from here without a second click. Put photos, a price range and a call or quote button near the top.';
  if ($n >= 10 && $time > 0 && $time < 20) return 'People do not stay. Check what shows first on a phone and cut anything slow or generic.';
  if ($n >= 3 && $n < 15 && $time >= 120) return 'Few people find this page, but those who do stay. Link to it from the home page.';
  if ($n >= 8 && $search >= max(3, $n * 0.4)) return 'Google sends people here. Keep it current and add a clear next step.';
  return '';
}

// Site-level things worth acting on, most useful first (max 3).
function an_flags($s, $pages){
  $f = [];
  $search = 0; $aiN = 0; foreach ($s['sources'] as $src){ if ($src['key'] === 'search') $search = $src['n']; if ($src['key'] === 'ai') $aiN = $src['n']; }
  if ($aiN >= 5 && $aiN > $search){
    $top = $s['landing'] ? array_reduce($s['landing'], fn($c, $e) => (!$c || ($e['from']['ai'] ?? 0) > ($c['from']['ai'] ?? 0)) ? $e : $c) : null;
    $f[] = ['tag' => 'AI', 'text' => "ChatGPT and other AI sent $aiN visits, more than search ($search)." . ($top && ($top['from']['ai'] ?? 0) ? ' Most landed on ' . $top['name'] . '.' : '')];
  }
  if ($s['prev'] >= 10 && $s['visits'] < $s['prev'] * 0.7){
    $f[] = ['tag' => 'Drop', 'text' => 'Visits fell ' . (int)round((1 - $s['visits'] / max(1, $s['prev'])) * 100) . '% (' . $s['prev'] . ' to ' . $s['visits'] . ').'];
  }
  if ($s['people'] >= 15 && $s['metro'] <= max(1, (int)floor($s['people'] * 0.05))){
    $f[] = ['tag' => 'Local', 'text' => 'Almost no visitors from the Nashville area (' . $s['metro'] . ' of ' . $s['people'] . ').'];
  }
  $home = $pages['/'] ?? null; $best = $s['best'];
  if ($home && $best && $best['path'] !== '/' && $home['exit'] >= 75 && $best['time'] >= 90){
    $f[] = ['tag' => 'Page', 'text' => $best['name'] . ' keeps people about ' . an_dur($best['time']) . ', but ' . $home['exit'] . '% leave from the home page. Link to it higher up.'];
  }
  if ($s['keywords_hidden'] && $search >= 10){
    $f[] = ['tag' => 'Search', 'text' => 'Google hides the search words people used. Connecting Search Console would show them.'];
  }
  return array_slice($f, 0, 3);
}

function an_dur($secs){
  $secs = (int)$secs; if ($secs < 60) return $secs . 's';
  $m = intdiv($secs, 60); $s = $secs % 60; return $m . 'm' . ($s ? ' ' . str_pad((string)$s, 2, '0', STR_PAD_LEFT) . 's' : '');
}

// ---------------------------------------------------------------- who came through: match form senders to records

function an_people(array $sites){
  $keys = [];
  foreach ($sites as $s) foreach ($s['senders'] as $p) if (($p['key'] ?? '') !== '') $keys[$p['key']] = $p;
  if (!$keys) return [];
  $idx = an_record_index();
  $out = [];
  foreach ($keys as $k => $p){
    if (isset($idx[$k])){ $out[$k] = $idx[$k]; continue; }
    // an older form matched by e-mail may also be a lead the portal knows by visitor id, and the other way round
    if (($p['vid'] ?? '') !== '' && isset($idx['v:' . $p['vid']])){ $out[$k] = $idx['v:' . $p['vid']]; continue; }
    $o = ($p['email'] ?? '') !== '' ? an_odoo_find($p['email']) : (($p['vid'] ?? '') !== '' ? an_odoo_find_vid($p['vid']) : null);
    $out[$k] = $o ?: ['kind' => 'unmatched', 'label' => '', 'url' => '', 'group' => 'unknown'];
  }
  return $out;
}

// email => record, from the portal's own data (jobs, roofing leads, trade partners, job applicants)
function an_record_index(){
  $idx = [];
  $put = function($email, $rec) use (&$idx){ $email = strtolower(trim((string)$email)); if ($email !== '' && !isset($idx[$email])) $idx[$email] = $rec; };
  if (function_exists('jobs_index') && function_exists('load_job')){
    foreach (jobs_index() as $row){
      $slug = is_array($row) ? (string)($row['slug'] ?? '') : (string)$row; if ($slug === '') continue;
      $j = load_job($slug); if (!$j) continue;
      $put($j['client_email'] ?? '', ['kind' => 'job', 'label' => (string)($j['title'] ?? $slug), 'url' => 'admin.php?job=' . rawurlencode($slug), 'group' => 'customer']);
      if (function_exists('mc1_on_job') && mc1_on_job($j)) foreach (array_slice(mc1_people($j), 1) as $mc1Q) $put($mc1Q['email'], ['kind' => 'job', 'label' => (string)($j['title'] ?? $slug), 'url' => 'admin.php?job=' . rawurlencode($slug), 'group' => 'customer']);   // MC1: every client
    }
  }
  if (!function_exists('leads_index') && is_file(__DIR__ . '/lead_lib.php')) require_once __DIR__ . '/lead_lib.php';
  if (function_exists('lead_summary_all')){
    // A2: every website lead, by e-mail and by Matomo visitor id (the form hit no longer carries the e-mail)
    foreach (lead_summary_all() as $r){
      $short = defined('LEAD_SITES') ? (LEAD_SITES[$r['site']]['short'] ?? 'Website') : 'Website';
      $rec = ['kind' => 'lead', 'kind_word' => ($r['group'] === 'trade' ? 'Trade lead' : $short . ' lead'), 'label' => $r['name'] !== '' ? $r['name'] : ($r['email'] ?: $r['id']),
        'url' => 'leads.php?id=' . rawurlencode((string)$r['id']), 'group' => $r['group'] === 'trade' ? 'trade' : 'customer', 'via' => (string)$r['via']];
      $put($r['email'], $rec);
      foreach ((array)($r['vids'] ?? [$r['vid']]) as $v) if ($v !== '' && !isset($idx['v:' . $v])) $idx['v:' . $v] = $rec;
    }
  } elseif (function_exists('leads_index') && function_exists('load_lead')){
    foreach (leads_index() as $id){ $l = load_lead($id); if (!$l || !empty($l['deleted'])) continue;
      $put($l['contact']['email'] ?? '', ['kind' => 'lead', 'label' => (string)($l['contact']['name'] ?? 'Roofing lead'), 'url' => 'leads.php?id=' . rawurlencode((string)$id), 'group' => 'customer']); }
  }
  if (function_exists('partners_index') && function_exists('load_partner')){
    foreach (partners_index() as $id){ $p = load_partner($id); if (!$p || !empty($p['deleted'])) continue;
      $name = trim((string)($p['company'] ?? '')) ?: (string)($p['contact']['name'] ?? 'Trade partner');
      $put($p['contact']['email'] ?? '', ['kind' => 'partner', 'label' => $name, 'url' => 'partners.php?id=' . rawurlencode((string)$id), 'group' => 'trade']); }
  }
  if (!function_exists('applicants_index') && is_file(__DIR__ . '/applicant_lib.php')) require_once __DIR__ . '/applicant_lib.php';
  if (function_exists('applicants_index') && function_exists('load_applicant')){
    foreach (applicants_index() as $id){ $a = load_applicant($id); if (!$a || !empty($a['deleted'])) continue;
      $put($a['contact']['email'] ?? '', ['kind' => 'applicant', 'label' => (string)($a['contact']['name'] ?? 'Job applicant'), 'url' => 'applicants.php?id=' . rawurlencode((string)$id), 'group' => 'trade']); }
  }
  return $idx;
}

// A website lead that is in Odoo but not (yet) in the portal.
function an_odoo_find($email){
  if (!function_exists('odoo_call') && is_file(__DIR__ . '/odoo_lib.php')) require_once __DIR__ . '/odoo_lib.php';
  if (!function_exists('odoo_call') || (function_exists('odoo_enabled') && !odoo_enabled())) return null;
  try {
    $r = odoo_call('crm.lead', 'search_read', [[['email_from', '=ilike', $email]]], ['fields' => ['id', 'name', 'contact_name', 'partner_name'], 'limit' => 1, 'order' => 'id desc'], $err);
  } catch (Throwable $e){ return null; }
  if (!is_array($r) || !$r) return null;
  $row = $r[0];
  $label = trim((string)($row['contact_name'] ?: ($row['partner_name'] ?: $row['name'])));
  $url = function_exists('odoo_lead_url') ? (string)odoo_lead_url((int)$row['id']) : '';
  return ['kind' => 'odoo', 'label' => $label !== '' ? $label : 'Lead in Odoo', 'url' => $url, 'group' => 'customer'];
}

// A2: a form sent since A2 carries no e-mail in Matomo. If the portal copy never arrived, Odoo still has the
// visitor id inside the lead's description (the "Website activity" link).
function an_odoo_find_vid($vid){
  if (!preg_match('/^[0-9a-f]{16}$/', (string)$vid)) return null;
  if (!function_exists('odoo_call') && is_file(__DIR__ . '/odoo_lib.php')) require_once __DIR__ . '/odoo_lib.php';
  if (!function_exists('odoo_call') || (function_exists('odoo_enabled') && !odoo_enabled())) return null;
  try {
    $r = odoo_call('crm.lead', 'search_read', [[['description', 'ilike', 'visitorId=' . $vid]]], ['fields' => ['id', 'name', 'contact_name', 'partner_name'], 'limit' => 1, 'order' => 'id desc'], $err);
  } catch (Throwable $e){ return null; }
  if (!is_array($r) || !$r) return null;
  $row = $r[0];
  $label = trim((string)($row['contact_name'] ?: ($row['partner_name'] ?: $row['name'])));
  $url = function_exists('odoo_lead_url') ? (string)odoo_lead_url((int)$row['id']) : '';
  return ['kind' => 'odoo', 'label' => $label !== '' ? $label : 'Lead in Odoo', 'url' => $url, 'group' => 'customer'];
}

// ---------------------------------------------------------------- AI reading the pages (from the AI bot feed)

function an_ai_reads($days){
  $f = AN_SECURE_DIR . '/ai-bot-feed/ai-bots-daily.json';
  if (!is_file($f)) return ['ready' => false];
  $j = json_decode((string)file_get_contents($f), true);
  if (!is_array($j)) return ['ready' => false];
  $agents = (array)($j['agents'] ?? []);
  $cut = (new DateTime('now', new DateTimeZone(AN_TZ)))->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
  $by = []; $pages = [];
  foreach ((array)($j['days'] ?? []) as $day => $sites){
    if ($day < $cut) continue;
    foreach ((array)$sites as $sid => $ag) foreach ((array)$ag as $name => $n){
      $kind = $agents[$name] ?? 'training';
      $by[(int)$sid][$kind] = ($by[(int)$sid][$kind] ?? 0) + (int)$n;
    }
  }
  foreach ((array)($j['pages'] ?? []) as $day => $sites){
    if ($day < $cut) continue;
    foreach ((array)$sites as $sid => $pp) foreach ((array)$pp as $path => $ag) $pages[(int)$sid][$path] = ($pages[(int)$sid][$path] ?? 0) + array_sum((array)$ag);
  }
  foreach ($pages as $sid => $pp){ arsort($pp); $pages[$sid] = array_slice($pp, 0, 5, true); }
  $any = false; foreach ($by as $k) foreach ($k as $n) if ($n) $any = true;
  return ['ready' => true, 'empty' => !$any, 'by' => $by, 'pages' => $pages, 'updated' => (string)($j['updated'] ?? '')];
}

// ---------------------------------------------------------------- the menu entry for Leads (A2)
// lib.php prints the menu on every screen and loads this file, so the Leads label lives here: "Leads" plus how
// many website leads are waiting for a reply (only the ones this login may see). Never breaks the menu.
function lead_nav_label(){
  $n = 0;
  try {
    if (!function_exists('lead_waiting_count') && is_file(__DIR__ . '/lead_lib.php')) require_once __DIR__ . '/lead_lib.php';
    if (function_exists('lead_waiting_count')) $n = (int)lead_waiting_count();
  } catch (Throwable $e) { $n = 0; }
  return 'Leads' . ($n > 0 ? ' <em class="wp-ct" title="' . $n . ' waiting for a reply">' . $n . '</em>' : '');
}

// ---------------------------------------------------------------- talk it through with Claude

function an_claude_url($siteName, $what, $text){
  $q = "I run $siteName, a Nashville business ($what). Our website analytics say: $text "
     . 'What should I change on the website first, and why? Keep it practical: three things, most useful first.';
  return 'https://claude.ai/new?q=' . rawurlencode($q);
}

} // function_exists guard
