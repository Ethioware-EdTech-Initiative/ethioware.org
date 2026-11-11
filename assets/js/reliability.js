/* Shared progressive enhancement. Public content does not depend on this module. */
(function (root) {
  'use strict';
  const memory = new Map();
  function storage(kind) {
    return {
      getItem(key) { try { return root[kind].getItem(key) ?? memory.get(kind + key) ?? null; } catch (_) { return memory.get(kind + key) ?? null; } },
      setItem(key, value) { memory.set(kind + key, String(value)); try { root[kind].setItem(key, String(value)); } catch (_) {} },
      removeItem(key) { memory.delete(kind + key); try { root[kind].removeItem(key); } catch (_) {} }
    };
  }
  class RequestError extends Error {
    constructor(code, status = 0, fields = {}, requestId = '') { super(code); Object.assign(this, {code, status, fields, requestId}); }
  }
  async function request(url, options = {}) {
    const {timeoutMs = 20000, ...init} = options;
    const controller = new AbortController();
    const timer = root.setTimeout(() => controller.abort(), timeoutMs);
    try {
      const response = await root.fetch(url, {...init, signal: controller.signal, credentials: 'same-origin', cache: 'no-store'});
      let data;
      try { data = await response.json(); }
      catch (e) { if (controller.signal.aborted) throw e; throw new RequestError('invalid_response', response.status); }
      if (!response.ok || !data || data.success !== true) {
        const error = new RequestError(data?.code || 'server', response.status, data?.field_errors || {}, data?.request_id || '');
        const retry = response.headers.get('Retry-After');
        const seconds = /^\d+$/.test(retry || '') ? Number(retry) : (Date.parse(retry) - Date.now()) / 1000;
        error.retryAfter = Math.min(3600, Math.max(1, Number.isFinite(seconds) ? seconds : 60));
        throw error;
      }
      return data;
    } catch (e) {
      if (e instanceof RequestError) throw e;
      throw new RequestError(controller.signal.aborted ? 'timeout' : 'network');
    } finally { root.clearTimeout(timer); }
  }
  function message(error) {
    const status = error?.status;
    if (status === 401) return 'Your session expired. Sign in to continue. Your entries are still here.';
    if (status === 403) return 'This account cannot perform that action. You can keep browsing or sign in with another account.';
    if (status === 429) return 'Too many attempts. Please wait before trying again.';
    if (error?.code === 'already_registered') return 'This email is already registered for early interest.';
    if (error?.code === 'request_changed') return 'Your request changed. Review your entries and submit again.';
    if (status === 422) return Object.values(error.fields || {}).join(' ') || 'Please check your form values.';
    if (status === 410) return 'This form has moved. Please visit /support or email info@ethioware.org.';
    return "We couldn't confirm your submission. Your entries are still here. Check your connection and try again, or email info@ethioware.org.";
  }
  function uuid() {
    if (root.crypto?.randomUUID) return root.crypto.randomUUID();
    const bytes = new Uint8Array(16); root.crypto.getRandomValues(bytes);
    bytes[6] = (bytes[6] & 15) | 64; bytes[8] = (bytes[8] & 63) | 128;
    const hex = [...bytes].map(v => v.toString(16).padStart(2, '0')).join('');
    return `${hex.slice(0,8)}-${hex.slice(8,12)}-${hex.slice(12,16)}-${hex.slice(16,20)}-${hex.slice(20)}`;
  }
  const pending = new Map();
  async function submit(url, body, options = {}) {
    const json = !(body instanceof root.FormData) && !(body instanceof root.URLSearchParams);
    const entries = json ? body : Object.fromEntries(body.entries());
    const fingerprint = (options.method || 'POST') + url + JSON.stringify(Object.keys(entries).sort().map(k => [k, entries[k]]));
    const key = pending.get(fingerprint) || uuid(); pending.set(fingerprint, key);
    const headers = {...options.headers, 'Idempotency-Key': key};
    if (json) headers['Content-Type'] = 'application/json';
    return request(url, {...options, method: options.method || 'POST', headers, body: json ? JSON.stringify(body) : body});
  }
  function showError(node, error, form) {
    node.textContent = message(error); node.setAttribute('role', 'alert'); node.setAttribute('tabindex', '-1'); node.focus();
    if (form) {
      form.querySelectorAll('[aria-invalid]').forEach(n => n.removeAttribute('aria-invalid'));
      for (const key of Object.keys(error.fields || {})) {
        const field = form.elements.namedItem(key);
        if (field?.setAttribute) { field.setAttribute('aria-invalid', 'true'); field.focus(); break; }
      }
    }
  }
  function cooldown(button, error, label) {
    if (error?.status !== 429) { button.disabled = false; button.textContent = label; return; }
    button.disabled = true; button.textContent = 'Please wait…';
    root.setTimeout(() => { button.disabled = false; button.textContent = label; }, (error.retryAfter || 60) * 1000);
  }
  function clearPrivateState() { for (const key of pending.keys()) if (key.includes('/api/profile.php')) pending.delete(key); }
  const api = {request, submit, clearPrivateState, message, showError, cooldown, uuid, RequestError, local: storage('localStorage'), session: storage('sessionStorage')};
  root.Ethioware = api;
  if (typeof module !== 'undefined') module.exports = api;
  if (!root.document) return;
  root.document.addEventListener('DOMContentLoaded', () => {
    const banner = root.document.createElement('aside'); banner.className = 'ew-connectivity'; banner.setAttribute('role', 'status'); banner.hidden = true;
    banner.textContent = "You're offline. You can keep reading. Reconnect to submit.";
    root.document.body.append(banner);
    const update = () => { banner.hidden = root.navigator.onLine !== false; root.document.documentElement.classList.toggle('ew-offline', !banner.hidden); };
    root.addEventListener('online', update); root.addEventListener('offline', update); update();
    root.document.querySelectorAll('img').forEach(img => {
      const fallback = () => {
        if (img.dataset.ewFailed) return;
        img.dataset.ewFailed = 'true';
        const text = root.document.createElement('span'); text.className = 'ew-media-fallback';
        text.textContent = img.alt ? img.alt + ' — image unavailable' : 'Image unavailable';
        img.hidden = true; img.insertAdjacentElement('afterend', text);
      };
      img.addEventListener('error', fallback);
      if (img.complete && !img.naturalWidth) fallback();
    });
    root.document.querySelectorAll('iframe[src]').forEach(frame => {
      try {
        const url = new URL(frame.src);
        if (url.origin === root.location.origin) return;
        const link = root.document.createElement('a'); link.href = url.href; link.target = '_blank'; link.rel = 'noopener noreferrer';
        link.className = 'ew-embed-link'; link.textContent = 'Open ' + (frame.title || 'this content') + ' directly if it does not load';
        frame.insertAdjacentElement('afterend', link);
      } catch (_) {}
    });
  });
})(typeof window !== 'undefined' ? window : globalThis);
