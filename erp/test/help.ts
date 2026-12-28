import type { AddressInfo } from 'node:net';
import { admin, PORT, prepare, secrets, startCluster } from '../scripts/cluster.ts';
import { pools } from '../src/db.ts';
import { createApp } from '../src/app.ts';
import { seed } from '../src/seed.ts';
import { devCodes } from '../src/auth.ts';
import { PASSWORD } from '../src/samples.ts';

export async function setup(database: string) {
  startCluster(); await prepare(database, true); const s = secrets();
  const p = pools({ host: '127.0.0.1', port: PORT, database, appPw: s.app, authPw: s.auth, healthPw: s.health }); await seed(p);
  const db = admin(database); await db.connect(); const sql = async (q: string, v: unknown[] = []) => (await db.query(q, v)).rows;
  const serve = (dev: boolean) => new Promise<{ url: string; close: () => void }>(ok => { const h = createApp(p, { dev }).listen(0, '127.0.0.1', () => ok({ url: `http://127.0.0.1:${(h.address() as AddressInfo).port}`, close: () => { h.closeAllConnections(); h.close(); } })); });
  const srv = await serve(true);
  const inst = Object.fromEntries((await sql('select code,id from institution')).map(r => [r.code, r.id])) as Record<string, string>;
  const id = async (name: string, code = 'sunrise') => (await sql('select id from person where full_name=$1 and institution_id=$2', [name, inst[code]]))[0].id as string;
  return { p, sql, serve, url: srv.url, inst, id, end: async () => { srv.close(); await db.end(); await p.end(); } };
}
export class Browser {
  jar: Record<string, string> = {}; csrf = ''; url: string;
  constructor(url: string) { this.url = url; }
  async go(path: string, body?: Record<string, string> | FormData, headers: Record<string, string> = {}) {
    const r = await fetch(this.url + path, { method: body ? 'POST' : 'GET', redirect: 'manual', headers: { cookie: Object.entries(this.jar).map(([k, v]) => `${k}=${v}`).join('; '), ...headers }, body: body instanceof FormData ? body : body ? new URLSearchParams(body) : undefined });
    for (const c of r.headers.getSetCookie()) { const [k, v] = c.split(';')[0].split(/=(.*)/s); this.jar[k] = v; }
    const text = await r.text(), m = /name="csrf" value="([^"]+)"/.exec(text); if (m) this.csrf = m[1];
    return { status: r.status, text, to: r.headers.get('location') ?? '', headers: r.headers };
  }
  post(path: string, body: Record<string, string> = {}) { return this.go(path, { csrf: this.csrf, ...body }); }
  /** Sends a form and follows the redirect, so the message on the next page can be read. */
  async send(path: string, body: Record<string, string> = {}) { const r = await this.post(path, body); return r.status === 303 ? { ...await this.go(r.to), to: r.to } : r; }
}
export async function signIn(url: string, login: string, role?: string, place?: string, password = PASSWORD) {
  const b = new Browser(url), code = /^\d{10}$/.test(login), parent = /^90000001|^90000002/.test(login);
  let r = await b.go('/login', { login, password: parent ? '' : password });
  if (code) { if (r.to !== '/code') throw new Error('no code page: ' + r.text); r = await b.go('/code', { code: devCodes.get(login)! }); }
  if (r.status !== 303) throw new Error(`sign-in failed for ${login}: ${r.text.slice(-300)}`);
  if (r.to === '/choose') { const t = (await b.go('/choose')).text; if (place) { const part = t.split('<div class="item">').find(x => x.includes(place) && x.includes(role ?? '')); await b.post('/choose', { id: /name="id" value="([^"]+)"/.exec(part!)![1] }); } }
  const h = await b.go(r.to === '/institutions' ? r.to : '/'); if (h.status === 303) await b.go(h.to);   // some roles start on another page
  if (!b.csrf && !(r.to === '/choose' && !place)) throw new Error('no form key after sign-in for ' + login); return b;
}
