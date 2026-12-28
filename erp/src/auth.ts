import { createHash, randomBytes, randomInt, scrypt, timingSafeEqual } from 'node:crypto';
import { promisify } from 'node:util';
import { asPerson, Forbidden, UserError, type Pools, type Role } from './db.ts';
import { f, get, postTo, setCookie, type Ctx } from './http.ts';
import { field, html, post, ROLE, when } from './ui.ts';
import { mobile } from './rules.ts';

const kdf = promisify(scrypt) as (p: string, s: Buffer, n: number, o: object) => Promise<Buffer>, COST = { N: 32768, r: 8, p: 1, maxmem: 64 * 1024 * 1024 };
const sha = (s: string) => createHash('sha256').update(s).digest('hex');
export async function hashPassword(pw: string) { const s = randomBytes(16); return `${s.toString('hex')}:${(await kdf(pw, s, 32, COST)).toString('hex')}`; }
async function verify(pw: string, h: string | null) { const [s, k] = (h ?? `${'0'.repeat(32)}:${'0'.repeat(64)}`).split(':'); const ok = timingSafeEqual(await kdf(pw, Buffer.from(s, 'hex'), 32, COST), Buffer.from(k, 'hex')); return ok && !!h; }
export const newPassword = () => { const a = 'abcdefghjkmnpqrstuvwxyz23456789'; return Array.from({ length: 12 }, (_, i) => (i && i % 4 === 0 ? '-' : '') + a[randomInt(a.length)]).join(''); };
export const isMobile = (l: string) => /^[6-9]\d{9}$/.test(l);

/** Practice copy only: codes are shown on screen because no SMS sender is registered yet. */
export const devCodes = new Map<string, string>();
async function sendCode(c: Ctx, login: string, code: string) { if (!c.dev) throw new Error('SMS sender is not set up'); devCodes.set(login, code); }

export type Session = { account_id: string; login: string; must_change: boolean; is_platform: boolean; membership_id: string | null };
export async function loadSession(c: Ctx): Promise<Session | null> {
  const t = c.cookies.erp; if (!t) return null;
  const s = (await c.p.auth.query(`select s.account_id,s.csrf,s.membership_id,a.login,a.must_change,a.is_platform,m.institution_id,m.person_id,m.role,i.name inst,i.kind,p.full_name,
      (select count(*) from membership x where x.account_id=a.id and (x.expires_at is null or x.expires_at>now())) n
    from session s join account a on a.id=s.account_id left join membership m on m.id=s.membership_id and (m.expires_at is null or m.expires_at>now())
    left join institution i on i.id=m.institution_id left join person p on p.institution_id=m.institution_id and p.id=m.person_id
    where s.token_hash=$1 and s.expires_at>now() and s.seen_at>now()-interval '60 minutes'`, [sha(t)])).rows[0];
  if (!s) return null;
  await c.p.auth.query(`update session set seen_at=now() where token_hash=$1 and seen_at<now()-interval '1 minute'`, [sha(t)]);
  c.csrf = s.csrf; c.many = s.n > 1 || (s.is_platform && s.n > 0);
  if (s.role) { c.who = { inst: s.institution_id, person: s.person_id, role: s.role }; c.instName = s.inst; c.kind = s.kind; c.name = s.full_name ?? 'Support team'; }
  return s;
}
async function startSession(c: Ctx, account: string, membership: string | null) {
  const t = randomBytes(32).toString('base64url');
  if (c.cookies.erp) await c.p.auth.query('delete from session where token_hash=$1', [sha(c.cookies.erp)]);
  await c.p.auth.query(`delete from session where expires_at<now()`);
  await c.p.auth.query(`insert into session(token_hash,account_id,membership_id,csrf,expires_at) values($1,$2,$3,$4,now()+interval '10 hours')`, [sha(t), account, membership, randomBytes(24).toString('base64url')]);
  setCookie(c, 'erp', t, 36000);
}
const places = (p: Pools, account: string) => p.auth.query(`select m.id,m.role,m.expires_at,i.name inst,p.full_name from membership m join institution i on i.id=m.institution_id left join person p on p.institution_id=m.institution_id and p.id=m.person_id
  where m.account_id=$1 and (m.expires_at is null or m.expires_at>now()) order by i.name,m.role`, [account]).then(r => r.rows);
async function enter(c: Ctx, account: { id: string; is_platform: boolean }) {
  const m = await places(c.p, account.id);
  if (!m.length && !account.is_platform) throw new UserError('This sign-in has no active place. Ask the office.');
  await c.p.auth.query(`delete from attempt where key='in:'||(select login from account where id=$1)`, [account.id]);
  await startSession(c, account.id, m.length === 1 && !account.is_platform ? m[0].id : null);
  return { to: account.is_platform && !m.length ? '/institutions' : m.length === 1 && !account.is_platform ? '/' : '/choose' };
}
export async function limit(c: Ctx, key: string, max: number) {
  await c.p.auth.query(`delete from attempt where at<now()-interval '15 minutes'`);
  await c.p.auth.query('insert into attempt(key) values($1)', [key]);
  if ((await c.p.auth.query('select count(*) n from attempt where key=$1', [key])).rows[0].n > max) throw new UserError('Too many tries. Wait 15 minutes and try again.');
}

