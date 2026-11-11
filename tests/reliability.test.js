const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const {JSDOM} = require('jsdom');
const script = fs.readFileSync('assets/js/reliability.js','utf8');
function setup(fetch) {
  const dom = new JSDOM('<!doctype html><html><body><form><input name="email"></form><p id="error"></p></body></html>',{url:'https://ethioware.org',runScripts:'outside-only'});
  dom.window.fetch = fetch; dom.window.eval(script); return dom;
}
const response = (status, data) => ({ok:status>=200&&status<300,status,headers:new Map(),json:async()=>data});
test('a successful HTML response never counts as a saved submission',async()=>{
 const d=setup(async()=>({...response(200),json:async()=>{throw new SyntaxError('HTML');}}));
 await assert.rejects(d.window.Ethioware.request('/submit'), e=>e.code==='invalid_response'); d.window.close();
});
test('requires an explicit boolean success and a successful HTTP status',async()=>{
 for(const [status,data] of [[200,{success:'true'}],[200,{}],[500,{success:true}]]) {
  const d=setup(async()=>response(status,data)); await assert.rejects(d.window.Ethioware.request('/submit')); d.window.close();
 }
});
test('timeout includes consuming the response body',async()=>{
 const d=setup(async(_url,options)=>({...response(200),json:()=>new Promise((_,reject)=>options.signal.addEventListener('abort',()=>reject(new Error('aborted'))))}));
 await assert.rejects(d.window.Ethioware.request('/submit',{timeoutMs:10}), e=>e.code==='timeout'); d.window.close();
});
test('network failure is classified without discarding entered values',async()=>{
 const d=setup(async()=>{throw new Error('offline');}); const input=d.window.document.querySelector('input');input.value='person@example.org';
 try { await d.window.Ethioware.request('/submit'); } catch(e) {d.window.Ethioware.showError(d.window.document.getElementById('error'),e,d.window.document.querySelector('form'));}
 assert.equal(input.value,'person@example.org');assert.match(d.window.document.getElementById('error').textContent,/couldn't confirm/);d.window.close();
});
test('same payload retry reuses its key; edited payload gets a new key',async()=>{
 const keys=[];const d=setup(async(_url,options)=>{keys.push(options.headers['Idempotency-Key']);return response(200,{success:true});});
 await d.window.Ethioware.submit('/submit',{name:'A'});await d.window.Ethioware.submit('/submit',{name:'A'});await d.window.Ethioware.submit('/submit',{name:'B'});
 assert.equal(keys[0],keys[1]);assert.notEqual(keys[0],keys[2]);d.window.close();
});
test('storage denial uses memory without throwing',()=>{
 const d=setup();Object.defineProperty(d.window,'sessionStorage',{get(){throw new Error('denied');}});
 const s=d.window.Ethioware.session;s.setItem('dismissed','1');assert.equal(s.getItem('dismissed'),'1');s.removeItem('dismissed');assert.equal(s.getItem('dismissed'),null);d.window.close();
});
test('rate-limit response exposes bounded retry delay and validation fields',async()=>{
 const d=setup(async()=>({...response(429,{success:false,field_errors:{email:'Check email'}}),headers:new Map([['Retry-After','900']])}));
 await assert.rejects(d.window.Ethioware.request('/submit'),e=>e.status===429&&e.retryAfter===900);d.window.close();
});
test('homepage sections without nav links, optional nodes or ScrollReveal do not throw',()=>{
 const d=setup();d.window.document.body.innerHTML='<section id="graduates"></section><section id="faq"></section>';
 assert.doesNotThrow(()=>d.window.eval(fs.readFileSync('assets/js/main.js','utf8')));
 assert.doesNotThrow(()=>d.window.dispatchEvent(new d.window.Event('scroll')));d.window.close();
});
test('offline banner is local and disappears on reconnect',()=>{
 const d=setup();let online=false;Object.defineProperty(d.window.navigator,'onLine',{get:()=>online});
 d.window.document.dispatchEvent(new d.window.Event('DOMContentLoaded'));
 assert.equal(d.window.document.querySelector('.ew-connectivity').hidden,false);
 online=true;d.window.dispatchEvent(new d.window.Event('online'));assert.equal(d.window.document.querySelector('.ew-connectivity').hidden,true);d.window.close();
});
test('failed application submission leaves the form editable and never displays thank-you',async()=>{
 const source=fs.readFileSync('apply.html','utf8');
 const d=new JSDOM(source,{url:'https://ethioware.org/apply',runScripts:'outside-only'});
 d.window.fetch=async()=>response(503,{success:false});d.window.eval(script);
 const {document}=d.window;const name=document.querySelector('input[name=full_name]') || document.querySelector('input[type=text]');name.value='Preserved name';
 for(const node of document.querySelectorAll('script:not([src])')) if(node.textContent.includes('function submitForm')) d.window.eval(node.textContent);
 await d.window.submitForm();
 assert.notEqual(document.getElementById('form-container').style.display,'none');assert.equal(document.getElementById('final-slide').classList.contains('hidden'),true);
 assert.equal(name.value,'Preserved name');assert.equal(document.getElementById('next-btn').disabled,false);
 assert.match(document.getElementById('application-error').textContent,/couldn't confirm/);d.window.close();
});
