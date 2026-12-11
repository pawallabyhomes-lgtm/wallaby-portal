#!/usr/bin/env python3
"""Change ARC1, end to end on a test portal: Archive locks a job (Winston, 10 Dec 2026).

An archived job (Past clients and Lost are archived too) opens for nobody outside the office: not the client, the
second client, the team, the inspector, the crew page, a sub's bid or trade link, or a calendar feed. A browser that
was let in before the job was archived loses every door at once. In the office only an owner login opens it or brings
it back; staff and Sales do not see it at all. Bringing it back opens it again for everyone, as before.

  python3 tests/e2e_arc1.py <port> <rig dir>      prints PASSED or FAILED
"""
import json, os, re, subprocess, sys, time
import requests

port, rig = sys.argv[1], sys.argv[2]
P = os.path.join(rig, 'var/www/portal')
BASE = 'http://127.0.0.1:%s/' % port
HOST = '127.0.0.1:%s' % port
JOB = os.path.join(P, 'data/rig-homes/job.json')
ERRLOG = os.path.join(rig, 'php-errors.log')
MAILF = os.path.join(rig, 'mail.log')
SAME = {'Origin': 'http://' + HOST, 'Referer': 'http://' + HOST + '/rig-homes'}
ok_n = 0; bad_n = 0
def ok(c, what):
    global ok_n, bad_n
    if c: ok_n += 1; print('  ok  ' + what)
    else: bad_n += 1; print('FAIL  ' + what)
def php(code):
    cmd = ['php', '-d', 'opcache.enable=0', '-r', 'chdir(%r); ob_start(); require "lib.php"; ob_end_clean(); %s' % (P, code)]
    if os.geteuid() == 0: cmd = ['runuser', '-u', 'www-data', '--'] + cmd
    r = subprocess.run(cmd, capture_output=True, text=True, cwd=P)
    return r.stdout
def session(who):
    s = requests.Session()
    if who:
        r = s.get(BASE + 'rigas', params={'e': who}); assert r.text.startswith('as '), r.text[:80]
    return s
def job(): return json.load(open(JOB))
def save(j): json.dump(j, open(JOB, 'w'))
def mails():
    raw = open(MAILF, encoding='utf-8', errors='replace').read() if os.path.exists(MAILF) else ''
    return [m for m in raw.split('\n.\n') if m.strip()]
def csrf_of(html):
    m = re.search(r'name="csrf" value="([^"]+)"', html); return m.group(1) if m else ''
CLOSED = 'This project page is closed'
def closed(r): return r.status_code == 403 and CLOSED in r.text and 'name="email"' not in r.text and 'Rig Test Ln' not in r.text and 'Rigtest' not in r.text

# ---------------------------------------------------------------- the test job: a file in each kind of folder, an inspector,
# a to-do for the client, a Sales owner, a bid request out to a sub, a trade with its own link
j = job()
files = os.path.join(P, 'data/rig-homes/files'); thumbs = os.path.join(P, 'data/rig-homes/thumbs'); os.makedirs(thumbs, exist_ok=True)
for sid, name, vis, f in (('rhac01', 'Arc client', 'client', 'arc-client.pdf'), ('rhat01', 'Arc team', 'team', 'arc-team.pdf'),
                          ('rhap01', 'Arc permit', 'permit', 'arc-permit.pdf')):
    j['sections'].append({'id': sid, 'name': name, 'vis': vis, 'shown': 'show', 'items': [{'file': f, 'label': name, 'type': 'pdf', 'date': 'Dec 10, 2026', 'ts': int(time.time())}]})
for sec in j['sections']:
    if sec['id'] == 'rhph01': sec['items'].append({'file': 'arc-all.pdf', 'label': 'Arc everyone', 'type': 'pdf', 'date': 'Dec 10, 2026', 'ts': int(time.time())})
for f in ('arc-client.pdf', 'arc-team.pdf', 'arc-permit.pdf', 'arc-all.pdf'):
    open(os.path.join(files, f), 'wb').write(b'%PDF-1.4\n% made-up\n%%EOF\n')
    open(os.path.join(thumbs, f + '.jpg'), 'wb').write(b'\xff\xd8\xff\xe0made-up\xff\xd9')
