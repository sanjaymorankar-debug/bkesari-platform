'use strict';

/* ============================================================
   School sign-ins and school invitations (decision D-053,
   docs/design/bkesari-id.md section 5).

   A student without an email signs in with a name and password their school
   gave them ("1001.s12": admission number 1001 at school 12). The password is
   Education's: the hub asks Education whether it is right, over a call signed
   with HUB_PROXY_SECRET, and never stores it. Such an account opens Education
   and nothing else, until the student confirms an email of their own.

   A person a verified school invited is let into Education in the invited
   role. The hub asks Education whether the invitation is real and is theirs.
   ============================================================ */

const crypto = require('crypto');
const { readRoutes } = require('./proxy');

/** Receives no mail; reserved everywhere, so only this file ever makes such an account. */
const EMAIL_DOMAIN = 'students.bkesari.com';
const LOGIN = /^[a-z0-9][a-z0-9-]{0,29}\.s\d{1,12}$/;
const INVITATION = /^[A-Za-z0-9]{20,100}$/;
const INVITED_ROLES = ['parent', 'student', 'teacher'];
const TIMEOUT_MS = 8000;

/** The sign-in name in lower case, or null when `value` is not one. The stored address is accepted too. */
function schoolLogin(value) {
  const n = String(value ?? '').trim().toLowerCase().replace(new RegExp(`@${EMAIL_DOMAIN.replaceAll('.', '\\.')}$`), '');
  return LOGIN.test(n) ? n : null;
}
const isSchoolEmail = (email) => String(email ?? '').trim().toLowerCase().endsWith(`@${EMAIL_DOMAIN}`);
const emailFor = (login) => `${login}@${EMAIL_DOMAIN}`;

/** The signature on a hub -> Education call: the path, the time and the whole body. */
function callSignature(secret, { path, ts, body }) {
  const digest = crypto.createHash('sha256').update(body).digest('hex');
  return crypto.createHmac('sha256', secret).update(['bkesari-call-v1', path, ts, digest].join('\n')).digest('base64url');
}

function createSchoolAccounts({ env = process.env, log = console, fetch: fetchImpl } = {}) {
  const doFetch = fetchImpl || ((...a) => globalThis.fetch(...a));

  /** Education's JSON answer, or null when it cannot be asked. */
  async function call(path, payload) {
    const secret = String(env.HUB_PROXY_SECRET || '').trim();
    const route = readRoutes(env).routes.find((r) => r.key === 'edu');
    if (!secret || !route) return null;
    const body = JSON.stringify(payload);
    const ts = String(Math.floor(Date.now() / 1000));
    try {
      const r = await doFetch(`${route.target}${path}`, {
        method: 'POST', redirect: 'error', signal: AbortSignal.timeout(TIMEOUT_MS), body,
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Bkesari-Call-Ts': ts, 'X-Bkesari-Call-Sig': callSignature(secret, { path, ts, body }) },
      });
      if (!r.ok) throw new Error(`answered ${r.status}`);
      const data = await r.json();
      return data && typeof data === 'object' ? data : null;
    } catch (err) {
      log.error(`Education ${path}:`, err.message);
      return null;
    }
  }

  return {
    /** { ok: true, name } | { ok: false, reason: 'credentials'|'school' } | null when Education cannot be asked. */
    checkPassword: (login, password) => call('/hub/school-sign-in', { login, password: String(password) }),

    /** { ok: true, role, school } | { ok: false, reason: 'unknown'|'email'|'school' } | null. */
    async invitation(token, email) {
      if (!INVITATION.test(String(token || ''))) return { ok: false, reason: 'unknown' };
      const r = await call('/hub/invitation', { token, email });
      return r && r.ok && !INVITED_ROLES.includes(r.role) ? { ok: false, reason: 'unknown' } : r;
    },
  };
}

module.exports = { createSchoolAccounts, schoolLogin, isSchoolEmail, emailFor, callSignature, EMAIL_DOMAIN };
