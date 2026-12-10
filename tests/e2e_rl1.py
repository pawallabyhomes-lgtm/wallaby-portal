#!/usr/bin/env python3
"""Change RL1, end to end on a test portal: team roles. Setup > Team roles (owner only), the role picker on the Team
tab, and what a role decides: the page a person opens (team page or inspector page), uploads, team emails, their own
sign-in link, and that people with no role keep exactly what they had.

  python3 tests/e2e_rl1.py <port> <rig dir>      prints PASSED or FAILED
"""
import json, os, re, sys, time
import requests

port, rig = sys.argv[1], sys.argv[2]
P = os.path.join(rig, 'var/www/portal')
BASE = 'http://127.0.0.1:%s/' % port
JOB = os.path.join(P, 'data/rig-homes/job.json')
ROLES = os.path.join(P, 'data/roles.json')
MAIL = os.path.join(rig, 'mail.log')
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
def mails():
    raw = open(MAIL, encoding='utf-8', errors='replace').read() if os.path.exists(MAIL) else ''
    return [m for m in raw.split('\n.\n') if m.strip()]
def hdr(m, name):
    head = m.split('\n\n', 1)[0] if '\n\n' in m else m.split('\r\n\r\n', 1)[0]
    x = re.search(r'^' + name + r': ?(.*)$', head, re.M | re.I)
    return x.group(1).strip() if x else None
def csrf_of(html):
    m = re.search(r'name="csrf" value="([^"]+)"', html); return m.group(1) if m else ''
def member(name):
    for t in job().get('team', []):
        if t.get('name') == name: return t
    return None
PHPERR = re.compile(r'<b>(Warning|Notice|Fatal error|Deprecated|Parse error)</b>|Uncaught ')

# the test job: an Inspector folder and a Project team folder, each with a document
j = job()
for sid, name, vis, f, shown in (('rhpm01', 'Permitted plans', 'permit', 'rl1-permit-plan.pdf', 'show'), ('rhtm01', 'Civil drawings', 'team', 'rl1-civil.pdf', 'show'),
                                  ('rhhd01', 'Old drafts', 'team', 'rl1-hidden.pdf', 'hide'), ('rhpx01', 'Old permit set', 'permit', 'rl1-permit-old.pdf', 'hide')):
    j['sections'].append({'id': sid, 'name': name, 'vis': vis, 'shown': shown, 'items': [{'file': f, 'label': name + ' set', 'type': 'pdf', 'date': 'Dec 10, 2026', 'ts': int(time.time())}]})
    open(os.path.join(P, 'data/rig-homes/files', f), 'wb').write(b'%PDF-1.4\n% made-up\n%%EOF\n')
for sec in j['sections']:
    if sec['id'] == 'rhph01': sec['items'].append({'file': 'rl1-everyone.pdf', 'label': 'Everyone set', 'type': 'pdf', 'date': 'Dec 10, 2026', 'ts': int(time.time())})
open(os.path.join(P, 'data/rig-homes/files', 'rl1-everyone.pdf'), 'wb').write(b'%PDF-1.4\n% made-up\n%%EOF\n')
save(j)

owner = session('winston@rig.test')

# ---------------------------------------------------------------- Setup > Team roles
r = owner.get(BASE + 'roles.php')
ok(r.status_code == 200 and '<h1>Team roles</h1>' in r.text and not PHPERR.search(r.text), 'Setup > Team roles opens for the owner')
ok('Building inspector' in r.text and 'City / permitting' in r.text and 'Civil engineer' in r.text, 'the starting list has the usual roles, the inspector and the city')
ok(r.text.index('Building inspector') > r.text.index('Inspector page</div>'), 'the inspector and the city are listed under Inspector page')
ok('href="roles.php"' in owner.get(BASE + 'admin.php').text, 'the Setup menu has Team roles for the owner')
for who in ('celine@rig.test', 'sales@rig.test'):
    s = session(who)
    ok(s.get(BASE + 'roles.php', allow_redirects=False).status_code == 403, '%s cannot open Team roles' % who.split('@')[0])
    ok('href="roles.php"' not in s.get(BASE + 'admin.php').text, '%s has no Team roles in the menu' % who.split('@')[0])
