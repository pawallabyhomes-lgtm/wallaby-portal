<?php
// Offline test runner for Roofing CRM. No network, no live portal required.
// Usage: php tests/run.php   (from portal/)  OR  php NEW/portal/tests/run.php from pack root.

$ROOT = dirname(__DIR__); // portal/
$pass = 0; $fail = 0; $lines = [];
$assert = function($cond, $msg) use (&$pass, &$fail, &$lines){
  if ($cond){ $pass++; $lines[] = "OK  $msg"; }
  else { $fail++; $lines[] = "FAIL  $msg"; }
};

// Isolate data under a temp dir
$tmp = sys_get_temp_dir() . '/roofcrm-test-' . bin2hex(random_bytes(4));
@mkdir($tmp . '/data/leads', 0755, true);
@mkdir($tmp . '/private/leads', 0755, true);
@mkdir($tmp . '/secure', 0755, true);

// Minimal stubs so lead_lib can load without full portal
if (!defined('DATA_DIR')) define('DATA_DIR', $tmp . '/data');
if (!defined('PORTAL_PRIVATE_DIR')) define('PORTAL_PRIVATE_DIR', $tmp . '/private');
if (!defined('PORTAL_BASE_URL')) define('PORTAL_BASE_URL', 'https://example.test/portal');
if (!defined('INTAKE_SECRET')) define('INTAKE_SECRET', 'test-secret-value-32chars-minimum!!');
if (!defined('ROOF_MIRROR_TO_ODOO')) define('ROOF_MIRROR_TO_ODOO', false);
if (!defined('PORTAL_TEMPLATES')){
  define('PORTAL_TEMPLATES', [
    'roof' => ['label'=>'Roof replacement','secs'=>[
      ['Quote & proposal','client'],['Roof Replacement Agreement','client'],
      ['Site photos','all'],['Measurements & aerials','team'],
      ['Insurance','team'],['Progress photos','all'],['Handover documents','client'],
    ]],
  ]);
}

// Stubs used by lead_lib / convert
if (!function_exists('esc')){ function esc($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); } }
if (!function_exists('slugify')){
  function slugify($s){ $s=strtolower(trim($s)); $s=preg_replace('/[^a-z0-9]+/','-',$s); $s=trim(preg_replace('/-+/','-',$s),'-'); return substr($s?:'job',0,60); }
}
if (!function_exists('valid_slug')){ function valid_slug($s){ return (bool)preg_match('/^[a-z0-9][a-z0-9-]{0,60}$/',$s); } }
if (!function_exists('jobs_index')){ function jobs_index(){ $f=DATA_DIR.'/jobs.json'; if(!is_file($f))return[]; $j=json_decode(file_get_contents($f),true); return is_array($j)?$j:[]; } }
if (!function_exists('save_jobs_index')){ function save_jobs_index($list){ file_put_contents(DATA_DIR.'/jobs.json', json_encode(array_values($list), JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES), LOCK_EX); } }
if (!function_exists('save_job')){
  function save_job($job){
    $slug=$job['slug']; if(!valid_slug($slug))return false;
    $dir=DATA_DIR."/$slug"; if(!is_dir("$dir/files")) mkdir("$dir/files",0755,true);
    file_put_contents("$dir/job.json", json_encode($job, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES), LOCK_EX);
    return true;
  }
}
if (!function_exists('load_job')){
  function load_job($slug){ $f=DATA_DIR."/$slug/job.json"; if(!is_file($f))return null; $j=json_decode(file_get_contents($f),true); return is_array($j)?$j:null; }
}
if (!function_exists('log_activity')){
  function log_activity(&$job,$type,$text,$who=''){ $job['activity']??=[]; $job['activity'][]=['ts'=>time(),'date'=>date('M j, Y g:i A'),'type'=>$type,'text'=>$text,'who'=>$who]; }
}
if (!function_exists('portal_notify')){ function portal_notify($s,$t,$o=[]){ $GLOBALS['_test_notices'][] = $s; } }
if (!function_exists('user_can')){ function user_can($cap,$u=null){ return true; } }

require_once $ROOT . '/lead_lib.php';

// ---- id shape
$id = lead_new_id();
$assert(lead_valid_id($id), "lead_new_id shape $id");
$assert(!lead_valid_id('nope'), 'reject bad id');

