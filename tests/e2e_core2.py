#!/usr/bin/env python3
"""Change CORE2 (Part 3 of the core), end to end on a test portal: the job pages ask the one rulebook too.

  - A document Winston sends the client with a message opens for them from then on, previews and the message link
    too, even after its folder is switched off or it moves to the inspector folder (Winston's pick, 10 Dec 2026).
    Only an Internal folder takes it back. The team never gets it this way.
  - A team member uploads only into a folder on the team page (never Client only), a client only into one on theirs.
  - A sub's plans come only from folders the team page shows (never a switched-off one).
  - The client signs only what they may open.

  python3 tests/e2e_core2.py <port> <rig dir>      prints PASSED or FAILED
"""
import json, os, re, subprocess, sys, time
import requests

port, rig = sys.argv[1], sys.argv[2]
P = os.path.join(rig, 'var/www/portal')
BASE = 'http://127.0.0.1:%s/' % port
JOB = os.path.join(P, 'data/rig-homes/job.json')
ERRLOG = os.path.join(rig, 'php-errors.log')
ok_n = 0; bad_n = 0
def ok(c, what):
    global ok_n, bad_n
    if c: ok_n += 1; print('  ok  ' + what)
    else: bad_n += 1; print('FAIL  ' + what)
def php(code):
    cmd = ['php', '-d', 'opcache.enable=0', '-r', 'chdir(%r); ob_start(); require "lib.php"; ob_end_clean(); %s' % (P, code)]
    if os.geteuid() == 0: cmd = ['runuser', '-u', 'www-data', '--'] + cmd
    return subprocess.run(cmd, capture_output=True, text=True, cwd=P).stdout
def session(who):
    s = requests.Session(); r = s.get(BASE + 'rigas', params={'e': who}); assert r.text.startswith('as '), r.text[:80]; return s
def job(): return json.load(open(JOB))
def save(j): json.dump(j, open(JOB, 'w'))
def sec(j, sid): return [s for s in j['sections'] if s['id'] == sid][0]
def files_in(sid): return [i.get('file') for i in sec(job(), sid)['items']]

# ---------------------------------------------------------------- the test job
j = job()
files = os.path.join(P, 'data/rig-homes/files'); thumbs = os.path.join(P, 'data/rig-homes/thumbs'); os.makedirs(thumbs, exist_ok=True)
now = int(time.time())
def item(f, label, **kw): return dict({'file': f, 'label': label, 'type': 'pdf', 'date': 'Dec 10, 2026', 'ts': now}, **kw)
j['sections'] += [
    {'id': 'c2ev', 'name': 'C2 everyone', 'vis': 'all', 'shown': 'show', 'items': [item('c2-plain.pdf', 'Plain plan')]},
    {'id': 'c2cl', 'name': 'C2 client only', 'vis': 'client', 'shown': 'show', 'items': []},
    {'id': 'c2tm', 'name': 'C2 team on', 'vis': 'team', 'shown': 'show', 'items': [item('c2-team-on.pdf', 'Team plan shown')]},
    {'id': 'c2th', 'name': 'C2 team off', 'vis': 'team', 'shown': 'hide', 'items': [item('c2-team-off.pdf', 'Team plan switched off'),
                                                                                    item('c2-sign-off.pdf', 'Sign this, switched off', sig_req=True)]},
    {'id': 'c2in', 'name': 'C2 inspector', 'vis': 'permit', 'shown': 'show', 'items': []},
    {'id': 'c2ow', 'name': 'C2 internal', 'vis': 'owner', 'shown': 'show', 'items': []},
]
save(j)
for f in ('c2-plain.pdf', 'c2-team-on.pdf', 'c2-team-off.pdf', 'c2-sign-off.pdf'):
    open(os.path.join(files, f), 'wb').write(b'%PDF-1.4\n% made-up ' + f.encode() + b'\n%%EOF\n')   # each file says its own name, so a download can be told apart
    open(os.path.join(thumbs, f + '.jpg'), 'wb').write(b'\xff\xd8\xff\xe0made-up\xff\xd9')
