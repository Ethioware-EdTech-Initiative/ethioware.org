// Only handles notifications. It deliberately caches nothing: pages hold private learner data.
self.addEventListener('install', function () { self.skipWaiting(); });
self.addEventListener('activate', function (e) { e.waitUntil(self.clients.claim()); });

self.addEventListener('push', function (e) {
  e.waitUntil(
    fetch('/api/notifications', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) { return r.ok ? r.json() : null; })
      .catch(function () { return null; })
      .then(function (j) {
        var latest = j && j.latest;
        return self.registration.showNotification(latest ? latest.title : 'Something new in Ethioware Learning', {
          icon: '/assets/icon-192.png', tag: 'lms', data: { url: latest && latest.url ? latest.url : '/notifications' }
        });
      })
  );
});

self.addEventListener('notificationclick', function (e) {
  e.notification.close();
  var url = (e.notification.data && e.notification.data.url) || '/notifications';
  if (url.charAt(0) !== '/') { url = '/notifications'; }
  e.waitUntil(self.clients.openWindow(url));
});
