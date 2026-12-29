'use strict';

/* ============================================================
   Per-project sign-in. Each bkesari project owns its accounts end to end:
   its own users, sessions, password_resets, otp codes, rate limits and
   audit log, in ITS OWN database, and its own session cookie scoped by
   name and path. Nothing here is shared between projects at run time:
   TaskList and the hub admin each call createProjectAuth() with their own
   database and their own table prefix, and a session from one is never
   looked up by the other.

   Methods
     - mobile number + OTP (primary, India-first)
     - email + password (secondary), bcrypt
   Protections
     - lock after 5 failed passwords for 15 minutes, counted per name typed,
       so a name without an account locks like one with
     - rate limits on sign-in, OTP sends/checks, sign-up and resets,
       counted in the database so every process shares them
     - CSRF: every state-changing request carries X-CSRF-Token. Signed-in,
       it must equal the token stored with the session; signed-out, it must
       equal the HttpOnly <cookie>_csrf cookie (double submit). Requests
       must also be JSON and, when the browser says, same-origin.
     - session tokens and reset tokens are stored only as SHA-256 hashes;
       OTP codes as an HMAC with the project's secret.
   ============================================================ */

const crypto = require('crypto');
const express = require('express');
const bcrypt = require('bcryptjs');
const builtin = require('./builtin-admins');
const { schoolLogin, isSchoolEmail, emailFor } = require('./school-accounts');

const SESSION_DAYS = 30;
const OTP_MINUTES = 10;
const OTP_MAX_TRIES = 5;
const RESET_MINUTES = 60;
const VERIFY_HOURS = 48;
const LOCK_AFTER = 5;
const LOCK_MINUTES = 15;
const BCRYPT_COST = 11;
const MIN_PASSWORD = 8;
// Compared against when no account matches, so a wrong email takes as long as a wrong password.
const DUMMY_HASH = bcrypt.hashSync(crypto.randomBytes(16).toString('hex'), BCRYPT_COST);

const sha256 = (s) => crypto.createHash('sha256').update(String(s)).digest('hex');
const randomToken = (bytes = 32) => crypto.randomBytes(bytes).toString('base64url');
function sameText(a, b) {
  const ha = crypto.createHash('sha256').update(String(a || '')).digest();
  const hb = crypto.createHash('sha256').update(String(b || '')).digest();
  return crypto.timingSafeEqual(ha, hb) && String(a || '').length > 0;
}

/** +91 mobile numbers, stored as the 10 digits. Accepts spaces, dashes, +91 / 0 prefixes. */
function normalizeMobile(value) {
  let d = String(value ?? '').replace(/[\s\-().]/g, '');
  if (d.startsWith('+91')) d = d.slice(3);
  else if (d.startsWith('0091')) d = d.slice(4);
  else if (d.length === 11 && d.startsWith('0')) d = d.slice(1);
  else if (d.length === 12 && d.startsWith('91')) d = d.slice(2);
  return /^[6-9]\d{9}$/.test(d) ? d : null;
}

function normalizeEmail(value) {
  const e = String(value ?? '').trim().toLowerCase();
  return e.length <= 254 && /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(e) ? e : null;
}

/** Why a password is not acceptable, or null. Long beats clever: 8+ characters, not all one kind. */
function passwordProblem(pw) {
  const p = String(pw ?? '');
  if (p.length < MIN_PASSWORD) return `Use at least ${MIN_PASSWORD} characters.`;
  if (p.length > 200) return 'That password is too long.';
  if (/^\d+$/.test(p)) return 'Use letters as well as numbers.';
  if (/^(.)\1+$/.test(p)) return 'Choose a less predictable password.';
  return null;
}

// Names nobody may take: they would read as the site itself speaking.
const RESERVED_USERNAMES = new Set(['admin', 'administrator', 'root', 'support', 'help', 'security', 'owner', 'system',
  'bkesari', 'gokesari', 'ladwani', 'education', 'tasklist', 'atip', 'postmaster', 'webmaster', ...builtin.USERNAMES]);

/** A user ID in lower case, or null: 4-30 letters, digits, dots, dashes or underscores, starting with a letter. */
function normalizeUsername(value) {
  const n = String(value ?? '').trim().toLowerCase();
  return /^[a-z][a-z0-9._-]{3,29}$/.test(n) ? n : null;
}

class AuthError extends Error {
  constructor(status, code, message, extra) { super(message); this.status = status; this.code = code; this.extra = extra; }
}

/**
 * @param {object} o
 * @param o.db        the project's database (db.js helpers: get/all/run/tx)
 * @param o.key       project key, e.g. 'tasklist'
 * @param o.name      display name, e.g. 'TaskList'
 * @param o.base      the project's path, e.g. '/tasklist' (cookie Path and routes)
 * @param o.cookie    session cookie name, e.g. 'tl_sid'
 * @param o.prefix    table prefix, e.g. 'tl_' (tables <prefix>users, …)
 * @param o.cookiePath  override the cookie path (the hub admin uses '/')
 * @param o.allowSignUp whether anyone may create an account (TaskList yes, hub admin no)
 * @param o.methods   ['otp','password'] (default both)
 * @param o.notify    { sms(to, text), mail(to, subject, text) } -> resolves true when sent
 * @param o.tier      () => 'dev'|'test'|'prod' for this request; dev/test may echo codes
 * @param o.secret    HMAC secret for OTP codes (string, 32+ chars)
 * @param o.log       console-like
 * @param o.tables    override table names: { users, sessions, resets, otp, audit, limits } (the bkesari ID uses `users`)
 * @param o.allowPasswordSignUp  whether /sign-up with a password is open (default: allowSignUp)
 * @param o.usernames  accounts may have a user ID (the users table has a `username` column) and sign in with it
 * @param o.registration  { table, confirmPath }: people may register with a user ID, email and password; the
 *                        account is made only when the emailed link is opened and the password typed again
 * @param o.schoolAccounts  portal/school-accounts.js: students may sign in with the name and password their school gave them
 * @param o.resetPath  where the "reset your password" link leads (default <base>/reset-password)
 * @param o.resolveSession  async (req) => { user, sessionId: null, csrf } | null: a session established elsewhere
 * @param o.accountLinks  [{ label, href }] for the shell's account menu; a label is a string or { en, mr, hi },
 *                        sent in the visitor's language (the k_lang cookie)
 */
/** The visitor's language, as the hub's pages read it (the k_lang cookie), else English. */
function langOf(req) {
  const m = /(?:^|;\s*)k_lang=(en|mr|hi)(?:;|$)/.exec(String((req && req.headers && req.headers.cookie) || ''));
  return m ? m[1] : 'en';
}

