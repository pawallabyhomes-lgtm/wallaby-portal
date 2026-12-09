#!/usr/bin/env python3
"""Change PH2, end to end on a test portal: upload a sideways phone photo, check its preview is upright,
press Rotate, check the photo, the preview and job.json.

  python3 tests/e2e_ph2.py <port> <rig dir>      prints PASSED or FAILED
"""
import io, json, os, re, struct, sys, glob, subprocess
import requests

port, rig = sys.argv[1], sys.argv[2]
P = os.path.join(rig, 'var/www/portal')
BASE = 'http://127.0.0.1:%s/' % port
ok_n = 0; bad_n = 0
def ok(c, what):
    global ok_n, bad_n
    if c: ok_n += 1; print('  ok  ' + what)
    else: bad_n += 1; print('FAIL  ' + what)

def session(who):
    s = requests.Session()
    r = s.get(BASE + 'rigas', params={'e': who}); assert r.text.startswith('as '), r.text[:80]
    return s

def make_photo():
    """A 600 x 300 JPEG with Exif Orientation 6, red at its top-left, made by PHP's GD."""
    code = r'''$im=imagecreatetruecolor(600,300);imagefill($im,0,0,imagecolorallocate($im,255,255,255));
imagefilledrectangle($im,0,0,150,75,imagecolorallocate($im,230,20,20));ob_start();imagejpeg($im,null,92);$b=ob_get_clean();
$t='MM'."\x00\x2A".pack('N',8).pack('n',1).pack('nnN',0x0112,3,1).pack('nn',6,0).pack('N',0);$d="Exif\0\0".$t;
$a="\xFF\xE1".pack('n',strlen($d)+2).$d;$jl=unpack('n',substr($b,4,2))[1];echo substr($b,0,4+$jl).$a.substr($b,4+$jl);'''
    return subprocess.run(['php', '-r', code], capture_output=True, check=True).stdout

def job():
    return json.load(open(os.path.join(P, 'data/rig-homes/job.json')))

def img_size(b):
    code = '$i=getimagesizefromstring(stream_get_contents(STDIN));echo $i?($i[0]."x".$i[1]):"none";'
    return subprocess.run(['php', '-r', code], input=b, capture_output=True).stdout.decode()

def red_corner(b):
    code = r'''$im=imagecreatefromstring(stream_get_contents(STDIN));$w=imagesx($im);$h=imagesy($im);
$f=function($x,$y)use($im){$c=imagecolorat($im,$x,$y);return(($c>>16)&255)>160&&(($c>>8)&255)<100;};
echo $f(10,10)?"tl":($f($w-11,10)?"tr":($f(10,$h-11)?"bl":($f($w-11,$h-11)?"br":"none")));'''
    return subprocess.run(['php', '-r', code], input=b, capture_output=True).stdout.decode()

owner = session('winston@rig.test')
page = owner.get(BASE + 'admin.php?job=rig-homes&tab=files').text
csrf = re.search(r'name="csrf" value="([^"]+)"', page).group(1)
secs = re.findall(r'name="act" value="upload">.*?name="sec" value="([^"]+)"', page, re.S) or re.findall(r'<form[^>]*upform[^>]*>.*?name="sec" value="([^"]+)"', page, re.S)
ok(bool(secs), 'the Files tab has an upload form')
sec = secs[0]
sec_i = [i for i, s in enumerate(job()['sections']) if s['id'] == sec][0]
before = {it['file'] for it in job()['sections'][sec_i]['items']}

# 1. upload a sideways phone photo: the preview comes out upright
photo = make_photo()
r = owner.post(BASE + 'admin.php', data={'act': 'upload', 'csrf': csrf, 'job': 'rig-homes', 'sec': sec},
               files={'files[]': ('IMG_0412.jpg', photo, 'image/jpeg')}, allow_redirects=False)
