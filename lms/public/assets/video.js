// Plays an expert session and records how much of it was actually watched (skipping ahead does not count).
(function () {
  var box = document.getElementById('player-box');
  if (!box) { return; }
  var status = document.getElementById('watch-status');
  var session = box.getAttribute('data-session');
  var csrf = box.getAttribute('data-csrf');
  var best = parseInt(box.getAttribute('data-watched'), 10) || 0;
  var key = 'lms-seen-' + session;
  var seen = {};
  try { JSON.parse(window.localStorage.getItem(key) || '[]').forEach(function (s) { seen[s] = true; }); } catch (e) { /* storage unavailable */ }
  var sent = best;
  var timer = null;
  var player = null;

  function percent() {
    var d = player && player.getDuration ? Math.floor(player.getDuration()) : 0;
    return d > 0 ? Math.min(100, Math.round(100 * Object.keys(seen).length / d)) : 0;
  }
  function send() {
    var p = Math.max(best, percent());
    if (p <= sent) { return; }
    sent = p;
    fetch('/api/progress/video', {
      method: 'POST', credentials: 'same-origin', keepalive: true,
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': csrf },
      body: JSON.stringify({ session: session, pct: p })
    }).then(function (r) { return r.json(); }).then(function (j) {
      if (j.ok) { best = j.pct; status.textContent = 'Watched ' + j.pct + '%.' + (j.quiz_open ? ' The quiz is open.' : ''); }
      else { sent = best; }
    }).catch(function () { sent = best; });
  }
  function tick() {
    seen[Math.floor(player.getCurrentTime())] = true;
    try { window.localStorage.setItem(key, JSON.stringify(Object.keys(seen).map(Number))); } catch (e) { /* ignore */ }
    var p = percent();
    if (p >= sent + 5 || (p >= 80 && sent < 80) || p === 100) { send(); }
  }
  window.onYouTubeIframeAPIReady = function () {
    player = new window.YT.Player('player', {
      videoId: box.getAttribute('data-video'),
      host: 'https://www.youtube-nocookie.com',
      playerVars: { rel: 0, playsinline: 1 },
      events: {
        onStateChange: function (ev) {
          clearInterval(timer);
          if (ev.data === window.YT.PlayerState.PLAYING) { timer = setInterval(tick, 1000); } else { send(); }
        }
      }
    });
  };
  var s = document.createElement('script');
  s.src = 'https://www.youtube.com/iframe_api';
  s.addEventListener('error', function () { status.textContent = 'The video could not load. Check your connection.'; });
  document.head.appendChild(s);
  window.addEventListener('pagehide', send);
})();
