// Cohort chat: polls for new messages. The page works without this file (reload to see new messages).
(function () {
  var main = document.querySelector('.chat-main');
  if (!main || !window.fetch) { return; }
  var list = document.getElementById('messages');
  var channel = main.getAttribute('data-channel');
  var csrf = main.getAttribute('data-csrf');
  var last = parseInt(main.getAttribute('data-last'), 10) || 0;
  var since = main.getAttribute('data-since') || '';
  var status = document.getElementById('chat-status');
  var form = document.getElementById('compose');
  var lastActive = Date.now();
  var timer = null;
  var busy = false;

  function parse(html) { var t = document.createElement('template'); t.innerHTML = html.trim(); return t.content.firstElementChild; }
  function nearBottom() { return window.innerHeight + window.scrollY >= document.body.offsetHeight - 160; }
  ['keydown', 'pointerdown', 'scroll', 'touchstart'].forEach(function (n) { window.addEventListener(n, function () { lastActive = Date.now(); }, { passive: true }); });

  function setBadge(n) {
    document.querySelectorAll('[data-chat-badge]').forEach(function (el) { el.textContent = n > 0 ? String(n) : ''; el.hidden = n <= 0; });
  }

  function poll() {
    if (busy || document.hidden) { return schedule(); }
    busy = true;
    var url = '/api/chat/poll?channel=' + encodeURIComponent(channel) + '&after=' + last + '&since=' + encodeURIComponent(since);
    fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) { if (!r.ok) { throw new Error('http ' + r.status); } return r.json(); })
      .then(function (j) {
        if (!j.ok) { return; }
        var stick = nearBottom();
        j.changed.forEach(function (m) {
          var old = document.getElementById('m' + m.id);
          if (old) { old.replaceWith(parse(m.html)); }
        });
        if (j.messages.length) {
          var empty = list.querySelector('.empty');
          if (empty) { empty.remove(); }
          j.messages.forEach(function (m) {
            if (!document.getElementById('m' + m.id)) { list.appendChild(parse(m.html)); }
            last = Math.max(last, m.id);
          });
          if (stick) { window.scrollTo(0, document.body.scrollHeight); }
        }
        since = j.now;
        setBadge(j.unread || 0);
        if (status) { status.textContent = ''; }
      })
      .catch(function () { if (status) { status.textContent = 'Offline. Trying again…'; } })
      .then(function () { busy = false; schedule(); });
  }

  function schedule() {
    clearTimeout(timer);
    timer = setTimeout(poll, Date.now() - lastActive < 60000 ? 3000 : 10000);
  }

  document.addEventListener('visibilitychange', function () { if (!document.hidden) { lastActive = Date.now(); poll(); } });

  // Send without a page reload (not for edits, which post normally).
  if (form && form.getAttribute('action').indexOf('/send') !== -1) {
    form.addEventListener('submit', function (ev) {
      var box = form.querySelector('textarea');
      var reply = form.querySelector('[name=reply_to]');
      var file = form.querySelector('input[type=file]');
      if (file && file.files.length) { return; } // a normal form post carries the attachment
      if (!box || !box.value.trim()) { ev.preventDefault(); return; }
      ev.preventDefault();
      var btn = form.querySelector('button[type=submit]');
      btn.disabled = true;
      fetch('/api/chat/send', {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': csrf },
        body: JSON.stringify({ channel: channel, body: box.value, reply_to: reply ? reply.value : '' })
      }).then(function (r) { return r.json(); }).then(function (j) {
        btn.disabled = false;
        if (j.ok) { box.value = ''; if (reply) { window.location = '/chat/' + channel; return; } if (status) { status.textContent = ''; } poll(); }
        else if (status) { status.textContent = j.message || 'Could not send.'; }
      }).catch(function () { btn.disabled = false; form.submit(); });
    });
  }

  window.scrollTo(0, document.body.scrollHeight);
  schedule();
})();
