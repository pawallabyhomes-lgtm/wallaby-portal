#!/usr/bin/env python3
"""Page tests for the test portal.

  python3 tests/pages.py record  <port>            write tests/pages-expected.json from a known-good portal
  python3 tests/pages.py check   <port> [rig dir]  every page answers as recorded, shows no PHP error,
                                                   and (with the rig folder) the PHP error log is empty
  python3 tests/pages.py compare <portA> <portB> [allow file]
                                                   every page is the same on two portals (before and after a change),
                                                   after taking out what changes on every load. A page listed in the
                                                   allow file (one "who path" a line) is expected to differ.
                                                   A line "strip <regex>" takes that text out of both pages first
                                                   (for a change that adds one menu line to every owner page).
It signs in as every kind of person: owner, staff, sales, client, team member, inspector, crew, nobody.
"""
import json, os, re, sys
import requests

HERE = os.path.dirname(os.path.abspath(__file__))
EXPECTED = os.path.join(HERE, 'pages-expected.json')
JOB_TABS = ['', 'overview', 'activity', 'client', 'contracts', 'files', 'money', 'msgs', 'packs', 'sched', 'send',
            'setup', 'share', 'site', 'subs', 'team', 'updates']
OWNER_PAGES = ['admin.php', 'admin.php?classic=1', 'today.php', 'messages.php', 'users.php', 'account.php',
               'partners.php', 'bids.php', 'leads.php', 'library.php', 'services.php', 'package_prices.php',
               'categories.php', 'costs.php', 'crew.php', 'todos.php', 'trades.php', 'applicants.php',
               'analytics.php', 'sitevisits.php', 'odoo.php', 'cph_setup.php', 'roof.php', 'crm.php',
               'quote.php?job=rig-homes', 'quote.php?job=rig-pools', 'roles.php']

def pages():
    out = []
    for p in OWNER_PAGES: out.append(('winston@rig.test', p))
    for job in ('rig-homes', 'rig-pools'):
        for t in JOB_TABS: out.append(('winston@rig.test', 'admin.php?job=%s%s' % (job, '&tab=' + t if t else '')))
    out.append(('winston@rig.test', 'admin.php?job=rig-homes&tab=overview&classic=1'))
    for who in ('celine@rig.test', 'sales@rig.test'):
        for p in ('admin.php', 'today.php', 'messages.php', 'admin.php?job=rig-homes&tab=overview', 'users.php', 'services.php'):
            out.append((who, p))
    out += [('alex@rig.test', 'rig-homes?k=ckrighomes01'), ('jordan@rig.test', 'rig-homes?k=ckrighomes01'),
            ('casey@rig.test', 'rig-pools?k=ckrigpools01'), ('', 'rig-homes?k=ckrighomes01'), ('', 'rig-homes?k=wrongkey'),
            ('designer@rig.test', 'rig-homes?t=tkrighomes01'), ('', 'rig-homes?t=tkrighomes01'),
            ('', 'rig-homes?p=pkrighomes01'), ('crew@rig.test', 'crew.php'), ('crew@rig.test', 'rig-homes'),
            ('', 'admin.php'), ('', 'today.php'), ('', 'messages.php'), ('', 'rig-homes'), ('', 'job.php'),
            ('', 'lib.php'), ('', 'mc1_lib.php'), ('', 'users_lib.php'), ('', 'data/users.json'), ('', 'config.php'),
            ('', 'tests/run.php'), ('', 'tools/migrate_unapproved.php')]
    return out

ERR = re.compile(r'<b>(Warning|Notice|Fatal error|Deprecated|Parse error)</b>|Uncaught |Stack trace:')

def norm(t):
    t = re.sub(r'127\.0\.0\.1(:|%3A)\d+', 'HOST', t)
    t = re.sub(r'\b[a-z]{1,4}_[0-9a-f]{8,12}\b', 'RID', t)   # ids made at random when the rig is built
    t = re.sub(r'\b[0-9a-f]{8}\b', 'ID8', t)
    t = re.sub(r'HOST(\\?)/[a-z0-9]{4,7}(?![a-z0-9.\-])', r'HOST\1/CODE', t)
    t = re.sub(r'[a-f0-9]{32,64}', 'HEX', t)
    t = re.sub(r'\?v=[0-9a-z.]+', '?v=N', t)
    t = re.sub(r'v=\d{6,}', 'v=N', t)
    t = re.sub(r'\b\d{1,2}:\d{2}(:\d{2})?\s?(AM|PM|am|pm)?', 'TIME', t)
    t = re.sub(r'"(ts|now|t)":\d+', r'"\1":N', t)
    t = re.sub(r'\d{10}', 'EPOCH', t)
    t = re.sub(r'(today|yesterday|\d+ (seconds?|minutes?|hours?|days?) ago|just now)', 'WHEN', t)
    return t