ok(requests.get(BASE + 'roles.php', allow_redirects=False).status_code in (302, 401, 403) or 'type="password"' in requests.get(BASE + 'roles.php').text, 'nobody signed in cannot open Team roles')

csrf = csrf_of(owner.get(BASE + 'roles.php').text)
before = open(ROLES).read() if os.path.exists(ROLES) else ''
owner.post(BASE + 'roles.php', data={'act': 'save', 'name': 'Should not save', 'page': 'team'})
ok((open(ROLES).read() if os.path.exists(ROLES) else '') == before, 'a change with no csrf token is refused')

r = owner.post(BASE + 'roles.php', data={'act': 'save', 'csrf': csrf, 'id': '', 'name': 'Pool engineer', 'page': 'team', 'mail': '1'})
roles = {x['id']: x for x in json.load(open(ROLES))['roles']}
pe = roles.get('pool-engineer')
ok(pe and pe['page'] == 'team' and pe['upload'] is False and pe['mail'] is True, 'add a role: Pool engineer, team page, no uploads, team emails')
ok('Added Pool engineer' in r.text, 'and it says so')
r = owner.post(BASE + 'roles.php', data={'act': 'save', 'csrf': csrf, 'id': '', 'name': 'pool ENGINEER', 'page': 'team'})
ok('already a role called Pool engineer' in r.text and len(json.load(open(ROLES))['roles']) == len(roles), 'a second role with the same name is refused')
r = owner.post(BASE + 'roles.php', data={'act': 'save', 'csrf': csrf, 'id': '', 'name': '  ', 'page': 'team'})
ok('Give the role a name first' in r.text, 'a role needs a name')
owner.post(BASE + 'roles.php', data={'act': 'save', 'csrf': csrf, 'id': 'pool-engineer', 'name': 'Pool engineer', 'page': 'inspector', 'upload': '1', 'mail': '1'})
pe = {x['id']: x for x in json.load(open(ROLES))['roles']}['pool-engineer']
ok(pe['page'] == 'inspector' and pe['upload'] is False and pe['mail'] is False, 'an inspector-page role never uploads and never gets team emails, whatever is ticked')
owner.post(BASE + 'roles.php', data={'act': 'save', 'csrf': csrf, 'id': 'pool-engineer', 'name': 'Pool engineer', 'page': 'team', 'upload': '1', 'mail': '1'})
owner.post(BASE + 'roles.php', data={'act': 'move', 'csrf': csrf, 'id': 'pool-engineer', 'dir': 'up'})
ids = [x['id'] for x in json.load(open(ROLES))['roles']]
ok(ids[-2:] == ['pool-engineer', 'city'], 'a role moves up the list')
r = owner.post(BASE + 'roles.php', data={'act': 'off', 'csrf': csrf, 'id': 'pool-engineer'})
ok({x['id']: x for x in json.load(open(ROLES))['roles']}['pool-engineer'].get('off') is True and 'is turned off' in r.text, 'a role can be turned off')
team = owner.get(BASE + 'admin.php', params={'job': 'rig-homes', 'tab': 'team'}).text
ok('value="pool-engineer"' not in team, 'a turned-off role is not in the Team tab picker')
owner.post(BASE + 'roles.php', data={'act': 'on', 'csrf': csrf, 'id': 'pool-engineer'})
ok('value="pool-engineer"' in owner.get(BASE + 'admin.php', params={'job': 'rig-homes', 'tab': 'team'}).text, 'turned back on, it is in the picker again')

