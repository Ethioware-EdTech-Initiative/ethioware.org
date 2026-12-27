(function () {
  'use strict';
  var box = document.getElementById('pdfcheck');
  var input = document.getElementById('pdffile');
  var out = document.getElementById('pdfresult');
  if (!box || !input || !out || !window.crypto || !window.crypto.subtle) { if (box) { box.hidden = true; } return; }
  input.addEventListener('change', function () {
    var f = input.files && input.files[0];
    out.className = '';
    if (!f) { out.textContent = ''; return; }
    if (f.size > 10 * 1024 * 1024) { out.textContent = 'That file is too large to be one of our certificates.'; out.className = 'bad'; return; }
    f.arrayBuffer().then(function (buf) {
      return window.crypto.subtle.digest('SHA-256', buf);
    }).then(function (d) {
      var hex = Array.prototype.map.call(new Uint8Array(d), function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
      if (hex === box.getAttribute('data-sha')) {
        out.textContent = 'This is the original PDF issued by Ethioware.'; out.className = 'good';
      } else {
        out.textContent = 'This file is not the PDF we issued for this code. Ask the sender for the original, or use the picture above as the reference.'; out.className = 'bad';
      }
    }).catch(function () { out.textContent = 'Your browser could not read that file.'; out.className = 'bad'; });
  });
}());
