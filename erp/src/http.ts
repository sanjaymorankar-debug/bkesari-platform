import http from 'node:http';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { asPerson, plain, NotFound, Forbidden, UserError, type Pools, type Q, type Role, type Who } from './db.ts';
import { html, Html, layout } from './ui.ts';
import { loadSession, type Session } from './auth.ts';
import { hasAadhaar } from './rules.ts';
import { receive } from './pay.ts';

export type Ctx = {
  p: Pools; dev: boolean; path: string; url: URL; params: string[]; form: FormData; ip: string; cookies: Record<string, string>; setCookies: string[];
  account: Session | null; who: Who | null; csrf: string; name: string; instName: string; kind: 'school' | 'college'; adult: boolean; many: boolean; flash: string; q: Q;
};
export type Reply = { title: string; body: Html; status?: number } | { to: string; flash?: string } | { mime: string; name: string; bytes: Buffer; inline?: boolean };
/** open: anyone · account: signed in, no place chosen yet · platform: our own staff · otherwise a list of roles */
export type Access = 'open' | 'account' | 'platform' | Role[];
type Route = { method: 'GET' | 'POST'; path: string; re: RegExp; access: Access; run: (c: Ctx) => Promise<Reply> };
export const routes: Route[] = [];
const add = (method: 'GET' | 'POST') => (path: string, access: Access, run: Route['run']) => { routes.push({ method, path, re: new RegExp('^' + path.replace(/:id/g, '([0-9a-f-]{36})') + '$'), access, run }); };
export const get = add('GET'), postTo = add('POST');
export const FIN: Role[] = ['office', 'accounts'];
/** Staff who serve every student but do not open student records. */
export const HELPERS: Role[] = ['nurse', 'counsellor', 'librarian', 'transport', 'warden'];
export const ALL: Role[] = ['office', 'teacher', 'student', 'parent'];

/** Reads one text field from the form: trimmed, with a length limit. */
export function f(c: Ctx, name: string, o: { need?: string; max?: number } = {}) {
  const v = c.form.get(name), s = (typeof v === 'string' ? v : '').replace(/\r\n/g, '\n').trim();
  if (o.need && !s) throw new UserError(`${o.need} is needed.`);
  if (s.length > (o.max ?? 200)) throw new UserError(`${o.need ?? 'One answer'} is too long.`);
  return s;
}
export const one = async (c: Ctx, sql: string, v: unknown[] = []) => { const r = (await c.q(sql, v))[0]; if (!r) throw new NotFound(); return r; };

const asset = (n: string) => readFileSync(join(import.meta.dirname, 'public', n));
const SEC = { 'Content-Security-Policy': "default-src 'none'; style-src 'self'; script-src 'self'; img-src 'self' data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'", 'X-Content-Type-Options': 'nosniff', 'X-Frame-Options': 'DENY', 'Referrer-Policy': 'same-origin', 'Cache-Control': 'no-store', 'Permissions-Policy': 'camera=(), microphone=(), geolocation=()' };
const cookie = (s?: string) => Object.fromEntries((s ?? '').split(/; */).filter(Boolean).map(x => { const i = x.indexOf('='); try { return [x.slice(0, i), decodeURIComponent(x.slice(i + 1))]; } catch { return [x.slice(0, i), '']; } }));
export const setCookie = (c: Ctx, k: string, v: string, age: number) => c.setCookies.push(`${k}=${encodeURIComponent(v)}; Path=/; HttpOnly; SameSite=Lax; Max-Age=${age}${c.dev ? '' : '; Secure'}`);

async function body(req: http.IncomingMessage): Promise<FormData> {
  const parts: Buffer[] = []; let n = 0;
  for await (const b of req) { n += b.length; if (n > 3_000_000) throw new UserError('This file is too large. The limit is 2 MB.'); parts.push(b); }
  if (!n) return new FormData();
  try { return await new Request('http://x/', { method: 'POST', headers: { 'content-type': req.headers['content-type'] ?? '' }, body: Buffer.concat(parts) }).formData(); }
  catch { throw new UserError('The form could not be read. Go back and try again.'); }
}