TRTOK = 'c2' * 24
php("require_once 'trades_lib.php'; $j = load_job('rig-homes'); $t = trade_blank(); $t['trade'] = 'Carpentry'; $t['partner_name'] = 'Pat Sub'; $t['email'] = 'pat@rig.test';"
    " $t['token_hash'] = hash('sha256', '%s'); trade_put($j, $t); save_job($j);" % TRTOK)

owner = session('winston@rig.test'); alex = session('alex@rig.test'); des = session('designer@rig.test')
CP = lambda: alex.get(BASE + 'rig-homes', params={'k': 'ckrighomes01'}).text
TP = lambda: des.get(BASE + 'rig-homes', params={'t': 'tkrighomes01'}).text
def door(s, d, f): return s.get(BASE + d, params={'j': 'rig-homes', 'f': f}).status_code
def doors(s, f): return [door(s, d, f) for d in ('cfile.php', 'cthumb.php', 'ifile.php')]
def thumbs_listed(page): m = re.search(r'"thumbs":(\[[^\]]*\])', page); return json.loads(m.group(1)) if m else []
csrf = re.search(r'name="csrf" value="([^"]+)"', owner.get(BASE + 'admin.php', params={'job': 'rig-homes', 'tab': 'messages'}).text).group(1)
def send(text, ref): return owner.post(BASE + 'admin.php', data={'act': 'msg_reply', 'csrf': csrf, 'job': 'rig-homes', 'reply': text, 'doc': ref}, allow_redirects=False)

# ---------------------------------------------------------------- 1. a document sent the ordinary way keeps opening for the client
cp = CP()
ok(all(c == 200 for c in doors(alex, 'c2-plain.pdf')) and 'c2-plain.pdf' in thumbs_listed(cp), 'before: the client opens the Everyone plan, with its preview')
send('Here is the plan.', 'c2ev|c2-plain.pdf')
m = job()['messages'][-1]
ok(m.get('doc', {}).get('file') == 'c2-plain.pdf' and not m['doc'].get('shared'), 'an ordinary send (from a folder on their page)')
j = job(); sec(j, 'c2ev')['shown'] = 'hide'; save(j)
cp = CP()
ok(all(c == 200 for c in doors(alex, 'c2-plain.pdf')), 'folder switched off: the client still opens the sent plan at every door %s' % doors(alex, 'c2-plain.pdf'))
ok('c2-plain.pdf' in thumbs_listed(cp), 'folder switched off: its preview is still offered to the client')
ok('c2-plain.pdf' in cp and 'C2 everyone' not in cp, 'folder switched off: the message keeps its link; the folder itself is off their page')
ok(all(c in (403, 404) for c in doors(des, 'c2-plain.pdf')), 'the team does not get it (it was sent to the client only) %s' % doors(des, 'c2-plain.pdf'))
j = job(); it = sec(j, 'c2ev')['items'].pop(); sec(j, 'c2in')['items'].append(it); save(j)
ok(all(c == 200 for c in doors(alex, 'c2-plain.pdf')) and 'c2-plain.pdf' in CP(), 'moved to the inspector folder: the client still opens it, link and all')
j = job(); it = sec(j, 'c2in')['items'].pop(); sec(j, 'c2ow')['items'].append(it); save(j)
cp = CP()
ok(all(c in (403, 404) for c in doors(alex, 'c2-plain.pdf')) and 'c2-plain.pdf' not in cp and 'c2-plain.pdf' not in thumbs_listed(cp), 'moved to an Internal folder: gone for the client, link and preview too')
ok('c2-team-off.pdf' not in thumbs_listed(cp) and 'c2-team-on.pdf' in thumbs_listed(cp), "the client's previews: a switched-off folder's file is not offered, a shown one is")

# ---------------------------------------------------------------- 2. uploads only into a folder on your own page
dcsrf = des.get(BASE + 'rigcsrf').text.strip()
def team_up(sid, name):
    return des.post(BASE + 'rig-homes?t=tkrighomes01', data={'act': 'team_upload', 'csrf': dcsrf, 'member': 'tm_rig1', 'sec': sid},
                    files={'files[]': (name, b'%PDF-1.4\n%%EOF\n', 'application/pdf')})