j['team'].append({'id': 'tm_insp', 'name': 'Ivy Inspects', 'role': 'Building inspector', 'role_id': 'inspector', 'email': 'insp@rig.test'})
j['stage'] = 'active'
save(j)
php("$u = user_ensure_job_person('insp@rig.test', 'Ivy Inspects', 'inspector'); user_update($u['id'], function($f){ $f['must_change'] = false; $f['link_user'] = true; return $f; });")
UF = os.path.join(P, 'data/users.json'); users = json.load(open(UF))
ul = users if isinstance(users, list) else users.get('users', [])
su = [u for u in ul if u.get('email') == 'sales@rig.test'][0]; su['brand'] = 'homes'; json.dump(users, open(UF, 'w'))   # a Homes salesperson
j = job(); j['sales_uid'] = su['id']; save(j)
tid = 't_abc1000001'
todos = os.path.join(P, 'data/todos.json')
cur = json.load(open(todos)) if os.path.exists(todos) else []
cur = cur if isinstance(cur, list) else cur.get('todos', [])
cur.append({'id': tid, 'title': 'Pick your tile', 'job': 'rig-homes', 'client_vis': True, 'wait': 'client', 'done': False, 'who': 'client', 'created_ts': int(time.time())})
json.dump(cur, open(todos, 'w'))
BIDTOK = 'arcbidtoken0123456789'
php("require_once 'bid_lib.php'; $r = bid_blank(); $r['id'] = 'bid-20261210-arc1'; $r['status'] = 'sent'; $r['job'] = 'rig-homes'; $r['job_name'] = 'Rig job';"
    " $r['title'] = 'Deck'; $r['trade'] = 'Carpentry'; $r['due'] = date('Y-m-d', time() + 7 * 86400);"
    " $r['files'] = [['sec' => 'rhph01', 'file' => 'arc-all.pdf', 'label' => 'Plan', 'type' => 'pdf']];"
    " $r['recipients'] = [['partner' => '', 'name' => 'Pat Sub', 'email' => 'pat@rig.test', 'token_hash' => bid_token_hash('%s'), 'status' => 'sent']];"
    " save_bid($r); $i = bids_index(); $i[] = $r['id']; save_bids_index($i);" % BIDTOK)
TRTOK = 'a1' * 24
php("require_once 'trades_lib.php'; $j = load_job('rig-homes'); $t = trade_blank(); $t['trade'] = 'Carpentry'; $t['partner_name'] = 'Pat Sub'; $t['email'] = 'pat@rig.test';"
    " $t['token_hash'] = hash('sha256', '%s'); trade_put($j, $t); save_job($j);" % TRTOK)
TRID = [t for t in job().get('trades', []) if t.get('email') == 'pat@rig.test'][0]['id']
j = job(); j['quote'] = {'status': 'draft', 'line': 'arc', 'base': [{'label': 'Arc secret line', 'price': 12345, 'cost': 9000}]}; save(j)
PJOB = os.path.join(P, 'data/rig-pools/job.json')
LEDGER = os.path.join(P, 'data/costs/_ledger.json'); os.makedirs(os.path.dirname(LEDGER), exist_ok=True)
json.dump({'rows': {'qb:9001': {'key': 'qb:9001', 'qb_id': '9001', 'kind': 'cost', 'job': 'rig-homes', 'line': '', 'name': 'Lumber Co', 'amount': 500.0, 'date': '2026-12-01', 'memo': '', 'src': 'qb', 'decided': '', 'by': '', 'ts': 0, 'not': [], 'type': 'Bill', 'num': ''}}, 'updated': 0}, open(LEDGER, 'w'))
SUGF = os.path.join(P, 'data/todo_suggestions.json')
json.dump([{'id': 's_arc1', 'title': 'Arc suggestion', 'job': 'rig-homes', 'src': 'Claude', 'ts': int(time.time())}], open(SUGF, 'w'))
if os.geteuid() == 0:   # the test portal runs as www-data: what this test makes must stay writable for it
    import shutil as _sh
    for x in (os.path.dirname(LEDGER), LEDGER, SUGF): _sh.chown(x, 'www-data', 'www-data')
dp1on = php("echo (function_exists('dp1_on') && dp1_on()) ? '1' : '0';").strip() == '1'
CALTOK = php("echo function_exists('dp1_cal_token') ? dp1_cal_token(load_job('rig-homes')) : '';").strip()

