const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const {execFileSync} = require('node:child_process');
const {JSDOM} = require('jsdom');
const html = execFileSync('php', ['-r', "$_SERVER['REQUEST_URI']='/ethioware-journal/dashboard'; require 'pages/journal.php';"], {encoding:'utf8'});
const tick = () => new Promise(resolve => setTimeout(resolve, 20));
async function setup() {
  const dom = new JSDOM(html, {url:'https://ethioware.org/ethioware-journal/dashboard', runScripts:'outside-only'});
  const w = dom.window, calls = [];
  w.EthiowareAuth = {ready:async()=>({user:{id:'one'}}),token:async()=>'test-token'};
  const state = {account:{full_name:'Student',school:'School'},email:'one@example.org',verification:{state:'pending'},manuscripts:[],files:[],intake_enabled:true};
  w.fetch = async (url, options) => {
    const body = options.body ? JSON.parse(options.body) : null; calls.push({url, body});
    return {ok:true,json:async()=>body?.action==='save'?{success:true,id:'a'.repeat(24),revision:body.revision+1}:{success:true,...state}};
  };
  w.eval(fs.readFileSync('assets/js/journal.js','utf8')); await tick();
  return {dom,w,calls,state};
}
test('journal account and manuscript content stay out of browser storage', async()=>{
  const s=await setup(); assert.equal(s.w.document.querySelector('#j-workspace').hidden,false);
  assert.equal(s.w.localStorage.length,0); assert.equal(s.w.sessionStorage.length,0);
  s.w.dispatchEvent(new s.w.CustomEvent('ethioware:identity',{detail:{signedIn:false}}));
  assert.equal(s.w.document.querySelector('#j-workspace').hidden,true); assert.equal(s.w.document.querySelector('#j-paper-list').children.length,0); s.dom.window.close();
});
test('concurrent first draft saves reuse the created manuscript and next revision',async()=>{
  const s=await setup(); s.w.document.querySelector('#j-new').click(); await tick();
  const form=s.w.document.querySelector('#j-draft'); form.elements.title.value='A saved discovery';
  form.dispatchEvent(new s.w.Event('submit',{bubbles:true,cancelable:true})); form.dispatchEvent(new s.w.Event('submit',{bubbles:true,cancelable:true})); await tick(); await tick();
  const saves=s.calls.filter(c=>c.body?.action==='save'); assert.equal(saves.length,2); assert.equal(saves[0].body.id,''); assert.equal(saves[1].body.id,'a'.repeat(24)); assert.equal(saves[1].body.revision,1);
  assert.equal(s.w.localStorage.length,0); s.dom.window.close();
});
test('public preview renders author input as text and excludes author emails',async()=>{
  const s=await setup(); s.w.document.querySelector('#j-new').click(); await tick();
  const form=s.w.document.querySelector('#j-draft'); form.elements.title.value='<img src=x onerror=alert(1)>';
  s.w.document.querySelector('#j-preview').click(); const preview=s.w.document.querySelector('#j-public-preview');
  assert.match(preview.textContent,/<img src=x/); assert.equal(preview.querySelector('img'),null); assert.equal(preview.textContent.includes('one@example.org'),false); s.dom.window.close();
});

test('an in-flight refresh cannot restore private content after sign-out',async()=>{
  const s=await setup(); let release;
  s.w.fetch=()=>new Promise(resolve=>{release=resolve;});
  s.w.document.querySelector('#j-refresh').click(); await tick();
  s.w.dispatchEvent(new s.w.CustomEvent('ethioware:identity',{detail:{signedIn:false}}));
  release({ok:true,json:async()=>({success:true,...s.state})}); await tick();
  assert.equal(s.w.document.querySelector('#j-workspace').hidden,true);
  assert.equal(s.w.document.querySelector('#j-editor').hidden,true); s.dom.window.close();
});

