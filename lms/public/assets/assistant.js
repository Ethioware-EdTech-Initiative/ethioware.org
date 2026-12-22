// "Ask a question": the assistant window on learner pages. Without this file, learners use /help as before.
(function () {
  var root = document.getElementById('assistant');
  if (!root || !window.fetch) { return; }
  var csrf = root.getAttribute('data-csrf');
  var STARTERS = ['When is my work due?', 'Can I get a deadline extension?', 'How is my final score calculated?', 'What is the capstone?'];
  var busy = false;

  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) { n.className = cls; }
    if (text) { n.textContent = text; }
    return n;
  }
  function button(cls, text, onClick) {
    var b = el('button', cls, text);
    b.type = 'button';
    b.addEventListener('click', onClick);
    return b;
  }

  var open = button('btn as-open', 'Ask a question', function () { toggle(true); });
  open.setAttribute('aria-expanded', 'false');
  open.setAttribute('aria-controls', 'as-panel');
  var panel = el('section', 'as-panel');
  panel.id = 'as-panel';
  panel.hidden = true;
  panel.setAttribute('role', 'dialog');
  panel.setAttribute('aria-label', 'Ask a question');
  var head = el('div', 'as-head');
  head.appendChild(el('strong', '', 'Ask a question'));
  head.appendChild(button('btn ghost small', 'Close', function () { toggle(false); }));
  var log = el('div', 'as-log');
  log.setAttribute('role', 'log');
  log.setAttribute('aria-live', 'polite');
  var form = el('form', 'as-form');
  var input = el('input');
  input.type = 'text';
  input.maxLength = 1000;
  input.autocomplete = 'off';
  input.placeholder = 'Type your question';
  input.setAttribute('aria-label', 'Your question');
  var send = el('button', 'btn small', 'Ask');
  send.type = 'submit';
  form.appendChild(input);
  form.appendChild(send);
  var note = el('p', 'as-note muted', (root.getAttribute('data-ai') ? "Automated answers, sometimes written by Google's AI." : 'Automated answers from the Help centre.') + ' Leave out passwords and personal details.');
  [head, log, form, note].forEach(function (n) { panel.appendChild(n); });
  root.appendChild(panel);
  root.appendChild(open);

  function toggle(show) {
    panel.hidden = !show;
    open.hidden = show;
    open.setAttribute('aria-expanded', show ? 'true' : 'false');
    if (!show) { open.focus(); return; }
    if (!log.children.length) {
      add('them', 'Hello! What would you like to know about your course?');
      choices(STARTERS);
    }
    if (!window.matchMedia('(pointer: coarse)').matches) { input.focus(); }
  }
  function show(node) {
    log.appendChild(node);
    // Start of the newest message, so a long answer is read from its beginning.
    log.scrollTop = node.offsetTop - log.offsetTop - 8;
    return node;
  }
  function add(who, text) { return show(el('div', 'as-msg ' + who, text)); }
  function clearChoices() {
    Array.prototype.forEach.call(log.querySelectorAll('.as-choices, .as-ask'), function (n) { n.remove(); });
  }
  function choices(list) {
    var row = el('div', 'as-choices');
    list.forEach(function (q) { row.appendChild(button('btn ghost small', q, function () { ask(q); })); });
    log.appendChild(row);
    return row;
  }
  // The ordinary help form, filled in. It posts to the same address as /help/ask and opens the new request.
  function askTeam(question, topic) {
    var f = el('form', 'as-ask');
    f.method = 'post';
    f.action = '/help/ask';
    [['_csrf', csrf], ['topic', topic], ['placement', 'assistant']].forEach(function (p) {
      var h = el('input');
      h.type = 'hidden'; h.name = p[0]; h.value = p[1];
      f.appendChild(h);
    });
    var label = el('label', '', 'Your question to the team');
    var box = el('textarea');
    box.name = 'body'; box.rows = 4; box.minLength = 10; box.maxLength = 3000; box.required = true; box.value = question;
    label.appendChild(box);
    f.appendChild(label);
    var go = el('button', 'btn small', 'Send to the team');
    go.type = 'submit';
    f.appendChild(go);
    log.appendChild(f);
  }

  function ask(question) {
    if (busy || !question) { return; }
    busy = true;
    send.disabled = true;
    clearChoices();
    add('me', question);
    var wait = add('them', 'Looking that up…');
    fetch('/api/assistant', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': csrf },
      body: JSON.stringify({ question: question })
    }).then(function (r) { return r.json(); }).then(function (j) {
      wait.remove();
      if (!j.ok) { add('them', j.message || 'That did not work. Please try again.'); return; }
      var msg = el('div', 'as-msg them answer');
      msg.innerHTML = j.html; // rendered and escaped on the server by Md::render
      show(msg);
      if (j.kind === 'none') {
        if (j.suggestions.length) {
          choices(j.suggestions).appendChild(button('btn ghost small', 'Ask the team', function () { clearChoices(); askTeam(question, j.topic); }));
        } else {
          askTeam(question, j.topic);
        }
      } else if (j.slug) {
        var more = el('p', 'more');
        more.appendChild(button('link', 'Still unclear? Ask the team', function () { more.remove(); askTeam(question, 'other'); }));
        msg.appendChild(more);
      }
    }).catch(function () {
      wait.remove();
      add('them', 'I could not reach the server. Check your connection and try again.');
      choices([question]);
    }).then(function () { busy = false; send.disabled = false; });
  }

  form.addEventListener('submit', function (ev) {
    ev.preventDefault();
    var q = input.value.trim();
    if (!q || busy) { return; }
    input.value = '';
    ask(q);
  });
  panel.addEventListener('keydown', function (ev) { if (ev.key === 'Escape') { toggle(false); } });
})();
