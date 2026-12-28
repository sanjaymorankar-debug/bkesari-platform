// Marks rules. The numbers come from a dated template, never from this file.
import data from './data/cbse.json' with { type: 'json' };
import { UserError } from './db.ts';
export type Part = { k: string; label: string; max: number };
export type MarksBody = { parts: Part[]; groups: { label: string; of: string[]; best?: number; out: number }[]; pass: number; grades: [number, string][] };
export type Scores = Record<string, string>;
export const isAB = (v: string) => /^ab$/i.test(v);
export const okScore = (v: string, max: number) => isAB(v) || (/^\d{1,3}(\.\d{1,2})?$/.test(v) && Number(v) <= max);
export type Line = { groups: number[]; total: number; grade: string; pass: boolean; absent: boolean };
/** Best tests first where the rule says so, each group scaled to its share, and only the total is rounded. Returns null while anything is missing. */
export function calc(b: MarksBody, s: Scores): Line | null {
  if (b.parts.some(p => !okScore(s[p.k] ?? '', p.max))) return null;
  const v = (k: string) => isAB(s[k]) ? 0 : Number(s[k]), max = (k: string) => b.parts.find(p => p.k === k)!.max;
  const groups = b.groups.map(g => { const x = g.of.map(k => [v(k), max(k)]).sort((a, c) => g.best ? c[0] / c[1] - a[0] / a[1] : 0).slice(0, g.best ?? g.of.length); return x.reduce((a, y) => a + y[0], 0) / x.reduce((a, y) => a + y[1], 0) * g.out; });
  const total = Math.round(groups.reduce((a, x) => a + x, 0) + 1e-9), main = b.parts.reduce((a, p) => p.max > a.max ? p : a);
  return { groups: groups.map(x => Math.round(x * 100 + 1e-7) / 100), total, grade: gradeOf(b.grades, total), pass: total >= b.pass, absent: isAB(s[main.k]) };
}
export const gradeOf = (g: [number, string][], t: number) => g.find(x => t >= x[0])?.[1] ?? g.at(-1)![1];
export function checkMarksBody(b: MarksBody) {
  const n = (x: number, a: number, z: number) => Number.isFinite(x) && x >= a && x <= z;
  if (!b.parts.length || b.parts.some(p => !p.label || !n(p.max, 1, 500)) || new Set(b.parts.map(p => p.k)).size < b.parts.length) throw new UserError('Every part needs a name and full marks.');
  if (b.groups.some(g => !g.of.length || g.of.some(k => !b.parts.some(p => p.k === k)) || !n(g.out, 0.5, 100) || (g.best != null && !n(g.best, 1, g.of.length)))) throw new UserError('Check how the parts are added up.');
  if (Math.abs(b.groups.reduce((a, g) => a + g.out, 0) - 100) > 0.001) throw new UserError('The parts must add up to 100.');
  if (!n(b.pass, 0, 100) || !b.grades.length || b.grades.at(-1)![0] !== 0 || b.grades.some((g, i) => !g[1] || (i > 0 && g[0] >= b.grades[i - 1][0]))) throw new UserError('Each grade must start lower than the one above it, and the last must start at 0.');
  return b;
}
const GR: [number, string][] = [[91, 'A1'], [81, 'A2'], [71, 'B1'], [61, 'B2'], [51, 'C1'], [41, 'C2'], [33, 'D'], [0, 'E']];
const two = (a: string, x: number, b: string, y: number): MarksBody => ({ parts: [{ k: 'th', label: a, max: x }, { k: 'pr', label: b, max: y }], groups: [{ label: a, of: ['th'], out: x }, { label: b, of: ['pr'], out: y }], pass: 33, grades: GR });
export const T9: MarksBody = { parts: [{ k: 't1', label: 'Test 1', max: 20 }, { k: 't2', label: 'Test 2', max: 20 }, { k: 't3', label: 'Test 3', max: 20 }, { k: 'ma', label: 'Multiple assessment', max: 5 }, { k: 'pf', label: 'Portfolio', max: 5 }, { k: 'se', label: 'Subject enrichment', max: 5 }, { k: 'ex', label: 'Final exam', max: 80 }],
  groups: [{ label: 'Best two tests', of: ['t1', 't2', 't3'], best: 2, out: 5 }, { label: 'Multiple assessment', of: ['ma'], out: 5 }, { label: 'Portfolio', of: ['pf'], out: 5 }, { label: 'Subject enrichment', of: ['se'], out: 5 }, { label: 'Final exam', of: ['ex'], out: 80 }], pass: 33, grades: GR };