# ---------------------------------------------------------------- the Team tab
team = owner.get(BASE + 'admin.php', params={'job': 'rig-homes', 'tab': 'team'}).text
ok(not PHPERR.search(team), 'the Team tab shows no PHP error')
ok('No role yet' in team and 'No role yet (team page, as before)' in team, 'someone added before roles shows "No role yet", and keeps the team page')
ok(re.search(r'<select name="role_id" class="rl1-pick"', team) and '<optgroup label="Inspector page">' in team, 'the Team tab has a role picker, grouped by page')
csrf = csrf_of(team)
def team_post(data):
    d = {'csrf': csrf, 'job': 'rig-homes'}; d.update(data)
    return owner.post(BASE + 'admin.php', data=d, allow_redirects=True)

r = team_post({'act': 'team_add', 'name': 'Sam Cityhall', 'role_id': 'city', 'role': 'City manager', 'email': 'city@rig.test', 'keep': ''})
c = member('Sam Cityhall')
ok(c and c.get('role_id') == 'city' and c.get('role') == 'City manager', 'add someone with the City / permitting role and their own title')
ok('as City / permitting (Inspector page)' in r.text, 'the message names the role and the page')
r = team_post({'act': 'team_add', 'name': 'Pat Inspects', 'role_id': 'inspector', 'role': '', 'email': 'inspector@rig.test', 'keep': ''})
pi = member('Pat Inspects')
ok(pi and pi.get('role_id') == 'inspector' and pi.get('role') == 'Building inspector', 'no title typed: the title is the role name')
r = team_post({'act': 'team_add', 'name': 'Casey Civil', 'role': 'Civil Engineer, PE', 'email': 'civil@rig.test', 'keep': ''})
cc = member('Casey Civil')
ok(cc and cc.get('role_id') == 'civil', 'an older form with no role picker: the role is worked out from the title')
team = owner.get(BASE + 'admin.php', params={'job': 'rig-homes', 'tab': 'team'}).text
ok('On the inspector page' in team and team.index('Sam Cityhall') > team.index('On the inspector page') > team.index('Rig Designer'), 'the Team tab lists the team page people, then the inspector page people')
ok('Inspector page</span>' in team and 'No uploads' not in team.split('On the inspector page')[0].split('Casey Civil')[-1], 'each card shows its tags (role, page, uploads, emails)')

# ---------------------------------------------------------------- the inspector page and the team page
# Sam's own link: emails a sign-in link by itself, which opens the inspector page as Sam
n = len(mails())
anon = requests.Session()
r = anon.get(BASE + 'rig-homes', params={'p': 'pkrighomes01', 'me': c['id']})
got = mails()[n:]
ok(r.status_code == 401 and len(got) == 1 and hdr(got[0], 'To') == 'city@rig.test', "Sam's own inspector link emails Sam a sign-in link")
tok = re.search(r'signin\.php\?t=([a-f0-9]{64})', got[0] if got else '')
ok(tok is not None and 'permitting page' in (got[0] if got else ''), 'the email is for the permitting page')
r = anon.get(BASE + 'signin.php', params={'t': tok.group(1) if tok else ''}, allow_redirects=False)
if r.status_code == 200 and 'name="t"' in r.text:   # a landing page that asks for a press first
    r = anon.post(BASE + 'signin.php', data={'t': tok.group(1), 'go': '1'}, allow_redirects=False)
