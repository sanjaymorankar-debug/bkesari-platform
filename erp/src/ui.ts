import type { Ctx } from './http.ts';
export class Html { s: string; constructor(s: string) { this.s = s; } }
const esc = (v: unknown) => String(v).replace(/[&<>"']/g, m => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[m]!);
const out = (v: unknown): string => v == null || v === false || v === true ? '' : v instanceof Html ? v.s : Array.isArray(v) ? v.map(out).join('') : esc(v);
/** Every value is escaped unless it is already Html, so typed text can never become page code. */
export const html = (t: TemplateStringsArray, ...v: unknown[]) => new Html(t.reduce((a, s, i) => a + s + (i < v.length ? out(v[i]) : ''), ''));

export const DAYS = ['', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
const MON = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
export const day = (d?: string | null) => d ? `${Number(d.slice(8, 10))} ${MON[Number(d.slice(5, 7)) - 1]} ${d.slice(0, 4)}` : '';
export const when = (d?: Date | null) => d ? new Intl.DateTimeFormat('en-IN', { timeZone: 'Asia/Kolkata', day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit' }).format(d) : '';
export const today = () => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' }).format(new Date());
export const weekday = (d: string) => new Date(d + 'T00:00:00Z').getUTCDay() || 7;
export const clock = (t: string) => { const [h, m] = t.split(':').map(Number); return `${h % 12 || 12}:${String(m).padStart(2, '0')} ${h < 12 ? 'am' : 'pm'}`; };

type F = { type?: string; value?: unknown; required?: boolean; hint?: string; options?: [string, string][]; blank?: string; attrs?: string; area?: boolean };
export function field(label: string, name: string, o: F = {}) {
  const at = new Html(`${o.required === false ? '' : ' required'}${o.attrs ? ' ' + o.attrs : ''}`), v = o.value ?? '';
  const hint = o.hint ? html`<small class="soft">${o.hint}</small>` : '';
  if (o.options) return html`<label><span>${label}</span><select name="${name}"${at}>${o.blank != null ? html`<option value="">${o.blank}</option>` : ''}${o.options.map(([k, t]) => html`<option value="${k}"${String(v) === k ? new Html(' selected') : ''}>${t}</option>`)}</select>${hint}</label>`;
  if (o.area) return html`<label><span>${label}</span><textarea name="${name}" rows="4"${at}>${v}</textarea>${hint}</label>`;
  return html`<label><span>${label}</span><input name="${name}" type="${o.type ?? 'text'}" value="${v}"${at}>${hint}</label>`;
}
export const check = (label: string, name: string, on = false, value = '1') => html`<label class="chk"><input type="checkbox" name="${name}" value="${value}"${on ? new Html(' checked') : ''}><span>${label}</span></label>`;
export const post = (c: Ctx, action: string, body: unknown, button: string, o: { alt?: boolean; file?: boolean; cls?: string; label?: string } = {}) =>
  html`<form method="post" action="${action}" class="${o.cls ?? ''}"${o.file ? new Html(' enctype="multipart/form-data"') : ''}><input type="hidden" name="csrf" value="${c.csrf}">${body}<p><button${o.alt ? new Html(' class="alt"') : ''}${o.label ? html` aria-label="${o.label}"` : ''}>${button}</button></p></form>`;
export const more = (title: string, body: unknown, open = false) => html`<details${open ? new Html(' open') : ''}><summary>${title}</summary><div class="inner">${body}</div></details>`;
export const table = (head: string[], rows: unknown[][], empty = 'Nothing here yet.', cards = false) => rows.length
  ? html`<div class="scroll ${cards || head.at(-1) === '' ? 'cards' : ''}" tabindex="0" role="region" aria-label="Table: ${head.filter(Boolean).join(', ')}"><table><thead><tr>${head.map(h => html`<th scope="col">${h}</th>`)}</tr></thead><tbody>${rows.map(r => html`<tr>${r.map((x, i) => html`<td data-h="${head[i] ?? ''}">${x}</td>`)}</tr>`)}</tbody></table></div>`
  : html`<p class="soft">${empty}</p>`;
const TAG: Record<string, [string, string]> = { waiting: ['wait', 'Waiting'], approved: ['good', 'Approved'], refused: ['err', 'Refused'], direct: ['good', 'Changed by office'], cancelled: ['soft', 'Cancelled'], P: ['good', 'Present'], A: ['err', 'Absent'], L: ['wait', 'Late'], E: ['soft', 'Approved leave'] };
export const tag = (k: string) => { const [c, t] = TAG[k] ?? ['soft', k]; return html`<span class="tag ${c}">${t}</span>`; };
export const facts = (rows: [string, unknown][]) => html`<dl class="facts">${rows.map(([k, v]) => html`<div><dt>${k}</dt><dd>${v === '' || v == null ? html`<span class="soft">Not given</span>` : v}</dd></div>`)}</dl>`;

type Nav = [string, string, [string, string][]?];
function nav(c: Ctx): Nav[] {
  const daily: [string, string][] = [['/attendance', 'Attendance'], ['/timetable', 'Timetable'], ['/leave', 'Leave'], ['/notices', 'Notices'], ['/holidays', 'Holidays']];
  const money: [string, string][] = [['/fees', 'Accounts'], ['/fee-list', 'Fee list'], ['/fee-requests', 'Requests'], ['/fee-match', 'Daily match']];
  const school = c.kind === 'school', fam: [string, string][] = [['/homework', 'Homework'], ...(school ? [['/exams', 'Exams and results']] : [['/courses', 'Courses'], ['/credits', c.who?.role === 'office' ? 'Exam cell' : c.who?.role === 'teacher' ? 'Marks' : 'Exams and results'], ...(c.who?.role === 'office' || c.who?.role === 'student' ? [['/jobs', 'Jobs']] : [])]) as [string, string][], ['/outside', 'Exam list'], ['/achievements', 'Sports and activities'], ...(school ? [['/aptitude', 'Aptitude and careers'] as [string, string]] : [])];
  const learn: Nav = [school ? '/exams' : '/courses', 'Learning', [...fam, ...(c.who?.role === 'office' ? [['/rules', 'Marks rules'] as [string, string]] : [])]];
  const camp = (l: [string, string][]): Nav => [l[0][0], 'Campus', l], H: [string, string] = ['/health', 'Health'], S: [string, string] = ['/store', 'Books and uniforms'], L: [string, string] = ['/library', 'Library'], B: [string, string] = ['/bus', 'Bus'], T: [string, string] = ['/talks', 'Counsellor'], help: Nav = ['/help', 'Help desk'], host: [string, string][] = school ? [] : [['/hostel', 'Hostel']];
  switch (c.who?.role) {
    case 'nurse': return [['/health', 'Sick bay'], ['/checkups', 'Health checks'], help];
    case 'counsellor': return [['/talks', 'My cases'], help];
    case 'librarian': return [['/library', 'Library'], help];
    case 'warden': return [['/hostel', 'Hostel'], help];
    case 'transport': return [['/bus', 'Bus'], help];
    case 'office': return [['/', 'Home'], ['/students', 'People', [['/students', 'Students'], ['/staff', 'Staff'], ['/approvals', 'Approvals'], ['/coaching', 'Coaching'], ['/consent', 'Consent'], ['/certificates', 'Certificates'], ['/cards', 'ID cards'], ['/admissions', 'Admissions'], (school ? ['/udise', 'UDISE+ and APAAR'] : ['/aishe', 'AISHE summary']) as [string, string]]], ['/attendance', 'Daily work', daily], learn, ['/fees', 'Fees', money], camp([S, L, B, ...host, ['/health', 'Health summary']]), ['/help', 'Help desk'], ['/setup', 'Setup', [['/setup', 'Institution'], ['/classes', 'Classes'], ['/year', 'New year'], ['/import', 'Import students'], ['/activity', 'Activity log'], ['/support', 'Support access']]]];
    case 'teacher': return [['/', 'Home'], ['/students', 'My students'], ['/approvals', 'Approvals'], ['/attendance', 'Daily work', daily], learn, camp([['/health', 'Health notes'], L, T]), ['/help', 'Help desk']];
    case 'accounts': return [['/', 'Home'], ['/fees', 'Fees', money], ['/store', 'Books and uniforms'], ['/help', 'Help desk']];
    case 'parent': return [['/', 'Home'], ['/students', 'My children', [['/students', 'Records'], ['/coaching', 'Coaching'], ['/certificates', 'Certificates'], ['/consent', 'Consent']]], ['/attendance', 'Every day', daily], learn, ['/fees', 'Fees'], camp([H, S, L, B, ...host, T]), ['/help', 'Help desk']];
    case 'student': return [['/', 'Home'], ['/students', 'My record', [['/students', 'Record'], ['/coaching', 'Coaching'], ['/certificates', 'Certificates'], ...(c.adult ? [['/consent', 'Consent'] as [string, string]] : [])]], ['/attendance', 'Every day', daily], learn, ['/fees', 'Fees'], camp([H, S, L, B, ...host, T]), ['/help', 'Help desk']];
    case 'support': return [['/', 'Home'], ['/activity', 'Activity log']];
    default: return [];
  }
}
/** Pages that belong to a menu entry with another name. */
const UNDER: Record<string, string> = { papers: 'exams', results: 'exams', remarks: 'exams', voice: 'exams', offering: 'credits', transcript: 'credits', hallticket: 'credits' };
export function layout(c: Ctx, title: string, body: Html) {
  const first = c.path.split('/')[1], here = '/' + (UNDER[first] ?? first), links = nav(c), cur = links.find(l => l[2] ? l[2].some(s => s[0] === here) : l[0] === here);
  const a = (h: string, t: string, on: boolean) => html`<a href="${h}"${on ? new Html(' aria-current="page"') : ''}>${t}</a>`;
  return html`<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>${title}${c.instName ? ' · ' + c.instName : ''}</title><link rel="stylesheet" href="/app.css"><link rel="icon" href="data:,"><script src="/app.js" defer></script></head><body>
<a class="skip" href="#main">Skip to content</a>
<header><div class="in"><div class="top"><b>${c.instName || 'School and college ERP'}${c.who ? html`<small>${c.name} · ${ROLE[c.who.role]}</small>` : ''}</b>${c.account ? html`<div class="row">${c.many ? html`<a class="plain" href="/choose">Change role or place</a>` : ''}<form method="post" action="/logout"><input type="hidden" name="csrf" value="${c.csrf}"><button class="dark">Sign out</button></form></div>` : ''}</div>
${links.length ? html`<nav aria-label="Main">${links.map(l => a(l[0], l[1], l === cur))}</nav>` : ''}</div></header>
${cur?.[2] ? html`<div class="sub"><nav class="in" aria-label="${cur[1]}">${cur[2].map(s => a(s[0], s[1], s[0] === here))}</nav></div>` : ''}
<main id="main" class="in">${c.dev ? html`<p class="dev">Practice copy with invented people. Do not enter real student details.</p>` : ''}${c.flash ? html`<p class="note" role="status">${c.flash}</p>` : ''}<h1>${title}</h1>${body}</main></body></html>`;
}
export const ROLE: Record<string, string> = { office: 'Office', teacher: 'Teacher', student: 'Student', parent: 'Parent', support: 'Support (view only)', accounts: 'Accounts', payments: 'Payment company', nurse: 'Nurse', counsellor: 'Counsellor', librarian: 'Library', transport: 'Transport', warden: 'Hostel warden' };
