#!/usr/bin/env python3
"""Change CORE3 (Part 4 of the core), end to end on a test portal: sign-in uses the one rulebook too.

One list of people (core/access.php acc_job_people) now feeds both the sign-in links and the door, so:
  - each person on the job who asks for a link gets one, and that link opens their own page;
  - someone not on the job gets no link;
  - a Team tab card whose role was deleted gets no link, and Winston is told why (not "not on this job");
  - the crew app counts only cards that open the team page (not an inspector's card).

  python3 tests/e2e_core3.py <port> <rig dir>      prints PASSED or FAILED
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
ok_n = 0; bad_n = 0
def ok(c, what):
    global ok_n, bad_n
    if c: ok_n += 1; print('  ok  ' + what)
    else: bad_n += 1; print('FAIL  ' + what)
def php(code):
    cmd = ['php', '-d', 'opcache.enable=0', '-r', 'chdir(%r); ob_start(); require "lib.php"; ob_end_clean(); %s' % (P, code)]
    if os.geteuid() == 0: cmd = ['runuser', '-u', 'www-data', '--'] + cmd
    return subprocess.run(cmd, capture_output=True, text=True, cwd=P).stdout
def job(): return json.load(open(JOB))
def save(j): json.dump(j, open(JOB, 'w'))
def mails():
    raw = open(MAILF, encoding='utf-8', errors='replace').read() if os.path.exists(MAILF) else ''
    return [m for m in raw.split('\n.\n') if m.strip()]
def mails_to(addr, since): return [m for m in mails()[since:] if re.search(r'^To:.*' + re.escape(addr), m, re.M | re.I)]

# ---------------------------------------------------------------- the people on the test job
j = job()
j['team'] += [{'id': 'tm_c3insp', 'name': 'Ivy Inspects', 'role': 'Building inspector', 'role_id': 'inspector', 'email': 'ivy3@rig.test'},
              {'id': 'tm_c3gone', 'name': 'Gone Role', 'role': 'Old role', 'role_id': 'no-such-role-c3', 'email': 'gone3@rig.test'}]
save(j)

PAGES = {'client': ('k', 'ckrighomes01'), 'team': ('t', 'tkrighomes01'), 'inspector': ('p', 'pkrighomes01')}
def ask(kind, email):
    q, key = PAGES[kind]
    return requests.Session().post(BASE + 'rig-homes?%s=%s&sicheck=1' % (q, key), data={'act': 'job_link', 'email': email})
def follow(mail_text):
    m = re.search(r'signin\.php\?t=([a-f0-9]{64})', mail_text)
    if not m: return None, None
    s = requests.Session()
    r = s.post(BASE + 'signin.php', data={'t': m.group(1), 'go': '1'}, allow_redirects=False)
    return s, r

# ---------------------------------------------------------------- 1. each person asks, gets a link, and the link opens their own page
for kind, email, page_q, who in (('client', 'alex@rig.test', 'k', 'the client'), ('team', 'designer@rig.test', 't', 'the team member'),
                                  ('inspector', 'ivy3@rig.test', 'p', "the inspector (Team tab card)")):
    n = len(mails())
    ask(kind, email)
    got = mails_to(email, n)
    ok(len(got) == 1, '%s asks on their page and gets one sign-in link' % who)
    if not got: continue
    s, r = follow(got[0])
    ok(r is not None and r.status_code in (302, 303), "%s's link signs them in" % who)
    q, key = PAGES[kind]
    page = s.get(BASE + 'rig-homes', params={q: key}) if s else None
    ok(page is not None and page.status_code == 200, "%s's link opens their own page (200; the sign-in wall answers 401)" % who)

# ---------------------------------------------------------------- 2. nobody else
n = len(mails())
ask('team', 'stranger3@rig.test')
ok(not mails_to('stranger3@rig.test', n), 'someone not on the job gets no link')
ok(any('stranger3@rig.test' in (a.get('text') or '') and 'not on this job' in (a.get('text') or '') for a in job().get('activity', [])), 'and Winston sees "not on this job"')
n = len(mails())
ask('inspector', 'designer@rig.test')
got = mails_to('designer@rig.test', n)
if got:
    s, r = follow(got[0])
    ins = s.get(BASE + 'rig-homes', params={'p': 'pkrighomes01'}) if s else None
    ok(ins is not None and ins.status_code in (401, 403), "a team member asking on the inspector page is not let into the inspector page")
else:
    ok(True, "a team member asking on the inspector page is not let into the inspector page (no link)")

# ---------------------------------------------------------------- 3. a card whose role was deleted
n = len(mails())
ask('team', 'gone3@rig.test')
ok(not mails_to('gone3@rig.test', n), 'a card whose role was deleted gets no link')
acts = [a.get('text') or '' for a in job().get('activity', []) if 'gone3@rig.test' in (a.get('text') or '')]
ok(any('role was deleted' in a for a in acts) and not any('not on this job' in a for a in acts), 'Winston is told the role was deleted, not "not on this job"')
owner_mail = [m for m in mails()[n:] if 'gone3@rig.test' in m]
ok(owner_mail and 'role was deleted' in owner_mail[-1], "the office email says the same")
todos = os.path.join(P, 'data/todos.json')
tl = json.load(open(todos)) if os.path.exists(todos) else []
tl = tl if isinstance(tl, list) else tl.get('todos', [])
ok(any('gone3@rig.test' in (t.get('title') or '') and 'no role' in (t.get('title') or '') for t in tl) or not os.path.exists(todos), 'the to-do says their card has no role')

# ---------------------------------------------------------------- 4. the crew app
cr = php("require_once 'crew_lib.php'; $j = load_job('rig-homes'); foreach (['designer@rig.test', 'ivy3@rig.test', 'gone3@rig.test'] as $e) echo $e, '=', wk_on_job(['id' => 'x', 'role' => 'crew', 'email' => $e], $j) ? 'on' : 'off', ' ';")
ok('designer@rig.test=on' in cr and 'ivy3@rig.test=off' in cr and 'gone3@rig.test=off' in cr, "the crew app: a team card is on the job; an inspector's card or a role-less card is not (%s)" % cr.strip())

size = os.path.getsize(ERRLOG) if os.path.exists(ERRLOG) else 0
ok(size == 0, 'the PHP error log is empty' + ('' if not size else ': ' + open(ERRLOG).read()[:400]))
print('core3: %d passed, %d failed' % (ok_n, bad_n))
print('PASSED' if not bad_n else 'FAILED')
sys.exit(1 if bad_n else 0)
