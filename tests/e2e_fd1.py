#!/usr/bin/env python3
"""Change FD1, end to end on a test portal: a job's link key alone (k=, t=, p=) opens nothing. Every door that served
files or took a client's press on the key alone now needs the browser to have come through the job page's sign-in:
ifile.php (files), roof_img.php (roof pictures), msgs.php (messages read), client_todo.php (tick a to-do),
dp1_api.php "I've sent it". Signed-in people and the office still get in exactly as before.

  python3 tests/e2e_fd1.py <port> <rig dir>      prints PASSED or FAILED
"""
import json, os, re, sys, time
import requests

port, rig = sys.argv[1], sys.argv[2]
P = os.path.join(rig, 'var/www/portal')
BASE = 'http://127.0.0.1:%s/' % port
HOST = '127.0.0.1:%s' % port
JOB = os.path.join(P, 'data/rig-homes/job.json')
ERRLOG = os.path.join(rig, 'php-errors.log')
ok_n = 0; bad_n = 0
def ok(c, what):
    global ok_n, bad_n
    if c: ok_n += 1; print('  ok  ' + what)
    else: bad_n += 1; print('FAIL  ' + what)
def session(who):
    s = requests.Session()
    if who:
        r = s.get(BASE + 'rigas', params={'e': who}); assert r.text.startswith('as '), r.text[:80]
    return s
def job(): return json.load(open(JOB))
def save(j): json.dump(j, open(JOB, 'w'))
SAME = {'Origin': 'http://' + HOST, 'Referer': 'http://' + HOST + '/rig-homes'}

# the test job: one document in each kind of shared folder, a roof picture, a to-do waiting on the client
j = job()
for sid, name, vis, f in (('rhfc01', 'Client papers', 'client', 'fd1-client.pdf'), ('rhft01', 'Team papers', 'team', 'fd1-team.pdf'),
                          ('rhfp01', 'Permit papers', 'permit', 'fd1-permit.pdf'), ('rhfa01', 'Everyone papers', 'all', 'fd1-all.pdf')):
    j['sections'].append({'id': sid, 'name': name, 'vis': vis, 'shown': 'show', 'items': [{'file': f, 'label': name, 'type': 'pdf', 'date': 'Dec 10, 2026', 'ts': int(time.time())}]})
    open(os.path.join(P, 'data/rig-homes/files', f), 'wb').write(b'%PDF-1.4\n% made-up\n%%EOF\n')
save(j)
open(os.path.join(P, 'data/rig-homes/roof-aerial.jpg'), 'wb').write(b'\xff\xd8\xff\xe0made-up-jpeg\xff\xd9')
tid = 't_0123456789'
todos = os.path.join(P, 'data/todos.json')
cur = json.load(open(todos)) if os.path.exists(todos) else []
cur = cur if isinstance(cur, list) else cur.get('todos', [])
cur.append({'id': tid, 'title': 'Pick your tile', 'job': 'rig-homes', 'client_vis': True, 'wait': 'client', 'done': False, 'who': 'client', 'created_ts': int(time.time())})
json.dump(cur, open(todos, 'w'))
def todo_done():
    for t in json.load(open(todos)):
        if t.get('id') == tid: return bool(t.get('done'))
    return None
def ifile(s, f, **key): return s.get(BASE + 'ifile.php', params=dict({'j': 'rig-homes', 'f': f}, **key)).status_code

# ---------------------------------------------------------------- nobody signed in, holding the link keys
anon = requests.Session()
for f, key in (('fd1-client.pdf', {'k': 'ckrighomes01'}), ('fd1-all.pdf', {'k': 'ckrighomes01'}), ('fd1-team.pdf', {'t': 'tkrighomes01'}),
               ('fd1-all.pdf', {'t': 'tkrighomes01'}), ('fd1-permit.pdf', {'p': 'pkrighomes01'}), ('fd1-all.pdf', {'p': 'pkrighomes01'})):
    ok(ifile(anon, f, **key) == 403, 'ifile: %s with only the %s key in the address is refused' % (f, list(key)[0]))