def f(s, door, name): return s.get(BASE + door, params={'j': 'rig-homes', 'f': name}).status_code
def bid(s): return s.get(BASE + 'bid.php', params={'t': BIDTOK})
def bfile(s): return s.get(BASE + 'bfile.php', params={'t': BIDTOK, 'f': 0}).status_code
def trade(s): return s.get(BASE + 'trades_sub.php', params={'t': TRTOK}).status_code
def cal(s): return s.get(BASE + 'dp1_cal.php', params={'j': 'rig-homes', 't': CALTOK}).status_code
def admin_job(s): return s.get(BASE + 'admin.php', params={'job': 'rig-homes'})
def office_csrf(s): return csrf_of(s.get(BASE + 'admin.php').text) or csrf_of(s.get(BASE + 'admin.php', params={'job': 'rig-pools', 'tab': 'setup'}).text)
def trades_page(s): return s.get(BASE + 'trades.php', params={'job': 'rig-homes', 't': TRID}).status_code
def costs_seed(s): return s.post(BASE + 'costs.php', data={'act': 'seed', 'job': 'rig-homes', 'csrf': office_csrf(s)}).status_code
def todo_add(s, slug): return s.post(BASE + 'todos.php', data={'act': 'add', 'job': slug, 'title': 'Arc test to-do', 'csrf': office_csrf(s)}).status_code
def tpl_from(s): return s.post(BASE + 'todos.php', data={'act': 'tpl_from_job', 'job': 'rig-homes', 'name': 'Arc tpl', 'csrf': office_csrf(s)}).status_code
def sign_sheet(s): return s.get(BASE + 'sign.php', params={'j': 'rig-homes'}).status_code
def q_copy(s): return s.post(BASE + 'quote.php?job=rig-pools', data={'act': 'q_copy', 'src': 'rig-homes', 'job': 'rig-pools', 'csrf': office_csrf(s)}, allow_redirects=False).status_code
def archive(s, to):
    c = csrf_of(s.get(BASE + 'admin.php', params={'job': 'rig-pools', 'tab': 'setup'}).text)
    return s.post(BASE + 'admin.php', data={'act': 'job_archive', 'to': to, 'csrf': c, 'job': 'rig-homes'}, allow_redirects=False)
def sm1(s, to, **extra):
    c = csrf_of(s.get(BASE + 'admin.php', params={'job': 'rig-pools', 'tab': 'setup'}).text)
    return s.post(BASE + 'admin.php', data=dict({'act': 'sm1_move', 'to': to, 'csrf': c, 'job': 'rig-homes'}, **extra), allow_redirects=False)

# ---------------------------------------------------------------- before: everyone gets in, as today
alex = session('alex@rig.test'); jordan = session('jordan@rig.test'); des = session('designer@rig.test'); insp = session('insp@rig.test')
owner = session('winston@rig.test'); cel = session('celine@rig.test'); sales = session('sales@rig.test'); anon = requests.Session()
ok(alex.get(BASE + 'rig-homes', params={'k': 'ckrighomes01'}).status_code == 200, 'before: the client opens the project page')
ok(f(alex, 'cfile.php', 'arc-client.pdf') == 200 and f(alex, 'cthumb.php', 'arc-client.pdf') == 200 and f(alex, 'ifile.php', 'arc-all.pdf') == 200, 'before: the client opens files and previews (cfile, cthumb, ifile)')
ok(jordan.get(BASE + 'rig-homes', params={'k': 'ckrighomes01'}).status_code == 200, 'before: the second client opens the page')
ok(des.get(BASE + 'rig-homes', params={'t': 'tkrighomes01'}).status_code == 200 and f(des, 'cfile.php', 'arc-team.pdf') == 200, 'before: the team member opens the team page and a team file')
ok(insp.get(BASE + 'rig-homes', params={'p': 'pkrighomes01'}).status_code == 200 and f(insp, 'cfile.php', 'arc-permit.pdf') == 200, 'before: the inspector opens the inspector page and an inspector file')
ok(cel.get(BASE + 'rig-homes', params={'k': 'ckrighomes01'}).status_code == 200 and admin_job(cel).status_code == 200, 'before: staff opens the job in the office and views the client page')
ok(admin_job(sales).status_code == 200, 'before: Sales opens its own job')
ok(bid(anon).status_code == 200 and bfile(anon) == 200, "before: the sub's bid link and its drawing open")
ok(trade(anon) == 200, "before: the sub's trade page opens")
if dp1on: ok(cal(anon) == 200, "before: the client's calendar feed answers")
ok(trades_page(cel) == 200 and sign_sheet(cel) == 200, "before: staff opens the job's subcontract and its QR sign sheet")
costsOn = costs_seed(owner) == 200
if costsOn: ok(costs_seed(cel) == 200, "before: staff reads the job's costs")
ok(todo_add(cel, 'rig-homes') == 200, 'before: staff adds a to-do on the job')
# a sign-in link emailed while the job was open, used after it is archived
n0 = len(mails())
requests.Session().post(BASE + 'rig-homes?k=ckrighomes01', data={'act': 'job_link', 'email': 'alex@rig.test'})
m = re.search(r'signin\.php\?t=([a-f0-9]{64})', ''.join(mails()[n0:]))
OLDTOK = m.group(1) if m else ''
ok(OLDTOK != '', 'before: a sign-in link went out to the client')

