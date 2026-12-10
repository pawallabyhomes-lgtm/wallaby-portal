#!/usr/bin/env python3
"""Change PS1 (with FO2 and CC1), end to end on a test portal.

PS1: every partner search finds close matches, not just exact spelling (Trade partners page, a job's Team tab picker,
     the Bid requests pickers). Winston's own test searches must each find the right record.
FO2: the folder sort switch and Arrange stay hidden until the three dots are pressed.
CC1: only the main client's Call / Text / Email card shows; the other clients wait behind one button.

  python3 tests/e2e_ps1.py <port> <rig dir>      prints PASSED or FAILED
The browser part runs when Playwright is installed; without it those checks are skipped, not failed.
Every person and company here is made up (company names only echo the words of Winston's test searches).
"""
import html, json, os, re, sys, time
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

def session(who):
    s = requests.Session()
    r = s.get(BASE + 'rigas', params={'e': who}); assert r.text.startswith('as '), r.text[:80]
    return s

owner = session('winston@rig.test')
csrf = re.search(r'name="csrf" value="([^"]+)"', owner.get(BASE + 'partners.php').text).group(1)

# ---------------------------------------------------------------- made-up directory
PEOPLE = [
    ('professional', 'Chapdelaine & Associates', 'Pat Sample (intake)', 'Land surveyor (PLS, CFS)', '615-799-0142', 'intake@chap.example', 'Survey', 'Fairview TN base. Primary: Davidson, Williamson'),
    ('professional', 'Keith & Associates Land Surveying Inc.', 'Lee Example', 'Surveyor', '615-555-0101', 'lee@keith.example', 'Survey', 'Nashville'),
    ('professional', 'M2 Group, LLC', 'Sam Test', 'Civil engineer', '615-555-0102', 'sam@m2.example', 'Engineering, Survey', 'Franklin'),
    ('trade', 'M2 Concrete Coatings', 'Jo Test', '', '615-555-0103', 'jo@m2c.example', 'Concrete / flatwork', 'Murfreesboro'),
    ('trade', 'Mid-South Quality Concrete LLC', 'Ray Test', '', '615-555-0104', 'ray@msq.example', 'Concrete / flatwork', 'Fairview, Dickson'),
    ('trade', 'Smith Roofing', 'Al Smith', 'Owner', '(615) 555-0199', 'al@smith.example', 'Roofing', 'Nashville'),
    ('trade', 'Green Acres Landscaping', 'Kim Test', '', '615-555-0105', 'kim@ga.example', 'Landscaping / planting', 'Brentwood'),
    ('trade', 'Precision Plumbing Co.', 'Dee Test', '', '615-555-0106', 'dee@pp.example', 'Plumbing', 'Nashville'),
    ('trade', 'Bright Electric', 'Eli Test', '', '615-555-0107', 'eli@be.example', 'Electrical / bonding', 'Franklin'),
    ('supplier', 'Cumberland Building Supply', 'Ann Test', 'Rep', '615-555-0108', 'ann@cbs.example', 'Building materials supplier', 'Nashville'),
]
ids = {}
for kind, co, nm, role, ph, em, tr, area in PEOPLE:
    r = owner.post(BASE + 'partners.php', data={'act': 'partner_create', 'csrf': csrf, 'kind': kind, 'company': co, 'name': nm, 'role': role,
                                                'phone': ph, 'email': em, 'trades': tr, 'service_areas': area}, allow_redirects=False)
    m = re.search(r'id=(sub-\d{8}-[a-z0-9]{4})', r.headers.get('Location', ''))
    ids[co] = m.group(1) if m else None
ok(all(ids.values()), 'ten made-up partners added through the Trade partners page')
CHAP, KEITH, M2G, M2C, MSQ = ids['Chapdelaine & Associates'], ids['Keith & Associates Land Surveying Inc.'], ids['M2 Group, LLC'], ids['M2 Concrete Coatings'], ids['Mid-South Quality Concrete LLC']
pdir = os.path.join(P, 'data/partners')
stamp = {i: os.path.getmtime(os.path.join(pdir, i, 'partner.json')) for i in ids.values()}