get('/login', 'open', async c => c.account ? { to: '/' } : ({ title: 'Sign in', body: html`<div class="two"><form method="post" action="/login" class="stack">
  ${field('Mobile number or user name', 'login', { attrs: 'autocomplete="username" autocapitalize="none"' })}
  ${field('Password', 'password', { type: 'password', required: false, hint: 'Staff and school students only. Parents and college students leave this empty.', attrs: 'autocomplete="current-password"' })}
  <p><button>Continue</button></p></form>
  ${c.dev ? html`<section class="note" id="samples"><h2>Practice sign-ins</h2><p>Choose a person to fill the form.</p>${(await import('./samples.ts')).SAMPLES.map(s => html`<button type="button" class="alt fill" data-login="${s.login}" data-password="${s.password}">${s.label}</button>`)}</section>` : ''}</div>` }));
postTo('/login', 'open', async c => {
  let login = f(c, 'login', { need: 'Mobile number or user name' }).toLowerCase(); const pw = f(c, 'password');
  try { login = mobile(login); } catch { /* a user name */ }
  await limit(c, 'ip:' + c.ip, c.dev ? 5000 : 60); await limit(c, 'in:' + login, 10);
  const a = (await c.p.auth.query('select * from account where login=$1', [login])).rows[0];
  const ok = await verify(pw, a?.password_hash ?? null);
  if (!ok && (pw || !isMobile(login))) throw new UserError('The user name or password is not right.');
  if (!isMobile(login)) return enter(c, a);
  // The same page comes next whether or not the number is known, so nobody can test numbers here.
  const real = a && (!a.password_hash || ok), code = String(randomInt(1_000_000)).padStart(6, '0');
  await c.p.auth.query('delete from otp where expires_at<now() or account_id=$1', [a?.id ?? null]);
  const id = (await c.p.auth.query(`insert into otp(account_id,code_hash,expires_at) values($1,$2,now()+interval '5 minutes') returning id`, [real ? a.id : null, sha(code)])).rows[0].id;
  if (real) await sendCode(c, login, code);
  setCookie(c, 'erp_code', id, 300); if (c.dev) setCookie(c, 'erp_dev', login, 300);
  return { to: '/code' };
});
get('/code', 'open', async c => !c.cookies.erp_code ? { to: '/login' } : ({ title: 'Enter the code', body: html`<p>If this mobile number is registered, a 6-digit code has been sent to it. Staff must also have entered the right password.</p>
  ${c.dev && devCodes.has(c.cookies.erp_dev ?? '') ? html`<p class="note">Practice copy: the code is <b id="devcode">${devCodes.get(c.cookies.erp_dev)}</b>. On the real system it arrives by SMS.</p>` : ''}
  <form method="post" action="/code" class="stack">${field('Code', 'code', { attrs: 'inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}"' })}<p><button>Sign in</button></p></form><p><a href="/login">Use another number</a></p>` }));
postTo('/code', 'open', async c => {
  const id = c.cookies.erp_code ?? '', bad = new UserError('The code is not right or has expired.');
  if (!/^[0-9a-f-]{36}$/.test(id)) throw bad;
  await limit(c, 'ip:' + c.ip, c.dev ? 5000 : 60);
  const o = (await c.p.auth.query(`update otp set tries=tries+1 where id=$1 and expires_at>now() and tries<5 returning *`, [id])).rows[0];
  if (!o || o.code_hash !== sha(f(c, 'code')) || !o.account_id) throw bad;
  if (!(await c.p.auth.query('delete from otp where id=$1', [id])).rowCount) throw bad;
  setCookie(c, 'erp_code', '', 0); setCookie(c, 'erp_dev', '', 0);
  const a = (await c.p.auth.query('select * from account where id=$1', [o.account_id])).rows[0];
  await c.p.auth.query('delete from attempt where key=$1', ['in:' + a.login]);
  return enter(c, a);
});
postTo('/logout', 'account', async c => { await c.p.auth.query('delete from session where token_hash=$1', [sha(c.cookies.erp)]); setCookie(c, 'erp', '', 0); return { to: '/login', flash: 'You are signed out.' }; });

get('/choose', 'account', async c => { const m = await places(c.p, c.account!.account_id);
  return { title: 'Choose where to work', body: html`${m.map(x => html`<div class="item"><div><h2>${x.inst}</h2><p>${x.full_name ?? 'Support team'} · ${ROLE[x.role]}${x.expires_at ? ` until ${when(x.expires_at)}` : ''}</p></div>${post(c, '/choose', html`<input type="hidden" name="id" value="${x.id}">`, 'Open', { label: `Open ${x.inst} as ${ROLE[x.role]}` })}</div>`)}${c.account!.is_platform ? html`<p><a href="/institutions">Institutions</a></p>` : ''}` }; });
