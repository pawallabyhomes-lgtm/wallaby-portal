#!/usr/bin/env python3
"""Change EM1, end to end on a test portal: group update and client message emails (subject, each person's own link,
who gets them, a document with a group update, the confirm step, Sent history) and a sign-in that lasts.

  python3 tests/e2e_em1.py <port> <rig dir>      prints PASSED or FAILED
"""
import base64, json, os, re, sys, time
import requests

port, rig = sys.argv[1], sys.argv[2]
P = os.path.join(rig, 'var/www/portal')
BASE = 'http://127.0.0.1:%s/' % port
JOB = os.path.join(P, 'data/rig-homes/job.json')
MAIL = os.path.join(rig, 'mail.log')
ok_n = 0; bad_n = 0
def ok(c, what):
    global ok_n, bad_n
    if c: ok_n += 1; print('  ok  ' + what)
    else: bad_n += 1; print('FAIL  ' + what)

def session(who):
    s = requests.Session()
    r = s.get(BASE + 'rigas', params={'e': who}); assert r.text.startswith('as '), r.text[:80]
    return s
def job(): return json.load(open(JOB))
def mails():
    raw = open(MAIL, encoding='utf-8', errors='replace').read() if os.path.exists(MAIL) else ''
    return [m for m in raw.split('\n.\n') if m.strip()]
def new_mails(before): return mails()[before:]
def hdr(m, name):
    head = m.split('\n\n', 1)[0] if '\n\n' in m else m.split('\r\n\r\n', 1)[0]
    x = re.search(r'^' + name + r': ?(.*)$', head, re.M | re.I)
    return x.group(1).strip() if x else None

# the test job: three clients on the client list (MC1 on), one team member, a document
open(os.path.join(P, 'data/mc1.json'), 'w').write(json.dumps({'mode': 'on'}))
files = os.path.join(P, 'data/rig-homes/files'); os.makedirs(files, exist_ok=True)
open(os.path.join(files, 'em1-plan-aa11.pdf'), 'wb').write(b'%PDF-1.4\n% made-up survey quote\n%%EOF\n')
j = job()
j['clients'] = [{'id': 'c1', 'name': 'Alex Rigtest', 'email': 'alex@rig.test', 'phone': '', 'role': 'owner', 'msgs': True},
                {'id': 'c2', 'name': 'Jordan Rigtest', 'email': 'jordan@rig.test', 'phone': '', 'role': 'owner', 'msgs': True},
                {'id': 'c3', 'name': 'Jonah Rigtest', 'email': 'jonah@rig.test', 'phone': '', 'role': 'owner', 'msgs': True}]
j['clients_seq'] = 3
j['sections'][1]['items'].append({'file': 'em1-plan-aa11.pdf', 'label': 'Survey quote', 'type': 'pdf', 'date': 'Dec 9, 2026', 'ts': int(time.time())})
sec1 = j['sections'][1]['id']
json.dump(j, open(JOB, 'w'))

owner = session('winston@rig.test')
page = owner.get(BASE + 'admin.php', params={'job': 'rig-homes', 'tab': 'updates'}).text
csrf = re.search(r'name="csrf" value="([^"]+)"', page).group(1)
form = re.search(r'<form method="post" id="em1-group">(.*?)</form>', page, re.S)
form = form.group(1) if form else ''
ok('name="to_client" value="1" checked' in form and re.search(r'name="mc1_up\[\]" value="c2" checked', form), 'group update: the owners are ticked at first')
ok(re.search(r'name="ids\[\]" value="tm_rig1"\s*>', form) is not None, 'group update: team members are not ticked at first')
ok('name="subject"' in form and 'required' not in re.search(r'<input type="text" name="subject"[^>]*>', form).group(0), 'group update: the subject can be left blank')
ok('name="doc"' in form and ('%s|em1-plan-aa11.pdf' % sec1) in form, 'group update: "Send a document with it" is there')
ok('This will go to:' in page, 'group update: the confirm step lists who it goes to')

def group(data):
    d = {'act': 'group_send', 'csrf': csrf, 'job': 'rig-homes', 'message': 'Hi Alex, the survey quotes are in. Have a look.'}
    d.update(data)
    return owner.post(BASE + 'admin.php', data=d, allow_redirects=True)