# ---------------------------------------------------------------- staff archives it (archiving is allowed; bringing back is not)
r = archive(cel, '1')
ok(r.status_code in (302, 303) and job().get('archived') is True, 'staff archives the job')
ok(any('Archived and locked by Celine' in (a.get('text') or '') for a in job().get('activity', [])), 'the Activity says it was archived and locked, and by whom')

# ---------------------------------------------------------------- after: every door outside the owner is shut, at once
n = len(mails())
for who, s, q in (('the client', alex, {'k': 'ckrighomes01'}), ('the second client', jordan, {'k': 'ckrighomes01'}),
                  ('the team member', des, {'t': 'tkrighomes01'}), ('the inspector', insp, {'p': 'pkrighomes01'}),
                  ('nobody signed in, holding the client link', anon, {'k': 'ckrighomes01'}), ('the crew page (no key)', anon, {}),
                  ('staff viewing the client page', cel, {'k': 'ckrighomes01'}), ('Sales viewing the client page', sales, {'k': 'ckrighomes01'})):
    ok(closed(anon.get(BASE + 'rig-homes', params=q) if s is anon else s.get(BASE + 'rig-homes', params=q)), 'archived: %s gets the closed page (no sign-in box, no job name or address)' % who)
r = anon.post(BASE + 'rig-homes?k=ckrighomes01', data={'act': 'job_link', 'email': 'alex@rig.test'})
ok(closed(r), 'archived: asking for a sign-in link gets the closed page')
ok(len(mails()) == n, 'archived: no sign-in email went to anyone')
for who, s, name in (('client', alex, 'arc-client.pdf'), ('second client', jordan, 'arc-all.pdf'), ('team member', des, 'arc-team.pdf'),
                     ('inspector', insp, 'arc-permit.pdf'), ('staff', cel, 'arc-client.pdf'), ('Sales', sales, 'arc-all.pdf')):
    codes = [f(s, d, name) for d in ('cfile.php', 'cthumb.php', 'ifile.php')]
    ok(all(c in (403, 404) for c in codes), 'archived: the %s, let in before, gets no file at any door %s' % (who, codes))
r = alex.post(BASE + 'msgs.php', data={'a': 'seen', 'j': 'rig-homes', 'k': 'ckrighomes01'})
ok(r.status_code == 403, 'archived: the client cannot mark messages read')
r = alex.post(BASE + 'client_todo.php', data={'j': 'rig-homes', 'k': 'ckrighomes01', 'id': tid, 'act': 'done'}, headers=SAME, allow_redirects=False)
ok(r.status_code == 403 and not [t for t in json.load(open(todos)) if t.get('id') == tid][0].get('done'), 'archived: the client cannot tick a to-do')
r = alex.post(BASE + 'dp1_api.php', data={'act': 'sent', 'j': 'rig-homes', 'k': 'ckrighomes01', 'inv': 'x'}, headers=SAME, allow_redirects=False)
ok(r.status_code == 403, '''archived: the client cannot press "I've sent it"''')
ok(alex.get(BASE + 'cph_ics.php', params={'j': 'rig-homes'}).status_code in (403, 404), "archived: the client's Add to my calendar file is refused")
ok(closed(alex.get(BASE + 'sign_room.php', params={'j': 'rig-homes', 'k': 'ckrighomes01'})), 'archived: the signing room shows the closed page')
if dp1on: ok(cal(anon) == 404, "archived: the client's calendar feed stops")
r = bid(anon)
ok(r.status_code == 200 and 'This job is closed' in r.text and 'Send my price' not in r.text, "archived: the sub's bid link shows This job is closed")
ok(bfile(anon) == 404, "archived: the bid drawing is refused")
ok(trade(anon) == 404, "archived: the sub's trade page is refused")

