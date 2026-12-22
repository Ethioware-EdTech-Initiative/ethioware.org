// Small progressive enhancements. Everything works without this file.
document.addEventListener('click', function (ev) {
  var el = ev.target.closest('[data-confirm]');
  if (el && !window.confirm(el.getAttribute('data-confirm'))) {
    ev.preventDefault();
  }
});

// "Give me more time" without a page reload when fetch is available; falls back to a normal form post.
document.addEventListener('submit', function (ev) {
  var form = ev.target;
  if (!form.matches || !form.matches('form[action="/extension/self"]') || !window.fetch) { return; }
  ev.preventDefault();
  var data = {};
  new FormData(form).forEach(function (v, k) { data[k] = v; });
  fetch('/api/extension/self', {
    method: 'POST',
    credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': data._csrf || '' },
    body: JSON.stringify(data)
  }).then(function (r) { return r.json(); }).then(function (j) {
    if (j.ok) { window.location.reload(); }
    else { window.alert(j.message || 'That did not work. Please try again.'); }
  }).catch(function () { form.submit(); });
});

// Unread chat badge in the header, refreshed once a minute (the chat page itself polls faster).
(function () {
  var badge = document.querySelector('[data-chat-badge]');
  if (!badge || !window.fetch || document.querySelector('.chat-main')) { return; }
  function refresh() {
    if (document.hidden) { return; }
    fetch('/api/chat/unread', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (j) { if (j && j.ok) { badge.textContent = j.unread > 0 ? String(j.unread) : ''; badge.hidden = j.unread <= 0; } })
      .catch(function () {});
  }
  setInterval(refresh, 60000);
})();