loc = r.headers.get('Location', '')
ok('?p=pkrighomes01' in loc and ('me=' + c['id']) in loc, 'the sign-in link lands on the inspector page, as Sam')
r = anon.get(BASE + 'rig-homes', params={'p': 'pkrighomes01', 'me': c['id']})
ok(r.status_code == 200 and 'Permitted plans' in r.text and 'Civil drawings' not in r.text and 'Photos' not in r.text, 'Sam sees only the Inspector folder')
ok(not PHPERR.search(r.text), 'the inspector page shows no PHP error')
ok(any('Sam Cityhall opened the permitting page' in (a.get('text') or '') for a in job().get('activity', [])), 'Activity names Sam on the permitting page')
r = anon.get(BASE + 'rig-homes', params={'t': 'tkrighomes01'})
ok(r.status_code == 401 and 'Civil drawings' not in r.text, 'Sam cannot open the team page')
r = anon.get(BASE + 'rig-homes', params={'k': 'ckrighomes01'})
ok(r.status_code == 401, 'or the client page')
ok(anon.get(BASE + 'rig-homes').status_code == 401, 'or the crew page (no key)')
# the file doors: only the Inspector folder, switched on
def door(s, f): return s.get(BASE + 'cfile.php', params={'j': 'rig-homes', 'f': f}).status_code
ok(door(anon, 'rl1-permit-plan.pdf') == 200, 'Sam can open the Inspector document')
ok(door(anon, 'rl1-civil.pdf') in (403, 404), 'Sam cannot download a Client + team document by its address')
ok(door(anon, 'rl1-everyone.pdf') in (403, 404), 'or an "Everyone" document (the inspector page does not show those)')
ok(door(anon, 'rl1-hidden.pdf') in (403, 404) and door(anon, 'rl1-permit-old.pdf') in (403, 404), 'or anything in a folder that is switched off')
ok(anon.get(BASE + 'cthumb.php', params={'j': 'rig-homes', 'f': 'rl1-civil.pdf'}).status_code in (403, 404), 'the preview door refuses the team document too')
ok(anon.get(BASE + 'ifile.php', params={'j': 'rig-homes', 'f': 'rl1-civil.pdf'}).status_code in (403, 404), 'and so does the other file door (ifile)')
ok(anon.get(BASE + 'ifile.php', params={'j': 'rig-homes', 'f': 'rl1-everyone.pdf'}).status_code in (403, 404), 'ifile does not give Sam "Everyone" documents either')

# the shared inspector link with two people on it does not guess who to email
n = len(mails())
r = requests.get(BASE + 'rig-homes', params={'p': 'pkrighomes01'})
ok(r.status_code == 401 and len(mails()) == n, 'the shared inspector link with two people on it emails nobody by itself')
r = requests.post(BASE + 'rig-homes?p=pkrighomes01', data={'act': 'job_link', 'email': 'inspector@rig.test'})
got = mails()[n:]
ok(len(got) == 1 and hdr(got[0], 'To') == 'inspector@rig.test', 'typing their email on the inspector sign-in sends Pat their own link')
n2 = len(mails()); requests.post(BASE + 'rig-homes?p=pkrighomes01', data={'act': 'job_link', 'email': 'nobody@rig.test'})
ok(not any(hdr(m, 'To') == 'nobody@rig.test' for m in mails()[n2:]), 'an email not on the job gets nothing (the office is told, as before)')

# the team page: Sam is not on it; Casey and the designer are
des = session('designer@rig.test')
tp = des.get(BASE + 'rig-homes', params={'t': 'tkrighomes01'})
ok(tp.status_code == 200 and 'Civil drawings' in tp.text and 'Permitted plans' not in tp.text, 'the designer (no role) still opens the team page, as before')
ok('Sam Cityhall' not in tp.text and 'Pat Inspects' not in tp.text, 'the team page does not list the people on the inspector page')
ok('Casey Civil' in tp.text, 'it lists the other team page people')
cl = session('alex@rig.test').get(BASE + 'rig-homes', params={'k': 'ckrighomes01'})
ok(cl.status_code == 200 and 'Sam Cityhall' not in cl.text and 'Rig Designer' in cl.text, "the client's Project team list leaves out the inspector page people")
ok(re.search(r'name="act" value="team_upload"', tp.text) is not None, 'the designer (no role) still has an upload box')

