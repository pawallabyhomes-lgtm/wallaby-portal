#!/usr/bin/env python3
"""Change IV1, end to end on a test portal: each job has its own video interview questions, the labels follow
the job, and the short interview link in the email goes straight to the recorder (v.php?c=CODE).

  python3 tests/e2e_iv1.py <port> <rig dir>      prints PASSED or FAILED
Made-up people only. The test portal cannot send email (it goes to mail.log) or texts.
"""
import hashlib, hmac, json, os, re, secrets, subprocess, sys, time
import requests

port, rig = sys.argv[1], sys.argv[2]
P = os.path.join(rig, 'var/www/portal')
BASE = 'http://127.0.0.1:%s/' % port
MAIL = os.path.join(rig, 'mail.log')
ok_n = 0; bad_n = 0
def ok(c, what):
    global ok_n, bad_n
    if c: ok_n += 1; print('  ok  ' + what)
    else: bad_n += 1; print('FAIL  ' + what)

def mails():
    raw = open(MAIL, encoding='utf-8', errors='replace').read() if os.path.exists(MAIL) else ''
    return [m for m in raw.split('\n.\n') if m.strip()]
def session(who):
    s = requests.Session()
    r = s.get(BASE + 'rigas', params={'e': who}); assert r.text.startswith('as '), r.text[:80]
    return s
def intake(fields, name, phone, email):
    lead = {'name': name, 'email': email, 'phone': phone, 'message': fields.pop('Details', ''), 'page': fields.get('Page', ''),
            'subject': 'Careers page', 'fields': fields}
    body = json.dumps({'kind': 'applicant', 'lead': lead, 'photos': []}).encode()
    ts = str(int(time.time())); nonce = secrets.token_hex(8)
    sig = hmac.new(b'rig-intake', ts.encode() + b'\n' + nonce.encode() + b'\n' + body, hashlib.sha256).hexdigest()
    return requests.post(BASE + 'intake.php', data=body, headers={'Content-Type': 'application/json', 'X-Wallaby-Timestamp': ts,
                         'X-Wallaby-Nonce': nonce, 'X-Wallaby-Signature': sig})
def rec(aid): return json.load(open(os.path.join(P, 'data/applicants', aid, 'applicant.json')))
def local(url):   # links carry the rig's fixed base address; send them to this test portal instead
    return re.sub(r'^https?://127\.0\.0\.1:\d+/', BASE, url)
def upload(token, q, n_bytes=4096, seq=0, last=1):
    return requests.post(BASE + 'apply_upload.php', params={'t': token, 'q': q, 'seq': seq, 'last': last, 'secs': 30, 'mime': 'video/webm'},
                         data=b'\x1aE\xdf\xa3' + b'0' * (n_bytes - 4))

GL_Q1 = 'How many years have you been in the building industry'
GL_Q3 = 'What do you do when you run out of work on a job site?'
PM_Q1 = 'Tell us about the last job you ran from start to finish'
PM_Q2 = 'A sub does not show up the morning they are booked'

# 1. a Grounds Lead application, exactly as the website form sends it today
n0 = len(mails())
r = intake({'Years': '4 to 9', 'Trades': 'Trim, tile', 'Truck': 'Yes', 'Physical': 'Yes', 'Ref1Name': 'Ref Example', 'Ref1Phone': '615-555-0141',
            'Role': 'Punch List & Grounds Lead', 'RoleSlug': 'punch-list-grounds-lead', 'Lang': 'en', 'Page': '/jobs/punch-list-grounds-lead.html'},
           'Gale Example', '615-555-0140', 'gale.iv1@example.test')
