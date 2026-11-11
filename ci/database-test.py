#!/usr/bin/env python3
"""Real disposable MySQL/MariaDB transactions + HTTP forms/profile store/webhooks.
Requires TEST_MYSQL_HOST/PORT or TEST_MYSQL_SOCKET; NEVER uses production config.
"""
import os,subprocess,tempfile,shutil,socket,time,urllib.request,urllib.error,json,uuid,hashlib,hmac,base64,ssl,threading,http.server
from pathlib import Path
root=Path(__file__).resolve().parents[1]
sock=os.environ.get('TEST_MYSQL_SOCKET','')
host=os.environ.get('TEST_MYSQL_HOST','127.0.0.1'); port=int(os.environ.get('TEST_MYSQL_PORT','3306'))
user=os.environ.get('TEST_MYSQL_USER','root'); password=os.environ.get('TEST_MYSQL_PASSWORD','')
dbname='ethioware_test_'+uuid.uuid4().hex[:12]
args=['mariadb' if shutil.which('mariadb') else 'mysql','--batch','--skip-column-names','-u',user]
args+=['--socket',sock] if sock else ['-h',host,'-P',str(port)]
env={**os.environ,'MYSQL_PWD':password}
def sql(query):return subprocess.check_output(args,input=query.encode(),env=env,stderr=subprocess.PIPE).decode().strip()
def count(table):return int(sql('USE '+dbname+'; SELECT COUNT(*) FROM '+table+';'))
sql('CREATE DATABASE '+dbname+' CHARACTER SET utf8mb4;')
with tempfile.TemporaryDirectory(prefix='ethioware-db-test-') as temp:
    site=Path(temp)/'site';site.mkdir()
    for name in ['api','research-scholars','chatbot']:
        shutil.copytree(root/name,site/name,ignore=shutil.ignore_patterns('config.php'))
    for name in ['apply-submit.php','support-submit.php','forms.php']:shutil.copy(root/name,site/name)
    values=['localhost' if sock else host,user,password,dbname,port,sock or None]
    expr=','.join('null' if v is None else str(v) if isinstance(v,int) else json.dumps(v) for v in values)
    (site/'research-scholars/config.php').write_text('<?php function rsp_get_connection(): mysqli {return new mysqli('+expr+');}')
    # Test-only identity boundary, never deployed. The real write service runs unchanged.
    (site/'chatbot/config.php').write_text('<?php')
    (site/'admin-query-test.php').write_text("<?php require __DIR__.'/chatbot/api/lib.php'; require __DIR__.'/chatbot/api/prompt.php'; require __DIR__.'/chatbot/admin/leads_query.php'; set_exception_handler(function($e){http_response_code(500); echo json_encode(['test_error'=>$e->getMessage()]);}); $db=ew_db(); $db->query(\"SET SESSION sql_mode='STRICT_TRANS_TABLES,ONLY_FULL_GROUP_BY'\"); ew_json(['success'=>true,'result'=>chatbot_admin_fetch_leads($db,[],1,10)]);")
    (site/'profile-store-test.php').write_text("<?php require __DIR__.'/api/lib/profile-write.php'; ew_request(['POST','DELETE']); ew_write_profile(ew_db(), ['issuer'=>'https://public-test.clerk.accounts.dev','user_id'=>'user_one','email'=>'verified@example.org','name'=>'Test','updated_at'=>100], $_SERVER['REQUEST_METHOD'], ew_body());")
    for f in ['db/applications.sql','db/supporters.sql','research-scholars/schema.sql','db/chatbot.sql','db/reliability-auth.sql']:
        sql('USE '+dbname+"; SET SESSION sql_mode='STRICT_TRANS_TABLES,ONLY_FULL_GROUP_BY'; "+(root/f).read_text())
    with socket.socket() as listener:listener.bind(('127.0.0.1',0));httpport=listener.getsockname()[1]
    origin=f'http://127.0.0.1:{httpport}';secret=base64.b64encode(b'disposable-webhook-test-secret').decode()
    php_env={**os.environ,'PUBLIC_ALLOWED_ORIGINS':origin,'APPLY_COHORT':'Test cohort','PUBLIC_AUTH_ENABLED':'true','PUBLIC_CLERK_PUBLISHABLE_KEY':'pk_test_'+base64.b64encode(b'public-test.clerk.accounts.dev$').decode(),'PUBLIC_CLERK_WEBHOOK_SECRET':'whsec_'+secret}
    server=subprocess.Popen(['php','-S',f'127.0.0.1:{httpport}','-t',str(site)],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,env=php_env)
    def request(path,data,key=None,method='POST',extra=None):
        body=json.dumps(data).encode() if isinstance(data,dict) else data
        headers={'Origin':origin,'Content-Type':'application/json' if isinstance(data,dict) else 'application/x-www-form-urlencoded'}
        if key:headers['Idempotency-Key']=key
        headers.update(extra or {})
        req=urllib.request.Request(origin+path,data=body,headers=headers,method=method)
        try:r=urllib.request.urlopen(req)
        except urllib.error.HTTPError as e:r=e
        return r.status,json.loads(r.read())
    def webhook(kind,data,event_id=None,signature_valid=True):
        payload=json.dumps({'type':kind,'data':data,'timestamp':int(time.time()*1000)}).encode()
        eid=event_id or 'msg_'+uuid.uuid4().hex;ts=str(int(time.time()))
        signature=base64.b64encode(hmac.new(base64.b64decode(secret),eid.encode()+b'.'+ts.encode()+b'.'+payload,hashlib.sha256).digest()).decode()
        return request('/api/clerk-webhook.php',payload,extra={'Content-Type':'application/json','svix-id':eid,'svix-timestamp':ts,'svix-signature':'v1,'+(signature if signature_valid else 'invalid')})
    try:
        for _ in range(100):
            try:
                with socket.create_connection(('127.0.0.1',httpport),timeout=.1):break
            except OSError:time.sleep(.05)
        apply=b'full_name=Test&email=test%40example.org&highschool=School&citizenship=Ethiopia&program=Engineering+Basics&grade=12&gpa=95&telegram=test_user&where_heard=LinkedIn&linkedin_follow=Yes'
        key=str(uuid.uuid4()); first=request('/apply-submit.php',apply,key); assert first[0]==200, first
        assert request('/apply-submit.php',apply,key)[0]==200 and count('applications')==1 and count('crm_outbox')==1
        assert request('/apply-submit.php',apply.replace(b'gpa=95',b'gpa=96'),key)[0]==409 and count('applications')==1
        sql("USE "+dbname+"; INSERT INTO chatbot_leads(session_id,referral_token) VALUES ('11111111-1111-4111-8111-111111111111','22222222-2222-4222-8222-222222222222'); INSERT INTO chatbot_events(referral_token,event,detail,created_at) VALUES ('22222222-2222-4222-8222-222222222222','apply_step','9','2026-10-24 10:00:00'),('22222222-2222-4222-8222-222222222222','apply_step','10','2026-10-24 10:01:00');")
        admin=request('/admin-query-test.php',b'',method='GET'); assert admin[0]==200,admin
        assert admin[1]['result']['rows'][0]['last_step']=='10'
        support=b'support_type=sponsor&full_name=Test&email=test%40example.org&country=Ethiopia&sponsor_amount=25&sponsor_frequency=monthly'
        assert request('/support-submit.php',support,str(uuid.uuid4()))[0]==200 and count('supporters')==1
        profile={'full_name':'Learner','audience':'learner','education_stage':'grade_12','interests':['research'],'organization':'','telegram':'','contact_preference':'email','consent_contact':False,'landing_path':'/apply','campaign':{}}
        pkey=str(uuid.uuid4());assert request('/profile-store-test.php',profile,pkey)[0]==200
        assert request('/profile-store-test.php',profile,pkey)[0]==200 and count('user_profiles')==1 and count('contact_consents')==1
        profile['consent_contact']=True;assert request('/profile-store-test.php',profile,str(uuid.uuid4()))[0]==200 and count('contact_consents')==2
        profile['consent_contact']=False;assert request('/profile-store-test.php',profile,str(uuid.uuid4()))[0]==200 and count('contact_consents')==3
        invalid={**profile,'education_stage':'invalid'};assert request('/profile-store-test.php',invalid,str(uuid.uuid4()))[0]==422
        assert sql('USE '+dbname+'; SELECT version FROM user_profiles;')=='4'
        # Simulate CRM queue schema failure: the form write rolls back too.
        before=count('applications');sql('USE '+dbname+'; RENAME TABLE crm_outbox TO held_outbox;')
        assert request('/apply-submit.php',apply,str(uuid.uuid4()))[0]==503 and count('applications')==before
        sql('USE '+dbname+'; RENAME TABLE held_outbox TO crm_outbox;')
        user_data={'id':'user_one','updated_at':200,'primary_email_address_id':'email_one','email_addresses':[{'id':'email_one','email_address':'new@example.org','verification':{'status':'verified'}}]}
        assert webhook('user.updated',user_data,signature_valid=False)[0]==401
        eid='msg_'+uuid.uuid4().hex;assert webhook('user.updated',user_data,eid)[0]==200
        assert webhook('user.updated',user_data,eid)[0]==200 and count('webhook_events')==1
        assert sql('USE '+dbname+'; SELECT email FROM user_profiles;')=='new@example.org'
        assert webhook('user.updated',{**user_data,'updated_at':150,'email_addresses':[]})[0]==200
        assert sql('USE '+dbname+'; SELECT email FROM user_profiles;')=='new@example.org'
        deleted=request('/profile-store-test.php',{},str(uuid.uuid4()),'DELETE'); assert deleted[0]==200, deleted
        assert sql('USE '+dbname+'; SELECT email FROM user_profiles;')=='' and count('contact_consents')==0
        assert request('/profile-store-test.php',profile,str(uuid.uuid4()))[0]==403
        assert request('/profile-store-test.php',{**profile,'consent_contact':False},pkey)[0]==403
        assert webhook('user.created',user_data)[0]==200 and sql('USE '+dbname+'; SELECT email FROM user_profiles;')==''
        assert webhook('user.deleted',{'id':'user_two'})[0]==200 and count('user_profiles')==2
        # Exercise the real cron worker over verified local HTTPS, including HMAC and retries.
        cert=Path(temp)/'cert.pem';private=Path(temp)/'key.pem'
        subprocess.run(['openssl','req','-x509','-newkey','rsa:2048','-nodes','-keyout',str(private),'-out',str(cert),'-days','1','-subj','/CN=localhost','-addext','subjectAltName=DNS:localhost'],check=True,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
        delivered=[]; receiver_status=[503]
        class CRM(http.server.BaseHTTPRequestHandler):
            def do_POST(self):
                body=self.rfile.read(int(self.headers['Content-Length']))
                assert hmac.compare_digest(self.headers['X-Instatic-Signature'],hmac.new(b'disposable-crm-secret',body,hashlib.sha256).hexdigest())
                payload=json.loads(body); assert payload['event_id']==self.headers['Idempotency-Key']
                delivered.append(payload);self.send_response(receiver_status[0]);self.send_header('Content-Length','8');self.send_header('Connection','close');self.end_headers();self.wfile.write(b'accepted')
            def log_message(self,*args):pass
        receiver=http.server.HTTPServer(('127.0.0.1',0),CRM)
        tls=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER);tls.load_cert_chain(cert,private);receiver.socket=tls.wrap_socket(receiver.socket,server_side=True)
        thread=threading.Thread(target=receiver.serve_forever,daemon=True);thread.start()
        worker_env={**php_env,'NO_PROXY':'localhost,127.0.0.1','no_proxy':'localhost,127.0.0.1','ETHIOWARE_SITE_ROOT':str(site),'PUBLIC_CRM_ENABLED':'true','PUBLIC_CRM_URL':f'https://localhost:{receiver.server_port}/sync','PUBLIC_CRM_SECRET':'disposable-crm-secret'}
        def worker(*args):return subprocess.run(['php','-d','curl.cainfo='+str(cert),str(root/'scripts/crm-worker.php'),*args],env=worker_env,capture_output=True,text=True)
        try:
            first=worker();assert first.returncode==0,first.stderr
            assert int(sql('USE '+dbname+'; SELECT COUNT(*) FROM crm_outbox WHERE attempts=1 AND delivered_at IS NULL;'))>0
            calls=len(delivered);worker();assert len(delivered)==calls, 'backoff must prevent immediate replay'
            sql('USE '+dbname+'; UPDATE crm_outbox SET next_attempt_at=NOW() WHERE delivered_at IS NULL;')
            receiver_status[0]=200;done=worker();assert done.returncode==0,done.stderr
            assert sql('USE '+dbname+'; SELECT COUNT(*) FROM crm_outbox WHERE delivered_at IS NULL;')=='0', (done.stdout,done.stderr,sql('USE '+dbname+'; SELECT last_error FROM crm_outbox WHERE delivered_at IS NULL;'))
            assert any(event['data'].get('deleted') for event in delivered)
            # Exhaust one independent event, then replay it deliberately.
            event_id='f'*64
            sql("USE "+dbname+"; INSERT INTO crm_outbox(event_id,aggregate_type,aggregate_id,version,payload,attempts) VALUES ('"+event_id+"','profile','dead_test',1,'{}',9);")
            receiver_status[0]=503;dead=worker();assert dead.returncode==1
            replay_id=sql("USE "+dbname+"; SELECT id FROM crm_outbox WHERE event_id='"+event_id+"';")
            receiver_status[0]=200;replayed=worker('--replay='+replay_id);assert replayed.returncode==0,replayed.stderr
            assert sql('USE '+dbname+'; SELECT COUNT(*) FROM crm_outbox WHERE dead_at IS NOT NULL;')=='0'
        finally:receiver.shutdown();receiver.server_close()
        print('Database/HTTPS worker tests passed: idempotency, changed payload, queue rollback, profile/consent, signed/duplicate/out-of-order webhooks, deletion tombstones, signed CRM delivery, backoff, dead letters and replay')
    finally:
        server.terminate();server.wait(timeout=5)
        sql('DROP DATABASE '+dbname+';')