# ---------------------------------------------------------------- 1. the Trade partners page
def board(q, **kw):
    t = owner.get(BASE + 'partners.php', params=dict({'q': q}, **kw)).text
    def ids_in(cls):
        m = re.search(r'<table class="list %s">(.*?)</table>' % cls, t, re.S)
        return re.findall(r'href="partners.php\?id=(sub-[^"]+)"', m.group(1)) if m else []
    sug = re.search(r'<div class="pssug">(.*?)</div>', t, re.S)
    return {'exact': ids_in('ps-exact'), 'close': ids_in('ps-close'), 'sug': re.findall(r'id=(sub-[^"]+)"', sug.group(1)) if sug else [], 'page': t}

r = board('Chabdellaine')
ok(r['exact'] == [] and r['close'] == [CHAP], '"Chabdellaine" finds Chapdelaine & Associates, as a close match')
ok('No exact match. Close matches' in r['page'], '... under "No exact match. Close matches"')
r = board('chapdelaine and associates')
ok(r['exact'] == [CHAP], '"chapdelaine and associates" finds it exactly ("and" and "&" are the same)')
ok(board('CHAPDELAINE   &   Associates,  LLC')['exact'] == [CHAP], 'case, punctuation, extra spaces and LLC do not count')
ok(board('keith associates')['exact'] == [KEITH], '"keith associates" finds Keith & Associates Land Surveying Inc.')
r = board('M2')
ok(r['exact'][:1] == [M2G] and set(r['exact']) == {M2G, M2C}, '"M2" finds M2 Group (and M2 Concrete Coatings)')
r = board('surveyor')
ok(CHAP in r['exact'] and KEITH in r['exact'] and M2G in r['exact'] and len(r['exact']) == 3, '"surveyor" finds the three surveyors (Survey, Surveying, Surveyor all meet)')
ok(board('615-799')['exact'] == [CHAP], '"615-799" finds the record with that phone')
ok(board('6157990142')['exact'] == [CHAP] and board('799 0142')['exact'] == [CHAP], 'a phone typed without dashes, or in pieces, finds it too')
r = board('Fairview')
ok(CHAP in r['exact'] and MSQ in r['exact'] and len(r['exact']) == 2, '"Fairview" finds both partners that serve Fairview')
ok(board('associates chapdelaine')['exact'] == [CHAP], 'words in any order')
ok(board('chapdelane')['close'] == [CHAP] and board('Smyth')['close'] == [ids['Smith Roofing']], 'one letter off, or the same sound, is a close match')
ok(board('roofer')['exact'] == [ids['Smith Roofing']], '"roofer" finds Roofing')
ok(board('cha')['exact'] == [CHAP], 'the start of a word is enough')
ok(board('chap.example')['exact'] == [CHAP], 'the email is searched too')
r = board('Chapdelaine Nashville')
ok(r['exact'] == [] and r['close'] == [], 'every word must match the same record')
r = board('xqzv')
ok(r['exact'] == [] and r['close'] == [] and len(r['sug']) == 3 and 'No exact match. Did you mean...?' in r['page'], 'nothing at all: "No exact match. Did you mean...?" with 3 names')
ok(board('Chapdelainne Asociates')['close'] == [CHAP], 'two words, both a little off, still find it')
r = board('Mid-South concrete')
ok(r['exact'][:1] == [MSQ], 'the company name ranks above a trade word')
r = board('concrete', kind='professional')
ok(r['exact'] == [] and 'Nothing here matches.' in r['page'] and '2 found with the tabs and filters cleared' in r['page'], 'the Professionals tab narrows the results, and says how many the other tabs hold')
ok(board('6157990142')['exact'] == [CHAP] and board('+1 615 799 0142')['exact'] == [CHAP] and board('16157990142')['exact'] == [CHAP], 'a phone with the country code (+1) finds it too')
t = owner.get(BASE + 'partners.php', params={'q': ' - # ', 'view': 'list'}).text
ok('class="psbar"' not in t and 'No exact match' not in t and t.count('href="partners.php?id=sub-') >= 10, 'a search of only punctuation is no search: the whole list shows')
ok(board('uality')['close'] == [MSQ], 'letters inside a company word ("uality" in Quality) are a close match, as the old search found them')
ok(board('ville')['close'] == [] and board('ville')['exact'] == [], '... but not inside an area or an email ("ville" does not bring in everyone in Nashville)')
r = board('Fairview')
ok(r['exact'][:2] == [CHAP, MSQ] or r['exact'][:2] == [MSQ, CHAP], 'Fairview: both partners, whole word')
r = board('chapdelaine', view='board')
ok('ps-exact' in r['page'] and 'class="board"' not in r['page'], 'a search on the Board shows the results as a list')
ok('id="audit"' not in board('chapdelaine', view='list')['page'], 'the audit box stays out of the search results')
t = owner.get(BASE + 'partners.php', params={'view': 'list'}).text
ok(t.count('href="partners.php?id=sub-') >= 10 and 'ps-exact' not in t, 'no search: the List shows everyone, as before')
t = board('<script>alert(1)</script>')['page']
ok('<script>alert(1)</script>' not in t and '&lt;script&gt;' in t, 'what is typed is shown safely')

