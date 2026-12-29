'use strict';

/**
 * School sign-ins and school invitations at the hub, end to end on PostgreSQL
 * (D-053, docs/design/bkesari-id.md section 5). Education is played by a small
 * server that checks the hub's signature on each question itself, answers as
 * the test says, and records what it is sent.
 *
 * Needs TEST_DATABASE_URL (a database it may WIPE); works in a schema of its own.
 */
const { describe, test, before, after, beforeEach } = require('node:test');
const assert = require('node:assert/strict');
const crypto = require('crypto');
const http = require('http');

const createDb = require('../portal/db.js');
const { createApp } = require('../portal/server.js');
const { verifyIdentityHeaders } = require('../portal/access.js');
const { schoolLogin, isSchoolEmail } = require('../portal/school-accounts.js');
const { skip, freshSchema } = require('./support/pg.js');
const { Browser } = require('./support/browser.js');

const quiet = { log() {}, warn() {}, error() {} };
const SECRET = 'test-only-proxy-secret-0123456789abcdef';
const TOKEN = 'T'.repeat(48);

test('a school sign-in name is recognised, and nothing else is', () => {
  for (const [typed, want] of [['1001.s12', '1001.s12'], [' A-7.S3 ', 'a-7.s3'], ['1001.s12@students.bkesari.com', '1001.s12'],
    ['asha.patil', null], ['asha@example.com', null], ['1001.s', null], ['.s1', null], ['1001.s12@example.com', null], ['', null], [null, null]]) {
    assert.equal(schoolLogin(typed), want, String(typed));
  }
  assert.ok(isSchoolEmail('X.S1@Students.bkesari.com'));
  assert.ok(!isSchoolEmail('x@evil-students.bkesari.com.example.com') && !isSchoolEmail('x@notstudents.bkesari.com'));
});