// ---------- college ----------
export type CollegeBody = { internal: number; exam: number; examPass: number; attendance: number; minCredits: number; repeatFee: number; recheckFee: number; grades: [number, string, number][]; needs: [string, string, number, number][]; totals: [number, number]; exits: [number, string][] };
/** One course. The exam has its own pass mark, so a good internal score alone never passes a course. */
export function course(b: CollegeBody, internal: string, exam: string): { total: number; grade: string; point: number } | null {
  if (!okScore(internal, b.internal) || !okScore(exam, b.exam)) return null; if (isAB(exam)) return { total: isAB(internal) ? 0 : Number(internal), grade: 'Ab', point: 0 };
  const total = Math.round(((isAB(internal) ? 0 : Number(internal)) + Number(exam)) * 100) / 100, g = b.grades.find(x => Math.round(total + 1e-9) >= x[0]);
  return !g || Number(exam) * 100 < b.examPass * b.exam ? { total, grade: 'F', point: 0 } : { total, grade: g[1], point: g[2] };
}
/** Credit-weighted average to two decimals. A failed course counts with 0 until it is passed. */
export const gpa = (r: Record<string, any>[]) => { const c = r.reduce((a, x) => a + x.credits, 0); return c ? Math.round(r.reduce((a, x) => a + x.credits * x.point, 0) / c * 100 + 1e-7) / 100 : 0; };
export const TYPES: Record<string, string> = { MAJOR: 'Major', MINOR: 'Minor', MD: 'Multidisciplinary', AEC: 'Ability enhancement', SEC: 'Skill enhancement', VAC: 'Value added', INTERN: 'Internship', RESEARCH: 'Research project' };
export const UGC: CollegeBody = { internal: 30, exam: 70, examPass: 35, attendance: 75, minCredits: 20, repeatFee: 50000, recheckFee: 30000, grades: [[90, 'O', 10], [80, 'A+', 9], [70, 'A', 8], [60, 'B+', 7], [50, 'B', 6], [45, 'C', 5], [40, 'P', 4]],
  needs: [['MAJOR', 'Major', 60, 80], ['MINOR', 'Minor', 24, 32], ['MD', 'Multidisciplinary', 9, 9], ['AEC', 'Ability enhancement', 8, 8], ['SEC', 'Skill enhancement', 9, 9], ['VAC', 'Value added', 6, 6], ['INTERN', 'Internship', 2, 2], ['RESEARCH', 'Research project', 0, 12]], totals: [120, 160], exits: [[40, 'Certificate'], [80, 'Diploma'], [120, 'Degree']] };
