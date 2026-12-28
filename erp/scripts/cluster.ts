// A private PostgreSQL for development, kept in .data. It does not touch any other database on this computer.
import { execFileSync } from 'node:child_process';
import { existsSync, mkdirSync, readdirSync, readFileSync, writeFileSync } from 'node:fs';
import { randomBytes } from 'node:crypto';
import { join, resolve } from 'node:path';
import pg from 'pg';

const root = resolve(import.meta.dirname, '..'), data = join(root, '.data'), pgdata = join(data, 'pg');
export const PORT = Number(process.env.ERP_DB_PORT ?? 54329);
const bin = (n: string) => { const d = process.env.PG_BIN ?? '/Applications/Postgres.app/Contents/Versions/latest/bin'; return existsSync(join(d, n)) ? join(d, n) : n; };

export type Secrets = { admin: string; app: string; auth: string; health: string };
export function secrets(): Secrets {
  const at = join(data, 'secrets.json'), s = JSON.parse(readFileSync(at, 'utf8'));
  if (!s.health) { s.health = randomBytes(24).toString('hex'); writeFileSync(at, JSON.stringify(s), { mode: 0o600 }); }   // added with release 4
  return s;
}

export function startCluster() {
  mkdirSync(data, { recursive: true, mode: 0o700 });
  if (!existsSync(join(data, 'secrets.json'))) { const r = () => randomBytes(24).toString('hex'); writeFileSync(join(data, 'secrets.json'), JSON.stringify({ admin: r(), app: r(), auth: r(), health: r() }), { mode: 0o600 }); }
  if (!existsSync(join(pgdata, 'PG_VERSION'))) {
    const pw = join(data, 'pw'); writeFileSync(pw, secrets().admin, { mode: 0o600 });
    execFileSync(bin('initdb'), ['-D', pgdata, '-U', 'erp_admin', '--auth=scram-sha-256', `--pwfile=${pw}`, '-E', 'UTF8', '--locale=C'], { stdio: 'pipe' });
    writeFileSync(pw, '');
  }
  try { execFileSync(bin('pg_ctl'), ['-D', pgdata, 'status'], { stdio: 'pipe' }); return; } catch { /* not running */ }
  execFileSync(bin('pg_ctl'), ['-D', pgdata, '-w', '-l', join(data, 'pg.log'), '-o', `-p ${PORT} -c listen_addresses=127.0.0.1 -c unix_socket_directories=''`, 'start'], { stdio: ['ignore', 'ignore', 'pipe'] });
}
export function stopCluster() { try { execFileSync(bin('pg_ctl'), ['-D', pgdata, '-m', 'fast', 'stop'], { stdio: 'pipe' }); } catch { /* already stopped */ } }

/** Creates the database from db/schema.sql if it is missing, then adds any upgrade it does not have yet, keeping its data. fresh=true drops it first (sample data only). */
export async function prepare(database: string, fresh = false): Promise<{ created: boolean }> {
  const s = secrets(), at = (db: string) => new pg.Client({ host: '127.0.0.1', port: PORT, user: 'erp_admin', password: s.admin, database: db });
  const a = at('postgres'); let created = false; await a.connect();
  try {
    for (const [r, pw] of [['erp_app', s.app], ['erp_auth', s.auth], ['erp_health', s.health]])
      if (!(await a.query('select 1 from pg_roles where rolname=$1', [r])).rowCount) await a.query(`create role ${r} login nosuperuser nobypassrls password '${pw}'`);
    if (!(await a.query(`select 1 from pg_roles where rolname='erp_owner'`)).rowCount) await a.query('create role erp_owner nologin');
    if (fresh) await a.query(`drop database if exists ${database} with (force)`);
    if (!(await a.query('select 1 from pg_database where datname=$1', [database])).rowCount) { await a.query(`create database ${database}`); created = true; }
  } finally { await a.end(); }
  const c = at(database); await c.connect();
  const run = async (file: string, name = '') => { await c.query('begin'); await c.query(readFileSync(join(root, file), 'utf8')); if (name) await c.query('insert into erp.upgrade(name) values($1)', [name]); await c.query('commit'); };
  try {
    if (created) await run('db/schema.sql');
    await c.query('create table if not exists erp.upgrade(name text primary key, at timestamptz not null default now())');
    const have = (await c.query('select name from erp.upgrade')).rows.map(r => r.name);
    for (const n of readdirSync(join(root, 'db/upgrades')).filter(n => n.endsWith('.sql')).sort()) if (!have.includes(n)) await run('db/upgrades/' + n, n);
  } finally { await c.end(); }
  return { created };
}
export const admin = (database: string) => new pg.Client({ host: '127.0.0.1', port: PORT, user: 'erp_admin', password: secrets().admin, database, options: '-c search_path=erp' });
