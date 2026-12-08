<?php
// RETIRED 2026-08-11, roadmap step 6.
// This screen used to read EspoCRM. The websites no longer feed Espo - every lead now goes
// straight into Odoo - so this page showed data that could only ever go stale.
// It now sends you to the live Odoo screen instead.
//
// The original page is backed up at:
//   /home/wallabyh/wallaby-secure/prestep6-bak-20260811-portal-crm.php.txt
// crm_lib.php and crm_config.php are left in place but are no longer called by anything.
// crm_config.php still holds the old Espo API key - worth deleting once Winston says so.
require_once __DIR__ . '/lib.php';
require_admin();
header('Location: odoo.php', true, 302);
echo '<!doctype html><meta charset="utf-8">'
   . '<title>Moved to Odoo</title>'
   . '<body style="font:16px/1.6 system-ui,Arial,sans-serif;max-width:560px;margin:60px auto;padding:0 20px;color:#23271f">'
   . '<h2 style="color:#1b2a22">This screen has moved</h2>'
   . '<p>The old CRM screen read EspoCRM, which no longer receives website leads. Everything now'
   . ' lives in Odoo.</p>'
   . '<p><a href="odoo.php" style="color:#3f6b4a">Go to the Odoo screen</a></p>'
   . '</body>';
