#!/usr/bin/env python3
"""Disposable DB/HTTP journal integration. Identity and Zenodo transport replaced ONLY in temp copy.
Run with TEST_MYSQL_SOCKET or TEST_MYSQL_HOST/PORT. Never reads production config.
"""
import re, os, subprocess, tempfile, shutil, socket, time, json, urllib.request, urllib.error, uuid, hashlib
from pathlib import Path
root=Path(__file__).resolve().parents[1]
name='journal_test_'+uuid.uuid4().hex[:12]
sock=os.environ.get('TEST_MYSQL_SOCKET',''); host=os.environ.get('TEST_MYSQL_HOST','127.0.0.1'); port=int(os.environ.get('TEST_MYSQL_PORT','3306'))
args=['mariadb' if shutil.which('mariadb') else 'mysql','--batch','--skip-column-names','-u',os.environ.get('TEST_MYSQL_USER','root')]
args+=['--socket',sock] if sock else ['-h',host,'-P',str(port)]
env={**os.environ,'MYSQL_PWD':os.environ.get('TEST_MYSQL_PASSWORD','')}
def sql(q): return subprocess.check_output(args,input=('USE '+name+'; '+q).encode(),env=env,stderr=subprocess.PIPE).decode().strip()
subprocess.run(args,input=('CREATE DATABASE '+name+' CHARACTER SET utf8mb4;').encode(),env=env,check=True)
server=None
try:
 with tempfile.TemporaryDirectory(prefix='ethioware-journal-test-') as tmp:
  site=Path(tmp)/'site'; site.mkdir(); storage=Path(tmp)/'private'; storage.mkdir()
  for folder in ['api','chatbot','research-scholars','pages','scripts']:
   shutil.copytree(root/folder,site/folder,ignore=shutil.ignore_patterns('config.php'))
  (site/'chatbot/config.php').write_text('<?php')
  vals=['localhost' if sock else host,os.environ.get('TEST_MYSQL_USER','root'),os.environ.get('TEST_MYSQL_PASSWORD',''),name,port,sock or None]
  expr=','.join('null' if x is None else str(x) if isinstance(x,int) else json.dumps(x) for x in vals)
  (site/'research-scholars/config.php').write_text('<?php function rsp_get_connection(): mysqli { return new mysqli('+expr+'); }')
  sql((root/'db/reliability-auth.sql').read_text()); sql((root/'db/journal.sql').read_text()); sql((root/'db/journal.sql').read_text())
  sql((root/'db/journal-auth.sql').read_text()); sql((root/'db/journal-admin.sql').read_text()); sql((root/'db/journal-admin.sql').read_text())
  # Keep endpoint validation, ownership, transactions and all SQL real; fake identity at one boundary.
  p=site/'api/lib/profile.php'; p.write_text(p.read_text().replace('function ew_public_auth():','function original_ew_public_auth():')+'''
function ew_public_auth(): array {
 $id=$_SERVER['HTTP_X_TEST_USER']??''; if (!$id) ew_fail(401,'sign_in','Sign in.');
 return ['issuer'=>'https://public.test','user_id'=>$id,'email'=>$id.'@example.org','name'=>'Synthetic Student'];
}
''')
  p=site/'api/lib/journal.php'; p.write_text(p.read_text().replace('function j_staff(mysqli','function original_j_staff(mysqli')+'''
function j_staff(mysqli $db,string $permission): array {
 $who=['issuer'=>'https://staff.test','user_id'=>$_SERVER['HTTP_X_TEST_STAFF']??''];
 if (!j_one($db,'SELECT permission FROM journal_grants WHERE issuer=? AND subject=? AND permission=?',[$who['issuer'],$who['user_id'],$permission])) ew_fail(403,'journal_grant','No journal permission.');
 return $who;
}
''')
  with socket.socket() as s: s.bind(('127.0.0.1',0)); httpport=s.getsockname()[1]
  origin='http://127.0.0.1:'+str(httpport)
  config={**os.environ,'PUBLIC_ALLOWED_ORIGINS':origin,'JOURNAL_READ_ENABLED':'true','JOURNAL_INTAKE_ENABLED':'true','JOURNAL_POLICY_APPROVED':'true','JOURNAL_ABANDONED_DAYS':'7','JOURNAL_GUARDIAN_CONTACT':'info@ethioware.org','JOURNAL_LANGUAGES':'English','JOURNAL_LICENSE':'cc-by-4.0','JOURNAL_PRIVATE_STORAGE':str(storage),'JOURNAL_ZENODO_ENV':'production','JOURNAL_PUBLISH_ENABLED':'true','JOURNAL_ZENODO_PRODUCTION_TOKEN':'synthetic-test-token','ETHIOWARE_SITE_ROOT':str(site)}
  (site/'router.php').write_text("<?php if(str_starts_with($_SERVER['REQUEST_URI'],'/ethioware-journal')) {require __DIR__.'/pages/journal.php'; return true;} return false;")
  log=open(Path(tmp)/'php.log','w+')
  mail=Path(tmp)/'mail.txt'; outbox=Path(tmp)/'outbox.txt'; outbox.write_text(''); mail_down=Path(tmp)/'mail-down'
  # Stand-in transport: keeps the latest message and a running outbox, and refuses mail while mail_down exists.
  sender=Path(tmp)/'sendmail.sh'; sender.write_text(f'test -e "{mail_down}" && exit 1\ncat > "{mail}"\ncat "{mail}" >> "{outbox}"\n')
  sendmail='sendmail_path=/bin/sh '+str(sender)
  command=['php','-d','upload_max_filesize=20M','-d','post_max_size=21M','-d',sendmail,'-S','127.0.0.1:'+str(httpport),'-t',str(site),str(site/'router.php')]
  server=subprocess.Popen(command,env=config,stdout=log,stderr=log)
  def req(path,body=None,user='one',staff='',method=None,content_type=None,cookie=None):
   data=json.dumps(body).encode() if isinstance(body,dict) else body
   h={'Origin':origin,'X-Test-User':user,'X-Test-Staff':staff}
   if cookie: h['Cookie']=cookie
   if data is not None:h['Content-Type']=content_type or 'application/json'
   r=urllib.request.Request(origin+path,data=data,headers=h,method=method or ('POST' if data is not None else 'GET'))
   try: response=urllib.request.urlopen(r)
   except urllib.error.HTTPError as e: response=e
   raw=response.read(); ct=response.headers.get('Content-Type','')
   return response.status,json.loads(raw) if 'application/json' in ct else raw,response.headers
  def post(body,**kw):
   code,data,_=req('/api/journal/workspace.php',body,**kw); return code,data
  def review(body):
   code,data,_=req('/api/journal/reviewer.php',body,staff='editor'); return code,data
  for _ in range(100):
   try:
    if req('/api/journal/workspace.php')[0]==200:break
   except OSError:time.sleep(.05)
  def minimal_pdf():
   objects=[b'<< /Type /Catalog /Pages 2 0 R >>',b'<< /Type /Pages /Kids [3 0 R] /Count 1 >>',b'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] >>']
   out=b'%PDF-1.4\n'; at=[]
   for n,o in enumerate(objects,1): at.append(len(out)); out+=b'%d 0 obj\n%s\nendobj\n'%(n,o)
   start=len(out); out+=b'xref\n0 4\n0000000000 65535 f \n'+b''.join(b'%010d 00000 n \n'%x for x in at)
   return out+b'trailer\n<< /Size 4 /Root 1 0 R >>\nstartxref\n%d\n%%%%EOF\n'%start
  def upload(kind,contents=minimal_pdf(),ext='pdf',user='one',consent=True):
   boundary='journaltestboundary'; body=b''
   for k,v in [('kind',kind),('consent','true' if consent else 'false')]:body+=f'--{boundary}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode()
   body+=f'--{boundary}\r\nContent-Disposition: form-data; name="file"; filename="test.{ext}"\r\nContent-Type: application/pdf\r\n\r\n'.encode()+contents+f'\r\n--{boundary}--\r\n'.encode()
   return req('/api/journal/upload.php',body,user=user,content_type='multipart/form-data; boundary='+boundary)
  # Enrollment verification is gone: no transcript is accepted and no onboarding action exists.
  assert upload('transcript')[0]==422
  assert upload('manuscript',b'not a pdf')[0]==422
  code,data,_=upload('manuscript'); assert code==200,data; manuscript=data['file']['id']
  assert post({'action':'onboard','full_name':'Test','school':'School','consent':True})[0]!=200
  assert 'verification' not in req('/api/journal/workspace.php')[1]
  # Transcripts collected earlier stay private, reviewable by staff and subject to cleanup.
  transcript='e'*32; (storage/transcript).write_bytes(b'%PDF-synthetic'); digest=hashlib.sha256(b'%PDF-synthetic').hexdigest()
  sql("INSERT INTO journal_files (id,account_id,kind,filename,mime,bytes,sha256,expires_at) SELECT '"+transcript+"',id,'transcript','verification.pdf','application/pdf',14,'"+digest+"',DATE_ADD(NOW(),INTERVAL 90 DAY) FROM journal_accounts WHERE subject='one';")
  assert req('/api/journal/file.php?id='+transcript)[0]==403
  assert req('/api/journal/file.php?id='+manuscript,user='two')[0]==403
  assert req('/api/journal/reviewer.php?action=verifications',staff='unrelated')[0]==403
  for perm in ['verify','review','publish','maintain']: sql("INSERT INTO journal_grants VALUES ('https://staff.test','editor','"+perm+"');")
  code,_,headers=req('/api/journal/file.php?id='+transcript+'&staff=1',staff='editor'); assert code==200 and 'no-store' in headers['Cache-Control'] and headers['Expires']=='0'
  assert sql("SELECT COUNT(*) FROM journal_audit WHERE action='document_access';")=='1'
  draft={'title':'Synthetic discovery of students’ “habits”','abstract':'A test abstract','subject':'Computing','keywords':'testing, research','authors':[{'name':'Stu’dent,Test','affiliation':'School','email':'one@example.org'}],'corresponding_email':'one@example.org','manuscript':manuscript,'ethics':'None','conflicts':'None','license':'cc-by-4.0','originality':True,'authorship':True,'posting_authorization':True}
  code,data=post({'action':'save','draft':draft}); assert code==200,data; mid=data['id']; rev=data['revision']
  assert post({'action':'save','id':mid,'revision':rev,'draft':draft},user='two')[0]==404
  assert post({'action':'save','draft':draft},user='two')[0]==422 # stolen file reference
  assert sql("SELECT COUNT(*) FROM journal_accounts WHERE consent_at IS NOT NULL;")=='0'
  # External coauthors approve exactly one saved draft using verified identity and an expiring secret.
  co={**draft,'authors':draft['authors']+[{'name':'External author','affiliation':'Other School','email':'two@example.org'}]}
  code,extra=post({'action':'save','draft':co}); assert code==200,extra; coid=extra['id']
  assert post({'action':'submit','id':coid})[0]==422
  links=lambda: re.findall(r'#confirm=([a-f0-9]{32})\.([a-f0-9]{64})',outbox.read_text())
  invited="SELECT COUNT(*) FROM journal_confirmations WHERE email='two@example.org';"
  # A refused invitation is withdrawn, so it can be sent again straight away.
  mail_down.write_text('1'); code,data=post({'action':'invite','id':coid}); assert code==200 and 'could not email two@example.org' in data['message'],data
  assert sql(invited)=='0' and links()==[]; mail_down.unlink()
  # Invitations are emailed at once, with queued notifications still switched off.
  code,data=post({'action':'invite','id':coid}); assert code==200 and 'emailed to two@example.org' in data['message'] and 'invites' not in data,data
  assert len(links())==1 and 'To: two@example.org' in outbox.read_text() and 'one@example.org listed you' in outbox.read_text()
  assert sql("SELECT COUNT(*) FROM journal_notifications WHERE recipient='two@example.org';")=='0'
  assert 'No invitations to send' in post({'action':'invite','id':coid})[1]['message'] and len(links())==1
  # An unanswered invitation can be resent after ten minutes, and the old link stops working.
  stale=links()[0]; sql('UPDATE journal_confirmations SET expires_at=DATE_SUB(expires_at,INTERVAL 11 MINUTE);')
  assert post({'action':'invite','id':coid})[0]==200 and len(links())==2
  assert req('/api/journal/confirm.php',{'id':stale[0],'token':stale[1],'action':'preview'},user='two')[0]==404
  cid,token=links()[-1]
  assert req('/api/journal/confirm.php',{'id':cid,'token':token,'action':'preview'},user='three')[0]==404
  preview=req('/api/journal/confirm.php',{'id':cid,'token':token,'action':'preview'},user='two'); assert preview[0]==200 and 'email' not in preview[1]['draft']['authors'][0]
  assert req('/api/journal/coauthor-file.php',{'id':cid,'token':token},user='two')[0]==200
  assert req('/api/journal/coauthor-file.php',{'id':cid,'token':token,'file':transcript},user='two')[0]==404
  assert req('/api/journal/confirm.php',{'id':cid,'token':token,'confirm':True},user='two')[0]==200
  sql('UPDATE journal_confirmations SET expires_at=DATE_SUB(expires_at,INTERVAL 11 MINUTE);')
  assert 'No invitations to send' in post({'action':'invite','id':coid})[1]['message'] and len(links())==2 # confirmed
  co['abstract']='Changed after confirmation'
  assert post({'action':'save','id':coid,'revision':extra['revision'],'draft':co})[0]==200
  assert post({'action':'submit','id':coid})[0]==422
  assert req('/api/journal/confirm.php',{'id':cid,'token':token,'confirm':True},user='two')[0]==409
  assert post({'action':'save','id':mid,'revision':999,'draft':draft})[0]==409
  bad={**draft,'posting_authorization':False}
  code,data=post({'action':'save','id':mid,'revision':rev,'draft':bad}); assert code==200,data; rev=data['revision']
  assert post({'action':'submit','id':mid})[0]==422
  code,data=post({'action':'save','id':mid,'revision':rev,'draft':draft}); rev=data['revision']; assert code==200,data
  code,data=post({'action':'submit','id':mid}); assert code==200 and data['email_sent'] is True and 'receipt' not in data and 'one@example.org' in data['message'],data
  sent=outbox.read_text()
  assert sent.count('We received your submission')==1 and 'To: one@example.org' in sent and 'Manuscript ID: '+mid in sent and 'Title: Synthetic discovery' in sent and 'charset=UTF-8' in sent
  receipt_row="SELECT CONCAT(attempts,':',delivered_at IS NOT NULL) FROM journal_notifications WHERE recipient='one@example.org' AND message LIKE '%Version: {}%';"
  assert sql(receipt_row.format(1))=='1:1'
  code,data=post({'action':'submit','id':mid}); assert code==200 and 'email_sent' not in data
  assert outbox.read_text()==sent # no second receipt
  assert sql('SELECT COUNT(*) FROM journal_versions;')=='1'
  # An account that never verified enrollment can submit, and submitting records its consent.
  assert sql('SELECT COUNT(*) FROM journal_verifications;')=='0'
  assert sql("SELECT policy_revision FROM journal_accounts WHERE subject='one' AND consent_at IS NOT NULL;")=='journal-2026-12-25'
  # The submitted file opens for its author and for review staff, and for nobody else.
  code,_,headers=req('/api/journal/file.php?id='+manuscript); assert code==200 and headers['Content-Disposition'].startswith('attachment')
  assert req('/api/journal/file.php?id='+manuscript+'&staff=1',staff='editor')[0]==200
  assert req('/api/journal/file.php?id='+manuscript,user='two')[0]==403
  assert req('/api/journal/file.php?id='+manuscript,user='')[0]==401
  assert req('/api/journal/file.php?id='+manuscript+'&staff=1',staff='unrelated')[0]==403
  assert post({'action':'save','id':mid,'revision':rev,'draft':draft})[0]==409
  assert review({'action':'decision','id':mid,'version':1,'decision':'revisions','reason':'Clarify methods'})[0]==200
  draft['response']='Methods clarified.'
  code,data=post({'action':'save','id':mid,'revision':rev,'draft':draft}); rev=data['revision']; assert code==200,data
  # A mail outage keeps the submission and leaves the receipt due for the maintenance job.
  mail_down.write_text('')
  code,data=post({'action':'submit','id':mid}); assert code==200 and data['email_sent'] is False and 'submission is saved' in data['message'],data
  assert sql(receipt_row.format(2))=='1:0' and sql('SELECT COUNT(*) FROM journal_versions;')=='2'
  mail_down.unlink()
  retry=subprocess.run(['php','-d',sendmail,str(site/'scripts/journal-maintenance.php')],env={**config,'JOURNAL_NOTIFICATIONS_ENABLED':'true'},capture_output=True,text=True); assert retry.returncode==0,retry.stderr
  assert sql(receipt_row.format(2))=='2:1' and 'Version: 2' in outbox.read_text()
  approve={'action':'decision','id':mid,'version':2,'decision':'approved','reason':'Suitable preprint'}
  assert review(approve)[0]==200
  assert review(approve)[0]==409 and sql('SELECT COUNT(*) FROM journal_jobs;')=='1'
  assert req('/ethioware-journal/articles/'+mid)[0]==404
  # The exact production worker runs against a deterministic local transport fixture, without network.
  fixture=Path(tmp)/'remote.json'; fixture.write_text('{}')
  transport=site/'scripts/transport-fixture.php'
  transport.write_text('''<?php
function j_remote(string $method,string $url,string $token,$body=null,?string $file=null): array {
 $path=getenv('J_TEST_REMOTE'); $state=json_decode(file_get_contents($path),true); $save=function()use(&$state,$path){file_put_contents($path,json_encode($state));};
 if ($method==='POST' && str_ends_with($url,'/depositions')) { $state['creates']=($state['creates']??0)+1; $state['remote']=['id'=>123,'links'=>['bucket'=>'https://zenodo.org/api/files/test'],'metadata'=>$body['metadata'],'files'=>[],'submitted'=>false]; $save(); return $state['remote']; }
 if ($method==='POST' && str_ends_with($url,'/actions/newversion')) { $state['newversions']=($state['newversions']??0)+1; $state['remote']['id']=124; $state['remote']['submitted']=false; $state['remote']['state']='inprogress'; $state['remote']['links']['latest_draft']='https://zenodo.org/api/deposit/depositions/124'; $save(); return $state['remote']; }
 if ($method==='PUT' && $file) { $state['remote']['files'][]=['id'=>'file'.count($state['remote']['files']),'filename'=>basename($url),'checksum'=>hash_file('md5',$file)]; $save(); return []; }
 if ($method==='PUT') { $m=$body['metadata']; // Zenodo tidies text it stores: "Family, Given" spacing, and straight quotes for curly ones.
  $tidy=fn($t)=>preg_replace(['/[\\x{2018}\\x{2019}]/u','/[\\x{201C}\\x{201D}]/u'],["'",'"'],trim($t));
  foreach ($m['creators'] as &$c) $c['name']=preg_replace('/,\s*/',', ',$tidy($c['name'])); unset($c); $m['title']=$tidy($m['title']); $state['remote']['metadata']=$m; $save(); return $state['remote']; }
 if ($method==='DELETE') { $state['remote']['files']=[]; $save(); return []; }
 if ($method==='POST' && str_ends_with($url,'/actions/publish')) { $state['remote']['submitted']=true; $state['remote']['state']='done'; $state['remote']['doi']='10.5281/zenodo.'.$state['remote']['id']; $save(); throw new RuntimeException('lost_response_after_remote_commit'); }
 return $state['remote'];
}
''')
  p=site/'scripts/journal-worker.php'; p.write_text(p.read_text().replace('function j_remote(', 'function original_j_remote(').replace("$db=ew_db();", "require __DIR__.'/transport-fixture.php'; $db=ew_db();"))
  def worker():return subprocess.run(['php',str(p)],env={**config,'J_TEST_REMOTE':str(fixture)},capture_output=True,text=True)
  result=worker(); assert result.returncode==0,result.stderr
  assert sql('SELECT state FROM journal_jobs;')=='reconcile'
  result=worker(); assert json.loads(fixture.read_text())['creates']==1 # no blind retry
  assert review({'action':'reconcile','id':mid,'version':2,'draft_id':'123','reason':'Matched remote marker'})[0]==200
  result=worker(); assert result.returncode==0,result.stderr
  assert sql('SELECT state FROM journal_jobs;')=='done',(result.stderr,sql('SELECT last_error FROM journal_jobs;'))
  assert json.loads(fixture.read_text())['creates']==1
  code,html,_=req('/ethioware-journal/articles/'+mid); assert code==200 and b'Preprint' in html and b'citation_doi' in html and b'one@example.org' not in html
  code,pdf,_=req('/api/journal/download.php?article='+mid+'&version=2',user=''); assert code==200 and pdf.startswith(b'%PDF') and b'https://doi.org/10.5281/zenodo.123  |  Ethioware Journal preprint, version 2' in pdf.replace(b'\\',b''),pdf[:200]
  assert (storage/manuscript).read_bytes()==minimal_pdf() and (storage/(manuscript+'.123')).read_bytes()==pdf
  assert req('/api/journal/download.php?article='+mid+'&version=2',user='')[0]==200
  assert review({'action':'publisher','id':mid,'state':'published','publisher_name':'External Journal','publisher_url':'https://example.org/paper','publisher_citation':'Published citation','reason':'Verified synthetic link'})[0]==200
  assert b'Read published paper' in req('/ethioware-journal/articles/'+mid)[1]
  assert req('/api/journal/download.php?article='+mid+'&version=2',user='')[0]==200 # preprint persists
  assert b'Version 2' in req('/ethioware-journal/articles/'+mid+'/versions/2?format=bibtex')[1]
  assert b'Synthetic discovery' in req('/ethioware-journal/archive?q=Synthetic&subject=Computing&year='+sql('SELECT YEAR(NOW());')+'&status=published')[1]
  assert mid.encode() in req('/ethioware-journal/sitemap.xml')[1]
  assert req('/ethioware-journal/articles/'+('f'*24))[0]==404
  # A later release uses Zenodo versioning, keeps old version URLs and downloads.
  code,data=post({'action':'save','id':mid,'revision':rev,'draft':{**draft,'title':'Second public release'}}); assert code==200,data
  assert post({'action':'submit','id':mid})[0]==200
  assert review({**approve,'version':3})[0]==200
  result=worker(); assert result.returncode==0,result.stderr
  assert review({'action':'reconcile','id':mid,'version':3,'draft_id':'124','reason':'Matched second version'})[0]==200
  result=worker(); assert result.returncode==0,result.stderr
  remote=json.loads(fixture.read_text()); assert remote['creates']==1 and remote['newversions']==1
  assert b'Second public release' in req('/ethioware-journal/articles/'+mid)[1]
  assert b'Synthetic discovery' in req('/ethioware-journal/articles/'+mid+'/versions/2')[1]
  assert req('/api/journal/download.php?article='+mid+'&version=2',user='')[0]==200
  # Deletion schedules private evidence but preserves public file bytes.
  assert req('/api/journal/workspace.php',method='DELETE')[0]==200
  assert sql("SELECT COUNT(*) FROM journal_files WHERE id='"+transcript+"' AND expires_at<=NOW();")=='1'
  assert req('/api/journal/download.php?article='+mid+'&version=2',user='')[0]==200
  maintenance=subprocess.run(['php',str(site/'scripts/journal-maintenance.php')],env=config,capture_output=True,text=True); assert maintenance.returncode==0,maintenance.stderr
  assert not (storage/transcript).exists() and (storage/manuscript).exists()
  print('Journal DB/HTTP tests passed: submission receipt and mail-outage retry, immediate coauthor invitations, submitted-file access, migration replay, consent, upload validation, private access/audit, grant denial, revision conflicts, submission without enrollment verification, immutable submissions, revision loop, unique approval, timeout reconciliation without duplicate deposit, public HTML/citations/search, persistent download, deletion and retention cleanup')
  server.terminate(); server.wait(timeout=5)
  import base64, hmac, struct
  totp_secret=base64.b32encode(os.urandom(20)).decode()
  def totp(step): d=hmac.new(base64.b32decode(totp_secret),struct.pack('>Q',step),'sha1').digest(); o=d[19]&15; return '%06d'%((struct.unpack('>I',d[o:o+4])[0]&0x7fffffff)%1000000)
  server=subprocess.Popen(command,env={**config,'JOURNAL_LOCAL_AUTH_ENABLED':'true','JOURNAL_ADMIN_EMAIL':'Admin@Example.org','JOURNAL_ADMIN_TOTP_SECRET':totp_secret},stdout=log,stderr=log)
  auth_url='/api/journal/auth.php'
  for _ in range(100):
   try:
    if req(auth_url)[0]==200: break
   except OSError: time.sleep(.05)
  def signin(email):
   assert req(auth_url,{'action':'request','email':email})[0]==200
   code=re.search(r'(?m)^[a-f0-9]{24}$',mail.read_text()).group()
   status,_,headers=req(auth_url,{'action':'verify','code':code})
   assert status==200,(email,status)
   cookie=headers['Set-Cookie']
   assert all(flag in cookie.lower() for flag in ('secure','httponly','samesite=lax','path=/'))
   assert req(auth_url,{'action':'verify','code':code})[0]==401
   return cookie.split(';')[0]
  assert req('/api/journal/workspace.php')[0]==401
  first=signin('local-one@example.org')
  second=signin('local-two@example.org')
  code,data=post({'action':'save','draft':{'title':'Local author draft'}},cookie=first)
  assert code==200,data
  assert post({'action':'save','id':data['id'],'revision':data['revision'],'draft':{}},cookie=second)[0]==404
  assert len(req('/api/journal/workspace.php',cookie=first)[1]['manuscripts'])==1
  assert req('/api/journal/workspace.php',cookie=second)[1]['manuscripts']==[]
  assert req(auth_url,{'action':'signout'},cookie=first)[0]==200
  assert req('/api/journal/workspace.php',cookie=first)[0]==401
  assert req('/api/journal/workspace.php',cookie=second,method='DELETE')[0]==200
  assert req('/api/journal/workspace.php',cookie=second)[0]==401
  assert req(auth_url,{'action':'request','email':'local-two@example.org'})[0]==200
  assert req(auth_url,{'action':'verify','code':re.search(r'(?m)^[a-f0-9]{24}$',mail.read_text()).group()})[0]==401   # removed authors stay out
  # Single-administrator reviewer access: use the REAL j_staff (undo the grant stub used above).
  p=site/'api/lib/journal.php'; p.write_text(p.read_text().replace('function j_staff(mysqli','function j_staff_stub(mysqli').replace('function original_j_staff(mysqli','function j_staff(mysqli')); time.sleep(3)  # let any opcode cache notice the file change
  queue='/api/journal/reviewer.php?action=verifications'
  transcript='a'*32; (storage/transcript).write_bytes(b'%PDF-synthetic')
  sql("INSERT INTO journal_accounts (issuer,subject,email) VALUES ('x','fixture','fixture@example.org'); INSERT INTO journal_files (id,account_id,kind,filename,mime,bytes,sha256) SELECT '"+transcript+"',id,'transcript','t.pdf','application/pdf',14,REPEAT('0',64) FROM journal_accounts WHERE subject='fixture';")
  r=req(queue); assert r[0]==401,r[:2]                           # no session
  other=signin('local-three@example.org'); assert req(queue,cookie=other)[0]==403   # ordinary author session
  admin=signin('admin@example.org')                             # email match is case-insensitive
  assert req(queue,cookie=admin)[0]==403 and req(queue,cookie=admin)[1]['code']=='mfa_required'
  assert req('/api/journal/file.php?id='+transcript+'&staff=1',cookie=admin)[0]==403
  assert req(auth_url,{'action':'admin','code':'123456'},cookie=other)[0]==403            # wrong person
  step=int(time.time())//30
  assert req(auth_url,{'action':'admin','code':'000000' if totp(step) != '000000' else '111111'},cookie=admin)[0]==401
  r=req(auth_url,{'action':'admin','code':totp(step)},cookie=admin); assert r[0]==200,r[:2]
  assert req(auth_url,{'action':'admin','code':totp(step)},cookie=admin)[0]==401           # replay refused
  assert req(auth_url,cookie=admin)[1]['admin_verified'] is True and req(auth_url,cookie=other)[1]['admin_verified'] is False
  assert req(queue,cookie=admin)[0]==200
  assert req(queue,cookie=other)[0]==403
  assert req('/api/journal/file.php?id='+transcript+'&staff=1',cookie=admin)[0]==200
  assert sql("SELECT COUNT(*) FROM journal_audit WHERE issuer='ethioware-journal-admin' AND action IN ('admin_signin','document_access');")=='2'
  assert req('/api/journal/reviewer.php',{'action':'verify','id':'1','state':'verified','reason':''},cookie=admin)[0]==422
  assert req('/api/journal/reviewer.php',{'action':'verify','id':'999','state':'verified','reason':'x'},cookie=other)[0]==403
  assert req(auth_url,{'action':'signout'},cookie=admin)[0]==200 and req(queue,cookie=admin)[0]==401
  rate=signin('admin@example.org')
  for _ in range(6): status=req(auth_url,{'action':'admin','code':'000000'},cookie=rate)[0]
  assert status==429                                            # brute force is throttled
  # The administrator signs in like an author, so removing that author account must never lock them out.
  sql('DELETE FROM request_limits;')                            # fresh sign-in code allowance
  admin=signin('admin@example.org')
  removal=req('/api/journal/workspace.php',cookie=admin,method='DELETE')
  signin('admin@example.org')
  assert removal[0]==409 and removal[1]['code']=='admin_account',removal[:2]
  assert req('/api/journal/workspace.php',cookie=admin)[0]==200   # nothing was removed or signed out
  # An account removed earlier (or before the address was made administrator) still gets reviewer access.
  sql("UPDATE journal_accounts SET email='',deleted_at=NOW() WHERE subject=SHA2('admin@example.org',256);")
  assert sql('SELECT COUNT(*) FROM journal_accounts WHERE subject=SHA2(\'admin@example.org\',256) AND deleted_at IS NOT NULL;')=='1'
  sql('DELETE FROM request_limits;')
  admin=signin('admin@example.org')
  assert req(auth_url,cookie=admin)[1]['admin'] is True
  r=req(auth_url,{'action':'admin','code':totp(int(time.time())//30+1)},cookie=admin); assert r[0]==200,r[:2]
  assert req(queue,cookie=admin)[0]==200
  assert req('/api/journal/workspace.php',cookie=admin)[0]==403   # the author account itself stays removed
  print('Journal email sign-in checks passed: mail capture, one-time codes, cookie settings, draft ownership, logout and account removal, single-admin reviewer access (email code + authenticator code, replay, brute-force limit, no lockout by account removal)')

finally:
 if server:server.terminate();server.wait(timeout=5)
 subprocess.run(args,input=('DROP DATABASE '+name+';').encode(),env=env,check=True)