r = team_up('c2cl', 'c2-by-team.pdf')
ok('not open for team uploads' in r.text and not files_in('c2cl'), 'a team member cannot upload into a Client only folder (by hand), nothing saved')
n = len(files_in('c2tm')); r = team_up('c2tm', 'c2-by-team-ok.pdf')
ok(len(files_in('c2tm')) == n + 1, 'a team member uploads into a Client + team folder, as before')
r = team_up('c2th', 'c2-by-team-off.pdf')
ok('not open for team uploads' in r.text and len(files_in('c2th')) == 2, 'nor into a switched-off folder')
acsrf = alex.get(BASE + 'rigcsrf').text.strip()
def client_up(sid, name):
    return alex.post(BASE + 'rig-homes?k=ckrighomes01', data={'act': 'client_upload', 'csrf': acsrf, 'sec': sid},
                     files={'files[]': (name, b'%PDF-1.4\n%%EOF\n', 'application/pdf')}, allow_redirects=False)
client_up('c2in', 'c2-by-client-insp.pdf'); client_up('c2th', 'c2-by-client-off.pdf')
ok(not files_in('c2in') and len(files_in('c2th')) == 2, 'the client cannot upload into the inspector folder or a switched-off one')
n = len(files_in('c2cl')); client_up('c2cl', 'c2-by-client.pdf')
ok(len(files_in('c2cl')) == n + 1, 'the client uploads into their Client only folder, as before')

# ---------------------------------------------------------------- 3. the sub's plans: only what the team page shows
got = b''.join(requests.get(BASE + 'trades_sub.php', params={'t': TRTOK, 'plan': k}).content for k in range(40))
ok(b'c2-team-on.pdf' in got and b'c2-team-off.pdf' not in got, "the sub's plans leave out a switched-off folder's files (a shown team folder's file is there)")

# ---------------------------------------------------------------- 4. the client signs only what they may open
sig = 'data:image/png;base64,' + __import__('base64').b64encode(b'\x89PNG\r\n\x1a\n' + b'\x00' * 40).decode()
r = alex.post(BASE + 'rig-homes?k=ckrighomes01', data={'act': 'client_approve', 'csrf': acsrf, 'sec': 'c2th', 'file': 'c2-sign-off.pdf', 'name': 'Alex Rig', 'sig': sig}, allow_redirects=False)
it = [i for i in sec(job(), 'c2th')['items'] if i['file'] == 'c2-sign-off.pdf'][0]
ok(not it.get('approval') and not it.get('approvals'), 'a document in a switched-off folder cannot be signed by hand')

# ---------------------------------------------------------------- 5. the pages still show the right folders
cp = CP(); tp = TP()
ok('C2 client only' in cp and 'C2 team on' in cp and 'C2 team off' not in cp and 'C2 inspector' not in cp and 'C2 internal' not in cp, "the client's page: their folders only")
ok('C2 team on' in tp and 'C2 client only' not in tp and 'C2 team off' not in tp and 'C2 inspector' not in tp, "the team page: the team's folders only")
ins = session('winston@rig.test').get(BASE + 'rig-homes', params={'p': 'pkrighomes01'}).text
ok('C2 inspector' in ins and 'C2 team on' not in ins and 'C2 internal' not in ins, 'the inspector page (the owner looking): Inspector folders only')
ocp = owner.get(BASE + 'rig-homes', params={'k': 'ckrighomes01'}).text
ok('C2 team off' in ocp and 'C2 internal' not in ocp, 'the owner viewing the client page also sees the switched-off folder, never Internal')

size = os.path.getsize(ERRLOG) if os.path.exists(ERRLOG) else 0
ok(size == 0, 'the PHP error log is empty' + ('' if not size else ': ' + open(ERRLOG).read()[:400]))
print('core2: %d passed, %d failed' % (ok_n, bad_n))
print('PASSED' if not bad_n else 'FAILED')
sys.exit(1 if bad_n else 0)
