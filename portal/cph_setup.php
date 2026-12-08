<?php
// cph_setup.php - pack CP2a (3 Nov 2026): Setup > Client portal. Each brand's defaults for the client home (Way C):
// the countdown words, the stops on the road, the order, titles and Showing switches of the sections, and the big photo.
// Owner only (portal_settings), like every other portal-wide setting. Saved in data/client_home.json through cph_api.php.
// A new job copies its brand's set once; after that it is the job's own, and a change here never reaches it (Winston, 3 Nov).
require_once __DIR__ . '/lib.php';
if (!function_exists('cph_brand_ok') && is_file(__DIR__ . '/cph_lib.php')) require_once __DIR__ . '/cph_lib.php';
require_admin();
require_cap('portal_settings');
if (!cph_view_load()){ http_response_code(500); exit('The client page code is missing. Tell Claude.'); }
$csrf = csrf_token();
portal_simple_head('Client portal');
portal_nav('clientportal');
?>
<link rel="stylesheet" href="cph.css?v=<?=cph_asset_v()?>">
<style>main.cph-smain{max-width:1240px;padding-bottom:90px}</style>
<main class="cph-smain">
<div class="cph-setup" data-cph-setup data-cph-csrf="<?=cph_e($csrf)?>">
  <div class="cph-shead"><h1>Client portal</h1><p>Set it once for each brand. Jobs you open from now on start from here; jobs already open keep what they have. You can still change anything on one job, on its Client page.</p></div>
  <div class="cph-cards">
    <?=cph_brand_card('pools')?>
    <?=cph_brand_card('homes')?>
  </div>
  <?php if (is_file(__DIR__ . '/nx_lib.php')){ require_once __DIR__ . '/nx_lib.php'; echo nx_setup_card($csrf); }   /* NX1: reminder emails to clients (off until switched on) */ ?><?php if (function_exists('dp1_setup_card')) echo dp1_setup_card($csrf);   /* DP1: Paying by Zelle, for the Payments card */ ?>
  <div class="cph-toast" data-cph-toast role="status" aria-live="polite" hidden></div>
</div>
</main>
<script src="cph.js?v=<?=cph_asset_v()?>" defer></script>
</body></html>