# the designer's role changes: inspector page, then a team role with no uploads and no team emails
ok(door(des, 'rl1-civil.pdf') == 200, 'the designer can download the Client + team document')
r = team_post({'act': 'team_upd', 'i': '0', 'name': 'Rig Designer', 'role_id': 'inspector', 'role': 'Designer', 'co': '', 'phone': '', 'email': 'designer@rig.test'})
ok(job()['team'][0].get('role_id') == 'inspector' and 'They open the inspector page now' in r.text, 'change a role on the card, and it says what changed')
ok(door(des, 'rl1-civil.pdf') in (403, 404), 'at once, while still signed in: the team document is refused')
ok(des.get(BASE + 'rig-homes', params={'t': 'tkrighomes01'}).status_code == 401, 'at once: the team page is closed to them')
ok(des.get(BASE + 'rig-homes', params={'p': 'pkrighomes01'}).status_code == 200, 'and the inspector page is open')
csrf = csrf_of(owner.get(BASE + 'roles.php').text)
owner.post(BASE + 'roles.php', data={'act': 'save', 'csrf': csrf, 'id': '', 'name': 'Viewer', 'page': 'team'})
r = team_post({'act': 'team_upd', 'i': '0', 'name': 'Rig Designer', 'role_id': 'viewer', 'role': 'Designer', 'co': '', 'phone': '', 'email': 'designer@rig.test'})
ok(job()['team'][0].get('role_id') == 'viewer', 'a team page role with no uploads and no team emails')
tp = des.get(BASE + 'rig-homes', params={'t': 'tkrighomes01'})
ok(tp.status_code == 200 and 'Civil drawings' in tp.text, 'they open the team page again')
ok(re.search(r'name="act" value="team_upload"', tp.text) is None, 'with no upload box')
dcsrf = des.get(BASE + 'rigcsrf').text.strip()
r = des.post(BASE + 'rig-homes?t=tkrighomes01', data={'act': 'team_upload', 'csrf': dcsrf, 'member': 'tm_rig1', 'sec': 'rhtm01'},
             files={'files[]': ('x.pdf', b'%PDF-1.4\n%%EOF\n', 'application/pdf')})
ok('does not upload documents' in r.text and len([i for s in job()['sections'] if s['id'] == 'rhtm01' for i in s['items']]) == 1, 'an upload by hand is refused, and nothing is saved')
team = owner.get(BASE + 'admin.php', params={'job': 'rig-homes', 'tab': 'team'}).text
ok('No uploads' in team and 'No team emails' in team, 'the card says No uploads and No team emails')

# team emails follow the role
n = len(mails())
team_post({'act': 'team_reply', 'reply': 'Survey is in.'})
to = sorted(hdr(m, 'To') for m in mails()[n:])
ok(to == ['civil@rig.test'], 'a team note emails only the team page people whose role gets team emails (%s)' % ', '.join(to))

# no role: back to as before
r = team_post({'act': 'team_upd', 'i': '0', 'name': 'Rig Designer', 'role_id': 'team', 'role': 'Designer', 'co': '', 'phone': '', 'email': 'designer@rig.test'})
tp = des.get(BASE + 'rig-homes', params={'t': 'tkrighomes01'})
ok(re.search(r'name="act" value="team_upload"', tp.text) is not None, 'Team member role: uploads again')

# their own links: Share tab, group update
sh = owner.get(BASE + 'admin.php', params={'job': 'rig-homes', 'tab': 'share'})
ok(sh.status_code == 200 and not PHPERR.search(sh.text), 'the Share tab opens')
links = json.load(open(os.path.join(P, 'data/links.json')))
ok(any(v.get('aud') == 'permit' and v.get('member') == c['id'] for v in links.values()), "Sam's own short link opens the inspector page")
code = next((k for k, v in links.items() if v.get('aud') == 'permit' and v.get('member') == c['id']), '')
r = anon.get(BASE + code)
ok(r.status_code == 200 and 'Permitted plans' in r.text, 'and it works for Sam')
up = owner.get(BASE + 'admin.php', params={'job': 'rig-homes', 'tab': 'updates'}).text
ucsrf = csrf_of(up)
n = len(mails())
owner.post(BASE + 'admin.php', data={'act': 'group_send', 'csrf': ucsrf, 'job': 'rig-homes', 'message': 'Hi Sam, the plans are in.', 'subject': 'Plans', 'ids[]': [c['id']], 'em1_ok': '1'})
got = mails()[n:]
ok(len(got) == 1 and hdr(got[0], 'To') == 'city@rig.test' and ('rig-homes?p=pkrighomes01&amp;me=' + c['id'] in got[0] or 'rig-homes?p=pkrighomes01&me=' + c['id'] in got[0]), "a group update to Sam carries Sam's own inspector link")

