<?php
// RIG config (test only). Same constant names as live, test values.
const ODOO_URL = '';
const ODOO_DB = '';
const ODOO_USER = '';
const ODOO_KEY = '';
const PORTAL_PASSCODE = 'rig-passcode-2026';
const PORTAL_BRANDS = [
  'pools' => ['name' => 'Wallaby Pools', 'phone' => '615-606-3092', 'tel' => '+16156063092', 'email' => 'info@wallabypools.com', 'site' => 'wallabypools.com'],
  'homes' => ['name' => 'Wallaby Homes', 'phone' => '629-231-1117', 'tel' => '+16292311117', 'email' => 'info@wallabyhomes.com', 'site' => 'wallabyhomes.com'],
  'roof'  => ['name' => 'Wallaby Roofing', 'phone' => '629-231-1117', 'tel' => '+16292311117', 'email' => 'info@wallabyhomes.com', 'site' => 'wallabyhomes.com/roofing'],
];
const PORTAL_BASE_URL = 'http://127.0.0.1:8800';
const PORTAL_ALLOWED_EXT = ['pdf','jpg','jpeg','png','webp','gif','heic','mp4','mov','dwg','doc','docx','xls','xlsx'];
const PORTAL_MAX_UPLOAD_MB = 25;
const PORTAL_SMTP_HOST = '';
const PORTAL_SMTP_PORT = 587;
const PORTAL_SMTP_USER = '';
const PORTAL_SMTP_PASS = '';
const PORTAL_SMTP_FROM = 'office@rig.test';
const INTAKE_SECRET = 'rig-intake';
const ROOF_MIRROR_TO_ODOO = false;
const GOOGLE_MAPS_KEY = '';
const ROOF_BRAND = 'Wallaby Roofing';
const ROOF_EMAIL = 'info@wallabyhomes.com';
const ROOF_PHONE = '629-231-1117';
// Safety: the test portal can never reach the real text service. This address answers nothing.
const MS1_QUO_URL = 'http://127.0.0.1:9/v1/messages';