ok(r.status_code in (302, 303), 'upload answers with a redirect')
items = job()['sections'][sec_i]['items']
new = [(i, it) for i, it in enumerate(items) if it['file'] not in before]
ok(len(new) == 1 and new[0][1].get('type') == 'img' and new[0][1].get('thumb'), 'the photo is on the job with a preview')
idx, it = new[0]
d = os.path.join(P, 'data/rig-homes/files')
ok(img_size(open(os.path.join(d, it['thumb']), 'rb').read()) == '240x480', 'the preview of a sideways phone photo is tall (240 x 480)')
ok(red_corner(open(os.path.join(d, it['thumb']), 'rb').read()) == 'tr', 'and upright: red at the top-right, as the Exif value says')

# 2. the page shows Rotate for it, and only for photos
page = owner.get(BASE + 'admin.php?job=rig-homes&tab=files').text
forms = re.findall(r'<form method="post" class="rotf">(.*?)</form>', page, re.S)
mine = [f for f in forms if ('value="%s"' % it['file']) in f]
ok(len(mine) == 1 and ('name="i" value="%d"' % idx) in mine[0], 'the Files tab shows a Rotate button for the photo, with its own number')
nimg = sum(1 for x in items if x.get('type') == 'img')
ok(len(forms) <= nimg, 'Rotate shows on photos only (%d buttons, %d photos in the folder and others)' % (len(forms), nimg))

# 3. press Rotate
oldthumb = it['thumb']; oldbytes = open(os.path.join(d, it['file']), 'rb').read()
r = owner.post(BASE + 'admin.php', data={'act': 'item_rotate', 'csrf': csrf, 'job': 'rig-homes', 'sec': sec, 'i': idx, 'file': it['file']}, allow_redirects=False)
ok(r.status_code in (302, 303) and 'tab=files' in r.headers.get('Location', ''), 'Rotate answers with a redirect back to the Files tab')
flash = owner.get(BASE + r.headers['Location']).text
ok('Photo turned a quarter turn to the right' in flash, 'the page says the photo was turned')
it2 = job()['sections'][sec_i]['items'][idx]
ok(it2['file'] == it['file'] and it2.get('thumb') and it2['thumb'] != oldthumb and it2.get('turned'), 'job.json: same photo, a new preview name, and when it was turned')
newbytes = open(os.path.join(d, it['file']), 'rb').read()
ok(len(newbytes) == len(oldbytes) and newbytes[newbytes.find(b'\xff\xda'):] == oldbytes[oldbytes.find(b'\xff\xda'):], 'the photo file keeps its picture data (only the Orientation value changed)')
tb = open(os.path.join(d, it2['thumb']), 'rb').read()
ok(img_size(tb) == '480x240' and red_corner(tb) == 'br', 'the new preview is wide, turned a quarter to the right (red now bottom-right)')
ok(not os.path.exists(os.path.join(d, oldthumb)), 'the old preview is gone from the folder (deleted: it can always be made again)')
page = owner.get(BASE + 'admin.php?job=rig-homes&tab=files').text
ok(('&amp;v=%d' % it2['turned']) in page, 'the link to the full photo carries a fresh version, so the browser fetches the turned one')
r = owner.get(BASE + 'cfile.php?j=rig-homes&f=' + it2['thumb'])
ok(r.status_code == 200 and r.content == tb, 'the new preview is served to the owner')

# 4. refusals
r = owner.post(BASE + 'admin.php', data={'act': 'item_rotate', 'csrf': csrf, 'job': 'rig-homes', 'sec': sec, 'i': idx, 'file': 'someone-else.jpg'}, allow_redirects=False)
flash = owner.get(BASE + r.headers['Location']).text
ok('nothing was turned' in flash and job()['sections'][sec_i]['items'][idx]['thumb'] == it2['thumb'], 'a stale button (wrong file) turns nothing')
r = owner.post(BASE + 'admin.php', data={'act': 'item_rotate', 'csrf': 'wrong', 'job': 'rig-homes', 'sec': sec, 'i': idx, 'file': it['file']}, allow_redirects=False)
ok(job()['sections'][sec_i]['items'][idx]['thumb'] == it2['thumb'], 'a wrong form token turns nothing')
anon = requests.Session()
r = anon.post(BASE + 'admin.php', data={'act': 'item_rotate', 'job': 'rig-homes', 'sec': sec, 'i': idx, 'file': it['file']}, allow_redirects=False)
ok(job()['sections'][sec_i]['items'][idx]['thumb'] == it2['thumb'], 'nobody signed in: nothing turned')

