#!/usr/bin/env python3
"""Disposable PHP server; no database or real accounts. Checks unavailable/validation boundaries."""
import os,subprocess,socket,time,urllib.request,urllib.error,json
with socket.socket() as sock:
    sock.bind(('127.0.0.1',0)); port=sock.getsockname()[1]
server=subprocess.Popen(['php','-S',f'127.0.0.1:{port}','-t','.'],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,env={**os.environ,'PUBLIC_ALLOWED_ORIGINS':f'http://127.0.0.1:{port}'})
def request(path,data=None,headers=None,method=None):
    req=urllib.request.Request(f'http://127.0.0.1:{port}'+path,data=data,headers=headers or {},method=method)
    try: response=urllib.request.urlopen(req)
    except urllib.error.HTTPError as e: response=e
    return response.status,response.headers,response.read().decode()
try:
    for _ in range(100):
        try:
            with socket.create_connection(('127.0.0.1',port),timeout=.1):break
        except OSError: time.sleep(.05)
    status,headers,body=request('/api/public-config.php'); config=json.loads(body)
    assert status==200 and config['success'] and config['auth_enabled'] is False
    assert headers['Cache-Control']=='no-store' and 'SECRET' not in body
    for kind in ['apply','sponsor','mentor','research']:
        status,_,body=request('/forms.php?type='+kind);assert status==200 and '<form method="post"' in body and '_request_id' in body
    for path in ['/apply-submit.php','/support-submit.php','/research-scholars/save_signup.php']:
        status,_,body=request(path);assert status==405 and json.loads(body)['success'] is False
        status,_,body=request(path,b'full_name%5B%5D=bad',{'Content-Type':'application/x-www-form-urlencoded'});assert status==422 and json.loads(body)['code']=='invalid_field'
        status,_,body=request(path,b'full_name=Someone',{'Content-Type':'application/x-www-form-urlencoded','Origin':'https://attacker.example'});assert status==403
    status,_,body=request('/forms.php?type=apply',b'full_name=Example',{'Content-Type':'application/x-www-form-urlencoded'});assert status==422 and 'text' in body and '<form' in body
    status,_,body=request('/api/profile.php');assert status==503 and json.loads(body)['success'] is False
    status,_,body=request('/api/clerk-webhook.php',b'{}',{'Content-Type':'application/json'});assert status==503
    print('HTTP method, validation, disabled-auth, origin, native form and no-store checks passed')
finally:
    server.terminate();server.wait(timeout=5)