# Who sees what (docmove) and the owner's "view as" list leave the inspector page people out
dm = owner.get(BASE + 'docmove.php', params={'a': 'list', 'j': 'rig-homes'})
ok(dm.status_code == 200 and 'Sam Cityhall' not in dm.text and 'Casey Civil' in dm.text, 'Who sees what lists only the team page people')
vt = owner.get(BASE + 'rig-homes', params={'t': 'tkrighomes01'}).text
tv = re.search(r'window\.WP_TEAMVIEW=(\{.*?\});', vt)
ok(tv is not None and 'Sam Cityhall' not in tv.group(1) and 'Casey Civil' in tv.group(1), 'the owner\'s "view the team page as" list leaves them out')

# the old permitting address on a job still opens the inspector page
j = job(); j['permit_email'] = 'oldcity@rig.test'; save(j)
n = len(mails())
requests.post(BASE + 'rig-homes?p=pkrighomes01', data={'act': 'job_link', 'email': 'oldcity@rig.test'})
got = mails()[n:]
ok(len(got) == 1 and hdr(got[0], 'To') == 'oldcity@rig.test', 'the old permitting address on a job still gets its link')

# a role that is turned off stays with the person who has it
csrf = csrf_of(owner.get(BASE + 'roles.php').text)
owner.post(BASE + 'roles.php', data={'act': 'off', 'csrf': csrf, 'id': 'city'})
ok(anon.get(BASE + 'rig-homes', params={'p': 'pkrighomes01', 'me': c['id']}).status_code == 200, 'turning the City role off does not lock Sam out')
team = owner.get(BASE + 'admin.php', params={'job': 'rig-homes', 'tab': 'team'}).text
ok('City / permitting (turned off)' in team, "Sam's card still names the role, marked turned off")
rp = owner.get(BASE + 'roles.php').text
ok(re.search(r'City / permitting</td>|City / permitting <span', rp) is not None and not PHPERR.search(rp), 'Team roles shows the turned-off role and its people')
r = owner.post(BASE + 'roles.php', data={'act': 'off', 'csrf': csrf, 'id': 'nope'})
ok('not on the list' in r.text, 'turning off a role that is not there says so')

# one person on the shared inspector link (and no old permitting address): it emails that person by itself, as before
jp = json.load(open(os.path.join(P, 'data/rig-pools/job.json')))
jp['team'] = [{'id': 'tm_rlp1', 'name': 'Lee Codes', 'role': 'Codes', 'role_id': 'inspector', 'email': 'codes@rig.test'}]
json.dump(jp, open(os.path.join(P, 'data/rig-pools/job.json'), 'w'))
n = len(mails())
r = requests.get(BASE + 'rig-pools', params={'p': 'pkrigpools01'})
got = mails()[n:]
ok(r.status_code == 401 and len(got) == 1 and hdr(got[0], 'To') == 'codes@rig.test', 'one person on the shared inspector link: it emails them their sign-in link by itself')

