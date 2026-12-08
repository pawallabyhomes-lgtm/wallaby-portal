<?php
/* ==========================================================================
   quote_shell_inc.php  ·  WallabyPortal pack v3.0
   --------------------------------------------------------------------------
   The single thing quote.php gains. One include, one anchor, one line:

       <?php @include __DIR__ . '/quote_shell_inc.php'; ?>

   Everything else this pack does lives in quote_shell.css and quote_shell.js,
   two new files owned entirely by v3.0. Nothing here reads, writes or changes
   any portal data.

   OFF SWITCHES, in the order they are checked:
     1. define('PORTAL_QUOTE_SHELL_OFF', true) in config.php
     2. ?classic=1 on the URL
     3. delete quote_shell.js and the screen falls back to what it does today

   THE CACHE BUSTER IS NOT OPTIONAL. Assets on wallabyhomes.com are served
   from a cache. Every pack since v2.9 has needed ?v= to get the new file
   through, and "installed, checksum verified" only ever proved the bytes were
   on the server, never that a browser got them. filemtime() means the query
   string changes by itself on every future edit.
   ========================================================================== */

if (!defined('PORTAL_QUOTE_SHELL_OFF') || PORTAL_QUOTE_SHELL_OFF !== true) {

    $qs_classic = (isset($_GET['classic']) && $_GET['classic'] === '1');

    if (!$qs_classic) {
        $qs_dir = __DIR__;
        $qs_css = $qs_dir . '/quote_shell.css';
        $qs_js  = $qs_dir . '/quote_shell.js';

        /* Only emit a tag for a file that is actually there. A half-installed
           pack must degrade to the portal's own screen, never to a broken one. */
        if (is_file($qs_css)) {
            echo '<link rel="stylesheet" href="quote_shell.css?v='
               . rawurlencode((string) filemtime($qs_css)) . '">' . "\n";
        }

        if (is_file($qs_js)) {
            /* defer so the portal's own inline scripts have defined their
               handlers and the form is complete before we move any node. */
            echo '<script defer src="quote_shell.js?v='
               . rawurlencode((string) filemtime($qs_js)) . '"></script>' . "\n";
        }
    }
}