ok(anon.get(BASE + 'roof_img.php', params={'j': 'rig-homes', 't': 'aerial', 'k': 'ckrighomes01'}).status_code == 403, 'roof picture with only the client key is refused')
r = anon.post(BASE + 'msgs.php', data={'a': 'seen', 'j': 'rig-homes', 'k': 'ckrighomes01'})
ok(r.status_code == 403, 'messages: "the client read them" with only the key is refused')
r = anon.post(BASE + 'client_todo.php', data={'j': 'rig-homes', 'k': 'ckrighomes01', 'id': tid, 'act': 'done'}, headers=SAME, allow_redirects=False)
ok(r.status_code == 403 and todo_done() is False, "a client's to-do cannot be ticked with only the key")
r = anon.post(BASE + 'dp1_api.php', data={'act': 'sent', 'j': 'rig-homes', 'k': 'ckrighomes01', 'inv': 'x'}, headers=SAME, allow_redirects=False)
ok(r.status_code == 403, '"I\'ve sent it" with only the key is refused')
ok(anon.get(BASE + 'cfile.php', params={'j': 'rig-homes', 'f': 'fd1-client.pdf', 'k': 'ckrighomes01'}).status_code == 403, 'cfile was already closed to the key alone, and still is')

# a client signed in somewhere else (another job's page) gets nothing on this job either
casey = session('casey@rig.test')
casey.get(BASE + 'rig-pools', params={'k': 'ckrigpools01'})
ok(ifile(casey, 'fd1-client.pdf', k='ckrighomes01') == 403, "another job's client holding this job's key is refused")

# ---------------------------------------------------------------- signed in, through the page: as before
alex = session('alex@rig.test')
ok(alex.get(BASE + 'rig-homes', params={'k': 'ckrighomes01'}).status_code == 200, 'the client opens their project page')
ok(ifile(alex, 'fd1-client.pdf') == 200 and ifile(alex, 'fd1-all.pdf') == 200 and ifile(alex, 'fd1-team.pdf') == 200, 'the signed-in client still gets their files through ifile')
ok(ifile(alex, 'fd1-permit.pdf') == 403, 'but not the Inspector folder (as before)')
r = alex.get(BASE + 'roof_img.php', params={'j': 'rig-homes', 't': 'aerial'})
ok(r.status_code == 200 and r.content.startswith(b'\xff\xd8'), 'the signed-in client sees the roof picture')
r = alex.post(BASE + 'msgs.php', data={'a': 'seen', 'j': 'rig-homes', 'k': 'ckrighomes01'})
ok(r.status_code == 200 and r.json().get('ok') is True, 'the signed-in client marks their messages read')
r = alex.post(BASE + 'client_todo.php', data={'j': 'rig-homes', 'k': 'ckrighomes01', 'id': tid, 'act': 'done'}, headers=SAME, allow_redirects=False)
ok(r.status_code == 303 and todo_done() is True, 'the signed-in client ticks their to-do')
r = alex.post(BASE + 'dp1_api.php', data={'act': 'sent', 'j': 'rig-homes', 'k': 'ckrighomes01', 'inv': 'x'}, headers=SAME, allow_redirects=False)
ok(r.status_code == 303, '"I\'ve sent it" from the signed-in client goes through (back to their page)')
ok(alex.post(BASE + 'msgs.php', data={'a': 'seen', 'j': 'rig-homes', 'k': 'wrongkey'}).status_code == 403, 'the key must still be right, even signed in')

des = session('designer@rig.test')
ok(des.get(BASE + 'rig-homes', params={'t': 'tkrighomes01'}).status_code == 200, 'the team member opens the team page')
ok(ifile(des, 'fd1-team.pdf') == 200 and ifile(des, 'fd1-all.pdf') == 200, 'the signed-in team member still gets team and Everyone files')
ok(ifile(des, 'fd1-client.pdf') == 403, 'but not client-only files (as before)')
ok(des.get(BASE + 'roof_img.php', params={'j': 'rig-homes', 't': 'aerial', 'k': 'ckrighomes01'}).status_code == 403, 'a team member holding the client key does not get the roof picture')

owner = session('winston@rig.test')
ok(ifile(owner, 'fd1-permit.pdf') == 200 and ifile(owner, 'fd1-client.pdf') == 200, 'the office gets every file, as before')
ok(owner.get(BASE + 'roof_img.php', params={'j': 'rig-homes', 't': 'aerial'}).status_code == 200, 'the office sees the roof picture')

size = os.path.getsize(ERRLOG) if os.path.exists(ERRLOG) else 0
ok(size == 0, 'the PHP error log is empty' + ('' if not size else ': ' + open(ERRLOG).read()[:300]))
print('fd1: %d passed, %d failed' % (ok_n, bad_n))
print('PASSED' if not bad_n else 'FAILED')
sys.exit(1 if bad_n else 0)
