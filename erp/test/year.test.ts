import { after, before, test } from 'node:test';
import assert from 'node:assert/strict';
import { asPerson } from '../src/db.ts';
import { today } from '../src/ui.ts';
import { Browser, setup, signIn } from './help.ts';
import { nextClass } from '../src/modules/year.ts';
let t: Awaited<ReturnType<typeof setup>>, office: Browser, parent: Browser, teacher: Browser, S = '', aarav = '', mum = '', me = '';
before(async () => { t = await setup('erp_test_c'); S = t.inst.sunrise; [office, parent, teacher] = [await signIn(t.url, '9000000001'), await signIn(t.url, '9000000101', 'Parent', 'Sunrise'), await signIn(t.url, '9000000003')]; aarav = await t.id('Aarav Patil'); mum = await t.id('Sunita Patil'); me = await t.id('Meera Kulkarni'); });
after(() => t.end());
const has = (r: { status: number; text: string }, x: string, st = 200) => { assert.equal(r.status, st, r.text.slice(-400)); assert.ok(r.text.includes(x), `missing: ${x}\n${r.text.slice(-700)}`); };
const later = (n: number) => { const d = new Date(today() + 'T00:00:00Z'); d.setUTCDate(d.getUTCDate() + n); return d.toISOString().slice(0, 10); };
const purpose = async (code: string, k = S) => (await t.sql('select id from consent_purpose where code=$1 and institution_id=$2 and not retired', [code, k]))[0].id as string;

test('paper consent: needs a linked signer, a sensible date and proof', async () => {
  const p = await purpose('photos'), url = `/students/${aarav}/consent`, ok = { signer: mum, signed: today(), kept: 'File 3, page 12', ['p_' + p]: 'yes' }, n = async () => (await t.sql('select count(*) n from consent'))[0].n;
  await office.go(url); has(await office.post(url, { ...ok, kept: '' }), 'Add a scan', 400); has(await office.post(url, { ...ok, ['p_' + p]: '' }), 'at least one answer', 400);
  has(await office.post(url, { ...ok, signer: await t.id('Ramesh Nair') }), 'linked to this student must sign', 400); has(await office.post(url, { ...ok, signer: me }), 'linked to this student must sign', 400); has(await office.post(url, { ...ok, signed: later(1) }), 'in the future', 400);
  await t.sql(`update consent_purpose set created_at=now()-interval '10 days'`); has(await office.post(url, { ...ok, signed: later(-20) }), 'wording was written on', 400); assert.equal(await n(), 0);
  has(await parent.go(url), 'do not have access', 403); has(await teacher.go(url), 'do not have access', 403);
  const fd = new FormData(); for (const [k, v] of Object.entries({ csrf: office.csrf, ...ok, signed: later(-3), kept: '' })) fd.set(k, v); fd.set('scan', new File(['%PDF-1.4 signed'], 'form.pdf')); assert.equal((await office.go(url, fd)).status, 303);
  const x = (await t.sql('select * from consent'))[0]; assert.deepEqual([x.by_person, x.recorded_by, x.answer, String(x.signed_on)], [mum, me, 'yes', later(-3)]); has(await office.go(`/students/${aarav}`), 'Paper form signed'); has(await parent.go('/consent'), 'on a paper form signed');
});
test('paper consent never replaces a newer answer, and the family can change it', async () => {
  const p = await purpose('photos'), url = `/students/${aarav}/consent`; await parent.go('/consent'); has(await parent.send('/consent', { student: aarav, purpose: p, answer: 'no' }), 'You refused');
  await office.go(url); for (const d of [later(-2), today()]) has(await office.post(url, { signer: mum, signed: d, kept: 'File 3', ['p_' + p]: 'yes' }), 'newer answer', 400); assert.equal((await t.sql('select answer from consent where student_id=$1 order by at desc limit 1', [aarav]))[0].answer, 'no');
});
test('paper consent: an adult student signs, not the parent', async () => {
  const b = await signIn(t.url, '9000000011'), nik = await t.id('Nikhil Patil', 'riverside'), p = await purpose('photos', t.inst.riverside), g = await t.id('Sunita Patil', 'riverside'), v = { signed: today(), kept: 'File 1', ['p_' + p]: 'yes' };
  await b.go(`/students/${nik}/consent`); has(await b.post(`/students/${nik}/consent`, { ...v, signer: g }), 'the student must sign', 400); has(await b.send(`/students/${nik}/consent`, { ...v, signer: nik }), 'Paper form recorded'); });