// ---- create + quote_due 24h
$L = lead_create([
  'name'=>'Test Homeowner','email'=>'a@example.com','phone'=>'6155550100',
  'street'=>'123 Oak St','message'=>'Need a new roof','source'=>'Wallaby Roofing',
], ['source_side'=>'client','notify'=>true]);
$assert($L && lead_valid_id($L['id']), 'lead_create returns lead');
$assert(($L['stage'] ?? '') === 'new', 'stage new');
$assert((int)$L['quote_due'] >= $L['created'] + 86400 - 2 && (int)$L['quote_due'] <= $L['created'] + 86400 + 2, 'quote_due = created+24h');
$assert(!empty($GLOBALS['_test_notices']), 'portal_notify on client intake');

// ---- save / load / index
$assert(load_lead($L['id'])['contact']['email'] === 'a@example.com', 'load_lead roundtrip');
$assert(in_array($L['id'], leads_index(), true), 'index contains lead');

// ---- dupe detection
$L2 = lead_create([
  'name'=>'Other','email'=>'a@example.com','phone'=>'6155559999','street'=>'999 Other',
  'source'=>'Office',
], ['source_side'=>'office','notify'=>false]);
$assert(($L2['dupe_of'] ?? '') === $L['id'], 'dupe by email sets dupe_of');

// ---- stage + lost reason
lead_set_stage($L2, 'lost', 'price');
save_lead($L2);
$assert(load_lead($L2['id'])['stage'] === 'lost', 'stage lost');
$assert(load_lead($L2['id'])['lost_reason'] === 'price', 'lost reason');

// ---- photos private
$okPhoto = lead_store_photo($L, ['name'=>'house.jpg','mime'=>'image/jpeg','data'=>str_repeat('JPEG', 100)]);
save_lead($L);
$assert($okPhoto, 'store photo');
$assert(is_dir(lead_private_dir($L['id'])), 'private dir exists');
$assert(!empty(load_lead($L['id'])['photos']), 'photo recorded on lead');

// ---- measure stub (no Google key)
$r = lead_measure($L, ['manual'=>['squares'=>22.5,'planes'=>[['name'=>'A']]]]);
save_lead($L);
$assert(!empty($r['ok']), 'manual measure ok');
$assert((load_lead($L['id'])['stage'] ?? '') === 'measured', 'stage measured after measure');

// ---- convert once
$err = null;
$job = lead_convert_to_job($L, $err);
$assert($job && !empty($job['slug']), 'convert to job: '.$err);
$assert(($job['brand'] ?? '') === 'roof', 'job brand roof');
$assert(!empty($job['roof_lead']) && $job['roof_lead'] === $L['id'], 'job links back to lead');
$assert(load_lead($L['id'])['job'] === $job['slug'], 'lead links to job');
$err2 = null;
$again = lead_convert_to_job($L, $err2);
$assert($again === null && $err2 !== null, 'refuse second convert');

// ---- HMAC intake helpers (inline)
$body = json_encode(['lead'=>['name'=>'HMAC','email'=>'h@example.com','phone'=>'6155550101','street'=>'1 Test','source'=>'Wallaby Roofing']]);
$sig = hash_hmac('sha256', $body, INTAKE_SECRET);
$assert(strlen($sig) === 64, 'hmac length');
$assert(hash_equals($sig, hash_hmac('sha256', $body, INTAKE_SECRET)), 'hmac stable');
$assert(!hash_equals($sig, hash_hmac('sha256', $body, 'wrong')), 'hmac rejects wrong secret');

// ---- wlb_portal_intake exists when lib loaded
// ROOT is .../NEW/portal; sibling lib is .../NEW/wallaby-secure/portal-intake-lib.php
$packLib = dirname($ROOT) . '/wallaby-secure/portal-intake-lib.php';
$assert(is_file($packLib), 'portal-intake-lib.php present at '.$packLib);
require_once $packLib;
$assert(function_exists('wlb_portal_intake'), 'wlb_portal_intake defined');