ok(r.status_code == 200 and r.json().get('ok'), 'a Grounds Lead application lands in the portal')
gl = rec(r.json()['id'])
ok(gl['qset'] == 'punch-list-grounds-lead', 'the Grounds Lead record keeps the Grounds Lead questions')
new = mails()[n0:]
inv = [m for m in new if 'We have your application' in m and 'gale.iv1@example.test' in m]
ok(len(inv) == 1, 'the applicant gets one email with the interview link')
link = re.search(r'(https?://\S+/v\.php\?c=[A-Z0-9]+)', inv[0]).group(1) if inv and re.search(r'v\.php\?c=', inv[0]) else ''
ok(link.endswith('v.php?c=' + gl['code']), 'the link in the email is the portal\'s own v.php with their code (not /v/CODE)')
ok(GL_Q1 in inv[0] and PM_Q1 not in inv[0] and 'about six minutes' in inv[0], 'the Grounds Lead email lists the Grounds Lead questions only, about six minutes as before')
r = requests.get(local(link), allow_redirects=False)
ok(r.status_code == 302 and r.headers.get('Location', '').endswith('apply_video.php?t=' + gl['token']), 'v.php sends the applicant straight to their recorder')
page = requests.get(BASE + 'apply_video.php', params={'t': gl['token']}).text
ok(GL_Q1 in page and GL_Q3 in page and PM_Q1 not in page and 'Six short questions' in page, 'the Grounds Lead recorder asks the six Grounds Lead questions')
ok('walk out to your truck' in page, 'the Grounds Lead recorder keeps its truck tip')

# 2. a Project Manager application, as the live project-manager.html form sends it
n0 = len(mails())
r = intake({'Years': '10 to 19', 'Trades': 'Superintendent on remodels, 6 years', 'Truck': 'Yes', 'Physical': 'Yes', 'Crew': 'Framing crew, a number for one',
            'Ref1Name': 'Ref Two', 'Ref1Phone': '615-555-0151', 'Role': 'Part-Time Project Manager', 'RoleSlug': 'project-manager', 'Lang': 'en',
            'Page': '/jobs/project-manager.html', 'Details': 'Ran a kitchen and bath remodel, 8 weeks.'},
           'Morgan Example', '615-555-0150', 'morgan.iv1@example.test')
ok(r.status_code == 200 and r.json().get('ok'), 'a Project Manager application lands in the portal')
pm = rec(r.json()['id'])
ok(pm['role'] == 'Part-Time Project Manager' and pm['role_slug'] == 'project-manager' and pm['qset'] == 'project-manager',
   'the record says Part-Time Project Manager and keeps the Project Manager questions')
new = mails()[n0:]
inv = [m for m in new if 'We have your application' in m and 'morgan.iv1@example.test' in m]
office = [m for m in new if 'New application - Part-Time Project Manager' in m]
ok(len(inv) == 1 and ('v.php?c=' + pm['code']) in inv[0], 'the PM applicant gets the working v.php link')
ok(inv and PM_Q1 in inv[0] and PM_Q2 in inv[0] and GL_Q3 not in inv[0] and GL_Q1 not in inv[0], 'the PM email lists the PM questions, none of the Grounds Lead ones')
ok(len(office) == 1 and 'Own truck and tools' in office[0] and 'Will pitch in on hands-on work' in office[0] and 'Truck that can tow' not in office[0],
   'the office email uses the PM labels (own truck and tools, pitch in), not "Truck that can tow"')
page = requests.get(BASE + 'apply_video.php', params={'t': pm['token']}).text
qs = json.loads(re.search(r'const QS = (\[.*?\]);', page, re.S).group(1))
ok(len(qs) == 7 and qs[0]['key'] == 'pm_last_job' and qs[4]['key'] == 'pm_truck_phone' and qs[5]['key'] == 'pm_end_of_day' and qs[6]['key'] == 'pm_hours_pay',
   'the PM recorder has the seven PM questions in order (the clean-site question is number 6)')
ok('Seven short questions' in page and 'Six short questions' not in page, 'the PM recorder says seven questions')
ok(inv and 'about seven minutes' in inv[0] and 'what you check before you leave the site' in inv[0], 'the PM email says about seven minutes and lists the clean-site question')
ok('show us your truck and tools' in page and 'walk out to your truck' not in page, 'the PM recorder tip matches question 5')