n = len(mails())
r = group({'subject': 'Survey quotes for 100 Rig Test Ln', 'to_client': '1', 'ids[]': ['tm_rig1']})
ok(len(mails()) == n and 'confirm' in r.text, 'without the confirm, nothing is sent')

n = len(mails())
r = group({'subject': 'Survey quotes for 100 Rig Test Ln', 'to_client': '1', 'mc1_up[]': ['c3'], 'ids[]': ['tm_rig1'], 'doc': '%s|em1-plan-aa11.pdf' % sec1, 'em1_ok': '1'})
got = new_mails(n)
ok(len(got) == 3, 'confirmed: one email to each person ticked (3)')
to = {hdr(m, 'To'): m for m in got}
ok(set(to) == {'alex@rig.test', 'jonah@rig.test', 'designer@rig.test'}, 'only the people ticked (Jordan was not)')
ok(all(hdr(m, 'Subject') == 'Survey quotes for 100 Rig Test Ln' for m in got), 'every email has the typed subject')
ca = to.get('alex@rig.test', ''); cj = to.get('jonah@rig.test', ''); tm = to.get('designer@rig.test', '')
want_c = 'http://127.0.0.1:%s/rig-homes?k=ckrighomes01' % port
ok((want_c + '&amp;me=c1' in ca or want_c + '&me=c1' in ca) and (want_c + '&amp;me=c3' in cj or want_c + '&me=c3' in cj), "each client's button and link are their own full link (job, key and who they are)")
ok('rig-homes?t=tkrighomes01&amp;me=tm_rig1' in tm or 'rig-homes?t=tkrighomes01&me=tm_rig1' in tm, "the team member's link opens the team page as that person")
ok(not re.search(r'127\.0\.0\.1:%s/b[a-z0-9]{2,6}["\s<]' % port, ''.join(got)), 'no short code link anywhere')
ok(all('filename="Survey quote.pdf"' in m and base64.b64encode(b'%PDF-1.4\n% made-up survey')[:20].decode() in m.replace('\n', '') for m in got), 'the document is attached to every email')
ok('Hi Jonah,' in cj and 'Hi Alex,' in ca, 'each client is greeted by their own first name')
s = job()['sends'][-1]
ok(s['subject'] == 'Survey quotes for 100 Rig Test Ln' and s['count'] == 3 and s.get('doc') == 'Survey quote' and any('Jonah' in x for x in s['to']), 'Sent history: subject, who, and the document')

# review B1: a client writes while a slow send is going out; their message must survive the send
import threading
fs = os.path.join(rig, 'fakesend.sh'); orig = open(fs).read()
open(fs, 'w').write('#!/bin/bash\nsleep 1\n' + orig.split('\n', 1)[1])
def client_writes():
    time.sleep(0.6)
    jj = job(); jj.setdefault('messages', []).append({'text': 'Written during the send', 'name': 'Alex Rigtest', 'date': 'Dec 9, 2026', 'from': 'client'}); json.dump(jj, open(JOB, 'w'))
th = threading.Thread(target=client_writes); th.start()
group({'subject': 'Slow send', 'to_client': '1', 'mc1_up[]': ['c2', 'c3'], 'em1_ok': '1'})
th.join(); open(fs, 'w').write(orig)
jj = job()
ok(any(m.get('text') == 'Written during the send' for m in jj.get('messages', [])) and jj['sends'][-1]['subject'] == 'Slow send', 'a message written during a slow send survives it, and the send is in Sent history')

n = len(mails())
group({'subject': '', 'to_client': '1', 'em1_ok': '1'})
got = new_mails(n)
ok(len(got) == 1 and hdr(got[0], 'Subject') == 'Project update - ' + job()['name'], 'a blank subject goes as "Project update - <job name>"')

j = job(); key = j['clientkey']; j['clientkey'] = ''; json.dump(j, open(JOB, 'w'))
n = len(mails())
r = group({'subject': 'Should not go', 'to_client': '1', 'ids[]': ['tm_rig1'], 'em1_ok': '1'})
ok(len(mails()) == n and 'No working portal link' in r.text, 'a client with no working link: NOTHING is sent (not even to the team member), and it says why')
j = job(); j['clientkey'] = key; json.dump(j, open(JOB, 'w'))