_sessions = {}
def get(port, who, path):
    key = (port, who)
    if key not in _sessions:
        s = requests.Session()
        if who:
            r = s.get('http://127.0.0.1:%s/rigas' % port, params={'e': who})
            if not r.text.startswith('as '): raise SystemExit('cannot sign in as %s on %s: %s' % (who, port, r.text[:80]))
        _sessions[key] = s
    return _sessions[key].get('http://127.0.0.1:%s/%s' % (port, path), allow_redirects=False, timeout=30)

def label(who, path): return '%s %s' % (who or 'nobody', path)

def main():
    if len(sys.argv) < 3: raise SystemExit(__doc__)
    mode, port = sys.argv[1], sys.argv[2]
    res = {'pass': 0, 'fail': 0}
    def ok(c, w, x=''):
        res['pass' if c else 'fail'] += 1
        if not c: print('FAIL ' + w + ('  [' + x + ']' if x else ''))
    if mode == 'record':
        exp = {}
        for who, path in pages():
            r = get(port, who, path)
            if ERR.search(r.text): raise SystemExit('PHP error on %s: not recording' % label(who, path))
            exp[label(who, path)] = r.status_code
        json.dump(exp, open(EXPECTED, 'w'), indent=1, sort_keys=True)
        print('recorded %d pages' % len(exp)); return
    if mode == 'check':
        exp = json.load(open(EXPECTED))
        for who, path in pages():
            r = get(port, who, path); l = label(who, path)
            ok(l in exp and r.status_code == exp[l], 'answers %s: %s' % (exp.get(l, 'not recorded'), l), 'got %s' % r.status_code)
            m = ERR.search(r.text)
            ok(not m, 'no PHP error on: ' + l, r.text[max(0, (m.start() if m else 0) - 60):(m.start() if m else 0) + 200].replace('\n', ' ') if m else '')
        if len(sys.argv) > 3:
            log = os.path.join(sys.argv[3], 'php-errors.log')
            size = os.path.getsize(log) if os.path.exists(log) else 0
            ok(size == 0, 'the PHP error log is empty', open(log).read()[:300].replace('\n', ' ') if size else '')
        print('pages: %d passed, %d failed' % (res['pass'], res['fail'])); sys.exit(1 if res['fail'] else 0)
    if mode == 'compare':
        port_b = sys.argv[3]
        allow = set(); strips = []
        if len(sys.argv) > 4 and os.path.exists(sys.argv[4]):
            for ln in open(sys.argv[4]):
                ln = ln.rstrip('\n')
                if not ln.strip() or ln.startswith('#'): continue
                if ln.startswith('strip '): strips.append(re.compile(ln[6:]))
                else: allow.add(ln.strip())
        for who, path in pages():
            a = get(port, who, path); b = get(port_b, who, path); l = label(who, path)
            ta, tb = norm(a.text), norm(b.text)
            for rx in strips: ta, tb = rx.sub('', ta), rx.sub('', tb)
            same = (a.status_code, ta) == (b.status_code, tb)
            if l in allow:
                ok(not same, 'differs as planned: ' + l, 'it did not change'); continue
            x = ''
            if not same:
                i = next((k for k in range(min(len(ta), len(tb))) if ta[k] != tb[k]), min(len(ta), len(tb)))
                x = 'status %s/%s at %d: A=%r B=%r' % (a.status_code, b.status_code, i, ta[max(0, i - 60):i + 100], tb[max(0, i - 60):i + 100])
            ok(same, 'same before and after: ' + l, x)
        print('same pages: %d passed, %d failed' % (res['pass'], res['fail'])); sys.exit(1 if res['fail'] else 0)
    raise SystemExit(__doc__)

if __name__ == '__main__': main()