# 3. answers: stored against the PM question keys; a 7th question is refused
r = upload(pm['token'], 1)
ok(r.status_code == 200 and r.json().get('done') and r.json().get('total') == 7, 'answer 1 is saved and the total is 7')
v = rec(pm['id'])['videos']
ok(len(v) == 1 and v[0]['q'] == 1 and v[0]['key'] == 'pm_last_job', 'answer 1 is filed under the PM question key')
r = upload(pm['token'], 8)
ok(r.status_code == 400, 'question 8 is refused (there are seven)')
n0 = len(mails())
for q in range(2, 8): upload(pm['token'], q)
a = rec(pm['id'])
ok(a['video_done'] and a['stage'] == 'video' and [x['key'] for x in a['videos']] == ['pm_last_job', 'pm_no_show', 'pm_quality', 'pm_bad_news', 'pm_truck_phone', 'pm_end_of_day', 'pm_hours_pay'],
   'all seven PM answers in: video done, stage Video, every answer under its own key')
done = [m for m in mails()[n0:] if 'Video interview complete' in m]
ok(len(done) == 1 and 'Own truck and tools' in done[0] and 'Truck that can tow' not in done[0], 'one "interview complete" email to the office, with PM labels')
r = upload(pm['token'], 1)
a = rec(pm['id'])
ok(len(a['videos']) == 7 and len([x for x in a['videos'] if x['q'] == 1]) == 1, 're-recording an answer replaces it (still seven answers)')

# 4. a record made before IV1: PM job but answers already filed under the Grounds Lead keys keeps the Grounds Lead six
old = dict(gl); old['id'] = 'app-20261209-' + secrets.token_hex(2); old['qset'] = ''
old.pop('qset'); old['role'] = 'Part-Time Project Manager'; old['role_slug'] = 'project-manager'
old['token'] = secrets.token_hex(6); old['code'] = 'OLDIV' + secrets.choice('ABCDEFGH')
old['videos'] = [{'q': 1, 'key': 'years', 'file': 'q1-old.webm', 'mime': 'video/webm', 'bytes': 9, 'secs': 9, 'ts': int(time.time())}]
d = os.path.join(P, 'data/applicants', old['id']); os.makedirs(d, exist_ok=True)
json.dump(old, open(os.path.join(d, 'applicant.json'), 'w'))
php = "require 'lib.php'; require 'applicant_lib.php'; $a = load_applicant('%s'); echo applicant_qset_key($a), '|', applicant_question_count($a), '|', applicant_questions('en', $a)[0]['key'];" % old['id']
out = subprocess.run(['php', '-r', php], cwd=P, capture_output=True, text=True).stdout.strip()
ok(out == 'punch-list-grounds-lead|6|years', 'an older record keeps the question set its answers belong to (%s)' % out)
php2 = "require 'lib.php'; require 'applicant_lib.php'; echo applicant_qset_key(['role_slug'=>'something-new']), '|', applicant_qset_key(null), '|', applicant_question_count();"
out2 = subprocess.run(['php', '-r', php2], cwd=P, capture_output=True, text=True).stdout.strip()
ok(out2 == 'punch-list-grounds-lead|punch-list-grounds-lead|6', 'a job with no question set of its own falls back to the Grounds Lead six')

# 5. the short link never says whether a code is real
r = requests.get(BASE + 'v.php', params={'c': 'ZZZZZZ'}, allow_redirects=False)
ok(r.status_code == 404 and 'This link has expired' in r.text and r.headers.get('X-Robots-Tag', '').startswith('noindex'), 'an unknown code gets the "expired" page, not indexed')
r = requests.get(BASE + 'v.php', allow_redirects=False)
ok(r.status_code == 404, 'no code: the same page')
f = os.path.join(P, 'data/applicants', gl['id'], 'applicant.json'); g = json.load(open(f)); g['token_exp'] = int(time.time()) - 60; json.dump(g, open(f, 'w'))
r = requests.get(BASE + 'v.php', params={'c': gl['code']}, allow_redirects=False)
ok(r.status_code == 404 and 'This link has expired' in r.text, 'an expired code gets the same page')
g['token_exp'] = int(time.time()) + 86400; json.dump(g, open(f, 'w'))
r = requests.get(BASE + 'v.php', params={'c': gl['code'].lower()}, allow_redirects=False)
ok(r.status_code == 302, 'a code typed in lower case still works')