# a role that is not on the list any more never means "no role": it shuts them out of the team page
j = job(); j['team'][0]['role_id'] = 'gone-role'; save(j)
ok(des.get(BASE + 'rig-homes', params={'t': 'tkrighomes01'}).status_code == 401, 'a role that is gone shuts them out of the team page')
ok(des.get(BASE + 'rig-homes', params={'p': 'pkrighomes01'}).status_code == 401 and door(des, 'rl1-permit-plan.pdf') in (403, 404), 'and it does not open the inspector page or its files either')
team = owner.get(BASE + 'admin.php', params={'job': 'rig-homes', 'tab': 'team'}).text
ok('Role missing' in team and 'Role missing: pick one' in team, 'their card says Role missing, and the picker asks for a new one')
csrf = csrf_of(team)
team_post({'act': 'team_upd', 'i': '0', 'name': 'Rig Designer', 'role_id': 'gone-role', 'role': 'Designer', 'co': '', 'phone': '', 'email': 'designer@rig.test'})
ok(job()['team'][0].get('role_id') == 'gone-role', 'saving the card as it is keeps them shut out (it does not quietly pick another role)')
team_post({'act': 'team_upd', 'i': '0', 'name': 'Rig Designer', 'role_id': 'team', 'role': 'Designer', 'co': '', 'phone': '', 'email': 'designer@rig.test'})
ok(des.get(BASE + 'rig-homes', params={'t': 'tkrighomes01'}).status_code == 200, 'picking a role again lets them back in')

# a damaged roles.json: everyone with a role is shut out, and nothing is written over it
good = open(ROLES).read()
open(ROLES, 'w').write(good[:len(good) // 2])
ok(des.get(BASE + 'rig-homes', params={'t': 'tkrighomes01'}).status_code == 401, 'a damaged roles list shuts out everyone who has a role')
ok(anon.get(BASE + 'rig-homes', params={'p': 'pkrighomes01', 'me': c['id']}).status_code == 401, 'the inspector page people too')
team_post({'act': 'team_upd', 'i': '0', 'name': 'Rig Designer', 'role_id': 'team', 'role': '', 'co': '', 'phone': '', 'email': 'designer@rig.test'})
ok(job()['team'][0].get('role') != 'Role missing', 'saving a card while the file is damaged never writes "Role missing" as the title')
r = owner.post(BASE + 'roles.php', data={'act': 'move', 'csrf': csrf_of(owner.get(BASE + 'roles.php').text), 'id': 'team', 'dir': 'down'})
ok('damaged, so nothing was saved' in r.text, 'a move says the file is damaged (not "already at the top")')
rp = owner.get(BASE + 'roles.php').text
ok('is damaged' in rp, 'Team roles says the file is damaged')
csrf = csrf_of(rp)
r = owner.post(BASE + 'roles.php', data={'act': 'save', 'csrf': csrf, 'id': '', 'name': 'Anything', 'page': 'team'})
ok('damaged, so nothing was saved' in r.text and open(ROLES).read() == good[:len(good) // 2], 'and nothing is saved over the damaged file')
open(ROLES, 'w').write(good)
open(ERRLOG, 'w').write(re.sub(r'.*RL1: data/roles.json cannot be read.*\n?', '', open(ERRLOG).read()) if os.path.exists(ERRLOG) else '')   # that warning was meant
ok(des.get(BASE + 'rig-homes', params={'t': 'tkrighomes01'}).status_code == 200, 'fixed, they are back in')

# crafted array fields are just empty, never a PHP warning
owner.post(BASE + 'roles.php', data={'act': 'save', 'csrf': csrf, 'id[]': 'x', 'name': 'Arr', 'page[]': 'team'})
owner.get(BASE + 'roles.php', params={'edit[]': 'x'})
team_post({'act': 'team_add', 'name': 'Arr Person', 'role_id[]': 'city', 'role': ''})
team_post({'act': 'team_upd', 'i': '0', 'name': 'Rig Designer', 'role_id[]': 'city', 'role': 'Designer', 'co': '', 'phone': '', 'email': 'designer@rig.test'})
ok(job()['team'][0].get('role_id') == 'team', 'a crafted role_id[] changes nothing')

size = os.path.getsize(ERRLOG) if os.path.exists(ERRLOG) else 0
ok(size == 0, 'the PHP error log is empty' + ('' if not size else ': ' + open(ERRLOG).read()[:300]))

print('rl1: %d passed, %d failed' % (ok_n, bad_n))
print('PASSED' if not bad_n else 'FAILED')
sys.exit(1 if bad_n else 0)
