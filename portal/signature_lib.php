<?php
// signature_lib.php - v1.7: Winston's email signature for portal-sent client emails.
//
// Same block as the Mac Mail signature in Website/email-signature/wallaby-signature.html,
// images served from https://www.wallabyhomes.com/sig/ (logo, social icons and the animated
// "Built by one team" line, wallaby-sig.gif). Appended by portal_notify() / portal_send_attach()
// when the caller passes 'sig' => true - i.e. emails that go to a CLIENT in Winston's voice
// (quote published, quote nudge, portal invite). Internal notifications never carry it.
//
// To change the signature, edit this one file. Keep it table-based and inline-styled: that is
// what Gmail, Apple Mail and Outlook render reliably.

if (!defined('PORTAL_SIG_BASE')) define('PORTAL_SIG_BASE', 'https://www.wallabyhomes.com/sig');

function portal_signature_html(){
  $b = PORTAL_SIG_BASE;
  return ''
  . '<table cellpadding="0" cellspacing="0" border="0" role="presentation" bgcolor="#f6f2ea" style="border-collapse:separate;background:#f6f2ea;border-radius:10px;margin-top:22px;width:100%;max-width:560px">'
  . '<tr><td style="padding:20px 22px">'
  . '<table cellpadding="0" cellspacing="0" border="0" role="presentation" style="border-collapse:collapse;font-family:Helvetica,Arial,sans-serif;color:#23271f;line-height:1.45">'
  . '<tr><td style="padding:0 0 10px 0"><img src="' . $b . '/logo-forest.png" alt="Wallaby" width="160" height="61" style="width:160px;height:61px;display:block;border:0"></td></tr>'
  . '<tr><td style="padding:0">'
  .   '<div style="font-family:Georgia,\'Times New Roman\',serif;font-size:18px;font-weight:bold;color:#1b2a22;letter-spacing:.3px">Winston Farzan</div>'
  .   '<div style="font-size:12.5px;color:#6b6f64;padding-top:2px">Owner &middot; General Contractor, Res, Com &amp; Ind&nbsp;Lic#&nbsp;75052</div>'
  .   '<div style="font-size:12.5px;color:#6b6f64">F.W.F. Construction LLC &nbsp;dba&nbsp;&ldquo;Wallaby Homes Nashville&rdquo;</div>'
  . '</td></tr>'
  . '<tr><td style="padding:9px 0"><div style="border-top:1px solid #d8b878;width:240px;height:0;line-height:0;font-size:0">&nbsp;</div></td></tr>'
  . '<tr><td style="padding:0;font-size:12.5px;color:#23271f">'
  .   '<div style="padding:1px 0"><span style="color:#b08850;font-weight:bold">Office</span>&nbsp;<a href="tel:+16292311117" style="color:#23271f;text-decoration:none">629&nbsp;231&nbsp;1117</a>&nbsp;&nbsp;<span style="color:#d8b878">|</span>&nbsp;&nbsp;<span style="color:#b08850;font-weight:bold">Cell</span>&nbsp;<a href="tel:+15125211759" style="color:#23271f;text-decoration:none">512&nbsp;521&nbsp;1759</a></div>'
  .   '<div style="padding:1px 0"><span style="color:#b08850;font-weight:bold">Email</span>&nbsp;<a href="mailto:Winston@WallabyHomes.com" style="color:#23271f;text-decoration:none">Winston@WallabyHomes.com</a></div>'
  .   '<div style="padding:1px 0"><span style="color:#b08850;font-weight:bold">Office</span>&nbsp;217 Willow St, Nashville, TN&nbsp;37210</div>'
  . '</td></tr>'
  . '<tr><td style="padding:10px 0 6px 0;font-size:12px">'
  .   '<a href="https://www.wallabyhomes.com" style="color:#1b2a22;text-decoration:none;font-weight:bold">Wallaby&nbsp;Homes</a><span style="color:#9aa896">&nbsp;&middot;&nbsp;Custom homes &amp; remodels</span><br>'
  .   '<a href="https://www.wallabypools.com" style="color:#1b2a22;text-decoration:none;font-weight:bold">Wallaby&nbsp;Pools</a><span style="color:#9aa896">&nbsp;&middot;&nbsp;Precast plunge pools</span><br>'
  .   '<a href="https://www.nashvillebackyardhomes.com" style="color:#1b2a22;text-decoration:none;font-weight:bold">Nashville&nbsp;Backyard&nbsp;Homes</a><span style="color:#9aa896">&nbsp;&middot;&nbsp;Backyard homes (DADUs)</span><br>'
  .   '<a href="https://www.deckbuildernashvilletn.com" style="color:#1b2a22;text-decoration:none;font-weight:bold">Deck&nbsp;Builder&nbsp;Nashville</a><span style="color:#9aa896">&nbsp;&middot;&nbsp;Decks &amp; outdoor living</span>'
  . '</td></tr>'
  . '<tr><td style="padding:6px 0 12px 0">'
  .   '<a href="https://www.instagram.com/wallabypoolsnashville" style="text-decoration:none;display:inline-block"><img src="' . $b . '/ic-instagram.png" alt="Instagram" width="28" height="28" style="width:28px;height:28px;border:0;display:inline-block"></a>&nbsp;&nbsp;'
  .   '<a href="https://www.youtube.com/@WallabyPools" style="text-decoration:none;display:inline-block"><img src="' . $b . '/ic-youtube.png" alt="YouTube" width="28" height="28" style="width:28px;height:28px;border:0;display:inline-block"></a>&nbsp;&nbsp;'
  .   '<a href="https://www.facebook.com/wallabypools" style="text-decoration:none;display:inline-block"><img src="' . $b . '/ic-facebook.png" alt="Facebook" width="28" height="28" style="width:28px;height:28px;border:0;display:inline-block"></a>'
  . '</td></tr>'
  . '<tr><td style="padding:0"><a href="https://www.wallabyhomes.com" style="text-decoration:none;display:block"><img src="' . $b . '/wallaby-sig.gif" alt="Wallaby, Built by one team - Homes, Pools, DADUs, Decks" width="516" height="66" style="width:100%;max-width:516px;height:auto;display:block;border:0;border-radius:4px"></a></td></tr>'
  . '<tr><td style="padding:8px 0 0 0;font-size:10.5px;color:#9aa896">Licensed General Contractor &middot; Middle Tennessee &middot; Authorized Plungie Partner</td></tr>'
  . '</table></td></tr></table>';
}

function portal_signature_text(){
  return "Winston Farzan\nOwner - General Contractor, Res, Com & Ind Lic# 75052\nF.W.F. Construction LLC dba \"Wallaby Homes Nashville\"\nOffice 629 231 1117 | Cell 512 521 1759\nWinston@WallabyHomes.com\n217 Willow St, Nashville, TN 37210\nwallabyhomes.com | wallabypools.com | nashvillebackyardhomes.com | deckbuildernashvilletn.com";
}
