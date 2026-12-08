<?php
// library_inc.php (v3.3) - included by portal_nav() in lib.php, right after v3.2's rail include,
// so it runs on every OWNER screen and never on a client, team, inspector or crew page.
//
// It does two small things:
//   1. adds Library and Packs to the top bar's own links, BEFORE rail.js runs, so the rail picks
//      them up like any other link and they need no special handling there;
//   2. hands library.js what it needs to draw the "Send a brochure" card on a job's Updates tab,
//      and to show the message that comes back from library_send.php.
//
// Fails open everywhere: no library.js, no card, and the portal is exactly as it was.
// Switch off: ?classic=1 for one page load, or define('PORTAL_LIBRARY_OFF', true) in config.php.

if (defined('PORTAL_LIBRARY_OFF') && PORTAL_LIBRARY_OFF) return;
if (!empty($_GET['classic'])) return;
if (!is_file(__DIR__ . '/library_lib.php')) return;
require_once __DIR__ . '/library_lib.php';

$__lvj = @filemtime(__DIR__ . '/library.js') ?: 1;
$__lvc = @filemtime(__DIR__ . '/library.css') ?: 1;
$__lpage = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));

// The job we are standing in, if any. admin.php keeps $job at the top level, so it is a global
// by the time portal_nav() runs. Anything missing just means no card.
$__ljob = (isset($GLOBALS['job']) && is_array($GLOBALS['job'])) ? $GLOBALS['job'] : null;
$__ltab = (string)($_GET['tab'] ?? '');

$__ldocs = [];
foreach (lib_docs() as $d){
  $__ldocs[] = [
    'id'    => (string)$d['id'],
    'title' => (string)$d['title'],
    'size'  => (int)($d['size'] ?? 0),
    'human' => human_size((int)($d['size'] ?? 0)),
    'brand' => (string)($d['brand'] ?? 'both'),
  ];
}
$__lpacks = [];
foreach (lib_packs() as $p){
  $__lpacks[] = [
    'id'      => (string)$p['id'],
    'name'    => (string)$p['name'],
    'docs'    => array_values((array)($p['docs'] ?? [])),
    'subject' => (string)($p['subject'] ?? ''),
    'body'    => trim(preg_replace('/\s*<\/p>\s*<p>\s*/i', "\n\n",
                 str_replace(['<p>', '</p>', '<br>'], ['', '', "\n"], (string)($p['body'] ?? '')))),
    'brand'   => (string)($p['brand'] ?? 'both'),
  ];
}

$__lcfg = [
  'page'  => $__lpage,
  'tab'   => $__ltab,
  'csrf'  => csrf_token(),
  'docs'  => $__ldocs,
  'packs' => $__lpacks,
  'max'   => LIB_MAX_ATTACH,
  'v'     => '3.3',
];
if ($__ljob){
  $__lbd = job_brand($__ljob);
  $__lcfg['job'] = [
    'slug'  => (string)($__ljob['slug'] ?? ''),
    'name'  => (string)($__ljob['name'] ?? ''),
    'brand' => (string)($__ljob['brand'] ?? 'homes'),
    'who'   => (string)($__ljob['client'] ?? ''),
    'email' => (string)($__ljob['client_email'] ?? ''),
    'label' => (string)($__lbd['name'] ?? 'Wallaby Homes'),
  ];
}
?>
<script>
window.WP_LIB=<?=json_encode($__lcfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)?>;
// Put the two links into the bar now, while it is the only thing on the page, so rail.js finds
// them when it runs and moves them with all the others.
(function(){
  try{
    var bar = document.querySelector('header.bar');
    if (!bar || bar.querySelector('a[href^="library.php"]')) return;
    var host = bar.querySelector('details.navmore') || bar;
    var mk = function(href, label){
      var a = document.createElement('a');
      a.href = href; a.textContent = label;
      return a;
    };
    var lib = mk('library.php', 'Library');
    var pk = mk('library.php?tab=packs', 'Packs');
    if (host.tagName === 'DETAILS'){ host.appendChild(lib); host.appendChild(pk); }
    else {
      var anchor = bar.querySelector('a[href^="services.php"], a[href^="package_prices.php"]');
      if (anchor && anchor.parentNode){ anchor.parentNode.insertBefore(lib, anchor); anchor.parentNode.insertBefore(pk, anchor); }
      else { bar.appendChild(lib); bar.appendChild(pk); }
    }
  }catch(e){}
})();
</script>
<link rel="stylesheet" href="library.css?v=<?=$__lvc?>">
<script src="library.js?v=<?=$__lvj?>" defer></script>
<?php
