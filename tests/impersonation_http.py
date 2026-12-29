"""Use HumHub 1.18's real admin identity switch, only on a disposable loopback installation."""
import json
import os
import time
from urllib.parse import urljoin, urlsplit

import requests
from bs4 import BeautifulSoup

assert os.environ.get('HUMHUB_TEST_DISPOSABLE') == '1'
base = os.environ.get('HUMHUB_TEST_BASE', 'http://127.0.0.1:33317/index.php')
assert urlsplit(base).scheme == 'http' and urlsplit(base).hostname == '127.0.0.1'
fixture = json.load(open(os.environ['HUMHUB_TEST_HTTP_FIXTURE'], encoding='utf-8'))

def check(condition, message):
    assert condition, message
    print('PASS:', message)

def login(username, password):
    session = requests.Session()
    session.trust_env = False
    for _ in range(25):
        try:
            r = session.get(base, params={'r': 'user/auth/login'}, timeout=10)
            break
        except requests.ConnectionError:
            time.sleep(.4)
    else:
        raise RuntimeError('Test server missing')
    f = BeautifulSoup(r.text, 'html.parser').select_one('#account-login-form')
    assert f is not None
    target = urljoin(base, f['action'])
    assert urlsplit(target).netloc == urlsplit(base).netloc
    data = {x['name']: x.get('value','') for x in f.select('input[type=hidden][name]')}
    data['Login[username]'] = username
    data[f.select_one('input[type=password]')['name']] = password
    r = session.post(target, data=data, timeout=30)
    assert r.status_code == 200 and 'dashboard' in r.url, (r.status_code, r.url)
    return session, r

def stream(session, content_id):
    r = session.get(base, params={'r':'dashboard/dashboard/stream', 'StreamQuery[contentId]':content_id},
                    headers={'X-Requested-With':'XMLHttpRequest'}, timeout=30)
    assert r.status_code == 200, (r.status_code, r.text[:600])
    return (r.json().get('content') or {}).get(str(content_id))

def reason(item):
    if not item:
        return None
    label = BeautifulSoup(item['output'], 'html.parser').select_one('.social-activity-reason')
    return label.get_text(strip=True) if label else None

def post_action(session, page, route, **params):
    soup = BeautifulSoup(page.text, 'html.parser')
    param = soup.select_one('meta[name=csrf-param]')['content']
    token = soup.select_one('meta[name=csrf-token]')['content']
    r = session.post(base, params={'r':route, **params}, data={param:token}, timeout=30)
    assert r.status_code == 200, (r.status_code, r.url, r.text[:600])
    return r

direct, _ = login(fixture['username'], fixture['password'])
admin, page = login(fixture['adminUsername'], fixture['adminPassword'])
check(fixture['actor'] in (reason(stream(direct, fixture['post'])) or ''), 'Direct viewer sees the network post')
check(stream(admin, fixture['adminOnly']) is not None, 'Administrator has their own additional network access')
check(stream(admin, fixture['private']) is not None, 'Administrator can access the denied private fixture')
check(stream(direct, fixture['private']) is None, 'Direct viewer cannot access administrator-only private Space')
check(stream(direct, fixture['adminOnly']) is None, 'Direct viewer does not inherit administrator network')
check(reason(stream(direct, fixture['allowedPrivate'])) is not None, 'Direct viewer sees authorized private Space reason')

page = post_action(admin, page, 'admin/user/impersonate', id=fixture['viewerId'])
check('dashboard' in page.url, 'Native administrative impersonation redirected to dashboard')
for key in ['post', 'native', 'allowedPrivate'] + (['video'] if 'video' in fixture else []):
    actual = stream(admin, fixture[key])
    expected = stream(direct, fixture[key])
    check(expected is not None and actual is not None and reason(actual) == reason(expected)
          and (key == 'native' or fixture['actor'] in (reason(actual) or '')),
          'Impersonated viewer matches direct viewer for ' + key)
check(stream(admin, fixture['private']) is None, 'Impersonated viewer cannot inherit administrator private access')
check(stream(admin, fixture['adminOnly']) is None, 'Impersonated viewer cannot inherit administrator network')
page = post_action(admin, page, 'user/auth/stop-impersonation')
check(stream(admin, fixture['adminOnly']) is not None, 'Native restoration returns to administrator network')
