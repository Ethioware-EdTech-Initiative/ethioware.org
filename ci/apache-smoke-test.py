#!/usr/bin/env python3
"""Run the real .htaccess against a disposable static Apache site, on loopback only."""
import tempfile,subprocess,socket,time,urllib.request,urllib.error,os,shutil
from pathlib import Path
repo=Path(__file__).resolve().parents[1]
binary=os.environ.get('HTTPD_BINARY') or shutil.which('apache2') or shutil.which('httpd') or '/usr/sbin/httpd'
modules=Path('/usr/libexec/apache2') if Path('/usr/libexec/apache2').exists() else Path('/usr/lib/apache2/modules')
mime='/etc/apache2/mime.types' if Path('/etc/apache2/mime.types').exists() else '/etc/mime.types'
with tempfile.TemporaryDirectory(prefix='ethioware-apache-') as tmp:
    root=Path(tmp);site=root/'site';site.mkdir();(site/'.htaccess').write_text((repo/'.htaccess').read_text()+'\nRewriteRule ^maintenance$ - [R=503,L]\n');(site/'index.html').write_text('Home');(site/'privacy.html').write_text('Privacy')
    (site/'pages').mkdir();(site/'pages/journal.php').write_text('Journal route')
    (site/'certificates').mkdir();(site/'certificates/WI_TEST.html').write_text('Certificate')
    for f in ['404.html','503.html']:
        source=repo/f
        (site/f).write_text(source.read_text() if source.exists() else ('We will be back shortly' if f == '503.html' else 'Page not found'))
    for f in ['api/lib/hidden.php','docs/internal.md','research-scholars/schema.sql','.env.local','api/config.php','scripts/worker.php']:
        p=site/f;p.parent.mkdir(parents=True,exist_ok=True);p.write_text('must not be served')
    with socket.socket() as s:s.bind(('127.0.0.1',0));port=s.getsockname()[1]
    mods=['mpm_prefork','authz_core','authz_host','unixd','dir','mime','rewrite','headers','filter','deflate','expires','setenvif']
    config='ServerRoot "'+tmp+'"\nServerName localhost\nPidFile "'+tmp+'/pid"\nListen 127.0.0.1:'+str(port)+'\nErrorLog "'+tmp+'/error.log"\n'
    for mod in mods:
        p=modules/('mod_'+mod+'.so')
        if p.exists():config+='LoadModule '+mod+'_module "'+str(p)+'"\n'
    config+='TypesConfig '+mime+'\nDocumentRoot "'+str(site)+'"\n<Directory "'+str(site)+'">\nAllowOverride All\nRequire all granted\n</Directory>\nDirectoryIndex index.html\n'
    conf=root/'httpd.conf';conf.write_text(config)
    process=subprocess.Popen([binary,'-f',str(conf),'-DFOREGROUND'],stdout=subprocess.DEVNULL,stderr=subprocess.PIPE,start_new_session=True)
    class NoRedirect(urllib.request.HTTPRedirectHandler):
        def redirect_request(self,*args):return None
    opener=urllib.request.build_opener(NoRedirect)
    def get(path):
        try:r=opener.open('http://127.0.0.1:'+str(port)+path)
        except urllib.error.HTTPError as e:r=e
        return r.status,r.headers,r.read().decode()
    try:
        for _ in range(100):
            try:
                with socket.create_connection(('127.0.0.1',port),timeout=.1):break
            except OSError:time.sleep(.05)
        checks=[('/ethioware-journal',200),('/ethioware-journal/archive',200),('/ethioware-journal/articles/'+('a'*24)+'/versions/2',200),('/',200),('/privacy',200),('/WI_TEST',200),('/missing',404),('/api/lib/hidden.php',403),('/docs/internal.md',403),('/research-scholars/schema.sql',403),('/.env.local',403),('/api/config.php',403),('/scripts/worker.php',403)]
        for path,status in checks:
            actual,headers,body=get(path);assert actual==status,(path,actual,body,(root/'error.log').read_text())
        status,headers,body=get('/ethioware-journal/');assert status==301 and headers['Location'].endswith('/ethioware-journal')
        status,headers,body=get('/ethioware-journal');assert headers['X-Robots-Tag']=='noindex, nofollow'
        status,headers,body=get('/maintenance');assert status==503 and headers['Retry-After']=='300' and 'back shortly' in body
        status,headers,body=get('/about');assert status==302 and headers['Location'].endswith('/#about'),dict(headers)
        print('Apache: certificate/pretty URLs, section redirect, branded 404/503 with Retry-After and private-file denial passed')
    finally:
        process.terminate();process.wait(timeout=5)
