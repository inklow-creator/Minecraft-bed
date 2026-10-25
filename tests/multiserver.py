"""Local mock-panel checks. Does not contact or operate a live Minecraft server."""
import http.cookiejar
import json
import pathlib
import re
import subprocess
import threading
import urllib.error
import urllib.parse
import urllib.request
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

ROOT = pathlib.Path(__file__).resolve().parents[1]
CONFIG = ROOT / 'config.php'
original = CONFIG.read_bytes()
calls = []

class Panel(BaseHTTPRequestHandler):
    def log_message(self, *args): pass
    def do_GET(self):
        assert self.headers.get('Authorization') == 'Bearer local-mock-key'
        self.send_response(200)
        self.send_header('Content-Type', 'application/json')
        self.end_headers()
        self.wfile.write(json.dumps({'attributes':{'current_state':'running','resources':{'cpu_absolute':12,'memory_bytes':1048576,'uptime':60000}}}).encode())
    def do_POST(self):
        calls.append((self.path, json.loads(self.rfile.read(int(self.headers['Content-Length'])))))
        self.send_response(204)
        self.end_headers()

server = ThreadingHTTPServer(('127.0.0.1', 18082), Panel)
threading.Thread(target=server.serve_forever, daemon=True).start()
jar = http.cookiejar.CookieJar()
browser = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))
BASE = 'http://127.0.0.1:18081/'

def request(path, data=None):
    body = urllib.parse.urlencode(data).encode() if data is not None else None
    try: response = browser.open(BASE + path, body, timeout=10)
    except urllib.error.HTTPError as error: response = error
    return response.status, response.read().decode(), response.url

def token(html): return re.search(r'name="csrf" value="([a-f0-9]+)"',html)[1]

try:
    config = """<?php
if (!defined('GOLDCRAFT_INTERNAL')) { http_response_code(404); exit; }
return ['database'=>['host'=>'127.0.0.1;port=13307','name'=>'goldcraft_repair_test','user'=>'gc_repair_test','password'=>'Disposable-local-db-123'],
'panel'=>['url'=>'http://127.0.0.1:18082','key'=>'local-mock-key','server'=>'aaaaaaaa','servers'=>['aaaaaaaa'=>'Alpha','bbbbbbbb'=>'Beta'],'allow_http'=>true]];
"""
    CONFIG.write_text(config)
    _, html, _ = request('login.php')
    code, html, url = request('login.php',{'csrf':token(html),'username':'TestOwner','password':'Disposable-local-owner-123'})
    assert code==200 and url.endswith('dashboard.php')
    code, html, _ = request('controls.php?server=aaaaaaaa')
    first_csrf = token(html)
    assert 'name="server" value="aaaaaaaa"' in html and '>Alpha<' in html
    request('controls.php?server=bbbbbbbb')
    code, html, url = request('controls.php',{'csrf':first_csrf,'server':'aaaaaaaa','action':'power','signal':'start','confirm':'yes'})
    assert calls == [('/api/client/servers/aaaaaaaa/power',{'signal':'start'})]
    assert 'Request sent.' in html and 'name="server" value="aaaaaaaa"' in html
    print('PASS: a form targets its original server even after another tab switches the session')
    code, _, _ = request('controls.php?server=cccccccc')
    assert code==400 and len(calls)==1
    code, html, _ = request('controls.php',{'csrf':first_csrf,'action':'power','signal':'start','confirm':'yes'})
    assert 'Reload this page' in html and len(calls)==1
    print('PASS: unknown and missing server targets cannot operate a server')
    _, html, _ = request('activity.php')
    assert 'Alpha [aaaaaaaa]' in html
    print('PASS: audit records identify the target server')
    code, body, _ = request('panel-live.php?server=bbbbbbbb')
    payload = json.loads(body)
    assert code == 200 and payload['state'] == 'running' and payload['resources']['cpu_absolute'] == 12
    code, _, _ = request('panel-live.php?server=unknown')
    assert code == 400
    _, html, _ = request('controls.php?server=aaaaaaaa')
    assert 'name="server" value="aaaaaaaa"' in html
    print('PASS: live status validates explicit server and does not switch the selected session')

    CONFIG.write_text(config.replace("'allow_http'=>true", "'allow_http'=>false"))
    _, html, _ = request('controls.php')
    assert 'explicitly enabled HTTP' in html and 'disabled' in html
    print('PASS: HTTP is rejected unless explicitly enabled in protected configuration')
finally:
    CONFIG.write_bytes(original)
    server.shutdown()