r = admin_job(cel)
ok(r.status_code == 403 and 'archived' in r.text and 'owner' in r.text, 'archived: staff cannot open the job in the office, and is told why')
ok(admin_job(sales).status_code == 403, 'archived: Sales cannot open its own job')
ok('rig-homes' not in cel.get(BASE + 'admin.php').text and 'rig-pools' in cel.get(BASE + 'admin.php').text, "archived: it is off staff's Jobs page")
ok('rig-homes' not in cel.get(BASE + 'messages.php').text, "archived: it is off staff's Messages")
r = archive(cel, '0')
ok(r.status_code == 403 and job().get('archived') is True, 'archived: staff cannot bring it back')
ok(trades_page(cel) == 403 and trades_page(sales) == 403, "archived: staff and Sales cannot open the job's subcontracts")
if costsOn: ok(costs_seed(cel) == 403, "archived: staff cannot read or change the job's costs")
nt = len(json.load(open(todos)))
ta, tb = todo_add(cel, 'rig-homes'), todo_add(sales, 'rig-homes')
ok(ta == 403 and tb == 403 and len(json.load(open(todos))) == nt, 'archived: staff and Sales cannot add a to-do on it %s' % [ta, tb, nt, len(json.load(open(todos)))])
ok(tpl_from(cel) == 403, "archived: staff cannot copy its to-dos into a template")
if costsOn:
    r = cel.post(BASE + 'costs.php', data={'act': 'assign', 'key': 'qb:9001', 'job': 'rig-pools', 'csrf': office_csrf(cel)})
    ok(r.status_code == 403 and json.load(open(LEDGER))['rows']['qb:9001'].get('job') == 'rig-homes', "archived: staff cannot move a purchase off it")
r = cel.post(BASE + 'todos.php', data={'act': 'sug_accept', 'id': 's_arc1', 'csrf': office_csrf(cel)})
ok(r.status_code == 403 and any(x.get('id') == 's_arc1' for x in json.load(open(SUGF))), "archived: staff cannot accept a suggestion on it")
ok(sign_sheet(cel) == 403, "archived: staff cannot open its QR sign sheet")
before_q = json.load(open(PJOB)).get('quote')
q_copy(cel)
ok('Arc secret line' not in json.dumps(json.load(open(PJOB)).get('quote')), "archived: staff cannot copy its quote onto another job")
cl = php("require_once 'crew_lib.php'; [$j, $off] = wk_job_for(['role' => 'staff', 'email' => 'celine@rig.test', 'id' => 'x'], 'rig-homes'); echo $off ? 'off' : 'on';").strip()
ok(cl == 'off', 'archived: the crew app treats it as off-team (hours kept, nothing written to the job)')
r = anon.get(BASE + 'signin.php', params={'t': OLDTOK})
ok('Rig Test Ln' not in r.text and 'Rigtest' not in r.text, 'archived: an old sign-in link page does not name the job')
r = anon.post(BASE + 'signin.php', data={'t': OLDTOK, 'go': '1'}, allow_redirects=False)
ok(r.status_code == 403 and 'This project page is closed' in r.text, 'archived: using the old sign-in link says the project page is closed')
r = bid(anon)
ok('Questions? Call' in r.text and 'Prices were due' not in r.text, "archived: the bid link does not talk about a due day")
r = anon.get(BASE + 'trades_sub.php', params={'t': TRTOK})
ok('This job is closed' in r.text, "archived: the sub's trade page says the job is closed")

r = admin_job(owner)
ok(r.status_code == 200, 'archived: the owner opens the job in the office')
ok('archived and locked' in owner.get(BASE + 'admin.php', params={'job': 'rig-homes', 'tab': 'setup'}).text, 'archived: Job details says it is archived and locked, with Bring this job back')
ok('rig-homes' in owner.get(BASE + 'admin.php').text, "archived: it is still on the owner's Jobs page (Past clients)")
ok(owner.get(BASE + 'rig-homes', params={'k': 'ckrighomes01'}).status_code == 200, 'archived: the owner can still view the client page')
ok(f(owner, 'cfile.php', 'arc-client.pdf') == 200 and f(owner, 'ifile.php', 'arc-all.pdf') == 200, 'archived: the owner still opens its files')
r = archive(owner, '1')
ok(job().get('archived') is True, 'a second Archive press from an old page leaves it archived (it never undoes itself)')