export function checkCollege(b: CollegeBody) {
  const n = (x: number, a: number, z: number) => Number.isFinite(x) && x >= a && x <= z; if (b.internal + b.exam !== 100 || !n(b.internal, 0, 90)) throw new UserError('Internal and exam marks must add up to 100.'); if (!n(b.examPass, 0, 100) || !n(b.attendance, 0, 100) || !n(b.minCredits, 1, 40)) throw new UserError('Percentages must be from 0 to 100.');
  if (!b.grades.length || b.grades.some((g, i) => !g[1] || !n(g[0], 1, 100) || !Number.isInteger(g[2]) || !n(g[2], 1, 10) || (i > 0 && (g[0] >= b.grades[i - 1][0] || g[2] > b.grades[i - 1][2])))) throw new UserError('Each grade must start lower than the one above it, with points from 1 to 10.'); return b;
}
export type SkillBody = { levels: string[]; subjects: Record<string, [string, string, string][]>; self: string[]; parent: string[] };
const HPC = 'CBSE holistic progress card samples, cbseacademic.nic.in/hpc-resources.html. Wording shortened';
export const BUILT: { code: string; kind: 'marks' | 'skills' | 'college'; title: string; body: MarksBody | SkillBody | CollegeBody; source: string; starts: string }[] = [
  { code: 'cbse-9-10', kind: 'marks', title: 'CBSE Classes 9 and 10, 80 and 20', body: T9, source: 'CBSE assessment scheme for Classes 9 and 10, 80 marks exam and 20 marks internal', starts: '2026-04-01' },
  { code: 'cbse-11-12-70', kind: 'marks', title: 'CBSE Classes 11 and 12, theory 70 and practical 30', body: two('Theory', 70, 'Practical', 30), source: 'CBSE senior secondary scheme, subjects with practical work', starts: '2026-04-01' },
  { code: 'cbse-11-12-80', kind: 'marks', title: 'CBSE Classes 11 and 12, theory 80 and internal 20', body: two('Theory', 80, 'Internal', 20), source: 'CBSE senior secondary scheme, subjects with internal marks', starts: '2026-04-01' },
  { code: 'test-100', kind: 'marks', title: 'One paper out of 100', body: { parts: [{ k: 'ex', label: 'Marks', max: 100 }], groups: [{ label: 'Marks', of: ['ex'], out: 100 }], pass: 33, grades: GR }, source: 'School test, no board rule', starts: '2026-04-01' },
  ...data.skills.map(s => ({ code: s.code, kind: 'skills' as const, title: s.title, body: { levels: s.levels, subjects: s.subjects, self: s.self, parent: s.parent } as unknown as SkillBody, source: HPC, starts: '2026-04-01' }))];
/** Copies to start from. Their numbers are not checked against any official document, so they can never be switched on as they are: a new version with the right numbers and source is needed. */
export const DRAFT = 'Not checked. Fill the numbers from the official document';
const later = (code: string, kind: 'marks' | 'college', title: string, body: MarksBody | CollegeBody) => ({ code, kind, title, body, source: DRAFT, starts: '2026-04-01' });
export const SCHOOL_RULES = [...BUILT, later('cisce', 'marks', 'ICSE and ISC, draft', T9), later('mh-state', 'marks', 'Maharashtra state board, draft', T9)];
export const COLLEGE_RULES = [{ code: 'ugc-credit', kind: 'college' as const, title: 'UGC credit framework, sample university numbers', body: UGC, source: 'UGC Curriculum and Credit Framework for Undergraduate Programmes. The university sets the marks split, cut marks, attendance and fees', starts: '2026-06-01' }, later('law', 'college', 'Law, LL.B., draft', UGC), later('bed', 'college', 'B.Ed., draft', UGC), later('pharm', 'college', 'B.Pharm., draft', UGC)];
/** Class 10 pass rule for the batch of 2027-28, CBSE circular Acad-70/2026: a passed skill subject can replace one failed maths, science or social science; a passed extra language can replace one failed language. */
export function pass2028(t: { r1: number; r2: number; mat: number; sci: number; sst: number; skill: number | null; extra: number | null }) {
  const N = { r1: 'Language 1', r2: 'Language 2', mat: 'Mathematics', sci: 'Science', sst: 'Social Science' }, fail = (Object.keys(N) as (keyof typeof N)[]).filter(k => t[k] < 33), left = new Set(fail), why: string[] = [];
  const core = fail.find(k => k === 'mat' || k === 'sci' || k === 'sst'), lang = fail.find(k => k === 'r1' || k === 'r2');
  if (core && (t.skill ?? 0) >= 33) { left.delete(core); why.push(`${N[core]} is replaced by the skill subject`); } if (lang && (t.extra ?? 0) >= 33) { left.delete(lang); why.push(`${N[lang]} is replaced by the extra language`); }
  return { pass: !left.size, left: [...left].map(k => N[k]), why };
}
export const APT = data.apt as [string, string, string, string, number][], JOBS = data.jobs as Record<string, string[]>;
/** Place on the 1 to 10 scale, from the printed Tamanna score tables. */
export function sten(level: string, gender: string, compare: string, i: number, raw: number) { const N = data.norm as Record<string, number[][]>, g = compare === 'own' && gender === 'Female' ? 'F' : compare === 'own' && gender === 'Male' ? 'M' : 'C'; return N[level + g][i].findIndex(u => raw <= u) + 1; }
export const band = (s: number) => s >= 8 ? 'High' : s >= 4 ? 'Average' : 'Low';
