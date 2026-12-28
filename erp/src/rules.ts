import { UserError } from './db.ts';
// Verhoeff check digit, used by Aadhaar numbers.
const D = [[0,1,2,3,4,5,6,7,8,9],[1,2,3,4,0,6,7,8,9,5],[2,3,4,0,1,7,8,9,5,6],[3,4,0,1,2,8,9,5,6,7],[4,0,1,2,3,9,5,6,7,8],[5,9,8,7,6,0,4,3,2,1],[6,5,9,8,7,1,0,4,3,2],[7,6,5,9,8,2,1,0,4,3],[8,7,6,5,9,3,2,1,0,4],[9,8,7,6,5,4,3,2,1,0]];
const P = [[0,1,2,3,4,5,6,7,8,9],[1,5,7,6,2,8,3,0,9,4],[5,8,0,3,7,9,6,1,4,2],[8,9,1,6,0,4,3,5,2,7],[9,4,5,3,1,2,6,8,7,0],[4,2,8,6,5,7,3,9,0,1],[2,7,9,3,8,0,6,4,1,5],[7,0,4,6,9,1,3,2,5,8]];
export const verhoeff = (n: string) => [...n].reverse().reduce((c, d, i) => D[c][P[i % 8][Number(d)]], 0) === 0;
export function hasAadhaar(text: string, phone = false) {
  if (phone) return false;
  text = text.replace(/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/g, ' ');   // our own record ids can look like one by chance
  for (const m of text.matchAll(/(?<!\d)[2-9]\d{3}[ -]?\d{4}[ -]?\d{4}(?!\d)/g)) if (verhoeff(m[0].replace(/\D/g, ''))) return true;
  return false;
}
/** Indian mobile number as 10 digits. */
export function mobile(v: string, label = 'Mobile number', need = true) {
  const n = v.replace(/[\s()-]/g, '').replace(/^(\+?91|0)(?=\d{10}$)/, '');
  if (!n && !need) return '';
  if (!/^[6-9]\d{9}$/.test(n)) throw new UserError(`${label} must be a 10-digit Indian mobile number.`);
  return n;
}
/** Accepts 2012-04-09 or 09/04/2012 and refuses dates that do not exist. */
export function date(v: string, label = 'Date') {
  const m = /^(\d{4})-(\d\d)-(\d\d)$/.exec(v) ?? (() => { const x = /^(\d{1,2})[/-](\d{1,2})[/-](\d{4})$/.exec(v); return x ? [v, x[3], x[2].padStart(2, '0'), x[1].padStart(2, '0')] : null; })();
  const s = m ? `${m[1]}-${m[2]}-${m[3]}` : '', d = new Date(s + 'T00:00:00Z');
  if (!s || Number.isNaN(d.getTime()) || d.toISOString().slice(0, 10) !== s || s < '1920-01-01' || s > '2100-01-01') throw new UserError(`${label} is not a valid date.`);
  return s;
}
export const FIELDS: Record<string, string> = { full_name: 'Full name', dob: 'Date of birth', gender: 'Gender', mobile: 'Mobile', email: 'Email', address: 'Address', mother_tongue: 'Mother tongue', emergency: 'Emergency contact' };
export const GENDERS: [string, string][] = [['Female', 'Female'], ['Male', 'Male'], ['Transgender', 'Transgender']];
export function fieldValue(name: string, v: string) {
  if (!(name in FIELDS)) throw new UserError('Choose which detail to change.');
  if (name === 'dob') { const d = date(v, 'Date of birth'); if (d >= new Date().toISOString().slice(0, 10)) throw new UserError('Date of birth must be in the past.'); return d; }
  if (name === 'mobile') return mobile(v);
  if (name === 'gender' && !GENDERS.some(g => g[0] === v)) throw new UserError('Choose Female, Male or Transgender.');
  if (name === 'email' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v)) throw new UserError('Email is not valid.');
  if (v.length < 2) throw new UserError('Enter the new detail.');
  return v;
}
/** Small CSV reader: quoted cells, commas and line breaks inside quotes. */
export function csv(text: string): string[][] {
  const rows: string[][] = []; let row: string[] = [], cell = '', q = false; text = text.replace(/^\uFEFF/, '');
  for (let i = 0; i < text.length; i++) { const ch = text[i];
    if (q) { if (ch === '"') { if (text[i + 1] === '"') { cell += '"'; i++; } else q = false; } else cell += ch; }
    else if (ch === '"') q = true; else if (ch === ',') { row.push(cell.trim()); cell = ''; }
    else if (ch === '\n') { row.push(cell.trim()); rows.push(row); row = []; cell = ''; } else if (ch !== '\r') cell += ch; }
  row.push(cell.trim()); rows.push(row);
  return rows.filter(r => r.some(Boolean));
}