test('the database refuses an office answer that is not marked as paper, and a barred parent', async () => {
  const p = await purpose('photos'), kabir = await t.id('Kabir Khan'), dad = await t.id('Ayesha Khan'), w = (person: string, role: any) => ({ inst: S, person, role });
  const add = (who: any, cols: string, v: unknown[]) => asPerson(t.p, who, q => q(`insert into consent(institution_id,student_id,purpose_id,answer,by_person${cols}) values($1,$2,$3,'yes',$4${v.map((_, i) => ',$' + (i + 5)).join('')})`, [S, kabir, p, dad, ...v]));
  await assert.rejects(add(w(me, 'office'), '', []), /row-level/); await assert.rejects(add(w(me, 'office'), ',recorded_by,signed_on', [me, today()]), /paper_or_online/); await assert.rejects(add(w(dad, 'parent'), ',recorded_by,signed_on,paper_note', [dad, today(), 'x']), /Only the office/);
  await assert.rejects(add(w(me, 'office'), ',recorded_by,signed_on,paper_note', [await t.id('Joseph Pinto'), today(), 'x']), /row-level/);
  await t.sql('update family_link set may_view=false where student_id=$1', [kabir]); await assert.rejects(add(w(me, 'office'), ',recorded_by,signed_on,paper_note', [me, today(), 'x']), /must sign/); });
test('consent page lists who has not answered, and the form prints the present wording', async () => { has(await office.go('/consent'), 'Answers still needed'); has(await office.go(`/students/${aarav}/consent/print`), 'I do not agree'); });

test('next class is suggested only when it is clear', () => { const l = [{ id: 'a', name: 'Class 10', division: 'A' }, { id: 'b', name: 'Class 11', division: 'A' }, { id: 'c', name: 'Class 11', division: 'B' }];
  assert.deepEqual([nextClass('Class 9', 'B', l), nextClass('Class 10', 'B', l), nextClass('Class 10', 'C', l), nextClass('Class 12', 'A', l), nextClass('Nursery', 'A', l)], ['a', 'c', '', '', '']); });