postTo('/choose', 'account', async c => { const m = (await places(c.p, c.account!.account_id)).find(x => x.id === f(c, 'id')); if (!m) throw new Forbidden(); await startSession(c, c.account!.account_id, m.id); return { to: '/' }; });

get('/password', 'account', async c => ({ title: 'Choose a new password', body: html`<p>Use at least 10 characters. Three or four unrelated words work well.</p>${post(c, '/password', html`${field('New password', 'password', { type: 'password', attrs: 'minlength="10" autocomplete="new-password"' })}${field('Type it again', 'again', { type: 'password', attrs: 'autocomplete="new-password"' })}`, 'Save password', { cls: 'stack' })}` }));
postTo('/password', 'account', async c => {
  const pw = f(c, 'password', { need: 'New password' });
  if (pw.length < 10) throw new UserError('The password needs at least 10 characters.'); if (pw !== f(c, 'again')) throw new UserError('The two passwords are not the same.');
  if (!(await c.p.auth.query('select password_hash from account where id=$1', [c.account!.account_id])).rows[0].password_hash) throw new UserError('This sign-in uses a code, not a password.');
  await c.p.auth.query('update account set password_hash=$2,must_change=false where id=$1', [c.account!.account_id, await hashPassword(pw)]);
  await c.p.auth.query('delete from session where account_id=$1 and token_hash<>$2', [c.account!.account_id, sha(c.cookies.erp)]);
  return { to: '/', flash: 'Your new password is saved.' };
});

// ---------- used by the office screens. The caller has already checked that the person belongs to this institution. ----------
/** Gives a person a sign-in for one role. Returns a one-time password when one was made. */
export async function giveLogin(p: Pools, inst: string, person: string, role: Role, login: string, withPassword: boolean): Promise<string | null> {
  const a = p.auth, made = withPassword ? newPassword() : null, h = made ? await hashPassword(made) : null;
  await a.query('insert into account(login,password_hash,must_change) values($1,$2,$3) on conflict(login) do nothing', [login, h, !!h]);
  const acc = (await a.query('select id,password_hash from account where login=$1', [login])).rows[0];
  let fresh = acc.password_hash === h;
  if (h && !acc.password_hash) { await a.query('update account set password_hash=$2,must_change=true where id=$1 and password_hash is null', [acc.id, h]); fresh = true; }
  await a.query('insert into membership(account_id,institution_id,person_id,role) values($1,$2,$3,$4) on conflict(account_id,institution_id,role,person_id) do update set expires_at=null', [acc.id, inst, person, role]);
  return fresh ? made : null;
}
export const loginsOf = (p: Pools, inst: string, person: string) => p.auth.query(`select a.id,a.login,a.password_hash is not null pw,array_agg(m.role) roles from membership m join account a on a.id=m.account_id where m.institution_id=$1 and m.person_id=$2 and (m.expires_at is null or m.expires_at>now()) group by a.id`, [inst, person]).then(r => r.rows);
async function onlyHere(p: Pools, inst: string, account: string) {
  if ((await p.auth.query('select 1 from membership where account_id=$1 and institution_id<>$2 and (expires_at is null or expires_at>now())', [account, inst])).rowCount) throw new UserError('This person also uses this sign-in at another institution, so one office alone cannot change it. Ask the support team.');
}
export async function resetPassword(p: Pools, inst: string, person: string) {
  const a = (await loginsOf(p, inst, person)).find(x => x.pw); if (!a) throw new UserError('This person signs in with a code and has no password.');
  await onlyHere(p, inst, a.id); const pw = newPassword();
  await p.auth.query('update account set password_hash=$2,must_change=true where id=$1', [a.id, await hashPassword(pw)]); await p.auth.query('delete from session where account_id=$1', [a.id]);
  return pw;
}
export async function changeNumber(p: Pools, inst: string, person: string, to: string) {
  const a = (await loginsOf(p, inst, person)).find(x => isMobile(x.login)); if (!a) throw new UserError('This person does not sign in with a mobile number.');
  await onlyHere(p, inst, a.id);
  if ((await p.auth.query('select 1 from account where login=$1', [to])).rowCount) throw new UserError('This mobile number cannot be used. Check it with the person, or ask the support team.');
  await p.auth.query('update account set login=$2 where id=$1', [a.id, to]); await p.auth.query('delete from session where account_id=$1', [a.id]);
}
export async function stopLogins(p: Pools, inst: string, person: string) { await p.auth.query('update membership set expires_at=now() where institution_id=$1 and person_id=$2 and (expires_at is null or expires_at>now())', [inst, person]); }
/** Changes to sign-ins happen outside the row rules, so they are written to the activity log here. */
export const note = (c: Ctx, object: string, id: string | null, text: string) => asPerson(c.p, c.who!, q => q('select log_view($1,$2,$3)', [object, id, text]));