// ---- Trade partners (v1.2): website field names in, clean record out
@mkdir($tmp . '/data/partners', 0755, true); @mkdir($tmp . '/private/partners', 0755, true);
require_once $ROOT . '/partner_lib.php';
$GLOBALS['_test_notices'] = [];
$P = partner_create([
  'name'=>'Sam Trades', 'email'=>'sam@example.com', 'phone'=>'6155550199', 'source'=>'Website', 'page'=>'https://wallabyhomes.com/subcontractors.html',
  'message'=>'We do roofing and gutters.',
  'fields'=>['Company'=>'Sam Trades LLC','Trades'=>'Roofing, Gutters','TradesOther'=>'Siding','ServiceAreas'=>'Nashville; Franklin','Experience'=>'12 years','CrewSize'=>'4',
             'Equipment'=>'Truck','EquipmentOther'=>'Lift','Rates'=>'Per square','LicensedInsured'=>'Yes, both','LicenseNumber'=>'TN-123','WorkersComp'=>'Yes','W9'=>'Yes','StartAvailability'=>'This week','SmsOptIn'=>'yes','Role'=>'Subcontractor / Trade Partner','Consent'=>'Yes'],
], ['source_side'=>'client']);
$assert($P && partner_valid_id($P['id']), 'partner_create returns partner');
$assert(($P['company'] ?? '') === 'Sam Trades LLC', 'company mapped from Company');
$assert(($P['trades'] ?? []) === ['Roofing','Gutters','Siding'], 'trades merged with TradesOther');
$assert(($P['equipment'] ?? '') === 'Truck, Lift', 'equipment merged');
$assert(($P['license_number'] ?? '') === 'TN-123', 'licence number mapped');
$assert(!empty($P['sms_opt_in']), 'sms opt in');
$assert(($P['stage'] ?? '') === 'applied', 'stage applied');
$assert(!empty($GLOBALS['_test_notices']), 'portal_notify on application');
$assert(load_partner($P['id'])['contact']['email'] === 'sam@example.com', 'load_partner roundtrip');
$assert(in_array($P['id'], partners_index(), true), 'partners index contains partner');
$okFile = partner_store_file($P, ['name'=>'insurance-coi.pdf','mime'=>'application/pdf','data'=>'%PDF-1.4 test']);
$assert($okFile && ($P['files'][0]['tag'] ?? '') === 'insurance', 'store file tags insurance from name prefix');
save_partner($P);
$P2 = partner_create(['name'=>'Sam Again','email'=>'SAM@example.com','source'=>'Website'], ['source_side'=>'client','notify'=>false]);
$assert(($P2['dupe_of'] ?? '') === $P['id'], 'partner dupe by email');
partner_set_stage($P2, 'declined', 'out_of_area'); save_partner($P2);
$assert(load_partner($P2['id'])['stage'] === 'declined' && load_partner($P2['id'])['decline_reason'] === 'out_of_area', 'partner declined with reason');
$P['docs']['coi']['ok'] = true; $P['docs']['coi']['expires'] = time() + 5 * 86400; save_partner($P);
[$dd, $dt, $dw] = partner_docs_status(load_partner($P['id']));
$assert($dd === 1 && $dt === count(PARTNER_DOCS) && count($dw) === 1, 'docs status counts + expiring warning');
$att = partner_attention();
$assert(count($att['new']) >= 1, 'attention lists new applications');
$assert(partner_soft_delete($P2['id']) && !in_array($P2['id'], partners_index(), true), 'partner soft delete');

// ---- no em dash in new portal PHP sources
foreach (['lead_lib.php','leads.php','intake.php','lead_file.php','partner_lib.php','partners.php','partner_file.php'] as $fn){
  $t = file_get_contents($ROOT . '/' . $fn);
  $assert(strpos($t, "\xE2\x80\x94") === false && strpos($t, "\xE2\x80\x93") === false, "$fn has no em/en dash");
  $assert(strpos($t, "\r") === false, "$fn has no CR");
}

// ---- stages list
foreach (LEAD_STAGES as $st) $assert($st !== '', "stage $st");
$assert(isset(LEAD_LOST_REASONS['price']), 'lost reason price');

// cleanup
function _rm($d){ if(!is_dir($d))return; foreach(scandir($d) as $x){ if($x==='.'||$x==='..')continue; $p="$d/$x"; is_dir($p)?_rm($p):@unlink($p);} @rmdir($d);} 
_rm($tmp);

echo implode("\n", $lines), "\n";
echo ($fail ? "FAILED" : "PASSED") . "  $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
