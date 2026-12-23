/* Private journal state lives in memory; no analytics or browser persistence of manuscripts. */
(function () {
  'use strict';
  const $ = (s, root = document) => root.querySelector(s);
  const $$ = (s, root = document) => [...root.querySelectorAll(s)];
  const page = document.body.dataset.journalPage;
  const status = $('#j-status');
  const emailAuth = $('#j-email-auth');
  const adminAuth = $('#j-admin-auth');
  let identityEpoch = 0;
  let state, selected, revision, saving = Promise.resolve(), autosave, staff, adminReauth;
  const el = (tag, text, cls) => { const n = document.createElement(tag); if (text !== undefined) n.textContent = text; if (cls) n.className = cls; return n; };
  function say(message, error = false) { if (!status) return; status.textContent = message; status.className = error ? 'j-error' : 'j-notice'; }
  function fail(error) { say(error.message || 'This request could not be completed. Try again.', true); }
  $('#j-copy-prompt')?.addEventListener('click', async () => {
    const prompt = $('#j-ai-prompt'), result = $('#j-copy-result');
    try { await navigator.clipboard.writeText(prompt.value); result.textContent = 'Copied.'; }
    catch (_) { prompt.focus(); prompt.select(); result.textContent = 'Press Ctrl+C (or Command+C) to copy the selected text.'; }
  });
  const theme = $('#j-theme');
  try { document.body.classList.toggle('dark-theme', localStorage.getItem('selected-theme') === 'dark'); } catch (_) { /* Theme works without storage. */ }
  theme?.addEventListener('click', () => { const dark = document.body.classList.toggle('dark-theme'); theme.setAttribute('aria-pressed', String(dark)); try { localStorage.setItem('selected-theme', dark ? 'dark' : 'light'); } catch (_) { /* Optional preference. */ } });
  async function api(path, body, method = body ? 'POST' : 'GET') {
    const epoch = identityEpoch;
    const token = page === '/reviewer' ? (adminAuth ? null : await staff?.session?.getToken()) : await window.EthiowareAuth?.token();
    if (!token && !emailAuth && !adminAuth) throw new Error('Please sign in with a verified email to continue.');
    const headers = token ? {Authorization: 'Bearer ' + token} : {};
    if (body && !(body instanceof FormData)) headers['Content-Type'] = 'application/json';
    const controller = new AbortController(), timer = setTimeout(() => controller.abort(), body instanceof FormData ? 90000 : 30000);
    let response;
    try { response = await fetch('/api/journal/' + path, {method, headers, body: body ? body instanceof FormData ? body : JSON.stringify(body) : undefined, cache: 'no-store', credentials: 'same-origin', signal: controller.signal}); }
    catch (error) { if (error.name === 'AbortError') throw new Error('We could not confirm the response. Refresh your workspace before retrying.'); throw error; }
    finally { clearTimeout(timer); }
    if (epoch !== identityEpoch) throw new Error('The signed-in account changed. Reload your workspace.');
    if (path.startsWith('file.php') && response.ok) return response.blob();
    const data = await response.json();
    if (epoch !== identityEpoch) throw new Error('The signed-in account changed. Reload your workspace.');
    if (!response.ok) { const e = new Error(data.message + (data.field_errors ? '\n' + Object.entries(data.field_errors).map(([k, v]) => k + ': ' + v).join('\n') : '')); e.code = data.code; throw e; }
    return data;
  }
  let viewer;
  function closeViewer() { if (!viewer) return; URL.revokeObjectURL(viewer.url); viewer.box.remove(); viewer = null; }
  // PDFs and images are shown under the button that asked for them; nothing is saved unless chosen.
  async function openFile(id, isStaff, name, after) {
    const blob = await api('file.php?id=' + id + (isStaff ? '&staff=1' : ''));
    const extension = {'application/pdf': '.pdf', 'image/png': '.png', 'image/jpeg': '.jpg'}[blob.type];
    closeViewer();
    const url = URL.createObjectURL(blob), save = el('a', 'Save a copy'); save.href = url; save.download = name || 'journal-document' + (extension || '');
    if (!extension) { save.click(); setTimeout(() => URL.revokeObjectURL(url), 30000); return; }
    const box = el('div', undefined, 'j-viewer'), bar = el('div', undefined, 'j-viewer-bar'), frame = el(blob.type === 'application/pdf' ? 'iframe' : 'img');
    frame.src = url; if (blob.type === 'application/pdf') frame.title = name || 'Document'; else frame.alt = name || 'Document';
    button('Close', closeViewer, bar); bar.append(save); box.append(bar, frame); viewer = {url, box}; after.after(box);
  }
  function fileButton(text, id, isStaff, name, parent) { const b = button(text, () => openFile(id, isStaff, name, b), parent); return b; }
  async function upload(file, kind) {
    if (!file) throw new Error('Choose a file first.');
    const body = new FormData(); body.append('kind', kind); body.append('file', file); if (kind === 'transcript') body.append('consent', 'true');
    return (await api('upload.php', body)).file;
  }
  function button(text, action, parent) { const b = el('button', text); b.type = 'button'; b.addEventListener('click', async () => { b.disabled = true; try { await action(); } catch (e) { fail(e); } finally { b.disabled = false; } }); parent.append(b); return b; }
  function renderFiles(d = {}) {
    const manuscript = $('#j-manuscript-files'); manuscript.replaceChildren(new Option('Choose an uploaded PDF', ''));
    const supplements = $('#j-supplement-files'); supplements.replaceChildren();
    for (const f of state.files) {
      if (f.kind === 'manuscript') manuscript.add(new Option(f.filename, f.id));
      else { const label = el('label', undefined, 'j-check'), check = el('input'); check.type = 'checkbox'; check.name = 'supplements'; check.value = f.id; check.checked = (d.supplements || []).includes(f.id); label.append(check, document.createTextNode(f.filename)); supplements.append(label); }
    }
    manuscript.value = d.manuscript || '';
  }
  function addAuthor(a = {}) {
    const row = el('div', undefined, 'j-author-row');
    for (const [name, title] of [['name', 'Author name'], ['affiliation', 'Public affiliation'], ['email', 'Private email']]) {
      const label = el('label', title), input = el('input'); input.dataset.authorField = name; input.value = a[name] || ''; input.maxLength = name === 'affiliation' ? 200 : name === 'email' ? 190 : 150; if (name === 'email') input.type = 'email'; label.append(input); row.append(label);
    }
    button('Remove author', () => { row.remove(); scheduleSave(); }, row); $('#j-authors').append(row);
  }
  function draft() {
    const form = $('#j-draft'), d = {};
    for (const key of ['title', 'abstract', 'subject', 'keywords', 'ethics', 'conflicts', 'response', 'corresponding_email', 'manuscript', 'license']) d[key] = form.elements[key].value;
    for (const key of ['originality', 'authorship', 'posting_authorization']) d[key] = form.elements[key].checked;
    d.authors = $$('.j-author-row').map(row => Object.fromEntries($$('[data-author-field]', row).map(i => [i.dataset.authorField, i.value]))).filter(a => a.name || a.email || a.affiliation);
    d.supplements = $$('[name=supplements]:checked').map(n => n.value); return d;
  }
  function edit(p) {
    clearTimeout(autosave); closeViewer(); selected = p?.id || ''; revision = p?.revision || 0;
    const d = p?.draft || {}, form = $('#j-draft'); form.reset(); $('#j-authors').replaceChildren();
    for (const key of ['title', 'abstract', 'subject', 'keywords', 'ethics', 'conflicts', 'response', 'corresponding_email', 'license']) if (d[key]) form.elements[key].value = d[key];
    for (const key of ['originality', 'authorship', 'posting_authorization']) form.elements[key].checked = d[key] === true;
    for (const a of d.authors?.length ? d.authors : [{name: state.account.full_name, email: state.email}]) addAuthor(a);
    if (!d.corresponding_email) form.elements.corresponding_email.value = state.email;
    renderFiles(d); $('#j-editor').hidden = false;
    const editable = !p || ['draft', 'revisions', 'posted'].includes(p.state);
    for (const input of $$('input,select,textarea,button', form)) input.disabled = !editable;
    // Outside the frozen form: a submitted manuscript can still be opened.
    const own = $('#j-own-files'); own.replaceChildren();
    if (!editable) {
      own.append(el('p', 'This version is read-only. You can still open the files you submitted.'));
      for (const fileId of [d.manuscript, ...(d.supplements || [])]) { const f = state.files.find(f => f.id === fileId); if (f) fileButton('Open ' + f.filename, f.id, false, f.filename, own); }
    }
    $('#j-draft-state').textContent = p ? p.id + ' · ' + p.state : 'New draft';
    $('#j-save-status').textContent = editable ? 'Draft changes autosave after a pause.' : 'Submitted version is frozen while screening is in progress.';
    $('#j-public-preview').hidden = true;
  }
  function save() {
    clearTimeout(autosave);
    const id = selected, rev = revision, d = draft();
    saving = saving.catch(() => {}).then(async () => {
      // Read current revision after prior saves complete; never overwrite another tab.
      const out = await api('workspace.php', {action: 'save', id: id || selected, revision: !id || id === selected ? revision : rev, draft: d});
      selected = out.id; revision = out.revision; $('#j-save-status').textContent = 'Draft saved.'; $('#j-draft-state').textContent = selected + ' · draft';
      return out;
    });
    return saving;
  }
  function scheduleSave() { clearTimeout(autosave); autosave = setTimeout(() => save().catch(fail), 1500); }
  async function refresh() {
    const epoch = identityEpoch, next = await api('workspace.php'); if (epoch !== identityEpoch) return; state = next; $('#j-workspace').hidden = false; if (emailAuth) emailAuth.hidden = true; else $('#j-signin').hidden = true;
    $('#j-onboarding').elements.full_name.value = state.account.full_name || ''; $('#j-onboarding').elements.school.value = state.account.school || '';
    $('#j-verification-status').textContent = state.verification ? state.verification.state + (state.verification.reason ? ': ' + state.verification.reason : '') : 'No enrollment verification submitted.';
    if (!state.intake_enabled) say('Journal intake is currently paused. Posted research remains available.');
    const list = $('#j-paper-list'); list.replaceChildren();
    if (!state.manuscripts.length) list.append(el('p', 'No manuscripts yet. Start a draft below.'));
    for (const p of state.manuscripts) {
      const box = el('article', undefined, 'j-notice'); box.append(el('h3', p.draft.title || p.id), el('p', p.state + ' · ' + p.id));
      for (const v of p.versions) box.append(el('p', 'Version ' + v.number + ': ' + v.state + (v.doi ? ' · ' + v.doi : '')));
      for (const c of p.decisions) box.append(el('p', c.created_at + ' · ' + c.decision + ': ' + c.reason));
      button('Open manuscript', async () => { if (!$('#j-editor').hidden && !$('#j-draft').elements.title.disabled) await save(); await saving.catch(() => {}); edit(p); $('#j-editor').scrollIntoView({behavior: 'smooth'}); }, box);
      if (p.public_version) { const link = el('a', 'View posted preprint'); link.href = '/ethioware-journal/articles/' + p.id; box.append(link); }
      const label = el('label', 'Report acceptance or request a correction / withdrawal'), input = el('textarea'); input.maxLength = 3000; label.append(input); box.append(label);
      button('Send editorial request', async () => { const out = await api('workspace.php', {action: 'report', id: p.id, message: input.value}); say(out.message); await refresh(); }, box); list.append(box);
    }
    if (state.languages && state.intake_enabled) say('Supported submission languages: ' + state.languages + '. Unattached uploads expire after ' + state.abandoned_days + ' days. Guardian contact: ' + state.guardian_contact);
    await confirmation();
  }
  async function confirmation() {
    const match = /^#confirm=([a-f0-9]{32})\.([a-f0-9]{64})$/.exec(location.hash); if (!match) return;
    const [, id, token] = match; const out = await api('confirm.php', {id, token, action: 'preview'}); const box = $('#j-confirmation'); box.hidden = false; box.replaceChildren(el('h2', 'Confirm your authorship'), el('h3', out.draft.title), el('p', out.draft.abstract));
    for (const a of out.draft.authors) box.append(el('p', a.name + ' · ' + a.affiliation));
    box.append(el('pre', JSON.stringify(out.draft, null, 2)));
    // Fetch through the authenticated boundary; never put bearer tokens in a URL.
    for (const file of [out.draft.manuscript, ...(out.draft.supplements || [])]) button('Download file for review', async () => {
      const auth = await window.EthiowareAuth?.token(); const r = await fetch('/api/journal/coauthor-file.php', {method: 'POST', body: JSON.stringify({id, token, file}), headers: {...(auth ? {Authorization: 'Bearer ' + auth} : {}), 'Content-Type': 'application/json'}, cache: 'no-store'}); if (!r.ok) throw new Error('Could not load the manuscript.'); const url = URL.createObjectURL(await r.blob()); const a = el('a'); a.href = url; a.download = 'manuscript.pdf'; a.click(); setTimeout(() => URL.revokeObjectURL(url), 30000);
    }, box);
    box.append(el('p', 'By confirming, you approve your listed contribution, author order, public metadata, selected files and license for public posting on Ethioware and Zenodo.'));
    button('Confirm contribution and posting', async () => { const r = await api('confirm.php', {id, token, confirm: true}); say(r.message); history.replaceState(null, '', location.pathname); box.hidden = true; }, box);
  }
  if (['/submit', '/dashboard'].includes(page)) {
    $('#j-signin')?.addEventListener('click', () => window.EthiowareAuth.signIn());
    $('#j-refresh').addEventListener('click', () => refresh().catch(fail));
    $('#j-signout').addEventListener('click', async () => { clearTimeout(autosave); await saving.catch(() => {}); try { if (emailAuth) await emailRequest({action: 'signout'}); else await window.EthiowareAuth.signOut(); location.reload(); } catch (error) { fail(error); } });
    window.addEventListener('ethioware:identity', e => { identityEpoch++; if (e.detail.signedIn) refresh().catch(fail); else { clearTimeout(autosave); closeViewer(); state = null; selected = null; revision = 0; $('#j-editor').hidden = true; $('#j-authors').replaceChildren(); $('#j-manuscript-files').replaceChildren(); $('#j-supplement-files').replaceChildren(); $('#j-confirmation').replaceChildren(); $('#j-public-preview').replaceChildren(); $('#j-own-files').replaceChildren(); $('#j-workspace').hidden = true; if (emailAuth) emailAuth.hidden = false; else $('#j-signin').hidden = false; $('#j-draft').reset(); $('#j-paper-list').replaceChildren(); } });
    if (emailAuth) bindEmailAuth();
    else window.EthiowareAuth.ready().then(c => c?.user && refresh()).catch(fail);
    $('#j-new').addEventListener('click', async () => { try { if (!$('#j-editor').hidden && !$('#j-draft').elements.title.disabled) await save(); await saving.catch(() => {}); edit(); } catch (e) { fail(e); } });
    $('#j-add-author').addEventListener('click', () => addAuthor());
    $('#j-draft').addEventListener('input', scheduleSave); $('#j-draft').addEventListener('change', scheduleSave);
    $('#j-draft').addEventListener('submit', e => { e.preventDefault(); save().then(() => say('Draft saved.')).catch(fail); });
    $('#j-onboarding').addEventListener('submit', async e => { e.preventDefault(); const f = e.currentTarget, b = $('[type=submit]', f); b.disabled = true; try { const file = await upload(f.elements.transcript.files[0], 'transcript'); const out = await api('workspace.php', {action: 'onboard', full_name: f.elements.full_name.value, school: f.elements.school.value, consent: f.elements.consent.checked, file_id: file.id}); say(out.message); f.elements.transcript.value = ''; await refresh(); } catch (error) { fail(error); } finally { b.disabled = false; } });
    for (const kind of ['manuscript', 'supplement']) $('#j-' + kind + '-upload').addEventListener('change', async e => { const input = e.target; input.disabled = true; clearTimeout(autosave); try { const d = draft(), f = await upload(input.files[0], kind); state.files.unshift(f); if (kind === 'manuscript') d.manuscript = f.id; else d.supplements.push(f.id); renderFiles(d); await save(); say('File uploaded and draft saved.'); } catch (error) { fail(error); } finally { input.value = ''; input.disabled = false; } });
    for (const [id, action] of [['j-invite', 'invite'], ['j-submit', 'submit']]) $('#' + id).addEventListener('click', async e => { const b = e.target; b.disabled = true; try { await save(); const r = await api('workspace.php', {action, id: selected}); say(r.message); if (action === 'submit') { $('#j-editor').hidden = true; await refresh(); say(r.message); status.focus(); } } catch (error) { fail(error); } finally { b.disabled = false; } });
    $('#j-preview').addEventListener('click', () => { const d = draft(), box = $('#j-public-preview'); box.replaceChildren(el('h2', 'Public preview'), el('p', 'Preprint · Not peer reviewed', 'j-label'), el('h3', d.title), el('p', d.authors.map(a => a.name + ' · ' + a.affiliation).join('; ')), el('p', d.abstract), el('p', 'Ethics: ' + d.ethics), el('p', 'Competing interests: ' + d.conflicts), el('p', 'License: ' + d.license)); for (const id of [d.manuscript, ...d.supplements]) { const f = state.files.find(f => f.id === id); if (f) fileButton('Preview ' + f.filename, id, false, f.filename, box); } box.hidden = false; });
    $('#j-remove-account').addEventListener('click', async () => { if (!window.confirm('Remove your journal account and private drafts? Published scholarly records remain subject to the withdrawal policy.')) return; try { const r = await api('workspace.php', undefined, 'DELETE'); say(r.message); $('#j-workspace').hidden = true; if (emailAuth) { identityEpoch++; clearTimeout(autosave); closeViewer(); state = null; selected = null; $('#j-draft').reset(); $('#j-editor').hidden = true; $('#j-own-files').replaceChildren(); $('#j-paper-list').replaceChildren(); emailAuth.hidden = false; } } catch (e) { fail(e); } });
  }
  async function emailRequest(body) {
    const response = await fetch('/api/journal/auth.php', {
      method: body ? 'POST' : 'GET',
      headers: body ? {'Content-Type': 'application/json'} : {},
      body: body ? JSON.stringify(body) : undefined,
      credentials: 'same-origin',
      cache: 'no-store',
    });
    const data = await response.json();
    if (!response.ok) throw new Error(data.message || 'Journal sign-in is temporarily unavailable.');
    return data;
  }
  function bindEmailAuth() {
    const send = $('#j-send-code'), verify = $('#j-verify-code');
    async function submit(event, request, complete) {
      event.preventDefault();
      const button = event.submitter || $('button', event.currentTarget);
      button.disabled = true;
      try { await emailRequest(request); await complete(); }
      catch (error) { fail(error); }
      finally { button.disabled = false; }
    }
    send.addEventListener('submit', event => submit(event, {action: 'request', email: send.elements.email.value}, () => {
      verify.hidden = false;
      say('Check your inbox for a sign-in code. The code expires in 15 minutes.');
      verify.elements.code.focus();
    }));
    verify.addEventListener('submit', event => submit(event, {action: 'verify', code: verify.elements.code.value.trim()}, async () => {
      verify.reset();
      say('Signed in.');
      await refresh();
    }));
    emailRequest().then(data => data.signed_in && refresh()).catch(fail);
  }
  async function script(src) { return new Promise((resolve, reject) => { const s = el('script'); s.src = src; s.crossOrigin = 'anonymous'; s.onload = resolve; s.onerror = reject; document.head.append(s); }); }
  async function queue(name) {
    const data = await api('reviewer.php?action=' + name), box = $('#j-queue'); closeViewer(); box.replaceChildren(el('h2', name === 'verifications' ? 'Student verification' : 'Manuscript review'));
    if (!(data.cases || data.manuscripts).length) box.append(el('p', 'No items in this queue.'));
    for (const c of data.cases || []) {
      const card = el('section', undefined, 'j-panel'); card.append(el('h3', c.full_name), el('p', c.school)); fileButton('Open private transcript', c.file_id, true, '', card);
      const form = el('form'); form.innerHTML = '<label>Decision<select name="state"><option value="verified">Verify enrollment</option><option value="clearer_document">Request clearer or newer document</option><option value="declined">Decline</option></select></label><label>Reason<textarea name="reason" required maxlength="3000"></textarea></label><button type="submit">Record enrollment decision</button>';
      form.addEventListener('submit', async e => { e.preventDefault(); try { const out = await api('reviewer.php', {action: 'verify', id: c.id, state: form.elements.state.value, reason: form.elements.reason.value}); say(out.message); await queue(name); } catch (e) { fail(e); } }); card.append(form); box.append(card);
    }
    for (const m of data.manuscripts || []) {
      const card = el('section', undefined, 'j-panel'); card.append(el('h3', m.id), el('p', m.state));
      for (const v of m.versions) {
        const details = el('details'), summary = el('summary', 'Version ' + v.number + ' · ' + v.state + ' · ' + v.snapshot.title); details.open = v.state === 'submitted'; details.append(summary);
        for (const f of v.snapshot.files) fileButton('Review ' + f.filename, f.id, true, f.filename, details);
        details.append(el('pre', JSON.stringify(v.snapshot, null, 2))); card.append(details);
        if (v.state === 'submitted') {
          const form = el('form'); form.innerHTML = '<label>Screening decision<select name="decision"><option value="revisions">Request revisions</option><option value="declined">Decline</option><option value="approved">Approve for posting</option></select></label><label>Reason / author comments<textarea name="reason" required maxlength="3000"></textarea></label><button type="submit">Record decision for this version</button>';
          form.addEventListener('submit', async e => { e.preventDefault(); try { const r = await api('reviewer.php', {action: 'decision', id: m.id, version: v.number, decision: form.elements.decision.value, reason: form.elements.reason.value}); say(r.message); await queue(name); } catch (e) { fail(e); } }); details.append(form);
        }
      }
      for (const c of m.decisions) card.append(el('p', c.created_at + ' · v' + c.version + ' · ' + c.decision + ': ' + c.reason));
      for (const job of m.jobs) {
        card.append(el('p', 'Publication job v' + job.version + ': ' + job.state + ' · ' + (job.last_error || '')));
        if (job.state === 'reconcile') {
          const form = el('form'); form.innerHTML = '<label>Existing Zenodo deposit ID<input name="draft_id" required pattern="[1-9][0-9]*"></label><label>Reconciliation evidence<textarea name="reason" required></textarea></label><button type="submit">Reconcile existing deposit</button>';
          form.addEventListener('submit', async e => { e.preventDefault(); try { const r = await api('reviewer.php', {action: 'reconcile', id: m.id, version: job.version, draft_id: form.elements.draft_id.value, reason: form.elements.reason.value}); say(r.message); await queue(name); } catch (e) { fail(e); } }); card.append(form);
        }
      }
      const maintenance = el('form'); maintenance.innerHTML = '<h3>Maintain publication record</h3><label>Action<select name="action"><option value="publisher">Verify external publication</option><option value="notice">Add correction or withdrawal notice</option></select></label><label>External status<select name="state"><option value="accepted">Accepted externally</option><option value="published">Published externally</option></select></label><label>Publisher / journal<input name="publisher_name" maxlength="200"></label><label>Verified HTTPS paper URL or DOI resolver<input name="publisher_url" type="url" maxlength="2000"></label><label>Publisher citation<textarea name="publisher_citation" maxlength="3000"></textarea></label><label>Verification reason / public notice<textarea name="reason" required maxlength="3000"></textarea></label><button type="submit">Save publication update</button>';
      maintenance.addEventListener('submit', async e => { e.preventDefault(); try { const out = await api('reviewer.php', {id: m.id, ...Object.fromEntries(new FormData(maintenance))}); say(out.message); await queue(name); } catch (e) { fail(e); } }); card.append(maintenance); box.append(card);
    }
  }
  function bindAdminAuth() {
    const send = $('#j-admin-send'), verify = $('#j-admin-verify'), totp = $('#j-admin-totp');
    const show = step => { send.hidden = step !== 'send'; verify.hidden = step !== 'verify'; totp.hidden = step !== 'totp'; adminAuth.hidden = step === 'done'; $('#j-reviewer').hidden = step !== 'done'; };
    async function enter() {
      const s = await emailRequest();
      if (s.admin_verified) { show('done'); await queue('verifications'); }
      else if (s.signed_in && s.admin) show('totp');
      else if (s.signed_in) { show('send'); say('This account is not the journal administrator. Sign out, then use the administrator email.', true); }
      else show('send');
    }
    async function submit(event, request, next) {
      event.preventDefault(); const b = event.submitter || $('button', event.currentTarget); b.disabled = true;
      try { await emailRequest(request); await next(); } catch (error) { fail(error); } finally { b.disabled = false; }
    }
    send.addEventListener('submit', e => submit(e, {action: 'request', email: send.elements.email.value}, () => { show('verify'); say('Check your inbox for a sign-in code. It expires in 15 minutes.'); verify.elements.code.focus(); }));
    verify.addEventListener('submit', e => submit(e, {action: 'verify', code: verify.elements.code.value.trim()}, async () => { verify.reset(); await enter(); if (!totp.hidden) { say('Enter the code from your authenticator app.'); totp.elements.code.focus(); } }));
    totp.addEventListener('submit', e => submit(e, {action: 'admin', code: totp.elements.code.value}, async () => { totp.reset(); say('Signed in.'); await enter(); }));
    $('#j-staff-signout').addEventListener('click', async () => { try { await emailRequest({action: 'signout'}); } finally { location.reload(); } });
    adminReauth = e => { if (e.code === 'mfa_required' || e.code === 'sign_in') enter().catch(() => {}); };
    enter().catch(fail);
  }
  if (page === '/reviewer' && adminAuth) {
    bindAdminAuth();
    for (const b of $$('[data-queue]')) b.addEventListener('click', () => queue(b.dataset.queue).catch(e => { fail(e); adminReauth(e); }));
  } else if (page === '/reviewer') {
    $('#j-staff-signin').addEventListener('click', async () => { try {
      const r = await fetch('/api/journal/staff-config.php', {cache: 'no-store'}), c = await r.json(); if (!c.enabled) throw new Error('Restricted staff sign-in is not configured.');
      if (!staff) { await script(c.ui_url); const s = el('script'); s.dataset.clerkPublishableKey = c.publishable_key; s.src = c.script_url; s.crossOrigin = 'anonymous'; await new Promise((resolve, reject) => { s.onload = resolve; s.onerror = reject; document.head.append(s); }); staff = window.Clerk; await staff.load({ui: {ClerkUI: window.__internal_ClerkUICtor}}); staff.addListener(async data => { $('#j-reviewer').hidden = !data.user; if (data.user) await queue('verifications').catch(fail); else $('#j-queue').replaceChildren(); }); }
      if (!staff.user) staff.openSignIn({forceRedirectUrl: location.href}); else { $('#j-reviewer').hidden = false; await queue('verifications'); }
    } catch (e) { fail(e); } });
    for (const b of $$('[data-queue]')) b.addEventListener('click', () => queue(b.dataset.queue).catch(fail));
    $('#j-staff-signout').addEventListener('click', async () => { await staff.signOut(); location.reload(); });
  }
})();
