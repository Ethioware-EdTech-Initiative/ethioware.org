const {test}=require('node:test');const assert=require('node:assert/strict');const fs=require('node:fs');const {JSDOM}=require('jsdom');
const tick=()=>new Promise(resolve=>setImmediate(resolve));
async function setup({dismissed=false,user=null,profile=null,path='/',offline=false}={}){
 const d=new JSDOM('<!doctype html><html><body><input id="active"></body></html>',{url:'https://ethioware.org'+path,runScripts:'outside-only',pretendToBeVisual:true});
 let now=0,interval,listener;const w=d.window;
 Object.defineProperty(w.performance,'now',{value:()=>now});w.setInterval=fn=>{interval=fn;return 1;};w.clearInterval=()=>{};
 w.fetch=async(url)=>({ok:true,status:200,headers:new Map(),json:async()=>url==='/api/public-config.php'?{success:true,auth_enabled:true,prompt_enabled:true,profile_enabled:true,offline_enabled:offline}:{success:true,profile}});
 w.eval(fs.readFileSync('assets/js/reliability.js','utf8'));
 if(dismissed)w.Ethioware.session.setItem('ew_auth_prompted','1');
 w.__internal_ClerkUICtor={};w.Clerk={user,session:{getToken:async()=>'token'},load:async()=>{},addListener:fn=>{listener=fn;},mountUserButton:()=>{},openSignIn:()=>{},signOut:async()=>{}};
 w.HTMLDialogElement.prototype.showModal=function(){this.open=true;};w.HTMLDialogElement.prototype.close=function(){this.open=false;};
 w.eval(fs.readFileSync('assets/js/public-auth.js','utf8'));await tick();await tick();
 return {d,w,advance(ms){now+=ms;interval?.();},listener:()=>listener};
}
test('invitation appears at five seconds, once per session',async()=>{
 const s=await setup();s.advance(4999);assert.equal(s.w.document.querySelector('.ew-invitation').hidden,true);
 s.advance(1);assert.equal(s.w.document.querySelector('.ew-invitation').hidden,false);
 s.w.document.querySelectorAll('.ew-invitation button')[1].click();s.advance(5000);assert.equal(s.w.document.querySelector('.ew-invitation').hidden,true);s.d.window.close();
});
test('dismissal survives page initialization and active inputs defer the invitation',async()=>{
 const a=await setup({dismissed:true});a.advance(6000);assert.equal(a.w.document.querySelector('.ew-invitation').hidden,true);a.d.window.close();
 const b=await setup();b.w.document.getElementById('active').focus();b.advance(6000);assert.equal(b.w.document.querySelector('.ew-invitation').hidden,true);b.w.document.getElementById('active').blur();b.advance(3000);assert.equal(b.w.document.querySelector('.ew-invitation').hidden,false);b.d.window.close();
});
test('hidden tab time is not counted',async()=>{
 const s=await setup();Object.defineProperty(s.w.document,'hidden',{value:true,configurable:true});s.advance(8000);
 Object.defineProperty(s.w.document,'hidden',{value:false});s.advance(4000);assert.equal(s.w.document.querySelector('.ew-invitation').hidden,true);s.advance(1000);assert.equal(s.w.document.querySelector('.ew-invitation').hidden,false);s.d.window.close();
});
test('signed-in returning users are not prompted',async()=>{
 const s=await setup({user:{id:'user_one'},profile:{completion_state:'complete'}});s.advance(6000);assert.equal(s.w.document.querySelector('.ew-invitation').hidden,true);assert.equal(s.w.document.querySelector('.ew-account button').textContent,'Your preferences');s.d.window.close();
});
test('mini signup shows only audience-specific fields and unchecked consent',async()=>{
 const s=await setup({user:{id:'user_one',fullName:'Ada'}});const form=s.w.document.querySelector('#ew-profile-form');assert.ok(form);
 assert.equal(form.elements.consent_contact.checked,false);form.elements.audience.value='learner';form.elements.audience.dispatchEvent(new s.w.Event('change'));
 assert.equal(s.w.document.getElementById('ew-education').hidden,false);assert.equal(s.w.document.getElementById('ew-organization').hidden,true);
 assert.equal(form.querySelector('[name=interests][value=sponsorship]'),null);
 form.elements.audience.value='partner';form.elements.audience.dispatchEvent(new s.w.Event('change'));assert.equal(s.w.document.getElementById('ew-education').hidden,true);assert.equal(s.w.document.getElementById('ew-organization').hidden,false);s.d.window.close();
});
test('privacy and Cognify pages do not initialize public authentication',async()=>{
 for(const path of ['/privacy','/privacy.html','/cognify/auth']){const s=await setup({path});assert.equal(s.w.document.querySelector('.ew-account'),null);s.d.window.close();}
});
test('authentication provider failure offers retry while leaving public content available',async()=>{
 const s=await setup();s.w.Clerk.openSignIn=()=>{throw new Error('provider unavailable');};s.w.document.querySelector('.ew-account button').click();await tick();await tick();
 assert.match(s.w.document.querySelector('.ew-dialog').textContent,/temporarily unavailable/);assert.ok(s.w.document.getElementById('active'));s.d.window.close();
});