# 5. three more presses: back to the photo as uploaded
for k in range(3):
    j = job(); it3 = j['sections'][sec_i]['items'][idx]
    owner.post(BASE + 'admin.php', data={'act': 'item_rotate', 'csrf': csrf, 'job': 'rig-homes', 'sec': sec, 'i': idx, 'file': it3['file']}, allow_redirects=False)
ok(open(os.path.join(d, it['file']), 'rb').read() == oldbytes, 'four presses give back the photo file exactly as uploaded')
left = [f for f in os.listdir(d) if f.startswith('thumb_IMG_0412')]
ok(len(left) == 1 and left[0] == job()['sections'][sec_i]['items'][idx]['thumb'], 'only the current preview is left in the folder (no pile of old ones)')
trash = glob.glob(os.path.join(rig, '**/_trash/**/thumb_IMG_0412*'), recursive=True)
ok(not trash, 'no old preview was moved into the trash (it never leaves its folder, Internal-only included)')
act = owner.get(BASE + 'admin.php?job=rig-homes&tab=activity').text
ok('turned a photo a quarter turn' in act, 'each turn is in the job activity')

# 7. an Internal-only folder: its photo names never reach the activity that staff can read
page = owner.get(BASE + 'admin.php?job=rig-homes&tab=files').text
r = owner.post(BASE + 'admin.php', data={'act': 'sec_add', 'csrf': csrf, 'job': 'rig-homes', 'name': 'Private papers'}, allow_redirects=False)
jj = job(); psec = [s for s in jj['sections'] if s['name'] == 'Private papers']
if psec:
    pid = psec[0]['id']
    owner.post(BASE + 'admin.php', data={'act': 'sec_vis', 'csrf': csrf, 'job': 'rig-homes', 'sec': pid, 'vis': 'owner'}, allow_redirects=False)
    owner.post(BASE + 'admin.php', data={'act': 'upload', 'csrf': csrf, 'job': 'rig-homes', 'sec': pid}, files={'files[]': ('Bank statement scan.jpg', photo, 'image/jpeg')}, allow_redirects=False)
    jj = job(); ps = [s for s in jj['sections'] if s['id'] == pid][0]
    ok(ps.get('vis') == 'owner' and len(ps['items']) == 1, 'an Internal-only folder with one photo')
    owner.post(BASE + 'admin.php', data={'act': 'item_rotate', 'csrf': csrf, 'job': 'rig-homes', 'sec': pid, 'i': 0, 'file': ps['items'][0]['file']}, allow_redirects=False)
    staff = session('celine@rig.test'); sa = staff.get(BASE + 'admin.php?job=rig-homes&tab=activity').text
    ok('turned a photo in an internal folder' in sa and 'Bank statement' not in sa, "staff see that a photo was turned in an internal folder, never its name")
    priv = os.path.join(rig, 'var/wallaby-portal-private', 'rig-homes')
    ok(not glob.glob(os.path.join(rig, '**/_trash/**/thumb_Bank*'), recursive=True), 'the internal photo\'s old preview never left the private folder')
else:
    print('  --  could not make an Internal-only folder on this test portal')

# 6. the client's page shows the current preview
client = session('alex@rig.test')
cp = client.get(BASE + 'rig-homes?k=ckrighomes01').text
last = job()['sections'][sec_i]['items'][idx]['thumb']
vis = job()['sections'][sec_i].get('vis', 'all')
if vis in ('all', 'client'):
    ok(last in cp and oldthumb not in cp, "the client's page shows the newest preview, not an old one")
else:
    print('  --  this folder is not shown to clients (%s); client check skipped' % vis)

print('\n%d passed, %d failed' % (ok_n, bad_n)); print('FAILED' if bad_n else 'PASSED')
sys.exit(1 if bad_n else 0)