test('new year: plan, checks, one step, history kept', async () => {
  const cls = async (n: string, d: string, year: string) => (await t.sql('select c.id from class_group c join academic_year y on y.id=c.year_id where c.name=$1 and c.division=$2 and y.name=$3 and c.institution_id=$4', [n, d, year, S]))[0]?.id as string;
  const cur = (await t.sql('select * from academic_year where current and institution_id=$1', [S]))[0], open = () => t.sql(`select p.full_name,c.name||' '||c.division cls,e.roll_no,y.name yr from enrolment e join person p on p.id=e.student_id join class_group c on c.id=e.class_id join academic_year y on y.id=c.year_id where e.ended is null and e.institution_id=$1 order by 1`, [S]);
  has(await office.go('/year'), 'Add the next year first'); has(await office.post('/year/prepare'), 'Add the next year first', 400); await office.go('/year'); const e = String(cur.ends).slice(0, 4);
  has(await office.send('/setup/year', { back: 'year', name: 'NEXT', starts: `${e}-04-01`, ends: `${Number(e) + 1}-03-31` }), 'Copy the classes'); has(await office.send('/year/prepare'), 'Where each student goes');
  const [a9, b9, a9n, a10n] = [await cls('Class 9', 'A', cur.name), await cls('Class 9', 'B', cur.name), await cls('Class 9', 'A', 'NEXT'), await cls('Class 10', 'A', 'NEXT')], nid = (await t.sql(`select id from academic_year where name='NEXT'`))[0].id, start = { next: nid, keep: '1', sure: '1' };
  const was = await open(); has(await office.go('/year'), 'are not planned'); has(await office.post('/year/start', start), 'are not planned', 400);
  has(await office.post(`/students/${aarav}/class`, { class: a10n, roll: '' }), 'not in the current year', 400); has(await office.post(`/year/${a9}`, { all: b9 }), 'class of the new year', 400);
  has(await office.go(`/year/${a9}`), `<option value="${a10n}" selected>`); await office.send(`/year/${a9}`, { all: a10n }); await office.send(`/year/${b9}`, { all: a10n }); const c4 = await cls('Class 4', 'A', cur.name), c4n = await cls('Class 4', 'A', 'NEXT'); await office.send(`/year/${c4}`, { all: c4n });
  // Kabir repeats, Rohan leaves
  const [kabir, rohan] = [await t.id('Kabir Khan'), await t.id('Rohan Joshi')], ids = (await t.sql('select student_id id from enrolment where class_id=$1 and ended is null', [a9])).map(x => x.id), v = Object.fromEntries(ids.map(i => ['s_' + i, a10n])); has(await office.send(`/year/${a9}`, { ...v, ['s_' + kabir]: a9n, ['s_' + rohan]: 'leave' }), 'Plan saved');
  await t.sql('update class_group set seats=3 where id=$1', [a10n]); has(await office.go('/year'), 'only 3 seats'); has(await office.post('/year/start', start), 'only 3 seats', 400); await t.sql('update class_group set seats=30 where id=$1', [a10n]);
  has(await office.post('/year/start', { ...start, sure: '' }), 'Tick the box', 400); assert.deepEqual(await open(), was, 'nothing moved before the start'); has(await teacher.go('/attendance'), 'Class 9 A');
  const lessons = (await t.sql('select count(*) n from timetable_slot where institution_id=$1', [S]))[0].n, two = await Promise.all([office.post('/year/start', start), office.post('/year/start', start)]); assert.deepEqual(two.map(x => x.status).sort(), [303, 400], 'a double click starts the year once');
  const now = await open(), of = (n: string) => now.find(x => x.full_name === n); assert.equal(now.length, was.length - 1); assert.ok(now.every(x => x.yr === 'NEXT')); assert.equal(of('Aarav Patil').cls, 'Class 10 A'); assert.equal(of('Kabir Khan').cls, 'Class 9 A'); assert.equal(of('Rohan Joshi'), undefined);
  const ten = now.filter(x => x.cls === 'Class 10 A'); assert.deepEqual(ten.map(x => x.roll_no), ten.map((_, i) => i + 1)); assert.equal((await t.sql('select count(*) n from enrolment where student_id=$1', [aarav]))[0].n, 2); assert.equal((await t.sql('select count(*) n from year_move'))[0].n, 0);
  assert.equal((await t.sql('select count(*) n from timetable_slot s join class_group c on c.id=s.class_id where s.institution_id=$1 and c.year_id=$2', [S, nid]))[0].n, lessons); assert.equal((await t.sql('select count(*) n from attendance_mark where student_id=$1', [aarav]))[0].n > 0, true);
  has(await parent.go('/'), 'Class 10 A'); has(await parent.go('/attendance'), 'No attendance taken yet'); has(await office.go(`/students/${rohan}`), 'No class now'); has(await office.go('/year'), 'Add the next year first'); has(await office.go('/activity'), 'started NEXT');
  assert.equal((await t.sql('select name from academic_year where current and institution_id=$1', [t.inst.riverside])).length, 1); assert.equal((await t.sql(`select count(*) n from enrolment where ended is not null and institution_id=$1`, [t.inst.riverside]))[0].n, 0, 'the college did not move');
});