# ---------------------------------------------------------------- 2. psearch.php, the pickers' door
def api(sess, **params): return sess.get(BASE + 'psearch.php', params=params)
r = api(owner, set='partners', q='Chabdellaine'); j = r.json()
ok(r.status_code == 200 and j['ok'] and j['close'] == [CHAP] and j['exact'] == [], 'psearch.php: the same answer as the Trade partners page')
ok(r.headers.get('Cache-Control', '').startswith('no-store') and 'json' in r.headers.get('Content-Type', ''), 'psearch.php: JSON, never cached')
j = api(owner, set='people', job='rig-homes', q='Chabdellaine').json()
ok(j['ok'] and j['close'] == ['r:' + CHAP], 'psearch.php people: the Team tab gets the directory card as r:<id>')
j = api(owner, set='people', job='rig-homes', q='zzqqx').json()
ok(len(j['suggest']) >= 3 and all('label' in s for s in j['suggest']), 'psearch.php always gives names for "Did you mean"')
ok(requests.get(BASE + 'psearch.php', params={'set': 'partners', 'q': 'm2'}).status_code == 401, 'signed out: refused (401)')
for who in ('alex@rig.test', 'designer@rig.test', 'crew@rig.test'):
    ok(api(session(who), set='partners', q='m2').status_code == 401, '%s cannot search the directory' % who.split('@')[0])
sales = session('sales@rig.test')
ok(api(sales, set='partners', q='m2').status_code == 403, 'a Sales login cannot search the partners list')
ok(api(owner, set='people', job='no-such-job', q='m2').status_code == 404 and api(owner, set='nope', q='m2').status_code == 400, 'an unknown job or list is refused')
r = owner.get(BASE + 'psearch.php?set[]=people&q[]=x&job[]=y')
ok(r.status_code == 400, 'crafted list values are refused, not an error')
j = api(sales, set='people', job='rig-homes', q='615-799')
ok(j.status_code in (200, 404), 'Sales: the people search answers only for their own jobs')
if j.status_code == 200: ok(j.json()['exact'] == [], 'Sales: a partner card\'s phone is not searched for them (they cannot open Trade partners)')
# a person known only from a past job is found by that job's name, as before
j0 = json.load(open(os.path.join(P, 'data/rig-pools/job.json')))
j0['team'] = j0.get('team', []) + [{'id': 'tmps1', 'name': 'Tara Madeup', 'role': 'Tile setter', 'company': '', 'email': 'tara@example.test'}]
json.dump(j0, open(os.path.join(P, 'data/rig-pools/job.json'), 'w'))
pname = j0.get('name') or 'rig-pools'
j = api(owner, set='people', job='rig-homes', q=pname.split()[-1]).json()
ok(any(k.startswith('j:rig-pools:') for k in j['exact'] + j['close']), 'Team tab search: a person from a past job is found by that job\'s name')
ok(requests.get(BASE + 'psearch_lib.php').status_code == 404, 'the library is never a page')
ok(api(owner, set='partners', q='x' * 500).status_code == 200, 'a very long search is cut, not an error')
ok(all(os.path.getmtime(os.path.join(pdir, i, 'partner.json')) == stamp[i] for i in ids.values()), 'searching changes nothing: no partner record written')

