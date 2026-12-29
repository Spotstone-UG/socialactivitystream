"""Real dashboard endpoint. Run only on a disposable, loopback HumHub installation."""
import json
import os
import sys
import time
from urllib.parse import urljoin, urlsplit

import requests
from bs4 import BeautifulSoup

assert os.environ.get('HUMHUB_TEST_DISPOSABLE') == '1'
base = os.environ.get('HUMHUB_TEST_BASE', 'http://127.0.0.1:33317/index.php')
assert urlsplit(base).scheme == 'http' and urlsplit(base).hostname == '127.0.0.1'
fixture = json.load(open(os.environ['HUMHUB_TEST_HTTP_FIXTURE'], encoding='utf-8'))
session = requests.Session()
session.trust_env = False
for attempt in range(25):
    try:
        r = session.get(base, params={'r': 'user/auth/login'}, timeout=10)
        break
    except requests.ConnectionError:
        time.sleep(.4)
else:
    raise RuntimeError('Test server missing')
def form(response, selector):
    soup = BeautifulSoup(response.text, 'html.parser')
    f = soup.select_one(selector)
    assert f is not None, (response.status_code, response.url, selector)
    target = urljoin(base, f['action'])
    assert urlsplit(target).netloc == urlsplit(base).netloc
    return f, target, {x['name']: x.get('value','') for x in f.select('input[type=hidden][name]')}
f, action, data = form(r, '#account-login-form')
data['Login[username]'] = fixture['username']
password_field = f.select_one('input[type=password]')
if password_field is not None:
    # HumHub 1.18 uses a single login form; 1.19 requests the password in a second step.
    data[password_field['name']] = fixture['password']
    r = session.post(action, data=data, timeout=30)
else:
    r = session.post(action, data=data, timeout=30)
    f, action, data = form(r, 'form:has(input[type=password])')
    data[f.select_one('input[type=password]')['name']] = fixture['password']
    r = session.post(action, data=data, timeout=30)
assert r.status_code == 200 and 'dashboard' in r.url, (r.status_code, r.url)

def stream(**kwargs):
    r = session.get(base, params={'r':'dashboard/dashboard/stream', **{'StreamQuery['+k+']':v for k,v in kwargs.items()}}, headers={'X-Requested-With':'XMLHttpRequest'}, timeout=30)
    assert r.status_code == 200, (r.status_code, r.text[:600])
    return r.json()

def entries(response):
    return response.get('content') or {}
def check(condition, message):
    assert condition, message
    print('PASS:', message)

id_ = str(fixture['post'])
native = str(fixture['native'])
private = str(fixture['private'])
if '--disabled' in sys.argv:
    r = stream(contentId=id_)
    check(id_ not in entries(r), 'Disabled module restores native subscription filtering')
    r = stream(contentId=native)
    check(native in entries(r) and 'social-activity-reason' not in entries(r)[native]['output'], 'Native original still renders without module label')
else:
    r = stream(contentId=id_)
    check(id_ in entries(r), 'Social original returned by real dashboard HTTP endpoint')
    item = entries(r)[id_]
    soup = BeautifulSoup(item['output'], 'html.parser')
    root = soup.select_one('[data-stream-entry="1"]')
    check(root is not None and str(root.get('data-content-key')) == id_, 'Original HumHub widget root and ID preserved')
    reason = root.select_one('.social-activity-reason')
    check(reason is not None and fixture['actor'] in reason.get_text(), 'Real original widget contains escaped network reason')
    check('Original post' in root.get_text(), 'Original content rendered')
    check(bool(root.select('.likeLinkContainer')) and bool(root.select('.stream-entry-addons')), 'Original widget retains interactive controls')
    r = stream(contentId=private)
    check(private not in entries(r) and 'social-activity-reason' not in json.dumps(r), 'Unauthorized private content ID cannot reveal original or reason')
    r = stream(contentId=native)
    check(native in entries(r), 'Native dashboard entry still renders')
    r = stream(limit=20,sort='c')
    order = [str(x) for x in r.get('contentOrder', [])]
    check(id_ in order and order.count(id_) == 1, 'Real initial dashboard includes original only once')
