// Loads Clerk, shows its sign-in form, then swaps the Clerk session token for our own session cookie.
(function () {
  var root = document.getElementById('signin-root');
  if (!root) { return; }
  var msg = document.getElementById('signin-msg');
  var mount = document.getElementById('clerk-mount');
  var staff = root.dataset.kind === 'staff';
  var busy = false;
  var mounted = false;
  function say(t) { msg.textContent = t; }
  // Passing a callback stops Clerk from leaving this page after signing out.
  function signOut() { return window.Clerk.signOut(function () {}); }

  function form() {
    if (mounted) { return; }
    mounted = true;
    // Come back to this page after signing in (without ?out=1), where the session is exchanged.
    var back = window.location.pathname;
    window.Clerk.mountSignIn(mount, {
      withSignUp: !staff, // staff accounts are created by invitation only
      forceRedirectUrl: back,
      signUpForceRedirectUrl: back
    });
  }

  function refuse(text) {
    say(text);
    signOut().then(function () { busy = false; form(); });
  }

  function exchange() {
    if (busy) { return; }
    busy = true;
    say('Signing you in…');
    window.Clerk.session.getToken().then(function (token) {
      return fetch('/auth/session', {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body: JSON.stringify({ token: token, kind: root.dataset.kind })
      });
    }).then(function (r) { return r.json(); }).then(function (j) {
      if (j.ok) { window.location.href = j.redirect || '/dashboard'; return; }
      refuse(j.message || 'Sign-in failed. Please try again.');
    }).catch(function () { busy = false; say('Network problem. Check your connection and try again.'); });
  }

  function load(src, attributes) {
    return new Promise(function (resolve, reject) {
      var s = document.createElement('script');
      s.src = src;
      s.async = true;
      s.crossOrigin = 'anonymous';
      Object.keys(attributes || {}).forEach(function (k) { s.setAttribute(k, attributes[k]); });
      s.addEventListener('load', resolve);
      s.addEventListener('error', reject);
      document.head.appendChild(s);
    });
  }

  function start() {
    window.Clerk.addListener(function (res) { if (res.session) { exchange(); } });
    if (window.Clerk.session) { exchange(); return; }
    say('');
    form();
  }

  // The UI bundle must be in place before clerk-js loads.
  load(root.dataset.ui)
    .then(function () { return load(root.dataset.src, { 'data-clerk-publishable-key': root.dataset.pk }); })
    .then(function () {
      return window.Clerk.load({ ui: { ClerkUI: window.__internal_ClerkUICtor } }).then(function () {
        if (root.dataset.out === '1' && window.Clerk.session) { return signOut().then(start); }
        start();
      }).catch(function () { say('Sign-in could not start. Reload and try again.'); });
    }, function () { say('Could not load the sign-in form. Check your connection and reload.'); });
})();
