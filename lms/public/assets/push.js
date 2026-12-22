// Turns browser notifications on or off for this device.
(function () {
  var box = document.getElementById('push');
  if (!box) { return; }
  var on = document.getElementById('push-on');
  var off = document.getElementById('push-off');
  var status = document.getElementById('push-status');
  var csrf = box.getAttribute('data-csrf');

  if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
    status.textContent = 'This browser cannot show notifications. On an iPhone, add this site to your home screen first.';
    return;
  }
  function key() {
    var s = box.getAttribute('data-key').replace(/-/g, '+').replace(/_/g, '/');
    while (s.length % 4) { s += '='; }
    var raw = window.atob(s), out = new Uint8Array(raw.length);
    for (var i = 0; i < raw.length; i++) { out[i] = raw.charCodeAt(i); }
    return out;
  }
  function send(path, body) {
    return fetch(path, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': csrf }, body: JSON.stringify(body) })
      .then(function (r) { return r.json(); }).then(function (j) { if (!j.ok) { throw new Error(j.message || 'failed'); } });
  }
  function show(subscribed) {
    on.hidden = subscribed; off.hidden = !subscribed;
    status.textContent = subscribed ? 'On for this device.' : 'Off for this device.';
  }
  navigator.serviceWorker.register('/sw.js').then(function (reg) {
    return reg.pushManager.getSubscription().then(function (sub) {
      show(!!sub);
      on.addEventListener('click', function () {
        reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key() }).then(function (s) {
          var j = s.toJSON();
          return send('/api/push/subscribe', { endpoint: j.endpoint, p256dh: j.keys.p256dh, auth: j.keys.auth }).then(function () { show(true); });
        }).catch(function () { status.textContent = 'Notifications were not turned on. Check the browser permission.'; });
      });
      off.addEventListener('click', function () {
        reg.pushManager.getSubscription().then(function (s) {
          if (!s) { show(false); return; }
          var endpoint = s.endpoint;
          s.unsubscribe().then(function () { return send('/api/push/unsubscribe', { endpoint: endpoint }); }).then(function () { show(false); });
        });
      });
    });
  }).catch(function () { status.textContent = 'Could not set up notifications.'; });
})();
