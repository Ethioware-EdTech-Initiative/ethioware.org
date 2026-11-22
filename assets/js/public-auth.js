/* Public Clerk identity and service preferences. Staff authentication is independent. */
(function () {
  'use strict';
  if (window.top !== window.self || /^\/(?:cognify|chatbot|privacy|404|503|offline)(?:\/|\.|$)/.test(location.pathname)) return;
  const journal = location.pathname.startsWith('/ethioware-journal');
  const E = window.Ethioware;
  if (!E) return;
  let config, clerk, initialization, dialog, profileForm, currentProfile, currentUser, syncing = 0;
  let lastInteraction = 0;
  const elapsedKey = 'ew_auth_visible_ms';
  let elapsed = Math.min(5000, Number(E.session.getItem(elapsedKey)) || 0);
  let lastTick = performance.now();
  const account = document.createElement('div'); account.className = 'ew-account';
  const accountButton = document.createElement('button'); accountButton.type = 'button'; accountButton.className = 'ew-button'; accountButton.textContent = 'Sign in';
  const userButton = document.createElement('div');
  account.append(accountButton, userButton); document.body.append(account);
  const invitation = document.createElement('aside'); invitation.className = 'ew-invitation'; invitation.hidden = true; invitation.setAttribute('aria-label', 'Join Ethioware');
  invitation.innerHTML = '<p><strong>Find your next step with Ethioware</strong></p><p>Sign in to save your interests and connect with the right program.</p><button class="ew-button ew-button-primary" type="button">Sign in or join</button><button class="ew-button" type="button">Maybe later</button>';
  document.body.append(invitation);
  function dismiss() { E.session.setItem('ew_auth_prompted', '1'); invitation.hidden = true; }
  invitation.querySelectorAll('button')[0].addEventListener('click', () => { dismiss(); signIn(); });
  invitation.querySelectorAll('button')[1].addEventListener('click', dismiss);
  document.addEventListener('keydown', e => { if (e.key === 'Escape') dismiss(); });
  document.addEventListener('focusin', e => {
    if (!e.target.closest('.ew-dialog,.ew-account,.ew-invitation') && e.target.matches('input,textarea,select')) lastInteraction = performance.now();
  });
  document.addEventListener('input', e => { if (!e.target.closest('.ew-dialog')) lastInteraction = performance.now(); });
  if (/\/(?:apply|support|pay|ethioware_supporter_registration)(?:\.|\/|$)/.test(location.pathname)) document.addEventListener('pointerdown', e => { if (!e.target.closest('.ew-account,.ew-dialog,.ew-invitation')) lastInteraction = performance.now(); });
  function makeDialog(title) {
    if (dialog?.open) dialog.close();
    dialog?.remove();
    dialog = document.createElement('dialog'); dialog.className = 'ew-dialog ph-no-capture ph-mask'; dialog.setAttribute('aria-labelledby','ew-dialog-title');
    dialog.innerHTML = '<button type="button" class="ew-close" aria-label="Close">×</button><h2 id="ew-dialog-title"></h2><div class="ew-dialog-body"></div>';
    dialog.querySelector('h2').textContent = title;
    const previousFocus = document.activeElement;
    dialog.querySelector('.ew-close').addEventListener('click', () => dialog.close());
    dialog.addEventListener('close', () => { previousFocus?.focus(); });
    document.body.append(dialog); dialog.showModal();
    return dialog.querySelector('.ew-dialog-body');
  }
  function unavailable() {
    const body = makeDialog('Sign-in is temporarily unavailable');
    body.innerHTML = '<p>You can keep browsing. Check your connection and try again.</p><div class="ew-dialog-actions"><button type="button">Try again</button><a href="mailto:info@ethioware.org">Contact Ethioware</a></div>';
    body.querySelector('button').addEventListener('click', () => { initialization = null; dialog.close(); signIn(); });
  }
  function deadline(promise, ms = 12000) {
    let timer;
    return Promise.race([promise, new Promise((_, reject) => { timer = setTimeout(() => reject(new Error('auth_timeout')), ms); })]).finally(() => clearTimeout(timer));
  }
  async function init() {
    if (initialization) return initialization;
    initialization = (async () => {
      config = await E.request('/api/public-config.php');
      await manageOffline(config.offline_enabled);
      if (!config.auth_enabled) { account.hidden = true; clearInterval(timer); return null; }
      account.hidden = false;
      if (!window.__internal_ClerkUICtor) {
        await deadline(new Promise((resolve, reject) => {
          document.getElementById('ew-clerk-ui')?.remove();
          const script = document.createElement('script'); script.id = 'ew-clerk-ui'; script.async = true; script.crossOrigin = 'anonymous';
          script.src = config.clerk_ui_url; script.onload = resolve; script.onerror = reject; document.head.append(script);
        }));
      }
      if (!window.Clerk) {
        await deadline(new Promise((resolve, reject) => {
          document.getElementById('ew-clerk-script')?.remove();
          const script = document.createElement('script'); script.id = 'ew-clerk-script'; script.async = true; script.crossOrigin = 'anonymous';
          script.dataset.clerkPublishableKey = config.publishable_key; script.src = config.clerk_script_url;
          script.onload = resolve; script.onerror = reject; document.head.append(script);
        }));
      }
      clerk = window.Clerk;
      await deadline(clerk.load({ui: {ClerkUI: window.__internal_ClerkUICtor}}));
      clerk.addListener(state => { updateIdentity(state.user).catch(() => {}); });
      await updateIdentity(clerk.user);
      return clerk;
    })().catch(error => { initialization = null; throw error; });
    return initialization;
  }
  async function manageOffline(enabled) {
    if (!('serviceWorker' in navigator)) return;
    try {
      if (enabled) await navigator.serviceWorker.register('/sw.js');
      else {
        for (const registration of await navigator.serviceWorker.getRegistrations()) {
          if (registration.active?.scriptURL === location.origin + '/sw.js') await registration.unregister();
        }
        if ('caches' in window) for (const key of await caches.keys()) if (key.startsWith('ethioware-public-')) await caches.delete(key);
      }
    } catch (_) { /* Reading and signing in do not depend on offline storage. */ }
  }
  async function signIn() {
    dismiss();
    try {
      const instance = await init(); if (!instance) { unavailable(); return; }
      if (instance.user) { if (!journal) await showProfile(); return; }
      const returnTo = location.origin + location.pathname + location.search + location.hash;
      instance.openSignIn({withSignUp: true, forceRedirectUrl: returnTo, signUpForceRedirectUrl: returnTo});
    } catch (_) { unavailable(); }
  }
  async function apiProfile(method = 'GET', body) {
    const token = await clerk.session?.getToken();
    if (!token) throw new E.RequestError('sign_in', 401);
    const options = {method, headers: {Authorization: 'Bearer ' + token}};
    return method === 'GET' ? E.request('/api/profile.php', options) : E.submit('/api/profile.php', body, options);
  }
  async function updateIdentity(user) {
    const id = user?.id || null;
    if (id === currentUser) return;
    currentUser = id; E.clearPrivateState(); const epoch = ++syncing;
    currentProfile = null; invitation.hidden = true;
    if (!id) {
      window.dispatchEvent(new CustomEvent('ethioware:identity', {detail: {signedIn: false}}));
      userButton.replaceChildren(); accountButton.hidden = false; accountButton.textContent = 'Sign in';
      profileForm?.reset(); if (dialog?.open) dialog.close(); return;
    }
    dismiss(); accountButton.textContent = 'Your preferences';
    userButton.replaceChildren(); clerk.mountUserButton(userButton);
    window.dispatchEvent(new CustomEvent('ethioware:identity', {detail: {signedIn: !!id}}));
    if (journal || !config.profile_enabled) { accountButton.hidden = true; return; }
    try {
      const result = await apiProfile(); if (epoch !== syncing) return;
      currentProfile = result.profile;
      if (!currentProfile || currentProfile.completion_state !== 'complete') await showProfile();
    } catch (_) { /* An explicit Preferences click offers a retry without blocking content. */ }
  }
  async function showProfile() {
    if (!config.profile_enabled) return;
    const body = makeDialog('What brings you to Ethioware?');
    body.innerHTML = '<p>A few details help us point you toward the right service. You can update these anytime.</p><form id="ew-profile-form"><label>Your name<input name="full_name" autocomplete="name" maxlength="150" required></label><label>I’m here as<select name="audience" required><option value="">Choose one</option><option value="learner">Learner</option><option value="parent">Parent or guardian</option><option value="mentor">Mentor or volunteer</option><option value="sponsor">Sponsor</option><option value="partner">Organization or partner</option></select></label><fieldset><legend>I’m interested in</legend><div id="ew-interests"></div></fieldset><label id="ew-education" hidden>Education stage<select name="education_stage"><option value="">Choose one</option><option value="grade_10">Grade 10</option><option value="grade_11">Grade 11</option><option value="grade_12">Grade 12</option><option value="graduate">High-school graduate</option><option value="university">University</option><option value="other">Other</option></select></label><label id="ew-organization" hidden>Organization (optional)<input name="organization" maxlength="150" autocomplete="organization"></label><label>Preferred follow-up channel<select name="contact_preference"><option value="email">Email</option><option value="telegram">Telegram</option></select></label><label id="ew-telegram" hidden>Telegram username<input name="telegram" maxlength="32" placeholder="@username"></label><label><input type="checkbox" name="consent_contact">Ethioware may contact me about the services I select. I can withdraw this later.</label><p>Your email comes from your verified sign-in account. <a href="/privacy">How we use your information</a></p><p class="ew-error" role="status" tabindex="-1"></p><div class="ew-dialog-actions"><button type="submit">Save preferences</button><button type="button" id="ew-later">Maybe later</button></div><button type="button" id="ew-remove-profile" hidden>Remove my service profile</button></form>';
    profileForm = body.querySelector('form');
    const form = profileForm, status = form.querySelector('[role=status]');
    const source = currentProfile || {full_name: clerk.user?.fullName || ''};
    for (const key of ['full_name','audience','education_stage','organization','telegram','contact_preference']) if (source[key]) form.elements[key].value = source[key];
    form.elements.consent_contact.checked = source.consent_contact === true;
    const services = {pretraining:'Career and pre-training sessions',research:'Research Scholars',mentorship:'Mentorship',sponsorship:'Sponsorship',partnership:'Partnership',unsure:'Not sure yet'};
    const forAudience = {learner:['pretraining','research','mentorship','unsure'],parent:['pretraining','research','mentorship','unsure'],mentor:['mentorship','research','unsure'],sponsor:['sponsorship','unsure'],partner:['partnership','sponsorship','unsure']};
    let selected = new Set(source.interests || []);
    function conditional() {
      const audience = form.elements.audience.value;
      for (const checkbox of form.querySelectorAll('[name=interests]')) {
        if (checkbox.checked) selected.add(checkbox.value); else selected.delete(checkbox.value);
      }
      const group = form.querySelector('#ew-interests'); group.replaceChildren();
      for (const key of forAudience[audience] || Object.keys(services)) {
        const label = document.createElement('label'), input = document.createElement('input');
        input.type = 'checkbox'; input.name = 'interests'; input.value = key; input.checked = selected.has(key);
        label.append(input, document.createTextNode(services[key])); group.append(label);
      }
      form.querySelector('#ew-education').hidden = audience !== 'learner'; form.elements.education_stage.required = audience === 'learner';
      form.querySelector('#ew-organization').hidden = !['mentor','partner'].includes(audience);
      const telegram = form.elements.contact_preference.value === 'telegram';
      form.querySelector('#ew-telegram').hidden = !telegram; form.elements.telegram.required = telegram;
    }
    form.elements.audience.addEventListener('change', conditional);
    form.elements.contact_preference.addEventListener('change', conditional); conditional();
    form.querySelector('#ew-later').addEventListener('click', () => dialog.close());
    const remove = form.querySelector('#ew-remove-profile'); remove.hidden = !currentProfile;
    remove.addEventListener('click', () => {
      const confirmed = makeDialog('Remove your service profile?');
      confirmed.innerHTML = '<p>This removes your service preferences and follow-up permission and requests removal from our CRM. Your sign-in account and existing applications are separate.</p><p class="ew-error" role="status"></p><div class="ew-dialog-actions"><button type="button">Remove profile</button><button type="button">Cancel</button></div>';
      confirmed.querySelectorAll('button')[1].addEventListener('click', () => dialog.close());
      confirmed.querySelector('button').addEventListener('click', async e => {
        e.target.disabled = true;
        try { await apiProfile('DELETE',{}); currentProfile = null; dialog.close(); await clerk.signOut(); }
        catch (error) { E.showError(confirmed.querySelector('[role=status]'),error); e.target.disabled = false; }
      });
    });
    form.addEventListener('submit', async event => {
      event.preventDefault(); const button = form.querySelector('[type=submit]'); if (button.disabled) return;
      const values = Object.fromEntries(new FormData(form));
      values.interests = [...form.querySelectorAll('[name=interests]:checked')].map(n=>n.value);
      values.consent_contact = form.elements.consent_contact.checked;
      values.landing_path = location.pathname; values.campaign = {};
      for (const key of ['utm_source','utm_medium','utm_campaign']) { const v = new URLSearchParams(location.search).get(key); if (v) values.campaign[key] = v; }
      button.disabled = true; button.textContent = 'Saving…'; status.textContent = '';
      try { const result = await apiProfile('POST', values); currentProfile = result.profile || {...values, completion_state:'complete'}; form.reset(); dialog.close(); }
      catch (error) {
        E.showError(status,error,form);
        if (error.status === 401) {
          const retry = document.createElement('button'); retry.type = 'button'; retry.textContent = 'Sign in again';
          retry.addEventListener('click', () => clerk.openSignIn({withSignUp:true})); status.append(retry);
        }
        E.cooldown(button,error,'Save preferences');
      }
    });
  }
  window.EthiowareAuth = {
    ready: init, signIn,
    async token() { const instance = await init(); return instance?.session?.getToken(); },
    async signOut() { const instance = await init(); await instance?.signOut(); }
  };
  accountButton.addEventListener('click', () => signIn());
  const timer = setInterval(() => {
    const now = performance.now();
    if (!document.hidden) elapsed = Math.min(5000, elapsed + now - lastTick);
    lastTick = now; E.session.setItem(elapsedKey, String(elapsed));
    if (E.session.getItem('ew_auth_prompted') || currentUser) { clearInterval(timer); return; }
    const active = document.activeElement;
    if (elapsed >= 5000 && !journal && config?.prompt_enabled && clerk && !clerk.user && !document.hidden
      && !document.querySelector('dialog[open],.cl-modalBackdrop') && !active?.matches('input,textarea,select') && now - lastInteraction > 2000) {
      invitation.hidden = false; E.session.setItem('ew_auth_prompted','1'); clearInterval(timer);
    }
  },250);
  document.addEventListener('visibilitychange', () => { lastTick = performance.now(); });
  init().catch(() => { accountButton.textContent = 'Sign in'; });
})();
