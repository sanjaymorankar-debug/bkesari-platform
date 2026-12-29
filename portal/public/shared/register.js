/* The bkesari ID's register, confirm-email, forgot and reset pages, and the
   sign-in details on /account (D-052). Each form says what it is in
   data-register; its boxes are rg-user, rg-email, rg-name, rg-pass, rg-pass2
   and rg-current. Talks to /account/api/auth with the CSRF token that API
   hands out. */
(function () {
  'use strict';
  const API = '/account/api/auth';
  const form = document.querySelector('[data-register]');
  if (!form) return;
  const kind = form.getAttribute('data-register');
  const token = form.getAttribute('data-token') || '';
  const val = (id) => { const el = document.getElementById(id); return el ? el.value : ''; };
  const err = (msg) => { document.getElementById('rg-err').textContent = msg || ''; };

  async function call(path, body) {
    // Asked for each time: the token changes when someone signs in or out in another tab.
    const s = await (await fetch(`${API}/session`, { credentials: 'same-origin', headers: { Accept: 'application/json' } })).json();
    const r = await fetch(API + path, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': s.csrf || '' },
      body: JSON.stringify(body),
    });
    const data = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(data.error || `Error ${r.status}`);
    return data;
  }

  function showDone(email, devLink) {
    const box = document.querySelector('[data-register-done]');
    const p = box.querySelector('[data-template]');
    if (p) p.textContent = p.getAttribute('data-template').replace('{email}', email);
    if (devLink) {
      const d = box.querySelector('[data-register-dev]');
      const a = document.createElement('a');
      a.href = devLink;
      a.textContent = 'Dev server only — open the emailed link';
      d.append(a);
      d.hidden = false;
    }
    form.hidden = true;
    box.hidden = false;
    box.focus();
  }

  const run = {
    async register() {
      const email = val('rg-email').trim();
      const r = await call('/register', { username: val('rg-user'), email, name: val('rg-name'), password: val('rg-pass') });
      showDone(email, r.devLink);
    },
    async confirm() {
      await call('/register/complete', { token, username: val('rg-user'), password: val('rg-pass') });
      location.replace('/account');
    },
    async forgot() {
      const email = val('rg-email').trim();
      const r = await call('/password/forgot', { email });
      showDone(email, r.devResetLink);
    },
    async reset() {
      await call('/password/reset', { token, password: val('rg-pass') });
      showDone('');
    },
    async account() {
      const body = {};
      if (val('rg-user').trim()) body.username = val('rg-user');
      if (val('rg-pass')) { body.newPassword = val('rg-pass'); body.currentPassword = val('rg-current'); }
      await call('/account', body);
      if (body.newPassword) { location.reload(); return; }
      const s = form.querySelector('[data-saved]');
      s.textContent = s.getAttribute('data-saved');
    },
  };

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    err('');
    const missing = [...form.querySelectorAll('[required]')].find((el) => !el.value.trim());
    if (missing) { missing.focus(); missing.reportValidity(); return; }
    if (document.getElementById('rg-pass2') && val('rg-pass') !== val('rg-pass2')) { err(form.getAttribute('data-mismatch')); return; }
    const btn = form.querySelector('button[type=submit]');
    btn.setAttribute('aria-busy', 'true');
    try { await run[kind](); } catch (ex) { err(ex.message); }
    btn.removeAttribute('aria-busy');
  });
}());