function createProjectAuth(o) {
  const {
    db, key, name, base, cookie, prefix,
    allowSignUp = true, methods = ['otp', 'password'],
    notify = {}, tier = () => 'prod', log = console, hooks = {}, builtinAdmins = null,
  } = o;
  if (!/^[a-z_]+$/.test(prefix)) throw new Error('table prefix must be lower-case letters and _');
  const cookiePath = o.cookiePath || base || '/';
  const csrfCookie = `${cookie}_csrf`;
  const secret = o.secret || crypto.randomBytes(32).toString('hex');
  if (!o.secret) log.warn(`${name}: no auth secret set; OTP codes will not survive a restart.`);
  const T = {
    users: `${prefix}users`, sessions: `${prefix}sessions`, resets: `${prefix}password_resets`,
    otp: `${prefix}otp_codes`, audit: `${prefix}audit_log`, limits: `${prefix}rate_limits`,
    ...(o.tables || {}),
  };
  for (const t of Object.values(T)) if (!/^[a-z_]+$/.test(t)) throw new Error(`bad table name ${t}`);
  const usernames = Boolean(o.usernames);
  const registration = o.registration || null;
  if (registration && !/^[a-z_]+$/.test(registration.table)) throw new Error(`bad table name ${registration.table}`);
  const resetPath = o.resetPath || `${base}/reset-password`;
  const allowPasswordSignUp = o.allowPasswordSignUp === undefined ? allowSignUp : Boolean(o.allowPasswordSignUp);
  // The line in the code email that says whose account this is.
  const codeNote = typeof o.codeNote === 'string' ? o.codeNote : `This is a separate account for ${name}.`;

  /* ---------- helpers ---------- */
  const clientIp = (req) => String(req.ip || req.socket?.remoteAddress || '').slice(0, 45);
  const isHttps = (req) => req.secure || String(req.headers['x-forwarded-proto'] || '').split(',')[0].trim() === 'https';
  const plainLocal = (req) => !isHttps(req) && /^(localhost|127\.0\.0\.1|\[::1\])(:\d+)?$/.test(String(req.headers.host || ''));

  function setCookie(req, res, nameValue, { maxAge, httpOnly = true, path = cookiePath } = {}) {
    const parts = [nameValue, `Path=${path}`, 'SameSite=Lax'];
    if (httpOnly) parts.push('HttpOnly');
    if (!plainLocal(req)) parts.push('Secure');
    if (maxAge !== undefined) parts.push(`Max-Age=${maxAge}`);
    res.append('Set-Cookie', parts.join('; '));
  }

  function readCookie(req, n) {
    const raw = String(req.headers.cookie || '');
    for (const part of raw.split(/;\s*/)) {
      const i = part.indexOf('=');
      if (i > 0 && part.slice(0, i) === n) {
        try { return decodeURIComponent(part.slice(i + 1)); } catch { return null; }
      }
    }
    return null;
  }

  const audit = (userId, actor, action, detail, req) =>
    db.run(`INSERT INTO ${T.audit} (user_id, actor, action, detail, ip) VALUES ($1,$2,$3,$4,$5)`,
      [userId || null, String(actor || '').slice(0, 254) || null, action, String(detail || '').slice(0, 500) || null, req ? clientIp(req) : null])
      .catch((err) => log.error(`${name} audit failed:`, err.message));

  /** Count a hit in `bucket` for the window; throws 429 past `max`. */
  async function limit(bucket, max, windowSeconds) {
    const row = await db.get(`INSERT INTO ${T.limits} (bucket, hits, window_start) VALUES ($1, 1, now())
      ON CONFLICT (bucket) DO UPDATE SET
        hits = CASE WHEN ${T.limits}.window_start < now() - make_interval(secs => $2) THEN 1 ELSE ${T.limits}.hits + 1 END,
        window_start = CASE WHEN ${T.limits}.window_start < now() - make_interval(secs => $2) THEN now() ELSE ${T.limits}.window_start END
      RETURNING hits, CEIL(EXTRACT(EPOCH FROM (window_start + make_interval(secs => $2) - now())))::int AS retry`,
    [bucket.slice(0, 200), windowSeconds]);
    if (row.hits > max) {
      throw new AuthError(429, 'rate_limited', 'Too many attempts. Please wait and try again.', { retryAfter: Math.max(1, row.retry) });
    }
  }

  /**
   * Wrong passwords are counted under the name that was typed, whether or not it has an account:
   * a lock kept on the account would tell a stranger which names have one. Claims one try, in one
   * statement, before the password is compared, so tries sent together all count and no more than
   * LOCK_AFTER are checked. Once a lock has run out, one more wrong try locks again; a right
   * password (startSession), a reset or a day without a try starts the count afresh.
   */
  const tryBucket = (id) => `wrong:${id}`.slice(0, 200);
  const lockedError = (minutes) => new AuthError(423, 'locked', `Too many wrong passwords. Try again in ${minutes} minute${minutes === 1 ? '' : 's'}, or reset your password.`);
  async function claimPasswordTry(id) {
    const row = await db.get(`INSERT INTO ${T.limits} AS l (bucket, hits, window_start) VALUES ($1, 1, now())
      ON CONFLICT (bucket) DO UPDATE SET
        hits = CASE WHEN l.window_start < now() - interval '1 day' THEN 1
          WHEN l.hits < $2::int THEN l.hits + 1
          WHEN l.window_start <= now() - make_interval(mins => $3::int) THEN $2::int
          ELSE $2::int + 1 END,
        window_start = CASE WHEN l.hits >= $2::int AND l.window_start > now() - make_interval(mins => $3::int) THEN l.window_start ELSE now() END
      RETURNING hits, GREATEST(CEIL(EXTRACT(EPOCH FROM (window_start + make_interval(mins => $3::int) - now())) / 60)::int, 1) AS minutes`,
    [tryBucket(id), LOCK_AFTER, LOCK_MINUTES]);
    if (row.hits > LOCK_AFTER) throw lockedError(row.minutes);
    return row.hits;
  }
  /** Forget the wrong passwords counted under every name this account signs in with. */
  const clearPasswordTries = (u) => db.run(`DELETE FROM ${T.limits} WHERE bucket = ANY($1::text[])`,
    [[u.email && String(u.email).toLowerCase(), u.mobile, u.username && `user:${String(u.username).toLowerCase()}`].filter(Boolean).map(tryBucket)]);

  const otpHash = (target, purpose, code) => crypto.createHmac('sha256', secret).update(`${key}|${purpose}|${target}|${code}`).digest('hex');

  function publicUser(u) {
    return u ? { id: Number(u.id), name: u.name || null, email: u.email || null, mobile: u.mobile || null, role: u.role,
      emailVerified: Boolean(u.email_verified), mobileVerified: Boolean(u.mobile_verified), hasPassword: Boolean(u.password_hash),
      ...(usernames ? { username: u.username || null } : {}) } : null;
  }

  /* ---------- sessions ---------- */
  async function startSession(req, res, user, how) {
    const token = randomToken();
    const csrf = randomToken(24);
    await db.run(`INSERT INTO ${T.sessions} (user_id, token_hash, csrf, expires_at, ip, user_agent)
      VALUES ($1,$2,$3, now() + make_interval(days => $4), $5, $6)`,
    [user.id, sha256(token), csrf, SESSION_DAYS, clientIp(req), String(req.headers['user-agent'] || '').slice(0, 300)]);
    await db.run(`UPDATE ${T.users} SET last_login_at = now() WHERE id = $1`, [user.id]);
    await clearPasswordTries(user);
    setCookie(req, res, `${cookie}=${token}`, { maxAge: SESSION_DAYS * 86400 });
    if (hooks.afterSignIn) hooks.afterSignIn(req, res, user, { setCookie: (v, opt) => setCookie(req, res, v, opt) });
    await audit(user.id, user.email || user.mobile, 'sign-in', how, req);
    return csrf;
  }

  /** The signed-in user for this request (cached on req), or null. */
  async function currentSession(req) {
    const cacheKey = `__auth_${key}`;
    if (req[cacheKey] !== undefined) return req[cacheKey];
    // A session vouched for by the caller (TaskList: the hub's bkesari ID, D-039) wins.
    if (o.resolveSession) {
      const outside = await o.resolveSession(req);
      if (outside) { req[cacheKey] = outside; return outside; }
    }
    const token = readCookie(req, cookie);
    let found = null;
    if (token && token.length >= 20 && token.length <= 100) {
      const row = await db.get(`SELECT s.id AS session_id, s.csrf, s.last_seen_at < now() - interval '5 minutes' AS stale, u.*
        FROM ${T.sessions} s JOIN ${T.users} u ON u.id = s.user_id
        WHERE s.token_hash = $1 AND s.expires_at > now() AND u.status = 'active'`, [sha256(token)]);
      if (row) {
        if (row.stale) db.run(`UPDATE ${T.sessions} SET last_seen_at = now() WHERE id = $1`, [row.session_id]).catch(() => {});
        found = { user: row, sessionId: row.session_id, csrf: row.csrf };
      }
    }
    req[cacheKey] = found;
    return found;
  }

  /* ---------- CSRF ---------- */
  function anonCsrf(req, res) {
    let t = readCookie(req, csrfCookie);
    if (!t || !/^[A-Za-z0-9_-]{20,64}$/.test(t)) {
      t = randomToken(24);
      setCookie(req, res, `${csrfCookie}=${t}`, { maxAge: 86400 });
    }
    return t;
  }

  async function checkCsrf(req) {
    const origin = req.headers.origin;
    if (origin) {
      let ok = false;
      try { ok = new URL(origin).host === req.headers.host; } catch { ok = false; }
      if (!ok) throw new AuthError(403, 'cross_site', 'Cross-site request refused.');
    }
    if (String(req.headers['sec-fetch-site'] || '') === 'cross-site') throw new AuthError(403, 'cross_site', 'Cross-site request refused.');
    if (!/^application\/json\b/i.test(String(req.headers['content-type'] || ''))) throw new AuthError(415, 'json_only', 'Send JSON.');
    const given = req.headers['x-csrf-token'];
    const session = await currentSession(req);
    const expected = session ? session.csrf : readCookie(req, csrfCookie);
    if (!sameText(given, expected)) throw new AuthError(403, 'csrf', 'Your session form expired. Reload the page and try again.');
  }

  /** Middleware: state-changing requests must pass the CSRF check. */
  const csrfGuard = (req, res, next) => {
    if (['GET', 'HEAD', 'OPTIONS'].includes(req.method)) return next();
    checkCsrf(req).then(() => next(), next);
  };

  /** Middleware for a project's API: 401 without a session; sets req.user. */
  const requireUser = (req, res, next) => {
    currentSession(req).then((s) => {
      if (!s) return res.status(401).json({ error: 'Sign in required', code: 'signin', signIn: `${base}/sign-in` });
      req.user = s.user;
      req.session = s;
      return next();
    }, next);
  };

  /* ---------- users ---------- */
  const findByEmail = (email) => db.get(`SELECT * FROM ${T.users} WHERE lower(email) = $1`, [email]);
  const findByUsername = (username) => db.get(`SELECT * FROM ${T.users} WHERE lower(username) = $1`, [username]);
  /** The user ID someone typed for themselves, checked, or an error that says why not. */
  function readUsername(value) {
    const n = normalizeUsername(value);
    if (!n) throw new AuthError(400, 'username', 'Choose a user ID of 4 to 30 letters, numbers, dots, dashes or underscores, starting with a letter.');
    // One shaped like a school sign-in ("a12.s5") would be asked of that school instead.
    if (RESERVED_USERNAMES.has(n) || schoolLogin(n)) throw new AuthError(409, 'username_taken', 'That user ID is not available. Choose another.');
    return n;
  }
  const findByMobile = (mobile) => db.get(`SELECT * FROM ${T.users} WHERE mobile = $1`, [mobile]);
  // A code or link is shown on screen only on the dev tier (and local runs),
  // and only when nothing could deliver it. Never on test or production
  // (decision D-029): there it goes by email or SMS, or not at all.
  const echoCodes = (req) => tier(req) === 'dev';

  // The built-in administrators, smorankar and sonalimorankar (D-036): an
  // account of this project's own, signed in with the username and the one
  // password whose scrypt hash is BUILTIN_ADMIN_PASSWORD_HASH. Their addresses
  // (<name>@builtin.bkesari.com) are reserved: nobody can sign up with one,
  // get a code for one, or put one on an account.
  const builtinHash = builtinAdmins
    ? builtin.parseHash((builtinAdmins.env || process.env).BUILTIN_ADMIN_PASSWORD_HASH) : null;
  const reservedEmail = (email) => Boolean(email) && builtin.isReservedEmail(email);
  const refuseReserved = (email) => {
    if (reservedEmail(email) || isSchoolEmail(email)) throw new AuthError(400, 'reserved', 'This email address is reserved.');
  };
  const isBuiltinAccount = (u) => Boolean(u && reservedEmail(u.email));


  async function deliver(req, kind, to, subject, text, devValue) {
    let sent = false;
    try {
      sent = kind === 'sms' ? Boolean(notify.sms && await notify.sms(to, text)) : Boolean(notify.mail && await notify.mail(to, subject, text));
    } catch (err) {
      const masked = kind === 'sms' ? `${to.slice(0, 2)}******${to.slice(-2)}` : `${to[0]}***${to.slice(to.lastIndexOf('@'))}`;
      log.error(`${name}: ${kind} to ${masked} failed:`, err.message);
    }
    if (sent) return {};
    // Dev only, and only when no provider is set: a configured one that failed is "could not send" (D-029).
    if (echoCodes(req) && !(kind === 'sms' ? notify.sms : notify.mail)) return { dev: devValue };
    throw new AuthError(503, 'delivery', kind === 'sms'
      ? 'We could not send the SMS right now. Try again later or sign in with email.'
      : 'We could not send the email right now. Try again later.');
  }

  /* ---------- routes ---------- */
  const router = express.Router();
  router.use(express.json({ limit: '20kb' }));
  router.use((req, res, next) => { res.set('Cache-Control', 'no-store'); next(); });
  router.use(csrfGuard);
  // Every field here is plain text or a number. A NUL, which PostgreSQL cannot store, or a nested
  // value is a bad request, never a 500.
  router.use((req, res, next) => next(Object.values(req.body || {}).some((v) => (v !== null && typeof v === 'object') || String(v).includes('\0'))
    ? new AuthError(400, 'json', 'Send plain text values.') : undefined));
  const wrap = (fn) => (req, res, next) => Promise.resolve(fn(req, res, next)).catch(next);

  // Who is signed in, the token forms must send, and what this project offers.
  router.get('/session', wrap(async (req, res) => {
    const s = await currentSession(req);
    res.json({
      project: { key, name, base }, user: publicUser(s && s.user), csrf: s ? s.csrf : anonCsrf(req, res),
      methods, allowSignUp, smsLive: Boolean(notify.sms), mailLive: Boolean(notify.mail),
    });
  }));

  // The shell's account menu reads this (data-me-url).
  router.get('/me', wrap(async (req, res) => {
    const s = await currentSession(req);
    // 200 either way: a signed-out visitor is not an error, and the browser
    // would log a 401 to the console on every page.
    if (!s) return res.json({ user: null, signInUrl: `${base}/sign-in` });
    const lang = langOf(req);
    res.json({ user: publicUser(s.user), signOut: { url: `${base}/api/auth/sign-out`, csrf: s.csrf, next: `${base}/sign-in` },
      links: (o.accountLinks || []).map((l) => ({ label: typeof l.label === 'string' ? l.label : l.label[lang] || l.label.en, href: l.href })) });
  }));

  async function builtinSignIn(req, res, username, password) {
    if (!password) throw new AuthError(400, 'password', 'Enter your password.');
    // Each try is counted before the password is checked, so tries sent
    // together cannot outrun the limits: 10 per address and 50 per name, every 15 minutes.
    await limit(`builtin:ip:${clientIp(req)}`, 10, 15 * 60);
    await limit(`builtin:user:${username}`, 50, 15 * 60);
    const ok = builtinHash ? await builtin.verifyPassword(password, builtinHash) : (await bcrypt.compare(String(password), DUMMY_HASH), false);
    if (!ok) {
      await audit(null, username, 'sign-in-failed', 'built-in administrator', req);
      throw new AuthError(401, 'credentials', 'That username and password do not match.');
    }
    const email = `${username}@${builtin.EMAIL_DOMAIN}`;
    const role = builtinAdmins.role || 'owner';
    const user = await db.tx(async (q) => {
      // A row with this address that this sign-in did not make (one from before the address
      // was reserved has a password or a mobile) is someone else's: its sessions end here, and
      // its password and mobile go, before it becomes the administrator's.
      const prior = await q.get(`SELECT id FROM ${T.users} WHERE lower(email) = $1 AND (password_hash IS NOT NULL OR mobile IS NOT NULL) FOR UPDATE`, [email]);
      if (prior) await q.run(`DELETE FROM ${T.sessions} WHERE user_id = $1`, [prior.id]);
      return q.get(`INSERT INTO ${T.users} (email, name, role, email_verified) VALUES ($1,$2,$3,TRUE)
        ON CONFLICT (lower(email)) WHERE email IS NOT NULL
        DO UPDATE SET role = EXCLUDED.role, status = 'active',
          password_hash = NULL, mobile = NULL, mobile_verified = FALSE, email_verified = TRUE RETURNING *`, [email, username, role]);
    });
    await audit(user.id, username, 'sign-in', 'built-in administrator', req);
    const csrf = await startSession(req, res, user, 'builtin');
    res.json({ user: publicUser(user), csrf });
  }

  /** The hub row for a school sign-in whose password Education has just accepted. */
  async function schoolUser(login, displayName) {
    const email = emailFor(login);
    const nm = String(displayName || '').trim().slice(0, 120) || login;
    return db.tx(async (q) => {
      // A row nobody confirmed was put there by someone else, before these addresses were
      // reserved: its sessions, password and mobile open nothing any more.
      const prior = await q.get(`SELECT id FROM ${T.users} WHERE lower(email) = $1 AND NOT email_verified FOR UPDATE`, [email]);
      if (prior) {
        await q.run(`DELETE FROM ${T.sessions} WHERE user_id = $1`, [prior.id]);
        await q.run(`UPDATE ${T.users} SET password_hash = NULL, mobile = NULL, mobile_verified = FALSE WHERE id = $1`, [prior.id]);
      }
      return q.get(`INSERT INTO ${T.users} (email, name, email_verified) VALUES ($1,$2,TRUE)
        ON CONFLICT (lower(email)) WHERE email IS NOT NULL
        DO UPDATE SET name = EXCLUDED.name, email_verified = TRUE RETURNING *`, [email, nm]);
    });
  }

  async function schoolSignIn(req, res, login, password) {
    if (!password) throw new AuthError(400, 'password', 'Enter your password.');
    // Counted before the password is checked, as for everyone else.
    // A whole class can share one address; its tries are not taken from the teachers' (signin:ip).
    await limit(`signin:school-ip:${clientIp(req)}`, 60, 15 * 60);
    await limit(`signin:id:school:${login}`, 10, 15 * 60);
    const answer = await o.schoolAccounts.checkPassword(login, password);
    if (!answer) throw new AuthError(503, 'education', 'School sign-ins are not working right now. Please try again in a few minutes.');
    if (!answer.ok) {
      await audit(null, emailFor(login), 'sign-in-failed', `school: ${answer.reason}`, req);
      throw answer.reason === 'school'
        ? new AuthError(403, 'school', 'Your school is not verified yet, so its sign-ins do not work. Please ask your school.')
        : new AuthError(401, 'credentials', 'That sign-in name and password do not match. Your school can give you a new password.');
    }
    const user = await schoolUser(login, answer.name);
    if (user.status !== 'active') throw new AuthError(403, 'status', 'This account is suspended.');
    if (o.onSchoolSignIn) await o.onSchoolSignIn(user);
    const prior = await currentSession(req);
    if (prior && prior.sessionId) await db.run(`DELETE FROM ${T.sessions} WHERE id = $1`, [prior.sessionId]);
    const csrf = await startSession(req, res, user, 'school');
    res.json({ user: publicUser(user), csrf });
  }

  router.post('/sign-in', wrap(async (req, res) => {
    if (!methods.includes('password')) throw new AuthError(404, 'method', 'Password sign-in is not offered here.');
    const { identifier, password } = req.body || {};
    const username = builtinAdmins ? builtin.normalizeUsername(identifier) : null;
    if (username) return builtinSignIn(req, res, username, password);
    const login = o.schoolAccounts ? schoolLogin(identifier) : null;
    if (login) return schoolSignIn(req, res, login, password);
    const email = normalizeEmail(identifier);
    const mobile = email ? null : normalizeMobile(identifier);
    const userId = usernames && !email && !mobile ? normalizeUsername(identifier) : null;
    if (!email && !mobile && !userId) throw new AuthError(400, 'identifier', usernames ? 'Enter your user ID or email.' : 'Enter your email or 10-digit mobile number.');
    if (!password) throw new AuthError(400, 'password', 'Enter your password.');
    await limit(`signin:ip:${clientIp(req)}`, 20, 15 * 60);
    const typed = email || mobile || `user:${userId}`;
    await limit(`signin:id:${typed}`, 10, 15 * 60);
    const attempt = await claimPasswordTry(typed);
    const found = email ? await findByEmail(email) : mobile ? await findByMobile(mobile) : await findByUsername(userId);
    // A built-in administrator's row signs in by its username only (above): a password or
    // mobile it carries from before its address was reserved opens nothing.
    const user = isBuiltinAccount(found) ? null : found;
    // Compare against a dummy hash for unknown users so timing does not reveal who has an account.
    const hash = (user && user.password_hash) || DUMMY_HASH;
    const ok = await bcrypt.compare(String(password), hash);
    if (!user || !ok || !user.password_hash) {
      // Logged either way, so both take as long. A name without an account is not written down: it may be a password typed in the wrong box.
      await audit(user && user.id, user && (email || mobile || userId), 'sign-in-failed', `${user ? '' : 'no such account, '}attempt ${attempt}`, req);
      if (attempt >= LOCK_AFTER) throw lockedError(LOCK_MINUTES);
      throw new AuthError(401, 'credentials', usernames ? 'That user ID or email and password do not match.' : 'That email/mobile and password do not match.');
    }
    if (user.status !== 'active') {
      // The right password is not a failed attempt, whatever the account's state.
      await clearPasswordTries(user);
      throw new AuthError(403, 'status', user.status === 'pending' ? 'Your account is waiting for approval.' : 'This account is suspended.');
    }
    const csrf = await startSession(req, res, user, 'password');
    res.json({ user: publicUser(user), csrf });
  }));

  router.post('/sign-up', wrap(async (req, res) => {
    if (!allowSignUp || !allowPasswordSignUp || !methods.includes('password')) throw new AuthError(403, 'closed', 'New accounts are not open here.');
    const body = req.body || {};
    const email = normalizeEmail(body.email);
    const nm = String(body.name || '').trim().slice(0, 120);
    if (!nm) throw new AuthError(400, 'name', 'Enter your name.');
    if (!email) throw new AuthError(400, 'email', 'Enter a valid email address.');
    refuseReserved(email);
    const problem = passwordProblem(body.password);
    if (problem) throw new AuthError(400, 'password', problem);
    await limit(`signup:ip:${clientIp(req)}`, 10, 60 * 60);
    if (await findByEmail(email)) throw new AuthError(409, 'exists', 'An account with this email already exists. Sign in instead.');
    const hash = await bcrypt.hash(String(body.password), BCRYPT_COST);
    const user = await db.get(`INSERT INTO ${T.users} (email, name, password_hash) VALUES ($1,$2,$3) RETURNING *`, [email, nm, hash]);
    await audit(user.id, email, 'sign-up', 'password', req);
    const extra = await sendVerify(req, user).catch((err) => { log.error(err.message); return {}; });
    const csrf = await startSession(req, res, user, 'sign-up');
    res.status(201).json({ user: publicUser(user), csrf, ...extra });
  }));

  // Registering with a user ID, email and password. Nothing is in the users
  // table until the emailed link is opened AND the password chosen here is
  // typed again (/register/complete): someone who registers with another
  // person's address holds neither that address nor, if its owner opens the
  // link, an account with a password they know (D-035).
  router.post('/register', wrap(async (req, res) => {
    if (!registration) throw new AuthError(404, 'method', 'Registration is not offered here.');
    const body = req.body || {};
    const username = readUsername(body.username);
    const email = normalizeEmail(body.email);
    if (!email) throw new AuthError(400, 'email', 'Enter a valid email address.');
    refuseReserved(email);
    const problem = passwordProblem(body.password);
    if (problem) throw new AuthError(400, 'password', problem);
    const nm = String(body.name || '').trim().slice(0, 120) || null;
    await limit(`register:ip:${clientIp(req)}`, 10, 60 * 60);
    await limit(`register:email:${email}`, 5, 60 * 60);
    if (await findByUsername(username)) throw new AuthError(409, 'username_taken', 'That user ID is not available. Choose another.');
    const hash = await bcrypt.hash(String(body.password), BCRYPT_COST);
    let out;
    if (await findByEmail(email)) {
      // Said only to the inbox, never on screen: whether an address has an account is its owner's business.
      const signIn = `${origin(req)}/auth/sign-in`;
      out = await deliver(req, 'mail', email, `You already have a ${name} account`,
        `Someone, perhaps you, tried to register at ${name} with this email, which already has an account.\n\nSign in: ${signIn}\n`
        + `To set or change your password, choose "Forgot password?" there.\n\nIf this was not you, ignore this email: nothing has changed.\n\n- bkesari`, signIn);
    } else {
      const token = randomToken();
      await db.run(`DELETE FROM ${registration.table} WHERE expires_at < now()`);
      const row = await db.get(`INSERT INTO ${registration.table} (username, email, name, password_hash, token_hash, expires_at)
        VALUES ($1,$2,$3,$4,$5, now() + make_interval(hours => $6)) RETURNING id`, [username, email, nm, hash, sha256(token), VERIFY_HOURS]);
      const link = `${origin(req)}${registration.confirmPath}?token=${token}`;
      try {
        out = await deliver(req, 'mail', email, `Confirm your email for ${name}`,
          `Welcome to ${name}.\n\nOpen this link to confirm your email and finish creating your account (user ID: ${username}):\n\n${link}\n\n`
          + `You will be asked for the password you chose. The link works for ${VERIFY_HOURS} hours.\n\nIf you did not register, ignore this email: no account is made.\n\n- bkesari`, link);
      } catch (err) {
        await db.run(`DELETE FROM ${registration.table} WHERE id = $1`, [row.id]);
        throw err;
      }
      await audit(null, email, 'register-requested', `user ID ${username}`, req);
    }
    res.status(202).json({ sent: true, expiresInHours: VERIFY_HOURS, ...(out.dev ? { devLink: out.dev } : {}) });
  }));

  /** The registration a link is for ({ username, email }), or null when it is unknown, spent or expired. */
  async function pendingRegistration(token) {
    if (!registration || String(token || '').length < 20) return null;
    return db.get(`SELECT username, email FROM ${registration.table} WHERE token_hash = $1 AND expires_at > now() AND attempts < $2`, [sha256(token), LOCK_AFTER]);
  }

  router.post('/register/complete', wrap(async (req, res) => {
    if (!registration) throw new AuthError(404, 'method', 'Registration is not offered here.');
    const body = req.body || {};
    const expired = () => new AuthError(400, 'token', 'This link has expired or was already used. Please register again.');
    if (String(body.token || '').length < 20) throw expired();
    if (!body.password) throw new AuthError(400, 'password', 'Enter your password.');
    await limit(`register-done:ip:${clientIp(req)}`, 30, 15 * 60);
    const wanted = body.username ? readUsername(body.username) : null;
    // The try is claimed before the password is compared, so tries sent together all count.
    const row = await db.get(`UPDATE ${registration.table} SET attempts = attempts + 1
      WHERE token_hash = $1 AND expires_at > now() AND attempts < $2 RETURNING *`, [sha256(body.token), LOCK_AFTER]);
    if (!row) throw expired();
    if (!(await bcrypt.compare(String(body.password), row.password_hash))) {
      const left = LOCK_AFTER - row.attempts;
      throw new AuthError(400, 'password', left > 0 ? `That is not the password you chose when registering. ${left} ${left === 1 ? 'try' : 'tries'} left.`
        : 'Too many wrong passwords. Please register again.');
    }
    const username = wanted || row.username;
    // ON CONFLICT: the email or the user ID may have been taken since, even by a request running now.
    const user = await db.get(`INSERT INTO ${T.users} (email, username, name, password_hash, email_verified) VALUES ($1,$2,$3,$4,TRUE)
      ON CONFLICT DO NOTHING RETURNING *`, [row.email, username, row.name, row.password_hash]);
    if (!user) {
      if (await findByEmail(row.email)) {
        await db.run(`DELETE FROM ${registration.table} WHERE email = $1`, [row.email]);
        throw new AuthError(409, 'exists', 'This email already has an account. Sign in, or use "Forgot password?".');
      }
      // The right password was given: this is not a failed try.
      await db.run(`UPDATE ${registration.table} SET attempts = 0 WHERE id = $1`, [row.id]);
      throw new AuthError(409, 'username_taken', 'Someone took that user ID in the meantime. Choose another.');
    }
    await db.run(`DELETE FROM ${registration.table} WHERE email = $1`, [row.email]);
    await audit(user.id, row.email, 'sign-up', `email link, user ID ${username}`, req);
    const csrf = await startSession(req, res, user, 'sign-up');
    res.status(201).json({ user: publicUser(user), csrf });
  }));

  async function sendVerify(req, user) {
    const token = randomToken();
    await db.run(`INSERT INTO ${T.resets} (user_id, purpose, token_hash, expires_at) VALUES ($1,'verify',$2, now() + make_interval(hours => $3))`,
      [user.id, sha256(token), VERIFY_HOURS]);
    const link = `${origin(req)}${base}/verify?token=${token}`;
    const out = await deliver(req, 'mail', user.email, `Confirm your ${name} email`,
      `Confirm the email for your ${name} account (this is a separate account from other bkesari projects):\n\n${link}\n\nThe link works for ${VERIFY_HOURS} hours.`, link)
      .catch(() => ({}));
    return out.dev ? { devVerifyLink: out.dev } : {};
  }

  // Where an emailed link leads: this site, never whatever Host a request claims. A forged
  // one would send the person, with their one-time token, to someone else's server.
  function origin(req) {
    const host = String(req.headers.host || '').toLowerCase();
    if (plainLocal(req)) return `http://${host}`;
    return /^([a-z0-9-]+\.)*bkesari\.com$/.test(host) ? `https://${host}` : 'https://bkesari.com';
  }

  router.post('/verify-email', wrap(async (req, res) => {
    const token = String((req.body || {}).token || '');
    if (token.length < 20) throw new AuthError(400, 'token', 'This link is not valid.');
    const row = await db.get(`UPDATE ${T.resets} SET used_at = now() WHERE token_hash = $1 AND purpose = 'verify' AND used_at IS NULL AND expires_at > now() RETURNING user_id`, [sha256(token)]);
    if (!row) throw new AuthError(400, 'token', 'This link has expired or was already used.');
    await db.run(`UPDATE ${T.users} SET email_verified = TRUE WHERE id = $1`, [row.user_id]);
    await audit(row.user_id, null, 'email-verified', null, req);
    res.json({ ok: true });
  }));

  // A one-time code by email (the default while SMS is on hold, D-029) or by
  // SMS: { email } or { mobile }. The code's target is the address itself.
  function codeTarget(body) {
    if (body.email !== undefined && body.email !== null && body.email !== '') {
      const email = normalizeEmail(body.email);
      if (!email) throw new AuthError(400, 'email', 'Enter a valid email address.');
      refuseReserved(email);
      return { channel: 'mail', target: email, find: () => findByEmail(email) };
    }
    const mobile = normalizeMobile(body.mobile);
    if (!mobile) throw new AuthError(400, 'mobile', 'Enter a valid 10-digit Indian mobile number.');
    return { channel: 'sms', target: mobile, find: () => findByMobile(mobile) };
  }

  router.post('/otp/send', wrap(async (req, res) => {
    if (!methods.includes('otp')) throw new AuthError(404, 'method', 'OTP sign-in is not offered here.');
    const body = req.body || {};
    const { channel, target, find } = codeTarget(body);
    const purpose = body.purpose === 'sign-up' ? 'sign-up' : 'sign-in';
    const existing = await find();
    if (purpose === 'sign-up' && !allowSignUp) throw new AuthError(403, 'closed', 'New accounts are not open here.');
    await limit(`otp:${channel === 'mail' ? 'email' : 'mobile'}:${target}`, 5, 60 * 60);
    await limit(`otp:ip:${clientIp(req)}`, 20, 60 * 60);
    // Do not reveal whether an address is registered: always answer the same way.
    const code = String(crypto.randomInt(0, 1000000)).padStart(6, '0');
    const mode = existing ? 'sign-in' : (allowSignUp ? 'sign-up' : 'none');
    if (mode !== 'none') {
      await db.run(`UPDATE ${T.otp} SET used_at = now() WHERE target = $1 AND used_at IS NULL`, [target]);
      await db.run(`INSERT INTO ${T.otp} (target, purpose, code_hash, expires_at) VALUES ($1,$2,$3, now() + make_interval(mins => $4))`,
        [target, mode, otpHash(target, mode, code), OTP_MINUTES]);
    }
    let out = {};
    if (mode !== 'none' && channel === 'mail') {
      out = await deliver(req, 'mail', target, `${code} is your ${name} code`,
        `Your ${name} code is ${code}\n\nIt works for ${OTP_MINUTES} minutes, once. Never share it with anyone.\n\n`
        + `${codeNote}\nIf you did not ask for this code, ignore this email.\n\n- bkesari`, code);
    } else if (mode !== 'none') {
      out = await deliver(req, 'sms', target, null,
        `${code} is your ${name} code. It works for ${OTP_MINUTES} minutes. Never share it. - bkesari`, code);
    } else if (channel === 'mail' ? !notify.mail : !notify.sms) {
      // Nothing to send, but answer as a real send would, provider or not.
      if (!echoCodes(req)) await deliver(req, channel, target, '', '', '');
    }
    await audit(existing ? existing.id : null, target, 'otp-sent', `${mode} ${channel}`, req);
    res.json({ sent: true, expiresInMinutes: OTP_MINUTES, ...(out.dev ? { devCode: out.dev } : {}) });
  }));

  router.post('/otp/verify', wrap(async (req, res) => {
    const body = req.body || {};
    const { channel, target, find } = codeTarget(body);
    const code = String(body.code || '').replace(/\D/g, '');
    if (code.length !== 6) throw new AuthError(400, 'code', 'Enter the 6-digit code.');
    await limit(`otpcheck:ip:${clientIp(req)}`, 30, 15 * 60);
    const expired = () => new AuthError(400, 'expired', 'That code has expired. Ask for a new one.');
    const row = await db.get(`SELECT id, purpose, code_hash, attempts FROM ${T.otp} WHERE target = $1 AND used_at IS NULL AND expires_at > now() ORDER BY id DESC LIMIT 1`, [target]);
    if (!row) throw expired();
    // Claim a try before comparing, in one statement: requests that arrive
    // together each get their own, so no more than OTP_MAX_TRIES are ever checked.
    const tryNo = await db.get(`UPDATE ${T.otp} SET attempts = attempts + 1
      WHERE id = $1 AND used_at IS NULL AND expires_at > now() AND attempts < $2 RETURNING attempts`, [row.id, OTP_MAX_TRIES]);
    if (!tryNo) {
      const now = await db.get(`SELECT used_at IS NULL AND expires_at > now() AS live FROM ${T.otp} WHERE id = $1`, [row.id]);
      if (now && now.live) throw new AuthError(429, 'tries', 'Too many wrong codes. Ask for a new one.');
      throw expired();
    }
    if (!sameText(otpHash(target, row.purpose, code), row.code_hash)) {
      throw new AuthError(400, 'code', `That code is not right. ${OTP_MAX_TRIES - tryNo.attempts} tries left.`);
    }
    // Spend it, also in one statement: of two requests carrying the right code, one signs in.
    if (!(await db.get(`UPDATE ${T.otp} SET used_at = now() WHERE id = $1 AND used_at IS NULL RETURNING id`, [row.id]))) throw expired();
    const col = channel === 'mail' ? 'email' : 'mobile';
    let user = await find();
    let created = false;
    if (!user) {
      if (row.purpose !== 'sign-up' || !allowSignUp) throw new AuthError(403, 'closed', 'New accounts are not open here.');
      const nm = String(body.name || '').trim().slice(0, 120) || null;
      // Two first sign-ups for one address at once: the unique index lets one in.
      const fresh = await db.get(`INSERT INTO ${T.users} (${col}, name, ${col}_verified) VALUES ($1,$2,TRUE) ON CONFLICT DO NOTHING RETURNING *`, [target, nm]);
      created = Boolean(fresh);
      user = fresh || await find();
      if (created) await audit(user.id, target, 'sign-up', `otp ${channel}`, req);
    }
    // Nor does a code (by mobile: their addresses get none) open a built-in administrator's row.
    if (isBuiltinAccount(user)) {
      await audit(user.id, target, 'sign-in-refused', 'otp: built-in administrator', req);
      throw new AuthError(403, 'builtin', 'This account signs in with its username and password.');
    }
    if (!created && !user[`${col}_verified`]) {
      // An email nobody has confirmed is not a way in: whoever put it on the
      // account (a password sign-up, or added it later) may not be the person
      // who reads that inbox, and would keep their password and sessions. The
      // password, or "Forgot password" (which confirms it), still work.
      if (channel === 'mail') {
        await audit(user.id, target, 'sign-in-refused', 'otp mail: email not confirmed', req);
        throw new AuthError(403, 'unconfirmed', `This email is not confirmed for its ${name} account yet. Sign in with your password, or use "Forgot password" to confirm it.`);
      }
      user = await db.get(`UPDATE ${T.users} SET ${col}_verified = TRUE WHERE id = $1 RETURNING *`, [user.id]);
    }
    if (user.status !== 'active') throw new AuthError(403, 'status', 'This account is suspended.');
    const csrf = await startSession(req, res, user, 'otp');
    res.json({ user: publicUser(user), csrf, created: row.purpose === 'sign-up' });
  }));

  router.post('/sign-out', wrap(async (req, res) => {
    const s = await currentSession(req);
    if (s) {
      await db.run(`DELETE FROM ${T.sessions} WHERE id = $1`, [s.sessionId]);
      await audit(s.user.id, s.user.email || s.user.mobile, 'sign-out', null, req);
    }
    setCookie(req, res, `${cookie}=`, { maxAge: 0 });
    if (hooks.afterSignOut) hooks.afterSignOut(req, res, { setCookie: (v, opt) => setCookie(req, res, v, opt) });
    res.json({ ok: true });
  }));

  router.post('/password/forgot', wrap(async (req, res) => {
    const email = normalizeEmail((req.body || {}).email);
    if (!email) throw new AuthError(400, 'email', 'Enter a valid email address.');
    refuseReserved(email);
    await limit(`reset:ip:${clientIp(req)}`, 10, 60 * 60);
    await limit(`reset:email:${email}`, 3, 60 * 60);
    // With no provider nobody gets a link, account or not (deliver answers 503); on dev it is shown.
    if (!notify.mail && !echoCodes(req)) await deliver(req, 'mail', email, '', '', '');
    const send = async () => {
      const user = await findByEmail(email);
      if (!user || user.status !== 'active') return {};
      const token = randomToken();
      await db.run(`INSERT INTO ${T.resets} (user_id, purpose, token_hash, expires_at) VALUES ($1,'reset',$2, now() + make_interval(mins => $3))`,
        [user.id, sha256(token), RESET_MINUTES]);
      await audit(user.id, email, 'reset-requested', null, req);
      const link = `${origin(req)}${resetPath}?token=${token}`;
      const out = await deliver(req, 'mail', email, `Reset your ${name} password`,
        `Someone asked to reset the password of your ${name} account. If it was you, open:\n\n${link}\n\nThe link works for ${RESET_MINUTES} minutes. If it was not you, ignore this email.`, link);
      return out.dev ? { devResetLink: out.dev } : {};
    };
    if (!notify.mail) return res.json({ sent: true, ...(await send()) });
    // The same answer, as fast, whether or not the email has an account and whether or not the
    // mail server takes it: the work is done after answering. deliver logs a mail that failed.
    res.json({ sent: true });
    return send().catch((err) => { if (!(err instanceof AuthError)) log.error(`${name}: reset link failed:`, err.message); });
  }));

  // Once a password is set, no other reset link sent before it works.
  const SPEND_RESETS = `UPDATE ${T.resets} SET used_at = now() WHERE user_id = $1 AND purpose = 'reset' AND used_at IS NULL`;

  router.post('/password/reset', wrap(async (req, res) => {
    const { token, password } = req.body || {};
    const problem = passwordProblem(password);
    if (problem) throw new AuthError(400, 'password', problem);
    if (String(token || '').length < 20) throw new AuthError(400, 'token', 'This link is not valid.');
    const hash = await bcrypt.hash(String(password), BCRYPT_COST);
    const row = await db.tx(async (q) => {
      const r = await q.get(`UPDATE ${T.resets} SET used_at = now() WHERE token_hash = $1 AND purpose = 'reset' AND used_at IS NULL AND expires_at > now() RETURNING user_id`, [sha256(token)]);
      if (!r) return null;
      // An email nobody had confirmed may have been put on the account by someone else: the person who
      // reads that inbox takes the account over, so the mobile it was opened with is no way in any more (D-035).
      const u = await q.get(`UPDATE ${T.users} SET password_hash = $1,
        mobile = CASE WHEN email_verified THEN mobile END, mobile_verified = email_verified AND mobile_verified, email_verified = TRUE WHERE id = $2 RETURNING *`, [hash, r.user_id]);
      // A new password ends every session, everywhere.
      await q.run(`DELETE FROM ${T.sessions} WHERE user_id = $1`, [r.user_id]);
      await q.run(SPEND_RESETS, [r.user_id]);
      return u;
    });
    if (!row) throw new AuthError(400, 'token', 'This link has expired or was already used. Ask for a new one.');
    await clearPasswordTries(row);
    await audit(row.id, null, 'password-reset', null, req);
    res.json({ ok: true });
  }));

  // Signed in: change name, add or change a password.
  router.post('/account', requireUser, wrap(async (req, res) => {
    const body = req.body || {};
    if (isBuiltinAccount(req.user) && (body.newPassword !== undefined || body.email !== undefined)) {
      throw new AuthError(403, 'builtin', 'A built-in administrator\'s password is set on the server (BUILTIN_ADMIN_PASSWORD_HASH), not here.');
    }
    if (isSchoolEmail(req.user.email)) throw new AuthError(403, 'school', 'Your school made this sign-in. Change your password in Education.');
    // A session from elsewhere (the hub admin opened with a bkesari ID) has no row in this users table.
    if (req.session.external) throw new AuthError(403, 'external', 'Change this in your bkesari account.');
    const sets = [];
    const vals = [];
    if (body.name !== undefined) { vals.push(String(body.name || '').trim().slice(0, 120) || null); sets.push(`name = $${vals.length}`); }
    if (usernames && body.username !== undefined) {
      if (isBuiltinAccount(req.user)) throw new AuthError(403, 'builtin', 'A built-in administrator\'s user ID cannot be changed.');
      const username = readUsername(body.username);
      const holder = await findByUsername(username);
      if (holder && Number(holder.id) !== Number(req.user.id)) throw new AuthError(409, 'username_taken', 'That user ID is not available. Choose another.');
      vals.push(username); sets.push(`username = $${vals.length}`);
    }
    if (body.newPassword !== undefined) {
      const problem = passwordProblem(body.newPassword);
      if (problem) throw new AuthError(400, 'password', problem);
      // Guesses at the current password are counted before it is checked, like sign-ins.
      if (req.user.password_hash) await limit(`password:user:${req.user.id}`, 10, 15 * 60);
      if (req.user.password_hash && !(await bcrypt.compare(String(body.currentPassword || ''), req.user.password_hash))) {
        throw new AuthError(400, 'current', 'Your current password is not right.');
      }
      vals.push(await bcrypt.hash(String(body.newPassword), BCRYPT_COST));
      sets.push(`password_hash = $${vals.length}`);
    }
    if (body.email !== undefined && !req.user.email) {
      const email = normalizeEmail(body.email);
      if (!email) throw new AuthError(400, 'email', 'Enter a valid email address.');
      refuseReserved(email);
      if (await findByEmail(email)) throw new AuthError(409, 'exists', 'Another account uses that email.');
      vals.push(email); sets.push(`email = $${vals.length}`);
    }
    if (!sets.length) return res.json({ user: publicUser(req.user) });
    vals.push(req.user.id);
    const u = await db.get(`UPDATE ${T.users} SET ${sets.join(', ')} WHERE id = $${vals.length} RETURNING *`, vals).catch((err) => {
      if (err.code === '23505') throw new AuthError(409, 'taken', 'That user ID or email is already in use. Choose another.');
      throw err;
    });
    // A new password ends the sessions elsewhere (this one stays) and the reset links already sent.
    if (body.newPassword !== undefined) {
      await db.run(`DELETE FROM ${T.sessions} WHERE user_id = $1 AND id IS DISTINCT FROM $2`, [u.id, req.session.sessionId]);
      await db.run(SPEND_RESETS, [u.id]);
    }
    await audit(u.id, u.email || u.mobile, 'account-updated', Object.keys(body).join(','), req);
    res.json({ user: publicUser(u) });
  }));

  // Errors from this router are JSON, with a machine-readable code.
  router.use((err, req, res, next) => {
    if (err instanceof AuthError) {
      if (err.extra && err.extra.retryAfter) res.set('Retry-After', String(err.extra.retryAfter));
      return res.status(err.status).json({ error: err.message, code: err.code, ...(err.extra || {}) });
    }
    if (err && err.type === 'entity.parse.failed') return res.status(400).json({ error: 'The request body is not valid JSON', code: 'json' });
    return next(err);
  });

  /** Mount the JSON API at <base>/api/auth. */
  function mount(app, at = `${base}/api/auth`) { app.use(at, router); }

  return {
    /** Reads the session again on this request (after the account behind it changed). */
    forget: (req) => { delete req[`__auth_${key}`]; },
    mount, router, requireUser, csrfGuard, checkCsrf, currentSession, publicUser, audit, limit, tables: T, readCookie,
    startSession, clientIp, plainLocal, origin, pendingRegistration,
    setCookie: (req, res, v, opt) => setCookie(req, res, v, opt),
    cookie, cookiePath, AuthError,
    /** For the migration and admin tools: create a user directly. */
    async createUser({ email, mobile, name: nm, password, role = 'member', migratedFrom = null }) {
      const hash = password ? await bcrypt.hash(String(password), BCRYPT_COST) : null;
      return db.get(`INSERT INTO ${T.users} (email, mobile, name, password_hash, role, migrated_from, email_verified)
        VALUES ($1,$2,$3,$4,$5,$6,$7) RETURNING *`, [normalizeEmail(email), normalizeMobile(mobile), nm || null, hash, role, migratedFrom, Boolean(email && migratedFrom)]);
    },
  };
}