# ---------------------------------------------------------------- 3. FO2 and CC1 set-up (three clients on the test job)
open(os.path.join(P, 'data/mc1.json'), 'w').write(json.dumps({'mode': 'on'}))
j = json.load(open(JOB))
j['clients'] = [{'id': 'c1', 'name': 'Alex Rigtest', 'email': 'alex@rig.test', 'phone': '615-555-0111', 'role': 'owner', 'msgs': True},
                {'id': 'c2', 'name': 'Jordan Rigtest', 'email': 'jordan@rig.test', 'phone': '615-555-0122', 'role': 'owner', 'msgs': True},
                {'id': 'c3', 'name': 'Jonah Rigtest', 'email': 'jonah@rig.test', 'phone': '', 'role': 'owner', 'msgs': True}]
j['clients_seq'] = 3
json.dump(j, open(JOB, 'w'))

# ---------------------------------------------------------------- 4. in a browser
try:
    from playwright.sync_api import sync_playwright
except Exception:
    sync_playwright = None
    print('  --  Playwright is not installed: the browser checks are skipped')
SHOWN = """sel => { const o = {}; document.querySelectorAll(sel + ' [data-ps-key]').forEach(r => { if (r.offsetParent) o[r.getAttribute('data-ps-key')] = r.closest('.ps-closebox') ? 'close' : 'exact'; });
  const g = [...document.querySelectorAll(sel + ' [data-ps-group]')].filter(x => x.offsetParent).length;
  const n = document.querySelector('.ps-note'); return {rows: o, groups: g, note: n && n.offsetParent ? n.innerText : '', sug: [...document.querySelectorAll('.ps-sug')].filter(b => b.offsetParent).map(b => b.textContent)}; }"""