# 6. the Applicants screen
owner = session('winston@rig.test')
board = owner.get(BASE + 'applicants.php').text
ok('Morgan Example' in board and '>PM<' in board and '>Grounds Lead<' in board, 'the board tags each tile with its job (PM, Grounds Lead)')
lst = owner.get(BASE + 'applicants.php', params={'view': 'list'}).text
ok('<th>Job</th>' in lst and '7/7' in lst and '0/6' in lst, 'the list has a Job column and counts each applicant against their own questions (7 for PM, 6 for Grounds Lead)')
card = owner.get(BASE + 'applicants.php', params={'id': pm['id']}).text
ok('Own truck and tools' in card and 'Jobs run, and in what role' in card and 'Crews or trades managed' in card and 'Truck that can tow' not in card,
   'the PM card uses the PM labels')
ok('The last job they ran, start to finish' in card and 'Years in the industry, and what trades' not in card, 'the PM card shows the PM questions under the videos')
gcard = owner.get(BASE + 'applicants.php', params={'id': gl['id']}).text
ok('Truck that can tow' in gcard and 'Years in the industry, and what trades' in gcard and 'v.php?c=' + gl['code'] in gcard,
   'the Grounds Lead card is as before, and shows the working v.php link')
csrf = re.search(r'name="csrf" value="([^"]+)"', board).group(1)
ok('name="role_slug"' in board and 'Part-Time Project Manager</option>' in board, 'adding by hand: a Job picker with both jobs')
r = owner.post(BASE + 'applicants.php', data={'csrf': csrf, 'act': 'applicant_create', 'name': 'Hand Example', 'phone': '615-555-0160', 'role_slug': 'project-manager', 'lang': 'en'}, allow_redirects=False)
hid = re.search(r'id=(app-[0-9]{8}-[a-z0-9]{4})', r.headers.get('Location', ''))
h = rec(hid.group(1)) if hid else {}
ok(h.get('role') == 'Part-Time Project Manager' and h.get('qset') == 'project-manager', 'a PM added by hand gets the PM questions')
r = owner.post(BASE + 'applicants.php', data={'csrf': csrf, 'act': 'applicant_create', 'name': 'Odd Example', 'phone': '615-555-0161', 'role_slug': '../../x', 'lang': 'en'}, allow_redirects=False)
hid = re.search(r'id=(app-[0-9]{8}-[a-z0-9]{4})', r.headers.get('Location', ''))
h = rec(hid.group(1)) if hid else {}
ok(h.get('role_slug') == 'punch-list-grounds-lead' and h.get('qset') == 'punch-list-grounds-lead', 'a made-up job name falls back to Grounds Lead')

# 7. "Send again" from the card emails the working link
n0 = len(mails())
r = owner.post(BASE + 'applicants.php', data={'csrf': csrf, 'act': 'applicant_resend', 'id': gl['id']}, allow_redirects=False)
again = [m for m in mails()[n0:] if 'gale.iv1@example.test' in m]
ok(again and ('v.php?c=' + gl['code']) in again[-1] and '/v/' + gl['code'] not in again[-1], '"Send again" emails the working v.php link')

