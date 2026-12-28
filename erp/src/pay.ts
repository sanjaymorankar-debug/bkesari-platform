// The payment company sits behind this file. Only the practice one exists now; a real one needs the same three steps:
// a page to send the family to, a check that a message is genuine, and a way to send a refund.
import { createHmac, randomBytes, timingSafeEqual } from 'node:crypto';
import { asPerson, type Pools } from './db.ts';

export type Event = { type: 'payment' | 'refund'; id: string; ok: boolean; amount: number; ref: string };
const root = randomBytes(32);                                         // practice only: a new key each time the program starts
const key = (inst: string) => createHmac('sha256', root).update(inst).digest();
export const sign = (inst: string, raw: string) => createHmac('sha256', key(inst)).update(raw).digest('hex');
export const newRef = () => 'PRAC' + randomBytes(8).toString('hex').toUpperCase();

/** Handles one message. The body is trusted only after its signature is checked with this institution's own key. */
export async function receive(p: Pools, dev: boolean, inst: string, raw: string, signature: string): Promise<{ status: number; result: string }> {
  const a = Buffer.from(sign(inst, raw)), b = Buffer.from(signature);
  if (!dev || a.length !== b.length || !timingSafeEqual(a, b)) return { status: 401, result: 'not genuine' };
  let e: Event; try { e = JSON.parse(raw); } catch { return { status: 400, result: 'not readable' }; }
  if (!/^[0-9a-f-]{36}$/.test(e.id ?? '') || typeof e.ok !== 'boolean' || typeof e.ref !== 'string' || !e.ref || (e.type === 'payment' && (!Number.isSafeInteger(e.amount) || e.amount < 100))) return { status: 400, result: 'not readable' };
  const result = await asPerson(p, { inst, person: null, role: 'payments' }, async q => (await q('select pay_provider p from institution'))[0]?.p !== 'practice' ? 'unknown'
    : e.type === 'refund' ? (await q('select settle_refund($1,$2,$3) r', [e.id, e.ok, e.ref]))[0].r : e.type === 'payment' ? (await q('select settle_online($1,$2,$3,$4) r', [e.id, e.ok, e.amount, e.ref]))[0].r : 'unknown');
  return { status: result === 'unknown' ? 404 : 200, result };
}
/** What the practice company does: signs a message and sends it. */
export const practiceSend = (p: Pools, inst: string, e: Event) => { const raw = JSON.stringify(e); return receive(p, true, inst, raw, sign(inst, raw)); };