# Message the client: one owner only
page = owner.get(BASE + 'admin.php', params={'job': 'rig-homes', 'tab': 'updates'}).text
mbox = re.search(r'<input type="hidden" name="act" value="msg_reply">(.*?)</form>', page, re.S)
mbox = mbox.group(1) if mbox else ''
ok(all(re.search(r'name="mc1_to\[\]" value="%s" checked' % c, mbox) for c in ('c1', 'c2', 'c3')), 'Message the client: a tick box per owner, all ticked at first')
ok('every client on this job shares' in mbox, 'and it says the message also shows on the shared client page')
n = len(mails())
r = owner.post(BASE + 'admin.php', data={'act': 'msg_reply', 'csrf': csrf, 'job': 'rig-homes', 'reply': 'Jordan, the quote is ready.', 'mc1_form': '1', 'mc1_to[]': ['c2']}, allow_redirects=True)
got = new_mails(n)
ok(len(got) == 1 and hdr(got[0], 'To') == 'jordan@rig.test', 'sent to one owner only: only that owner gets the email')
ok(got and hdr(got[0], 'Subject') == 'New message about your project - ' + job()['name'], 'the client message email has the new subject')
s = job()['sends'][-1]
ok(s.get('kind') == 'message' and s['to'] == ['Jordan Rigtest'] and s['count'] == 1, 'Sent history: the client message, and who it was emailed to')
cp = session('alex@rig.test').get(BASE + 'rig-homes?k=ckrighomes01').text
ok('Jordan, the quote is ready.' in cp, 'the message shows on the shared client page (as Winston chose)')

# a sign-in that lasts: the cookie is kept on the device for 12 hours, and the session in the portal's own folder
r = requests.Session(); x = r.get(BASE + 'rigas', params={'e': 'winston@rig.test'})
ck = [c for c in r.cookies if c.name == 'WALLABYPORTAL']
ok(ck and ck[0].expires and ck[0].expires - time.time() > 11 * 3600, 'the sign-in cookie lasts 12 hours on the device')
sess_files = [f for d in [os.path.realpath(os.path.join(P, '../../wallaby-secure/sessions'))] if os.path.isdir(d) for f in os.listdir(d) if f.startswith('sess_')]
ok(len(sess_files) > 0, "sign-ins are kept in the portal's own folder (not the server's 24-minute one)")
a2 = r.get(BASE + 'admin.php')
ok(a2.status_code == 200 and 'type="password"' not in a2.text, 'still signed in on the next page')

# the confirm step in a real browser (when Playwright is installed)
try:
    from playwright.sync_api import sync_playwright
except Exception:
    sync_playwright = None
    print('  --  Playwright is not installed: the browser check is skipped')
if sync_playwright:
    with sync_playwright() as pw:
        b = pw.chromium.launch(); pg = b.new_page(viewport={'width': 1280, 'height': 1000}); errs = []; seen = []
        pg.on('pageerror', lambda e: errs.append(str(e)))
        pg.on('dialog', lambda d: (seen.append(d.message), d.dismiss()))
        pg.goto(BASE + 'rigas?e=winston@rig.test'); pg.goto(BASE + 'admin.php?job=rig-homes&tab=updates'); pg.wait_for_timeout(1200)
        n = len(mails())
        pg.fill('#em1-group textarea[name=message]', 'Browser test'); pg.click('#em1-group button'); pg.wait_for_timeout(800)
        ok(seen and seen[-1].startswith('This will go to:') and 'Alex Rigtest' in seen[-1] and 'Rig Designer' not in seen[-1] and 'Subject: Project update - ' in seen[-1], 'browser: Send update shows "This will go to:" with every name ticked and the subject')
        ok(len(mails()) == n, 'browser: pressing Cancel sends nothing')
        ok(not errs, 'browser: no script errors on the Updates tab')
        b.close()

err = os.path.join(rig, 'php-errors.log')
ok(not os.path.exists(err) or os.path.getsize(err) == 0, 'no PHP error logged')
print('\n%d passed, %d failed' % (ok_n, bad_n)); print('FAILED' if bad_n else 'PASSED'); sys.exit(1 if bad_n else 0)
