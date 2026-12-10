#!/usr/bin/env python3
"""THE CORE, part 1, end to end on a test portal: the access map. For every kind of folder (Everyone, Client only,
Client + team, Inspector; switched on and off; a document sent to the client in a message) and every audience
(client, team, inspector, office), it asks each door the same question: may this person have this document?
  page    does the job page list the folder?          cfile   the main file door
  cthumb  the preview door                           ifile   the second file door
and compares every answer with the one rulebook (core/access.php). It prints the map. A door that disagrees with the
rulebook fails the test (KNOWN lists any accepted exception; it is empty).

  python3 tests/e2e_core1.py <port> <rig dir>      prints PASSED or FAILED
"""
import json, os, re, subprocess, sys, time
import requests

port, rig = sys.argv[1], sys.argv[2]
P = os.path.join(rig, 'var/www/portal')
BASE = 'http://127.0.0.1:%s/' % port
JOB = os.path.join(P, 'data/rig-homes/job.json')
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
    s = requests.Session()
    r = s.get(BASE + 'rigas', params={'e': who}); assert r.text.startswith('as '), r.text[:80]
    return s

# ---- the folders: one document in each; a preview for each; two documents sent to the client in messages
FOLDERS = [('all', 'show'), ('client', 'show'), ('team', 'show'), ('permit', 'show'), ('all', 'hide'), ('client', 'hide'), ('team', 'hide'), ('permit', 'hide')]
j = json.load(open(JOB))
files = os.path.join(P, 'data/rig-homes/files'); thumbs = os.path.join(P, 'data/rig-homes/thumbs')
os.makedirs(thumbs, exist_ok=True)
DOCS = []
for vis, shown in FOLDERS:
    name = 'Map %s %s' % (vis, 'on' if shown == 'show' else 'off')
    f = 'map-%s-%s.pdf' % (vis, shown)
    items = [{'file': f, 'label': name, 'type': 'pdf', 'date': 'Dec 10, 2026', 'ts': int(time.time())}]
    DOCS.append((f, name, vis, shown, False))
    if vis in ('permit',) or (vis == 'team' and shown == 'hide'):
        sf = 'map-%s-%s-sent.pdf' % (vis, shown); items.append({'file': sf, 'label': name + ' sent', 'type': 'pdf', 'date': 'Dec 10, 2026', 'ts': int(time.time())})
        DOCS.append((sf, name, vis, shown, True))
        j.setdefault('messages', []).append({'from': 'owner', 'text': 'Have a look.', 'date': 'Dec 10, 2026', 'doc': {'shared': True, 'file': sf, 'label': name + ' sent'}})
    j['sections'].append({'id': 'mp' + vis[:2] + shown[:2], 'name': name, 'vis': vis, 'shown': shown, 'items': items})
for f, *_ in DOCS:
    open(os.path.join(files, f), 'wb').write(b'%PDF-1.4\n% made-up\n%%EOF\n')
    open(os.path.join(thumbs, f + '.jpg'), 'wb').write(b'\xff\xd8\xff\xe0made-up\xff\xd9')
# an inspector on the job (RL1 role) with a login
j['team'].append({'id': 'tm_insp', 'name': 'Ivy Inspects', 'role': 'Building inspector', 'role_id': 'inspector', 'email': 'insp@rig.test'})
json.dump(j, open(JOB, 'w'))
php("$u = user_ensure_job_person('insp@rig.test', 'Ivy Inspects', 'inspector'); user_update($u['id'], function($f){ $f['must_change'] = false; $f['link_user'] = true; return $f; });")

# ---- the rulebook's answers
rule = json.loads(php("$j = load_job('rig-homes'); $o = []; foreach (%s as $f) foreach (['client','team','inspector','office'] as $a) $o[$f][$a] = acc_can_open_file($j, $f, [$a]); echo json_encode($o);"
                      % ('[' + ','.join("'%s'" % d[0] for d in DOCS) + ']')))

# ---- each audience opens its own page first (that is what lets it into the file doors)
S = {'client': session('alex@rig.test'), 'team': session('designer@rig.test'), 'inspector': session('insp@rig.test'), 'office': session('winston@rig.test')}
PAGE = {'client': 'rig-homes?k=ckrighomes01', 'team': 'rig-homes?t=tkrighomes01', 'inspector': 'rig-homes?p=pkrighomes01'}
html = {}
for a, u in PAGE.items():
    r = S[a].get(BASE + u); ok(r.status_code == 200, '%s opens their page' % a); html[a] = r.text

def door(a, d, f):
    s = S[a]
    if d == 'page':
        if a == 'office': return None   # the office works in admin.php, not on a shared page
        return ('>' + [x for x in DOCS if x[0] == f][0][1] + '<') in html[a] or ('"' + [x for x in DOCS if x[0] == f][0][1] + '"') in html[a]
    if d == 'cfile':  return s.get(BASE + 'cfile.php', params={'j': 'rig-homes', 'f': f}).status_code == 200
    if d == 'cthumb': return s.get(BASE + 'cthumb.php', params={'j': 'rig-homes', 'f': f}).status_code == 200
    if d == 'ifile':  return s.get(BASE + 'ifile.php', params={'j': 'rig-homes', 'f': f}).status_code == 200