test('a submitted manuscript is read-only but its files can still be downloaded', async()=>{
  const s=await setup(); const id='b'.repeat(32);
  s.state.files=[{id,filename:'manuscript-abc.pdf',kind:'manuscript'}];
  s.state.manuscripts=[{id:'a'.repeat(24),revision:1,state:'submitted',versions:[{number:1,state:'submitted'}],decisions:[],draft:{title:'Sent',authors:[],supplements:[],manuscript:id}}];
  s.w.document.querySelector('#j-refresh').click(); await tick();
  [...s.w.document.querySelectorAll('#j-paper-list button')].find(b=>b.textContent==='Open manuscript').click(); await tick();
  assert.equal(s.w.document.querySelector('#j-submit').disabled,true);
  const own=s.w.document.querySelector('#j-own-files button');
  assert.equal(own.textContent,'Open manuscript-abc.pdf'); assert.equal(own.disabled,false);
  const revoked=[]; s.w.URL.createObjectURL=()=>'blob:test'; s.w.URL.revokeObjectURL=u=>revoked.push(u);
  s.w.fetch=async()=>({ok:true,blob:async()=>new s.w.Blob(['%PDF-'],{type:'application/pdf'})});
  own.click(); await tick();
  assert.equal(s.w.document.querySelector('#j-own-files iframe').getAttribute('src'),'blob:test');
  assert.equal(s.w.document.querySelector('.j-viewer a').download,'manuscript-abc.pdf');
  s.w.dispatchEvent(new s.w.CustomEvent('ethioware:identity',{detail:{signedIn:false}}));
  assert.equal(s.w.document.querySelector('#j-own-files').children.length,0); assert.deepEqual(revoked,['blob:test']); s.dom.window.close();
});
test('the submission confirmation stays on screen after the workspace reloads', async()=>{
  const s=await setup(); s.state.languages='English';
  s.w.fetch=async(url,options)=>{ const body=options.body?JSON.parse(options.body):null;
    return {ok:true,json:async()=>body?.action==='save'?{success:true,id:'a'.repeat(24),revision:1}:body?.action==='submit'?{success:true,message:'Submission received.'}:{success:true,...s.state}}; };
  s.w.document.querySelector('#j-new').click(); await tick();
  s.w.document.querySelector('#j-submit').click(); await tick(); await tick();
  assert.equal(s.w.document.querySelector('#j-status').textContent,'Submission received.'); s.dom.window.close();
});

test('the author guidelines offer a formatting prompt that copies in one click', async()=>{
  const page=execFileSync('php',['-r',"$_SERVER['REQUEST_URI']='/ethioware-journal/author-guidelines'; require 'pages/journal.php';"],{encoding:'utf8'});
  const dom=new JSDOM(page,{url:'https://ethioware.org/ethioware-journal/author-guidelines',runScripts:'outside-only'}), w=dom.window, copied=[];
  Object.defineProperty(w.navigator,'clipboard',{value:{writeText:async text=>{copied.push(text);}}});
  w.eval(fs.readFileSync('assets/js/journal.js','utf8'));
  w.document.querySelector('#j-copy-prompt').click(); await tick();
  assert.match(copied[0],/formatting task only/); assert.match(copied[0],/Copy every word exactly/);
  assert.equal(w.document.querySelector('#j-copy-result').textContent,'Copied.'); dom.window.close();
});

test('students can submit without an enrollment step and see the common questions', async()=>{
  const s=await setup(), d=s.w.document;
  assert.equal(d.querySelector('#j-onboarding'),null); assert.equal(d.querySelector('input[type=file][name=transcript]'),null);
  assert.equal(/transcript/i.test(d.querySelector('#j-workspace').textContent),false);
  const questions=[...d.querySelectorAll('.j-faq summary')].map(n=>n.textContent);
  assert.ok(questions.includes('Who can submit?')); assert.ok(questions.includes('How do I know my paper arrived?'));
  assert.equal(d.querySelector('.j-faq a[href$="manuscript-template.docx"]')!==null,true);
  assert.equal(d.querySelector('.j-faq').closest('#j-workspace'),null); // readable before signing in
  s.dom.window.close();
});

test('a new student with no saved name can save a draft before typing it', async()=>{
  const s=await setup(); s.state.account={full_name:'',school:''};
  s.w.document.querySelector('#j-refresh').click(); await tick(); s.w.document.querySelector('#j-new').click(); await tick();
  const form=s.w.document.querySelector('#j-draft'), submit=()=>form.dispatchEvent(new s.w.Event('submit',{bubbles:true,cancelable:true}));
  submit(); await tick();
  assert.deepEqual(s.calls.filter(c=>c.body?.action==='save').at(-1).body.draft.authors,[]);
  s.w.document.querySelector('[data-author-field=name]').value='New Student'; submit(); await tick();
  assert.equal(s.calls.filter(c=>c.body?.action==='save').at(-1).body.draft.authors[0].email,'one@example.org'); s.dom.window.close();
});
