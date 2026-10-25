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
assert 'Unavailable' in html
for path, title in [('dashboard.php', 'Overview'), ('controls.php', 'Server controls'), ('console.php', 'Console'), ('activity.php', 'Activity log'), ('staff.php', 'Staff accounts'), ('connection.php', 'Connection')]:
    page_code, page_html, page_url = owner.request(path)
    assert page_code == 200 and page_url.endswith(path)
    assert '<title>' + title + ' · GoldCraft</title>' in page_html
    if path != 'console.php': assert 'href="' + path + '" aria-current="page"' in page_html
assert 'name="action" value="power"' not in html and 'name="action" value="create_user"' not in html
_, controls, _ = owner.request('controls.php')
assert 'disabled' in controls and 'Start server' in controls
_, connection, _ = owner.request('connection.php')
assert 'Client API key' in connection and 'YOUR_CLIENT_API_KEY' not in connection and 'Built for your team' in connection
print('PASS: separate page routes, active navigation, disconnected controls, and connection guide')
csrf = token(html)
code, _, _ = owner.request('dashboard.php', {'csrf': 'bad', 'action': 'power', 'signal': 'start'})
assert code == 403
print('PASS: owner login, disconnected state and authenticated CSRF rejection')

password = 'Disposable-test-pass-123'
for role in ('admin', 'operator', 'viewer'):
    code, html, url = owner.request('staff.php', {'csrf': csrf, 'action': 'create_user', 'username': 'test_' + role, 'password': password, 'role': role})
    assert code == 200 and url.endswith('staff.php') and 'Staff account created' in html
    member = Browser()
    code, member_html, url = member.login('test_' + role, password)
    assert code == 200 and url.endswith('dashboard.php')
    assert 'href="staff.php"' not in member_html
    assert 'href="console.php"' not in member_html
    for private_path in ('staff.php', 'console.php', 'connection.php'):
        denied_code, _, _ = member.request(private_path)
        assert denied_code == 403
    member_csrf = token(member_html)
    _, denied, _ = member.request('dashboard.php', {'csrf': member_csrf, 'action': 'command', 'command': 'say forbidden', 'confirm': 'yes'})
    assert 'Only the owner can run console commands' in denied
    _, denied, _ = member.request('dashboard.php', {'csrf': member_csrf, 'action': 'create_user', 'username': 'escalated', 'password': password, 'role': 'admin'})
    assert 'Only the owner can manage accounts' in denied
    if role != 'admin':
        _, denied, _ = member.request('dashboard.php', {'csrf': member_csrf, 'action': 'power', 'signal': 'start', 'confirm': 'yes'})
        assert 'Your role cannot change server power' in denied
    else:
        _, power_html, _ = member.request('controls.php')
        assert 'Start server' in power_html
    print('PASS:', role, 'permissions and forged POST rejection')

_, html, _ = owner.request('staff.php')
row = re.search(r'<tr><td>.*?<strong>test_viewer</strong>.*?</tr>', html, re.S)[0]
row = row[row.rfind('<tr>'):]
user_id = re.search(r'name="user_id" value="(\d+)"', row)[1]
_, html, _ = owner.request('staff.php', {'csrf': csrf, 'action': 'revoke_user', 'user_id': user_id})
assert 'Access revoked' in html
_, _, url = member.request('dashboard.php')
assert url.endswith('login.php')
print('PASS: revocation invalidates existing session access')

_, html, _ = owner.request('dashboard.php', {'csrf': csrf, 'action': 'create_user', 'username': 'ExtraOwner', 'password': password, 'role': 'owner'})
assert 'Staff account created' in html
# Owners can grant Owner, but cannot edit or revoke a different owner.
second = Browser()
code, second_html, url = second.login('ExtraOwner', password)
assert code == 200 and url.endswith('dashboard.php')
second_csrf = token(second_html)
_, denied, _ = second.request('staff.php', {'csrf':second_csrf,'action':'edit_user','user_id':'1','username':'HijackedOwner','role':'viewer','password':password})
assert 'Another owner is protected' in denied
_, denied, _ = second.request('staff.php', {'csrf':second_csrf,'action':'revoke_user','user_id':'1'})
assert 'Account cannot be revoked' in denied
_, denied, _ = owner.request('staff.php', {'csrf':csrf,'action':'edit_user','user_id':'1','username':os.environ['TEST_OWNER_USER'],'role':'viewer','password':''})
assert 'must remain an owner' in denied
print('PASS: another owner cannot be edited or revoked; self-demotion blocked')
# Reset a non-owner account, rename it and invalidate its existing session.
admin = Browser()
_, _, _ = admin.login('test_admin', password)
_, team_html, _ = owner.request('staff.php')
row = re.search(r'<strong>test_admin</strong>.*?</tr>',team_html,re.S)[0]
admin_id = re.search(r'name="user_id" value="(\d+)"',row)[1]
_, edited, _ = owner.request('staff.php', {'csrf':csrf,'action':'edit_user','user_id':admin_id,'username':'renamed_admin','role':'operator','password':'Reset-disposable-pass-456'})
assert 'Account updated' in edited
_, _, old_url = admin.request('dashboard.php')
assert old_url.endswith('login.php')
code, new_html, url = admin.login('renamed_admin','Reset-disposable-pass-456')
assert code == 200 and url.endswith('dashboard.php') and 'href="staff.php"' not in new_html
_, edited, _ = owner.request('staff.php', {'csrf':csrf,'action':'edit_user','user_id':admin_id,'username':'renamed_admin','role':'owner','password':''})
assert 'Account updated' in edited
_, denied, _ = owner.request('staff.php', {'csrf':csrf,'action':'edit_user','user_id':admin_id,'username':'altered_owner','role':'viewer','password':''})
assert 'Another owner is protected' in denied
print('PASS: username/password/role edits invalidate sessions; promoted owners become protected')
code, _, _ = owner.request('logout.php', {'csrf': csrf})
assert code == 200
_, _, url = owner.request('dashboard.php')
assert url.endswith('login.php')
print('PASS: owner creation permitted and logout clears access')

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