# Doors that disagree with the rulebook today. Part 2 moves the doors onto the rulebook and empties this list.
# Part 2 (10 Dec 2026) moved every file door onto the rulebook. Winston's rules: a switched-off folder is the
# office's only; a document sent to the client in a message opens for the client (never Internal).
KNOWN = set(l.strip() for l in '''
'''.strip().splitlines() if l.strip())

print('\n  THE ACCESS MAP  (Y = may open, . = may not; rulebook first, then page / cfile / cthumb / ifile)')
print('  %-34s %-16s %-16s %-16s %-16s' % ('document', 'client', 'team', 'inspector', 'office'))
found = []
for f, name, vis, shown, sent in DOCS:
    cells = []
    for a in ('client', 'team', 'inspector', 'office'):
        want = rule[f][a]; got = {d: door(a, d, f) for d in ('page', 'cfile', 'cthumb', 'ifile')}
        cell = ('Y' if want else '.') + ' ' + ''.join('-' if got[d] is None else ('Y' if got[d] else '.') for d in ('page', 'cfile', 'cthumb', 'ifile'))
        cells.append(cell)
        for d, g in got.items():
            if g is None: continue
            if d == 'page' and sent: continue       # a sent document is not a folder: the page shows it in Messages, not in its folder
            if g != want: found.append('%s %s %s' % (d, a, f))
    print('  %-34s %-16s %-16s %-16s %-16s' % (f + (' (sent)' if sent else ''), *cells))
print()
for x in found:
    if x in KNOWN: print('  known  ' + x)
# an agreement in the standard "Contract document" folder (switched off) still opens for the client; Sales off its jobs gets nothing
j = json.load(open(JOB))
j['sections'].append({'id': 'mpcontract', 'name': 'Contract document', 'vis': 'client', 'shown': 'hide',
    'items': [{'file': 'map-agree.pdf', 'label': 'Pool agreement', 'type': 'pdf', 'contract': 'pool', 'cver': 1, 'sig_req': True, 'ts': int(time.time())}]})
json.dump(j, open(JOB, 'w'))
open(os.path.join(files, 'map-agree.pdf'), 'wb').write(b'%PDF-1.4\n% made-up\n%%EOF\n')
open(os.path.join(thumbs, 'map-agree.pdf.jpg'), 'wb').write(b'\xff\xd8\xff\xe0made-up\xff\xd9')
ok(door('client', 'cfile', 'map-agree.pdf') and door('client', 'cthumb', 'map-agree.pdf'), 'the client opens their agreement (and its preview) from the switched-off Contract document folder')
ok(not door('team', 'cfile', 'map-agree.pdf'), 'the team does not')
sales = session('sales@rig.test')
ok(sales.get(BASE + 'cfile.php', params={'j': 'rig-homes', 'f': 'map-all-show.pdf'}).status_code in (403, 404) and sales.get(BASE + 'cthumb.php', params={'j': 'rig-homes', 'f': 'map-all-show.pdf'}).status_code in (403, 404), 'a Sales login gets no files from a job that is not theirs')
# Sales on its own job gets the office's files; taken off the job while signed in, it loses them at once
users = json.load(open(os.path.join(P, 'data/users.json')))
su = [u for u in (users if isinstance(users, list) else users.get('users', [])) if u.get('email') == 'sales@rig.test'][0]; uid = su['id']
su['brand'] = 'homes'; json.dump(users, open(os.path.join(P, 'data/users.json'), 'w'))   # a Homes salesperson (the test job is Homes)
j = json.load(open(JOB)); j['sales_uid'] = uid; json.dump(j, open(JOB, 'w'))
ok(sales.get(BASE + 'rig-homes', params={'k': 'ckrighomes01'}).status_code == 200, 'Sales opens its own job through the client link')
ok(sales.get(BASE + 'cfile.php', params={'j': 'rig-homes', 'f': 'map-all-hide.pdf'}).status_code == 200, 'Sales on its own job gets a switched-off folder file (office)')
j = json.load(open(JOB)); j.pop('sales_uid', None); json.dump(j, open(JOB, 'w'))
ok(all(sales.get(BASE + d, params={'j': 'rig-homes', 'f': 'map-all-hide.pdf'}).status_code in (403, 404) for d in ('cfile.php', 'cthumb.php', 'ifile.php')), 'Sales taken off the job while signed in: every door refuses at once')
ok(door('office', 'cfile', 'map-all-hide.pdf') and session('celine@rig.test').get(BASE + 'cfile.php', params={'j': 'rig-homes', 'f': 'map-all-hide.pdf'}).status_code == 200, 'the owner and staff still get every file')
ok(not [x for x in found if x not in KNOWN], 'every door agrees with the rulebook (apart from the known list): ' + ', '.join(x for x in found if x not in KNOWN))
ok(not [x for x in KNOWN if x not in found], 'every known disagreement is still there (when one is fixed, take it off the list): ' + ', '.join(x for x in KNOWN if x not in found))
print('core1: %d passed, %d failed' % (ok_n, bad_n))
print('PASSED' if not bad_n else 'FAILED')
sys.exit(1 if bad_n else 0)