export function createApp(p: Pools, o: { dev: boolean }) {
  const css = asset('app.css'), js = asset('app.js');
  return http.createServer(async (req, res) => {
    const url = new URL(req.url ?? '/', 'http://x');
    const send = (status: number, h: Record<string, string | string[]>, b: Buffer | string) => { res.writeHead(status, { ...SEC, ...h }); res.end(b); };
    if (url.pathname === '/app.css') return send(200, { 'Content-Type': 'text/css', 'Cache-Control': 'max-age=300' }, css);
    if (url.pathname === '/app.js') return send(200, { 'Content-Type': 'text/javascript', 'Cache-Control': 'max-age=300' }, js);
    const hook = req.method === 'POST' && /^\/hook\/payments\/([0-9a-f-]{36})$/.exec(url.pathname);
    if (hook) { try { const b: Buffer[] = []; let n = 0; for await (const x of req) { n += x.length; if (n > 65536) return send(413, {}, ''); b.push(x); }
      const r = await receive(p, o.dev, hook[1], Buffer.concat(b).toString('utf8'), String(req.headers['x-signature'] ?? '')); return send(r.status, { 'Content-Type': 'text/plain' }, r.result);
    } catch (e: any) { console.error('Payment message failed', e?.code ?? '', e?.message); return send(500, {}, ''); } }
    const c: Ctx = { p, dev: o.dev, path: url.pathname, url, params: [], form: new FormData(), ip: req.socket.remoteAddress ?? '', cookies: cookie(req.headers.cookie), setCookies: [], account: null, who: null, csrf: '', name: '', instName: '', kind: 'school', adult: false, many: false, flash: '', q: async () => { throw new Error('no institution'); } };
    try {
      c.account = await loadSession(c);
      if (c.cookies.flash) { c.flash = c.cookies.flash.slice(0, 300); setCookie(c, 'flash', '', 0); }
      let hit: Route | undefined;
      for (const r of routes) { const m = r.method === req.method && r.re.exec(url.pathname); if (m) { hit = r; c.params = m.slice(1); break; } }
      if (!hit) throw new NotFound();
      const reply = await run(c, hit, req);
      if ('bytes' in reply) return send(200, { 'Content-Type': reply.mime, 'Content-Disposition': `${reply.inline ? 'inline' : 'attachment'}; filename="${reply.name.replace(/[^\w. -]/g, '_')}"` }, reply.bytes);
      if ('to' in reply) { if (reply.flash) setCookie(c, 'flash', reply.flash, 60); return send(303, { Location: reply.to, 'Set-Cookie': c.setCookies }, ''); }
      send(reply.status ?? 200, { 'Content-Type': 'text/html; charset=utf-8', 'Set-Cookie': c.setCookies }, layout(c, reply.title, reply.body).s);
    } catch (e: any) {
      const u = plain(e);
      if (!u) console.error('Internal error', req.method, url.pathname, e?.code ?? '', e?.stack ?? e);   // no form values in the log
      const st = u?.status ?? 500, title = st === 404 ? 'Page not found' : st === 403 ? 'No access' : u ? 'Not saved' : 'Something went wrong';
      send(st, { 'Content-Type': 'text/html; charset=utf-8', 'Set-Cookie': c.setCookies }, layout(c, title, html`<p class="err" role="alert">${u ? u.message : 'The problem is on our side. Nothing was saved. Please try again.'}</p><p><a href="/" ${st === 400 ? new Html('data-back') : ''}>${st === 400 ? 'Go back and correct it' : 'Go to Home'}</a></p>`).s);
    }
  });
}

async function run(c: Ctx, r: Route, req: http.IncomingMessage): Promise<Reply> {
  if (r.method === 'POST') {
    const o = req.headers.origin;
    if (o && o !== 'null' && new URL(o).host !== req.headers.host) throw new Forbidden('This form came from another website.');
    if (o === 'null' || req.headers['sec-fetch-site'] === 'cross-site') throw new Forbidden('This form came from another website.');
    c.form = await body(req);
    if (r.access !== 'open' && (!c.csrf || c.form.get('csrf') !== c.csrf)) throw c.account ? new Forbidden('This page is out of date. Go back, reload it and try again.') : new Forbidden('You are signed out. Sign in again.');
    for (const [k, v] of c.form) if (typeof v === 'string' && !['csrf', 'login', 'password', 'code', 'again', 'apaar'].includes(k) && hasAadhaar(v, /mobile|phone/.test(k)))
      throw new UserError('This looks like an Aadhaar number. This system does not store Aadhaar numbers. Remove it and try again.');
  }
  if (r.access === 'open') return r.run(c);
  if (!c.account) return { to: '/login' };
  if (c.account.must_change && r.path !== '/password' && r.path !== '/logout') return { to: '/password' };
  if (r.access === 'account') return r.run(c);
  if (r.access === 'platform') { if (!c.account.is_platform) throw new Forbidden(); return r.run(c); }
  if (!c.who) return { to: c.account.is_platform && !c.many ? '/institutions' : '/choose' };
  if (!r.access.includes(c.who.role)) throw new Forbidden();
  return asPerson(c.p, c.who, async q => { c.q = q; if (c.who!.role === 'student') c.adult = (await q('select is_adult($1) a', [c.who!.person]))[0].a; return r.run(c); });
}