# 8. review round 1: old /v/CODE links, an unknown job's name, odd input, "New link", the guess limit
#    The live web server sends any unknown address to index.php; a second test server does the same here.
p2 = str(int(port) + 500)
srv = subprocess.Popen(['php', '-d', 'opcache.enable=0', '-d', 'error_log=' + os.path.join(rig, 'php-errors.log'), '-S', '127.0.0.1:' + p2, 'index.php'],
                       cwd=P, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
try:
    time.sleep(0.8)
    r = requests.get('http://127.0.0.1:%s/v/%s' % (p2, gl['code']), allow_redirects=False)
    ok(r.status_code == 302 and r.headers.get('Location') == '/v.php?c=' + gl['code'], 'an old link /v/CODE (already sent to applicants) is passed on to v.php')
    r = requests.get('http://127.0.0.1:%s/v/%s/' % (p2, gl['code'].lower()), allow_redirects=False)
    ok(r.status_code == 302 and r.headers.get('Location') == '/v.php?c=' + gl['code'], 'the same in lower case, with a slash on the end')
    r2 = requests.get('http://127.0.0.1:%s/somewhere' % p2, allow_redirects=False)
    ok(r2.status_code == 302 and r2.headers.get('Location') == 'https://wallabyhomes.com/', 'any other unknown address still goes to the main site')
finally:
    srv.terminate(); srv.wait(timeout=5)
r = intake({'Years': '1 to 3', 'Truck': 'No', 'Role': 'Construction Lead', 'RoleSlug': 'construction-lead', 'Lang': 'en', 'Page': '/jobs/field-lead.html'},
           'Casey Example', '615-555-0170', 'casey.iv1@example.test')
cl = rec(r.json()['id']) if r.status_code == 200 else {}
board = owner.get(BASE + 'applicants.php').text
ok(cl.get('qset') == 'punch-list-grounds-lead' and '>Construction Lead<' in board, 'a job the portal has no questions for: Grounds Lead questions, but the tile says its own job name')
r = requests.get(BASE + 'v.php?c[]=x', allow_redirects=False)
ok(r.status_code == 404, 'v.php with odd input: the expired page, no error')
r = owner.post(BASE + 'applicants.php', data={'csrf': csrf, 'act': 'applicant_create', 'name': 'Arr Example', 'phone': '615-555-0162', 'role_slug[]': 'project-manager', 'lang': 'en'}, allow_redirects=False)
hid = re.search(r'id=(app-[0-9]{8}-[a-z0-9]{4})', r.headers.get('Location', ''))
ok(hid and rec(hid.group(1)).get('role_slug') == 'punch-list-grounds-lead', 'adding by hand with odd job input falls back to Grounds Lead, no error')
oldcode, oldtok = pm['code'], pm['token']
r = owner.post(BASE + 'applicants.php', data={'csrf': csrf, 'act': 'applicant_newlink', 'id': pm['id']}, allow_redirects=False)
pm2 = rec(pm['id'])
ok(pm2['code'] != oldcode and pm2['token'] != oldtok, '"New link" makes a new short code and a new token')
ok(requests.get(BASE + 'v.php', params={'c': oldcode}, allow_redirects=False).status_code == 404, 'the old short link stops working after "New link"')
r = requests.get(BASE + 'v.php', params={'c': pm2['code']}, allow_redirects=False)
ok(r.status_code == 302 and r.headers.get('Location', '').endswith('t=' + pm2['token']), 'the new short link works')
for i in range(32): requests.get(BASE + 'v.php', params={'c': 'BAD%03d' % i}, headers={'CF-Connecting-IP': '203.0.113.%d' % i}, allow_redirects=False)
r = requests.get(BASE + 'v.php', params={'c': pm2['code']}, allow_redirects=False)
ok(r.status_code == 404, 'after 30 wrong codes from one address (a made-up CF-Connecting-IP header does not hide it), that address gets the expired page for a while')
mf = open(os.path.join(P, 'data/applicant-code-misses.json')).read()
ok('203.0.113' not in mf and len(mf) < 2000, 'the counter keeps only real connection addresses, and stays small')
os.remove(os.path.join(P, 'data/applicant-code-misses.json'))
ok(requests.get(BASE + 'v.php', params={'c': pm2['code']}, allow_redirects=False).status_code == 302, 'once the time is up, the real code works again')

errs = open(os.path.join(rig, 'php-errors.log'), errors='replace').read() if os.path.exists(os.path.join(rig, 'php-errors.log')) else ''
ok(not re.search(r'Fatal|Parse error|Warning', errs), 'no PHP errors or warnings during the test')

print('%d passed, %d failed' % (ok_n, bad_n)); print('PASSED' if bad_n == 0 else 'FAILED'); sys.exit(0 if bad_n == 0 else 1)
