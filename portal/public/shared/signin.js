/* The bkesari ID's sign-in page (/auth/sign-in, D-039). "Continue with
   Google" is a plain link; this file runs the password (with a user ID, an
   email or a built-in administrator's username) and the email code.
   Talks to /account/api/auth with the CSRF token that API hands out. A file,
   not an inline script, so the hub's Content-Security-Policy holds. */
(function () {
  'use strict';
  const API = '/account/api/auth';
  const $ = (id) => document.getElementById(id);
  const box = document.querySelector('[data-signin]');
  if (!box) return;
  const next = box.getAttribute('data-next') || '/';
  let csrf = null;
  let email = null;

  async function session() {
    const r = await fetch(`${API}/session`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
    const s = await r.json();
    csrf = s.csrf;
    return s;
  }
  async function call(path, body) {
    if (!csrf) await session();
    const r = await fetch(API + path, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': csrf || '' },
      body: JSON.stringify(body || {}),
    });
    const data = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(data.error || `Error ${r.status}`);
    if (data.csrf) csrf = data.csrf;
    return data;
  }
  const err = (msg) => { $('si-err').textContent = msg || ''; };
  const busy = (form, on) => { const b = form.querySelector('button[type=submit]'); if (on) b.setAttribute('aria-busy', 'true'); else b.removeAttribute('aria-busy'); };
  const done = () => { location.href = next; };

  session().catch(() => {});

  const form = $('si-send');
  const idInput = $('si-email');

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    err('');
    const identifier = idInput.value.trim();
    if (!identifier) { idInput.focus(); return; }
    if (!$('si-pass').value) { err(form.getAttribute('data-need-password')); $('si-pass').focus(); return; }
    busy(form, true);
    try {
      await call('/sign-in', { identifier, password: $('si-pass').value });
      return done();
    } catch (ex) {
      err(ex.message);
    }
    busy(form, false);
  });

  $('si-code-btn').addEventListener('click', async () => {
    err('');
    const value = idInput.value.trim();
    if (!value.includes('@')) { err(form.getAttribute('data-need-email')); idInput.focus(); return; }
    const btn = $('si-code-btn');
    btn.setAttribute('aria-busy', 'true');
    try {
      email = value;
      const r = await call('/otp/send', { email, purpose: 'sign-in' });
      const sent = $('si-sent');
      sent.textContent = (sent.getAttribute('data-template') || '').replace('{email}', email);
      if (r.devCode) { const d = $('si-dev'); d.textContent = `Dev server only — your code is ${r.devCode}`; d.hidden = false; }
      form.hidden = true;
      $('si-verify').hidden = false;
      $('si-code').focus();
    } catch (ex) {
      err(ex.message);
    }
    btn.removeAttribute('aria-busy');
  });

  $('si-verify').addEventListener('submit', async (e) => {
    e.preventDefault();
    err('');
    busy(e.target, true);
    try {
      await call('/otp/verify', { email, code: $('si-code').value });
      return done();
    } catch (ex) {
      err(ex.message);
    }
    busy(e.target, false);
  });
}());
