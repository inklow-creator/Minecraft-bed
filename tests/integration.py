"""Integration against a disposable database and running PHP app, never production.

TEST_BASE=http://127.0.0.1:8081 TEST_OWNER_USER=TestOwner \
TEST_OWNER_PASSWORD=... python3 tests/integration.py
Creates and revokes test accounts. Use a fresh database for each run.
"""
import http.cookiejar
import os
import re
import urllib.error
import urllib.parse
import urllib.request

BASE = os.environ.get('TEST_BASE', 'http://127.0.0.1:8081')
assert urllib.parse.urlsplit(BASE).hostname in ('localhost', '127.0.0.1'), 'Local disposable tests only'


class RedirectRecorder(urllib.request.HTTPRedirectHandler):
    def __init__(self):
        self.requests = []

    def redirect_request(self, request, response, code, message, headers, new_url):
        redirected = super().redirect_request(request, response, code, message, headers, new_url)
        self.requests.append((request.get_method(), code, redirected.get_method()))
        return redirected


class Browser:
    def __init__(self):
        self.redirects = RedirectRecorder()
        self.opener = urllib.request.build_opener(self.redirects, urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

    def request(self, path, data=None):
        body = urllib.parse.urlencode(data).encode() if data is not None else None
        try:
            response = self.opener.open(BASE + '/' + path, body)
        except urllib.error.HTTPError as error:
            response = error
        return response.status, response.read().decode(), response.url

    def login(self, username, password):
        _, html, _ = self.request('login.php')
        csrf = token(html)
        return self.request('login.php', {'csrf': csrf, 'username': username, 'password': password})


def token(html):
    return re.search(r'name="csrf" value="([a-f0-9]+)"', html)[1]


anonymous = Browser()
code, html, url = anonymous.request('dashboard.php')
assert code == 200 and url.endswith('login.php')
code, _, _ = anonymous.request('login.php', {'username': 'anyone', 'password': 'anything', 'csrf': 'bad'})
assert code == 403
print('PASS: unauthenticated redirect and CSRF rejection')

owner = Browser()
code, html, url = owner.login(os.environ['TEST_OWNER_USER'], os.environ['TEST_OWNER_PASSWORD'])
assert code == 200 and url.endswith('dashboard.php')
assert 'Pterodactyl is not connected' in html and 'Staff accounts' in html
assert 'disabled' in html and 'Unavailable' in html
csrf = token(html)
code, _, _ = owner.request('dashboard.php', {'csrf': 'bad', 'action': 'power', 'signal': 'start'})
assert code == 403
print('PASS: owner login, disconnected state and authenticated CSRF rejection')

password = 'Disposable-test-pass-123'
for role in ('admin', 'operator', 'viewer'):
    code, html, _ = owner.request('dashboard.php', {'csrf': csrf, 'action': 'create_user', 'username': 'test_' + role, 'password': password, 'role': role})
    assert code == 200 and 'Staff account created' in html
    member = Browser()
    code, member_html, url = member.login('test_' + role, password)
    assert code == 200 and url.endswith('dashboard.php')
    assert 'id="team"' not in member_html
    assert 'id="command"' not in member_html
    member_csrf = token(member_html)
    _, denied, _ = member.request('dashboard.php', {'csrf': member_csrf, 'action': 'command', 'command': 'say forbidden', 'confirm': 'yes'})
    assert 'Only the owner can run console commands' in denied
    _, denied, _ = member.request('dashboard.php', {'csrf': member_csrf, 'action': 'create_user', 'username': 'escalated', 'password': password, 'role': 'admin'})
    assert 'Only the owner can manage accounts' in denied
    if role != 'admin':
        _, denied, _ = member.request('dashboard.php', {'csrf': member_csrf, 'action': 'power', 'signal': 'start', 'confirm': 'yes'})
        assert 'Your role cannot change server power' in denied
    else:
        assert 'Start server' in member_html
    print('PASS:', role, 'permissions and forged POST rejection')

_, html, _ = owner.request('dashboard.php')
row = re.search(r'<tr><td>test_viewer</td>.*?</tr>', html, re.S)[0]
user_id = re.search(r'name="user_id" value="(\d+)"', row)[1]
_, html, _ = owner.request('dashboard.php', {'csrf': csrf, 'action': 'revoke_user', 'user_id': user_id})
assert 'Access revoked' in html
_, _, url = member.request('dashboard.php')
assert url.endswith('login.php')
print('PASS: revocation invalidates existing session access')

_, html, _ = owner.request('dashboard.php', {'csrf': csrf, 'action': 'create_user', 'username': 'ExtraOwner', 'password': password, 'role': 'owner'})
assert 'Invalid role' in html
code, _, _ = owner.request('logout.php', {'csrf': csrf})
assert code == 200
_, _, url = owner.request('dashboard.php')
assert url.endswith('login.php')
print('PASS: owner role escalation blocked and logout clears access')

failed = Browser()
code, html, url = failed.login('does_not_exist', 'wrong-password')
assert code == 200 and url.endswith('login.php') and 'Invalid username or password.' in html
assert ('POST', 303, 'GET') in failed.redirects.requests
code, html, _ = failed.request('login.php')
assert code == 200 and 'Invalid username or password.' not in html
print('PASS: failed login redirects to GET; refresh consumes no password resubmission')

attacker = Browser()
statuses = [attacker.login('does_not_exist', 'wrong-password')[0] for _ in range(11)]
assert 429 in statuses
print('PASS: failed-login rate limit')
print('All integration checks passed. No live panel requests were made.')