describe('school sign-ins and invitations on PostgreSQL', { skip }, () => {
  let db, server, base, edu;
  const saved = {};
  const env = { APP_ENV: '', HUB_ADMIN_EMAIL: '', HUB_ADMIN_PASSWORD: '', HUB_OWNER_EMAILS: 'admin@example.com', HUB_ADMIN_NOTIFY_EMAILS: '', LADWANI_ORIGIN: '',
    HUB_AUTH_SECRET: 'test-only-hub-secret-0123456789abcdef', HUB_PROXY_SECRET: SECRET, GOOGLE_CLIENT_ID: '', GOOGLE_CLIENT_SECRET: '', BUILTIN_ADMIN_PASSWORD_HASH: '' };
  const outbox = [];
  let pages = []; let calls = []; let extraHeaders = {}; let down = false;
  const passwords = new Map(); // login -> { password, name, verified }
  const invitations = new Map(); // token -> { email, role, school, reason }
  let ip = 0;

  before(async () => {
    edu = await new Promise((resolve) => {
      const s = http.createServer((req, res) => {
        let body = '';
        req.on('data', (d) => { body += d; });
        req.on('end', () => {
          res.setHeader('content-type', 'application/json');
          if (!req.url.startsWith('/hub/')) {
            pages.push({ url: req.url, who: verifyIdentityHeaders(SECRET, req.headers, 'edu') });
            for (const [k, v] of Object.entries(extraHeaders)) res.setHeader(k, v);
            return res.end('{"ok":true}');
          }
          if (down) { res.statusCode = 500; return res.end('{}'); }
          const ts = req.headers['x-bkesari-call-ts'];
          const want = crypto.createHmac('sha256', SECRET).update(`bkesari-call-v1\n${req.url}\n${ts}\n${crypto.createHash('sha256').update(body).digest('hex')}`).digest('base64url');
          if (req.headers['x-bkesari-call-sig'] !== want || Math.abs(Date.now() / 1000 - Number(ts)) > 5) { res.statusCode = 404; return res.end('{}'); }
          const q = JSON.parse(body);
          calls.push({ url: req.url, q });
          if (req.url === '/hub/school-sign-in') {
            const a = passwords.get(q.login);
            return res.end(JSON.stringify(!a || a.password !== q.password ? { ok: false, reason: 'credentials' } : a.verified === false ? { ok: false, reason: 'school' } : { ok: true, name: a.name }));
          }
          const i = invitations.get(q.token);
          return res.end(JSON.stringify(!i ? { ok: false, reason: 'unknown' } : i.email !== q.email ? { ok: false, reason: 'email' } : i.reason ? { ok: false, reason: i.reason } : { ok: true, role: i.role, school: i.school }));
        });
      });
      s.listen(0, '127.0.0.1', () => resolve(s));
    });
    const { url } = await freshSchema('school_accounts');
    db = await createDb({ env: { DATABASE_URL: url }, quiet: true });
    Object.assign(env, { EDU_ORIGIN: `http://127.0.0.1:${edu.address().port}` });
    for (const k of Object.keys(env)) { saved[k] = process.env[k]; process.env[k] = env[k]; }
    const notify = () => ({ mail: async (to, subject, text) => { outbox.push({ to, subject, text }); return true; } });
    const { app } = createApp(db, { notify, log: quiet });
    server = await new Promise((r) => { const s = app.listen(0, '127.0.0.1', () => r(s)); });
    base = `http://127.0.0.1:${server.address().port}`;
  });
  beforeEach(() => { pages = []; calls = []; extraHeaders = {}; down = false; });
  after(async () => {
    if (server) await new Promise((r) => server.close(r));
    if (edu) await new Promise((r) => edu.close(r));
    if (db) await db.end();
    for (const [k, v] of Object.entries(saved)) { if (v === undefined) delete process.env[k]; else process.env[k] = v; }
  });

  async function post(b, path, json, at = `198.51.100.${(ip += 1) % 250}`) {
    const s = await b.fetch('GET', '/account/api/auth/session');
    return b.fetch('POST', path, { json, csrf: s.json.csrf, headers: { 'x-forwarded-for': at } });
  }
  const signIn = async (login, password, b = new Browser(base)) => ({ b, r: await post(b, '/account/api/auth/sign-in', { identifier: login, password }) });
  async function codeUser(email) {
    const b = new Browser(base);
    await post(b, '/account/api/auth/otp/send', { email });
    const code = /code is (\d{6})/.exec(outbox.filter((m) => m.to === email).pop().text)[1];
    assert.equal((await post(b, '/account/api/auth/otp/verify', { email, code })).status, 200);
    return b;
  }
  const html = { headers: { accept: 'text/html' } };
  const hubUser = (email) => db.get('SELECT * FROM users WHERE lower(email) = $1', [email]);

  test('a school sign-in opens Education as a student, and nothing else', async () => {
    passwords.set('1001.s12', { password: 'k7mp-q2rt', name: 'Meera Pawar' });
    const { b, r } = await signIn(' 1001.S12 ', 'k7mp-q2rt');
    assert.equal(r.status, 200, r.text);
    assert.deepEqual(calls[0].q, { login: '1001.s12', password: 'k7mp-q2rt' });
    const row = await hubUser('1001.s12@students.bkesari.com');
    assert.equal(row.password_hash, null, 'the hub keeps no password');

    assert.equal((await b.fetch('GET', '/edu/exam', html)).status, 200);
    assert.deepEqual({ url: pages[0].url, ...pages[0].who }, { url: '/exam', userId: Number(row.id), email: '1001.s12@students.bkesari.com', role: 'student', name: 'Meera Pawar', project: 'edu' });

    for (const p of ['/tasklist/', '/ladwani/']) assert.match((await b.fetch('GET', p, html)).location || '', /^\/access\/request/, p);
    for (const key of ['tasklist', 'ladwani', 'edu']) assert.equal((await b.fetch('GET', `/access/request?project=${key}`, html)).location, '/account');
    const csrf = (await b.fetch('GET', '/hub/api/me')).json.signOut.csrf;
    assert.equal((await b.fetch('POST', '/hub/api/access/requests', { json: { project: 'tasklist', role: 'viewer' }, csrf })).status, 403);
    const shown = (await b.fetch('GET', '/hub/api/me')).json.projects.map((p) => p.key);
    assert.ok(shown.includes('edu') && !shown.includes('tasklist') && !shown.includes('ladwani'), shown.join());

    for (const change of [{ newPassword: 'another-pass-1' }, { username: 'meera.p' }, { email: 'x@example.com' }]) {
      assert.equal((await b.fetch('POST', '/account/api/auth/account', { json: change, csrf })).status, 403, JSON.stringify(change));
    }
    const account = await b.fetch('GET', '/account', html);
    assert.match(account.text, /Your school made this sign-in/);
    assert.doesNotMatch(account.text, /data-register="account"|students\.bkesari\.com/);
  });

  test('wrong passwords, an unverified school and Education being down are refused, and tries run out', async () => {
    passwords.set('2.s1', { password: 'right', name: 'A' });
    passwords.set('3.s1', { password: 'right', name: 'B', verified: false });
    let r = (await signIn('2.s1', 'wrong')).r;
    assert.equal(r.status, 401);
    assert.equal(await hubUser('2.s1@students.bkesari.com'), null, 'no account from a wrong password');
    r = (await signIn('3.s1', 'right')).r;
    assert.equal(r.status, 403);
    assert.match(r.json.error, /not verified/);
    down = true;
    assert.equal((await signIn('2.s1', 'right')).r.status, 503);
    down = false;
    for (let i = 0; i < 8; i += 1) await signIn('2.s1', 'wrong');
    assert.equal((await signIn('2.s1', 'right')).r.status, 429, 'the right password too, from any address');
  });

  test('a class signing in from one address does not use up the tries of everyone else there', async () => {
    const at = '203.0.113.77';
    const from = (identifier) => post(new Browser(base), '/account/api/auth/sign-in', { identifier, password: 'wrong' }, at);
    for (let i = 0; i < 60; i += 1) assert.equal((await from(`c${i}.s9`)).status, 401, `student ${i}`);
    assert.equal((await from('c60.s9')).status, 429, 'school sign-ins: 60 per address');
    assert.equal((await from('teacher@example.com')).status, 401, 'a teacher at the same address is still checked');
  });

  test('nobody else can take or use an address or user ID shaped like a school sign-in', async () => {
    const mail = 'b-9.s4@students.bkesari.com';
    for (const [path, json] of [['otp/send', { email: mail }], ['password/forgot', { email: mail }], ['register', { username: 'someone', email: mail, password: 'long-enough-1' }]]) {
      assert.equal((await post(new Browser(base), `/account/api/auth/${path}`, json)).json.code, 'reserved', path);
    }
    assert.equal((await post(new Browser(base), '/account/api/auth/register', { username: 'b-9.s4', email: 'b@example.com', password: 'long-enough-1' })).json.code, 'username_taken');

    // A row someone put there before: its password, mobile and sessions are worth nothing.
    const planted = await db.get("INSERT INTO users (email, mobile, password_hash) VALUES ($1, '9876543210', 'x') RETURNING id", [mail]);
    await db.run("INSERT INTO hub_sessions (user_id, token_hash, csrf, expires_at) VALUES ($1, $2, 'c', now() + interval '1 day')", [planted.id, 'a'.repeat(64)]);
    passwords.set('b-9.s4', { password: 'pw', name: 'Real Child' });
    assert.equal((await signIn('b-9.s4', 'pw')).r.status, 200);
    const row = await hubUser(mail);
    assert.deepEqual([row.mobile, row.password_hash, row.email_verified], [null, null, true]);
    assert.equal((await db.get('SELECT count(*)::int AS n FROM hub_sessions WHERE user_id = $1', [planted.id])).n, 1);
  });

  test('a new password ends the sessions made with the old one, for school accounts only', async () => {
    passwords.set('5.s1', { password: 'one', name: 'C' });
    const thief = (await signIn('5.s1', 'one')).b;
    const child = (await signIn('5.s1', 'one')).b;
    const parent = await codeUser('parent5@example.com');
    const [c, p] = [await hubUser('5.s1@students.bkesari.com'), await hubUser('parent5@example.com')];

    // The child changes it: this browser stays.
    extraHeaders = { 'X-Bkesari-School-End': `${c.id},${p.id}` };
    const res = await child.fetch('GET', '/edu/account/password', html);
    assert.equal(res.headers.get('x-bkesari-school-end'), null, 'never sent to the browser');
    extraHeaders = {};
    assert.match((await thief.fetch('GET', '/edu/', html)).location, /^\/auth\/sign-in/);
    assert.equal((await child.fetch('GET', '/edu/', html)).status, 200);
    assert.ok((await parent.fetch('GET', '/hub/api/me')).json.user, 'nobody else can be signed out this way');

    // The school resets it: every browser goes.
    const admin = await codeUser('admin@example.com');
    extraHeaders = { 'X-Bkesari-School-End': String(c.id) };
    await admin.fetch('GET', '/edu/', html);
    extraHeaders = {};
    assert.match((await child.fetch('GET', '/edu/', html)).location, /^\/auth\/sign-in/);
  });

  test('a student who confirms an email of their own keeps the account under it', async () => {
    passwords.set('6.s1', { password: 'one', name: 'Dev' });
    const b = (await signIn('6.s1', 'one')).b;
    const before6 = await hubUser('6.s1@students.bkesari.com');
    extraHeaders = { 'X-Bkesari-School-Own': Buffer.from('dev@example.com').toString('base64url') };
    await b.fetch('GET', '/edu/account/own', html);
    extraHeaders = {}; pages = [];
    assert.equal((await b.fetch('GET', '/edu/', html)).status, 200, 'still signed in');
    assert.deepEqual([pages[0].who.email, pages[0].who.userId, pages[0].who.role], ['dev@example.com', Number(before6.id), 'student']);
    const again = await codeUser('dev@example.com');
    assert.equal((await again.fetch('GET', '/hub/api/me')).json.user.id, Number(before6.id));

    // One whose email already has a bkesari ID: that ID is let in, the school's one is closed.
    await codeUser('esha@example.com');
    passwords.set('7.s1', { password: 'one', name: 'Esha' });
    const e = (await signIn('7.s1', 'one')).b;
    extraHeaders = { 'X-Bkesari-School-Own': Buffer.from('esha@example.com').toString('base64url') };
    await e.fetch('GET', '/edu/account/own', html);
    extraHeaders = {};
    assert.match((await e.fetch('GET', '/edu/', html)).location, /^\/auth\/sign-in/);
    assert.equal((await (await codeUser('esha@example.com')).fetch('GET', '/edu/', html)).status, 200);
    assert.equal(await hubUser('7.s1@students.bkesari.com'), null, 'the name is free for another child');

    // Anyone else's session: the header changes nothing.
    const g = await codeUser('gauri@example.com');
    await db.run("INSERT INTO project_access (user_id, email, project_key, role) SELECT id::text, email, 'edu', 'parent' FROM users WHERE email = 'gauri@example.com'");
    extraHeaders = { 'X-Bkesari-School-Own': Buffer.from('stolen@example.com').toString('base64url') };
    await g.fetch('GET', '/edu/', html);
    extraHeaders = {};
    await g.fetch('GET', '/edu/', html);
    assert.equal(await hubUser('stolen@example.com'), null);
  });

  test('a verified school\'s invitation lets the invited person in, once they say so', async () => {
    invitations.set(TOKEN, { email: 'aai@example.com', role: 'parent', school: 'Verified <School>' });
    const guest = await new Browser(base).fetch('GET', `/edu/invitations/${TOKEN}`, html);
    assert.equal(guest.location, `/auth/sign-in?next=${encodeURIComponent(`/edu/invitations/${TOKEN}`)}`);

    const b = await codeUser('aai@example.com');
    const csrf = (await b.fetch('GET', '/hub/api/me')).json.signOut.csrf;
    await b.fetch('POST', '/hub/api/access/requests', { json: { project: 'edu', role: 'teacher' }, csrf });
    const at = await b.fetch('GET', `/edu/invitations/${TOKEN}`, html);
    assert.equal(at.location, `/access/invitation/${TOKEN}`);
    const page = await b.fetch('GET', at.location, html);
    assert.match(page.text, /Verified &lt;School&gt; invited you/);
    assert.equal(await db.get("SELECT 1 AS x FROM project_access WHERE email = 'aai@example.com'"), null, 'opening the page gives nothing');

    assert.equal((await b.fetch('POST', '/hub/api/access/invitation', { json: { token: TOKEN } })).status, 403, 'no CSRF token');
    assert.equal((await b.fetch('POST', '/hub/api/access/invitation', { json: { token: TOKEN }, csrf })).status, 201);
    const g = await db.get("SELECT * FROM project_access WHERE email = 'aai@example.com'");
    assert.deepEqual([g.project_key, g.role, g.status, g.approved_by], ['edu', 'parent', 'active', 'invitation from Verified <School>']);
    assert.equal((await db.get("SELECT status FROM access_requests WHERE email = 'aai@example.com'")).status, 'approved', 'the waiting request is answered');
    assert.ok(await db.get("SELECT 1 AS x FROM audit_log WHERE action = 'school-grant' AND target = 'edu:aai@example.com'"));
    assert.equal((await b.fetch('GET', `/edu/invitations/${TOKEN}`, html)).status, 200);
    assert.equal(pages.at(-1).who.role, 'parent');
    assert.match((await b.fetch('GET', '/tasklist/', html)).location, /^\/access\/request/);
  });

  test('an invitation gives nothing to someone else, from an unverified school, or after the admin removed the person', async () => {
    const other = await codeUser('other@example.com');
    const csrf = (await other.fetch('GET', '/hub/api/me')).json.signOut.csrf;
    const refuse = async (token, words) => {
      const p = await other.fetch('GET', `/access/invitation/${token}`, html);
      assert.match(p.text, words);
      assert.doesNotMatch(p.text, /data-invitation=/);
      assert.equal((await other.fetch('POST', '/hub/api/access/invitation', { json: { token }, csrf })).status >= 403, true);
      assert.match((await other.fetch('GET', '/edu/', html)).location, /^\/access\/request/);
    };
    invitations.set('U'.repeat(48), { email: 'other@example.com', role: 'teacher', school: 'S', reason: 'school' });
    invitations.set('A'.repeat(48), { email: 'other@example.com', role: 'school_admin', school: 'S' });
    invitations.set('R'.repeat(48), { email: 'other@example.com', role: 'teacher', school: 'S' });
    await refuse(TOKEN, /another email address/);
    await refuse('U'.repeat(48), /not verified yet/);
    await refuse('N'.repeat(48), /already been used/);
    await refuse('A'.repeat(48), /already been used/);
    await refuse('short', /already been used/);

    await db.run("INSERT INTO project_access (user_id, email, project_key, role, status, revoked_at) SELECT id::text, email, 'edu', 'teacher', 'revoked', now() FROM users WHERE email = 'other@example.com'");
    await refuse('R'.repeat(48), /was removed before/);
    assert.equal((await db.get("SELECT status FROM project_access WHERE email = 'other@example.com'")).status, 'revoked');

    // The same for a school sign-in the admin removed.
    passwords.set('8.s1', { password: 'one', name: 'H' });
    await signIn('8.s1', 'one');
    await db.run("UPDATE project_access SET status = 'revoked' WHERE email = '8.s1@students.bkesari.com'");
    const h = await signIn('8.s1', 'one');
    assert.match((await h.b.fetch('GET', '/edu/', html)).location, /^\/access\/request/);
  });
});