/** The tables for one project, as SQL. `prefix` like 'tl_'. Safe to run more than once. */
function authSchema(prefix) {
  if (!/^[a-z_]+$/.test(prefix)) throw new Error('bad prefix');
  const p = prefix;
  return `
CREATE TABLE IF NOT EXISTS ${p}users (
  id              BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  email           VARCHAR(254) NULL,
  mobile          VARCHAR(10)  NULL,
  name            VARCHAR(120) NULL,
  password_hash   VARCHAR(100) NULL,
  role            VARCHAR(20)  NOT NULL DEFAULT 'member',
  status          VARCHAR(12)  NOT NULL DEFAULT 'active' CHECK (status IN ('active','pending','suspended')),
  email_verified  BOOLEAN      NOT NULL DEFAULT FALSE,
  mobile_verified BOOLEAN      NOT NULL DEFAULT FALSE,
  failed_attempts INTEGER      NOT NULL DEFAULT 0,
  locked_until    TIMESTAMPTZ  NULL,
  settings        JSONB        NOT NULL DEFAULT '{}'::jsonb,
  migrated_from   VARCHAR(80)  NULL,
  created_at      TIMESTAMPTZ  NOT NULL DEFAULT now(),
  last_login_at   TIMESTAMPTZ  NULL,
  CHECK (email IS NOT NULL OR mobile IS NOT NULL)
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_${p}users_email ON ${p}users (lower(email)) WHERE email IS NOT NULL;
CREATE UNIQUE INDEX IF NOT EXISTS uq_${p}users_mobile ON ${p}users (mobile) WHERE mobile IS NOT NULL;

CREATE TABLE IF NOT EXISTS ${p}sessions (
  id           BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  user_id      BIGINT       NOT NULL REFERENCES ${p}users(id) ON DELETE CASCADE,
  token_hash   CHAR(64)     NOT NULL UNIQUE,
  csrf         VARCHAR(64)  NOT NULL,
  created_at   TIMESTAMPTZ  NOT NULL DEFAULT now(),
  last_seen_at TIMESTAMPTZ  NOT NULL DEFAULT now(),
  expires_at   TIMESTAMPTZ  NOT NULL,
  ip           VARCHAR(45)  NULL,
  user_agent   VARCHAR(300) NULL
);
CREATE INDEX IF NOT EXISTS idx_${p}sessions_user ON ${p}sessions (user_id);

CREATE TABLE IF NOT EXISTS ${p}password_resets (
  id         BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  user_id    BIGINT      NOT NULL REFERENCES ${p}users(id) ON DELETE CASCADE,
  purpose    VARCHAR(10) NOT NULL DEFAULT 'reset' CHECK (purpose IN ('reset','verify')),
  token_hash CHAR(64)    NOT NULL UNIQUE,
  expires_at TIMESTAMPTZ NOT NULL,
  used_at    TIMESTAMPTZ NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS ${p}otp_codes (
  id         BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  target     VARCHAR(254) NOT NULL,
  purpose    VARCHAR(10)  NOT NULL,
  code_hash  CHAR(64)     NOT NULL,
  attempts   INTEGER      NOT NULL DEFAULT 0,
  expires_at TIMESTAMPTZ  NOT NULL,
  used_at    TIMESTAMPTZ  NULL,
  created_at TIMESTAMPTZ  NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS idx_${p}otp_target ON ${p}otp_codes (target, id);

CREATE TABLE IF NOT EXISTS ${p}rate_limits (
  bucket       VARCHAR(200) PRIMARY KEY,
  hits         INTEGER      NOT NULL,
  window_start TIMESTAMPTZ  NOT NULL
);

CREATE TABLE IF NOT EXISTS ${p}audit_log (
  id         BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  user_id    BIGINT       NULL,
  actor      VARCHAR(254) NULL,
  action     VARCHAR(40)  NOT NULL,
  detail     VARCHAR(500) NULL,
  ip         VARCHAR(45)  NULL,
  created_at TIMESTAMPTZ  NOT NULL DEFAULT now()
);
`;
}

module.exports = { createProjectAuth, authSchema, normalizeMobile, normalizeEmail, normalizeUsername, passwordProblem, AuthError, LOCK_AFTER, LOCK_MINUTES, SESSION_DAYS };
