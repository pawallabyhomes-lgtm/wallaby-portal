<?php
// crew_inc.php (pack v3.8) - included by portal_nav() in lib.php right after v3.5's costs include, so it runs on every
// OWNER screen and never on a client, team, inspector or crew page. Only an owner login gets anything at all:
//   every owner screen         crew.js (gives the two rail items their own icons) and crew.css
//   admin.php?job=X&tab=setup  the "Site for the Crew app" card: printed here hidden, crew.js moves it under Job details
//   users.php                  the crew card itself is printed by users.php (one anchored line); this adds its styles
// Fails open: with no crew.js the portal is exactly as it was. Off: ?classic=1, or define('PORTAL_CREW_OFF', true).
if (!function_exists('crew_enabled') || !crew_enabled()) return;
if (!empty($_GET['classic'])) return;
if (!function_exists('crew_can_see') || !crew_can_see()) return;

$__kpage = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
$__kjob = (isset($GLOBALS['job']) && is_array($GLOBALS['job']) && !empty($GLOBALS['job']['slug'])) ? $GLOBALS['job'] : null;
$__ktab = (string)($_GET['tab'] ?? '');
$__kvj = @filemtime(__DIR__ . '/crew.js') ?: 1;
$__kvc = @filemtime(__DIR__ . '/crew.css') ?: 1;
$__kcfg = ['page' => $__kpage, 'v' => WK_VERSION];
if ($__kpage === 'admin.php' && $__kjob && $__ktab === (function_exists('mc1_site_tab') ? mc1_site_tab($__kjob) : 'setup')){   // MC1: its own page (tab=site) on an MC1 job
  $__ksite = wk_site($__kjob);
  $__kcfg['site'] = ['job' => (string)$__kjob['slug'], 'site' => $__ksite, 'key' => WK_GEOAPIFY_KEY, 'radius' => WK_RADIUS_DEFAULT, 'csrf' => function_exists('csrf_token') ? csrf_token() : '',
                     'address' => (($__ksite['address'] ?? '') !== '' ? $__ksite['address'] : (trim((string)($__kjob['client_address'] ?? '')) !== '' ? trim((string)$__kjob['client_address']) : (string)($__kjob['name'] ?? ''))),
                     'in_progress' => wk_job_in_progress($__kjob)];
}
?>
<link rel="stylesheet" href="crew.css?v=<?= $__kvc ?>">
<script>window.WP_CREW=<?= json_encode($__kcfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?>;</script>
<script src="crew.js?v=<?= $__kvj ?>" defer></script>
<?php if (isset($__kcfg['site'])){ $__ks = $__kcfg['site']['site']; $__kr = (int)($__ks['radius'] ?? WK_RADIUS_DEFAULT); ?>
<section id="wk-site" class="wk-sitecard" hidden aria-labelledby="wk-site-h">
  <h3 id="wk-site-h">Site for the Crew app</h3>
  <p class="wk-muted">The Crew app shows this job to the people on its team once the site is set, and they clock in inside the circle.</p>
  <p class="wk-sitestate" data-state><?php if ($__ks){ ?>Set: <?= wk_esc($__ks['address'] !== '' ? $__ks['address'] : ($__ks['lat'] . ', ' . $__ks['lng'])) ?>, <?= $__kr ?> m (<?= (int)round($__kr * 3.281) ?> ft) around the pin.<?php } else { ?><span class="wk-tag wk-tag-left">Not set</span> This job does not show in the Crew app yet.<?php } ?>
  <?php if (!$__kcfg['site']['in_progress']) echo '<br><span class="wk-muted">This job is not in progress (it is quoting, parked or archived), so the app hides it either way.</span>'; ?></p>
  <img class="wk-map" data-map alt="Map of the site pin" hidden width="600" height="240">
  <form class="wk-siteform" data-siteform novalidate>
    <div class="wk-grid">
      <div class="wk-full"><label for="wk-addr">Address</label>
        <div class="wk-row"><input id="wk-addr" type="text" name="address" value="<?= wk_esc($__kcfg['site']['address']) ?>" autocomplete="off"><button type="button" class="wk-btn" data-geocode>Use the job address</button></div>
        <small class="wk-muted" data-found></small></div>
      <div class="wk-full"><?php $__kmc1 = function_exists('mc1_on_job') && mc1_on_job($__kjob); /* MC1: no box named pin (read as a PIN / password box) */ ?><label for="wk-<?= $__kmc1 ? 'maplink' : 'pin' ?>">Or paste a Google Maps <?= $__kmc1 ? 'link' : 'pin or link' ?></label><input id="wk-<?= $__kmc1 ? 'maplink' : 'pin' ?>" type="text" name="<?= $__kmc1 ? 'maplink' : 'pin' ?>" placeholder="36.1627, -86.7816" autocomplete="off"></div>
      <div><label for="wk-rad">Circle around the pin (metres)</label><div class="wk-row"><input id="wk-rad" type="number" name="radius" min="30" max="2000" step="5" value="<?= $__kr ?>" inputmode="numeric"><small class="wk-muted" data-feet><?= (int)round($__kr * 3.281) ?> ft</small></div></div>
      <div><label for="wk-note">Note for the crew (shows in the app)</label><input id="wk-note" type="text" name="note" maxlength="240" value="<?= wk_esc($__ks['note'] ?? '') ?>" placeholder="<?= (function_exists('mc1_on_job') && mc1_on_job($__kjob)) ? 'Park on the street. Side gate is open.' : 'Gate code 1234. Park on the street.' ?>"></div>
    </div>
    <input type="hidden" name="lat" value="<?= wk_esc($__ks['lat'] ?? '') ?>"><input type="hidden" name="lng" value="<?= wk_esc($__ks['lng'] ?? '') ?>">
    <input type="hidden" name="area" value="<?= wk_esc($__ks['area'] ?? '') ?>"><input type="hidden" name="src" value="<?= wk_esc($__ks['src'] ?? '') ?>">
    <div class="wk-row wk-actions"><button type="submit" class="wk-primary">Save the site</button><?php if ($__ks) echo '<button type="button" class="wk-btn" data-clear>Clear it</button>'; ?><span class="wk-msg" data-msg role="status"></span></div>
  </form>
</section>
<?php }