# ---------------------------------------------------------------- bring it back: open again for everyone, as before
r = archive(owner, '0')
ok(r.status_code in (302, 303) and not job().get('archived'), 'the owner brings it back')
ok(alex.get(BASE + 'rig-homes', params={'k': 'ckrighomes01'}).status_code == 200 and f(alex, 'cfile.php', 'arc-client.pdf') == 200, 'back: the client opens the page and files again (still signed in)')
ok(des.get(BASE + 'rig-homes', params={'t': 'tkrighomes01'}).status_code == 200 and insp.get(BASE + 'rig-homes', params={'p': 'pkrighomes01'}).status_code == 200, 'back: the team member and the inspector open their pages again')
ok(admin_job(cel).status_code == 200 and admin_job(sales).status_code == 200, 'back: staff and Sales open it in the office again')
ok(bid(anon).status_code == 200 and 'This job is closed' not in bid(anon).text and bfile(anon) == 200 and trade(anon) == 200, "back: the sub's bid link, drawing and trade page open again")
if dp1on: ok(cal(anon) == 200, 'back: the calendar feed answers again')

# ---------------------------------------------------------------- Past client and Lost lock it too (Winston's pick)
r = sm1(owner, 'past')
ok(job().get('archived') is True and closed(alex.get(BASE + 'rig-homes', params={'k': 'ckrighomes01'})), 'moving it to Past clients archives and locks it')
r = sm1(owner, 'active')
ok(not job().get('archived') and alex.get(BASE + 'rig-homes', params={'k': 'ckrighomes01'}).status_code == 200, 'moving it back to In progress opens it again')
r = sm1(cel, 'lost', reason='price', reason_note='')
ok(job().get('archived') is True and job().get('lost') and closed(alex.get(BASE + 'rig-homes', params={'k': 'ckrighomes01'})), 'staff marks it Lost: archived and locked')
ok(sm1(cel, 'new').status_code == 403 and job().get('archived') is True, 'staff cannot reopen a Lost job')
r = sm1(owner, 'new')
ok(not job().get('archived') and alex.get(BASE + 'rig-homes', params={'k': 'ckrighomes01'}).status_code == 200, 'the owner reopens it as a New lead: open again')

# ---------------------------------------------------------------- speed: staff's Jobs page with many jobs (the archive rule reads every job once)
import shutil
base = job()
base['activity'] = [{'date': 'Dec 1, 2026', 'text': 'Padding line %d ' % i + 'x' * 300, 'who': 'You'} for i in range(150)]
made = []
for i in range(120):
    sl = 'rig-speed-%03d' % i; d = os.path.join(P, 'data', sl); os.makedirs(os.path.join(d, 'files'), exist_ok=True)
    jj = dict(base); jj['slug'] = sl; jj['name'] = 'Speed job %d' % i; jj['archived'] = (i % 10 == 0)
    json.dump(jj, open(os.path.join(d, 'job.json'), 'w')); made.append(sl)
idxf = os.path.join(P, 'data/jobs.json'); idx = json.load(open(idxf)); json.dump(idx + made, open(idxf, 'w'))
def timed(s, url):
    best = 99.0
    for _ in range(2):
        t0 = time.time(); s.get(BASE + url); best = min(best, time.time() - t0)
    return best
to, ts = timed(owner, 'admin.php'), timed(cel, 'admin.php')
tto, tts = timed(owner, 'today.php'), timed(cel, 'today.php')
print('  ..  122 jobs: Jobs page owner %.2fs, staff %.2fs; Today owner %.2fs, staff %.2fs' % (to, ts, tto, tts))
ok(ts < to * 2 + 0.6 and tts < tto * 2 + 0.6, "staff's Jobs page and Today stay about as quick as the owner's with 122 jobs")
ok('rig-speed-010' not in cel.get(BASE + 'admin.php').text and 'rig-speed-011' in cel.get(BASE + 'admin.php').text, "and staff's Jobs page still leaves the archived ones out")
json.dump(idx, open(idxf, 'w'))
for sl in made: shutil.rmtree(os.path.join(P, 'data', sl), ignore_errors=True)

size = os.path.getsize(ERRLOG) if os.path.exists(ERRLOG) else 0
ok(size == 0, 'the PHP error log is empty' + ('' if not size else ': ' + open(ERRLOG).read()[:400]))
print('arc1: %d passed, %d failed' % (ok_n, bad_n))
print('PASSED' if not bad_n else 'FAILED')
sys.exit(1 if bad_n else 0)