if sync_playwright:
    with sync_playwright() as p:
        b = p.chromium.launch(); pg = b.new_page(viewport={'width': 1280, 'height': 900}); errs = []
        # a page left during the portal's own page-change animation reports "Transition was aborted"; not an error
        pg.on('pageerror', lambda e: None if 'Transition was aborted' in str(e) else errs.append(str(e)))
        pg.goto(BASE + 'rigas?e=winston@rig.test')

        # PS1 on the Team tab
        pg.goto(BASE + 'admin.php?job=rig-homes&tab=team'); pg.wait_for_timeout(800)
        order0 = pg.eval_on_selector_all('#ppllist [data-ps-key]', 'els => els.map(e => e.getAttribute("data-ps-key"))')
        groups0 = pg.eval_on_selector_all('#ppllist [data-ps-group]', 'els => els.filter(x => x.offsetParent).length')
        box = pg.locator('#pplsearch')
        def team(q):
            box.fill(q); pg.wait_for_timeout(900); return pg.evaluate(SHOWN, '#ppllist')
        v = team('Chabdellaine')
        ok(v['rows'] == {'r:' + CHAP: 'close'} and v['groups'] == 0, 'Team tab: "Chabdellaine" shows Chapdelaine under Close matches, every empty heading hidden')
        ok('No exact match. Close matches' in pg.text_content('#ppllist .ps-h'), 'Team tab: it says "No exact match. Close matches"')
        v = team('surveyor')
        ok(set(v['rows']) == {'r:' + CHAP, 'r:' + KEITH, 'r:' + M2G} and set(v['rows'].values()) == {'exact'} and 1 <= v['groups'] < groups0, 'Team tab: "surveyor" shows the three, only their headings stay')
        v = team('615-799')
        ok(v['rows'] == {'r:' + CHAP: 'exact'}, 'Team tab: "615-799" finds Chapdelaine by phone')
        v = team('Fairview')
        ok(set(v['rows']) == {'r:' + CHAP, 'r:' + MSQ}, 'Team tab: "Fairview" finds both by service area')
        v = team('xqzv')
        ok(v['rows'] == {} and 'No exact match. Did you mean...?' in v['note'] and len(v['sug']) == 3, 'Team tab: nothing found gives "Did you mean...?" with 3 names')
        pg.locator('.ps-sug').first.click(); pg.wait_for_timeout(900)
        v = pg.evaluate(SHOWN, '#ppllist')
        ok(len(v['rows']) >= 1 and v['note'] == '', 'Team tab: pressing a suggested name searches for it')
        team('Chabdellaine')
        pg.locator('#ppllist [data-ps-key="r:%s"] input[type=checkbox]' % CHAP).check()
        team('')
        order1 = pg.eval_on_selector_all('#ppllist [data-ps-key]', 'els => els.map(e => e.getAttribute("data-ps-key"))')
        shown1 = pg.eval_on_selector_all('#ppllist [data-ps-key]', 'els => els.filter(e => e.offsetParent).length')
        ok(order1 == order0 and shown1 == len(order0), 'Team tab: clearing the box puts everyone back, in the first order')
        ok(pg.locator('#ppllist [data-ps-key="r:%s"] input[type=checkbox]' % CHAP).is_checked(), 'Team tab: a ticked person stays ticked through a search')
        box.fill('Chabdellaine'); box.press('Enter'); pg.wait_for_timeout(1200)
        ok('Pat Sample (intake)' not in [t.get('name') for t in json.load(open(JOB)).get('team', [])], 'Team tab: Enter in the search box never sends the form')
        with pg.expect_navigation(): pg.click('#pane-known button:has-text("Add selected")')
        team_now = [t.get('name') for t in json.load(open(JOB)).get('team', [])]
        ok('Pat Sample (intake)' in team_now, 'Team tab: the ticked close match is added to the job')
        ok(pg.locator('.rck').first.evaluate('e => getComputedStyle(e).textTransform') == 'none', 'Team tab: names show in plain case, not capitals')

        # PS1 on Bid requests
        pg.goto(BASE + 'bids.php?view=new&job=rig-homes&trade=Roofing'); pg.wait_for_timeout(800)
        pg.locator('details:has(#pfilter) summary').click()
        bbox = pg.locator('#pfilter')
        bbox.fill('Qualty concrete'); pg.wait_for_timeout(900)
        v = pg.evaluate(SHOWN, '#pothers')
        ok(v['rows'] == {MSQ: 'close'}, 'Bid requests: "Qualty concrete" (a typo) finds Mid-South Quality Concrete as a close match')
        bbox.fill('m2 conc'); pg.wait_for_timeout(900)
        v = pg.evaluate(SHOWN, '#pothers')
        ok(v['rows'] == {M2C: 'exact'} and v['groups'] == 1, 'Bid requests: "m2 conc" finds M2 Concrete Coatings, other categories hidden')
        bbox.fill(''); pg.wait_for_timeout(400)
        ok(pg.eval_on_selector_all('#pothers [data-ps-key]', 'els => els.filter(e => e.offsetParent).length') == pg.locator('#pothers [data-ps-key]').count(), 'Bid requests: clearing shows everyone again')

        # FO2: the sort switch and Arrange behind three dots
        pg.goto(BASE + 'admin.php?job=rig-homes'); pg.wait_for_timeout(1500)
        ok(pg.locator('.dm-tree .fo-dots').is_visible() and not pg.locator('.dm-tree .fo-bar').is_visible(), 'FO2: the folder list shows three dots; the sort switch and Arrange are hidden')
        pg.click('.dm-tree .fo-dots'); pg.wait_for_timeout(300)
        ok(pg.locator('.dm-tree .fo-bar').is_visible() and pg.locator('.fo-arrange').is_visible(), 'FO2: pressing the dots shows My order / Newest / Most files and Arrange')
        ok(pg.get_attribute('.dm-tree .fo-dots', 'aria-expanded') == 'true', 'FO2: the dots say they are open (for a screen reader)')
        pg.click('.fo-opt:has-text("Newest")'); pg.wait_for_timeout(300)
        ok(pg.locator('.dm-tree .fo-bar').is_visible() and 'Newest' in pg.inner_text('.dm-tree .fo-now'), 'FO2: after a sort the switch stays open, and the list says "Newest first"')
        pg.click('.dm-tree .fo-dots'); pg.wait_for_timeout(300)
        ok(not pg.locator('.dm-tree .fo-bar').is_visible(), 'FO2: pressing the dots again hides it')
        pg.click('.dm-tree .fo-dots'); pg.wait_for_timeout(200); pg.keyboard.press('Escape'); pg.wait_for_timeout(200)
        ok(not pg.locator('.dm-tree .fo-bar').is_visible() and pg.evaluate('document.activeElement.className') == 'fo-dots', 'FO2: Escape closes it and puts the focus back on the dots')
        pg.reload(); pg.wait_for_timeout(1500)
        ok(not pg.locator('.dm-tree .fo-bar').is_visible(), 'FO2: hidden again on the next visit')
        pg.click('.dm-tree .fo-dots'); pg.click('.fo-opt:has-text("My order")'); pg.wait_for_timeout(300)

        # CC1: the main client only, the others behind one button
        vis = "() => [...document.querySelectorAll('.wj-contact .wj-c')].filter(x => x.offsetParent).map(x => x.querySelector('strong').textContent)"
        ok(pg.evaluate(vis) == ['Alex Rigtest'], 'CC1: only the main client\'s card shows')
        ok('2 more contacts' in pg.inner_text('.wj-morebtn') and 'Jordan Rigtest, Jonah Rigtest' in pg.inner_text('.wj-morebtn'), 'CC1: one button says "2 more contacts" and names them')
        pg.click('.wj-morebtn'); pg.wait_for_timeout(200)
        ok(pg.evaluate(vis) == ['Alex Rigtest', 'Jordan Rigtest', 'Jonah Rigtest'] and pg.get_attribute('.wj-morebtn', 'aria-expanded') == 'true', 'CC1: pressing it opens the other two cards')
        pg.click('.wj-morebtn'); pg.wait_for_timeout(200)
        ok(pg.evaluate(vis) == ['Alex Rigtest'], 'CC1: pressing it again closes them')
        ok(pg.locator('.wj-contact a[href="tel:615-555-0122"]').count() == 1, 'CC1: Client 2\'s Call is still there, behind the button')

        # tablet and phone
        pg.set_viewport_size({'width': 820, 'height': 1000}); pg.goto(BASE + 'admin.php?job=rig-homes&tab=files'); pg.wait_for_timeout(1500)
        a2 = pg.locator('.fo-arrange2')
        ok(a2.is_visible() and a2.inner_text().strip() == '', 'FO2 tablet: Arrange is a three-dots button, not a word')
        a2.click(); pg.wait_for_timeout(300); pg.click('.dm-pop .dm-opt:has-text("Arrange folders")'); pg.wait_for_timeout(300)
        ok(pg.locator('.fo-sheet').count() == 1, 'FO2 tablet: the dots open Arrange folders')
        pg.keyboard.press('Escape')
        pg.set_viewport_size({'width': 390, 'height': 844}); pg.goto(BASE + 'admin.php?job=rig-homes'); pg.wait_for_timeout(1500)
        rows = "() => [...document.querySelectorAll('.wm-float .wm-frow')].filter(x => x.offsetParent).map(x => x.querySelector('.wm-fw').textContent)"
        ok(pg.evaluate(rows) == ['Alex Rigtest'] and pg.locator('.wm-float button:has-text("+2 more")').is_visible(), 'CC1 phone: the floating bar shows the main client and "+2 more"')
        pg.click('.wm-float button:has-text("+2 more")'); pg.wait_for_timeout(200)
        ok(pg.evaluate(rows) == ['Alex Rigtest', 'Jordan Rigtest', 'Jonah Rigtest'], 'CC1 phone: "+2 more" opens the others')
        ok(not errs, 'no script errors in the browser' + ('' if not errs else ': ' + errs[0][:120]))
        b.close()

err = os.path.join(rig, 'php-errors.log')
ok(not os.path.exists(err) or os.path.getsize(err) == 0, 'no PHP error logged')
print('\n%d passed, %d failed' % (ok_n, bad_n)); print('FAILED' if bad_n else 'PASSED'); sys.exit(1 if bad_n else 0)
