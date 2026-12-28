// Release 3: admissions, homework, marks and report cards, outside exams, aptitude, UDISE+ and APAAR.
import { after, before, test } from 'node:test';
import assert from 'node:assert/strict';
import { setup, signIn, Browser } from './help.ts';
import { asPerson, type Role } from '../src/db.ts';
import { APT, BUILT, calc, checkMarksBody, okScore, pass2028, sten, T9, type MarksBody } from '../src/marks.ts';
import { compare } from '../src/modules/udise.ts';
let t: Awaited<ReturnType<typeof setup>>, office: Browser, second: Browser, mum: Browser, son: Browser, other: Browser;
before(async () => { t = await setup('erp_test_e'); [office, second, mum, son, other] = await Promise.all([signIn(t.url, '9000000001'), signIn(t.url, '9000000002'), signIn(t.url, '9000000101', 'Parent', 'Sunrise'), signIn(t.url, '1001.sunrise'), signIn(t.url, '9000000104')]); });
after(() => t.end());
const as = async (role: Role, name: string) => ({ inst: t.inst.sunrise, person: await t.id(name), role });
const loginOf = async (person: string) => (await t.sql(`select a.login from membership m join account a on a.id=m.account_id where m.person_id=$1 limit 1`, [person]))[0].login as string;
const klass = async (n: string, d = 'A') => (await t.sql('select id from class_group where institution_id=$1 and name=$2 and division=$3', [t.inst.sunrise, n, d]))[0].id as string;
const fileForm = (b: Browser, o: Record<string, string>, k: string, text: string, name = 'a.csv') => { const d = new FormData(); d.set('csrf', b.csrf); for (const [a, v] of Object.entries(o)) d.set(a, v); d.set(k, new File([text], name)); return d; };

test('Class 9 marks: best two tests of three, shares add to 100, only the total is rounded', () => {
  const s = { t1: '12', t2: '18', t3: '15', ma: '4', pf: '4.5', se: '5', ex: '61' }, r = calc(T9, s)!;
  assert.deepEqual(r.groups, [4.13, 4, 4.5, 5, 61]); assert.equal(r.total, 79); assert.equal(r.grade, 'B1');       // 33/40*5 = 4.125; 78.625 rounds to 79
  assert.equal(calc(T9, { ...s, t3: '' }), null, 'missing marks give no total'); assert.equal(calc(T9, { ...s, t3: 'AB' })!.total, 78); assert.equal(calc(T9, { ...s, ex: 'AB' })!.absent, true);
  for (const [v, ok] of [['80', true], ['80.5', false], ['-1', false], ['ab', true], ['7.25', true], ['1e1', false], ['', false]] as const) assert.equal(okScore(v, 80), ok, v);
  const g = (n: number) => calc(BUILT.find(b => b.code === 'test-100')!.body as MarksBody, { ex: String(n) })!; for (const [n, x] of [[100, 'A1'], [91, 'A1'], [90, 'A2'], [81, 'A2'], [80, 'B1'], [71, 'B1'], [61, 'B2'], [51, 'C1'], [41, 'C2'], [33, 'D'], [32, 'E'], [0, 'E']] as const) assert.equal(g(n).grade, x, String(n)); assert.equal(g(33).pass, true); assert.equal(g(32).pass, false);
  for (const b of BUILT) if (b.kind === 'marks') checkMarksBody(b.body as MarksBody); assert.throws(() => checkMarksBody({ ...T9, groups: T9.groups.slice(1) }), /100/);
});
test('Class 10 pass rule from 2027-28', () => {
  const b = { r1: 50, r2: 50, mat: 50, sci: 50, sst: 50, skill: null, extra: null }; assert.equal(pass2028(b).pass, true); assert.equal(pass2028({ ...b, mat: 32 }).pass, false); assert.equal(pass2028({ ...b, mat: 32, skill: 33 }).pass, true);
  assert.equal(pass2028({ ...b, mat: 32, sci: 20, skill: 60 }).pass, false); assert.equal(pass2028({ ...b, r2: 20, skill: 60 }).pass, false); assert.equal(pass2028({ ...b, r2: 20, extra: 40 }).pass, true); assert.equal(pass2028({ ...b, r2: 20, extra: 32 }).pass, false);
});
test('aptitude scale reads the printed tables', () => { for (const l of ['9', '10']) for (const g of ['Female', 'Male', '']) APT.forEach((a, i) => { let was = 0; for (let r = 0; r <= a[4]; r++) { const s = sten(l, g, 'own', i, r); assert.ok(s >= 1 && s <= 10 && s >= was, `${l}${g} ${a[0]} ${r}`); was = s; } assert.equal(was, 10); }); });

test('admissions: apply, documents, offer, accept, admit; seats cannot be oversold', async () => {
  const w = new Browser(t.url), page = await w.go('/apply?at=sunrise'); assert.match(page.text, /no test and no interview/);
  await office.post('/admissions/intake', { year: '2027-28', name: 'Class 9', seats: '1', note: '' }); const it = (await t.sql(`select id from intake where institution_id=$1 and class_name='Class 9'`, [t.inst.sunrise]))[0].id;
  const f = (n: string, m: string) => ({ at: 'sunrise', intake: it, full_name: n, dob: '2013-05-01', gender: 'Female', parent_name: 'Asha Test', mobile: m, last_school: '', agree: '1' });
  assert.match((await w.go('/apply', { ...f('No Agree', '9000000501'), agree: '' })).text, /need your agreement/);
  const one = await w.go('/apply', f('First Child', '9000000501')), code = /id="appcode">([^<]+)</.exec(one.text)![1], two = await w.go('/apply', f('Second Child', '9000000502')); assert.equal(two.status, 200);
  assert.match((await w.go('/apply', f('First Child', '9000000501'))).text, /already here/); assert.ok(!JSON.stringify(await t.sql('select * from application')).includes(code), 'the code itself is not kept');
  assert.match((await w.go('/apply/mine', { code: 'AAAA-BBBB-CCCC-DDDD' })).text, /No application has this code/);
  const png = new FormData(); png.set('code', code); png.set('kind', 'birth'); png.set('doc', new File([Buffer.from('89504e470d0a1a0a00', 'hex')], 'x.png')); assert.match((await w.go('/apply/file', png)).text, /Birth certificate received/);
  const bad = new FormData(); bad.set('code', code); bad.set('kind', 'photo'); bad.set('doc', new File(['<script>'], 'x.png')); assert.match((await w.go('/apply/file', bad)).text, /must be a PDF, PNG or JPEG/);
  const [a, b] = await t.sql('select id from application where intake_id=$1 order by number', [it]);
  await Promise.all([office.post(`/admissions/${a.id}`, { do: 'offer', by: '2099-01-01' }), second.post(`/admissions/${b.id}`, { do: 'offer', by: '2099-01-01' })]);
  assert.equal((await t.sql(`select count(*) n from application where intake_id=$1 and status='offered'`, [it]))[0].n, 1, 'one seat gives one offer, even at the same moment');
  const st = (await t.sql('select status from application where id=$1', [a.id]))[0].status; if (st !== 'offered') { await t.sql(`update application set status='new' where id=$1`, [b.id]); await office.post(`/admissions/${a.id}`, { do: 'offer', by: '2099-01-01' }); }
  assert.match((await office.post(`/admissions/${a.id}`, { do: 'admit', admission_no: 'N1', class: await klass('Class 9'), relation: 'Mother' })).text, /not accepted a seat yet/);
  assert.match((await w.go('/apply/answer', { code, ok: '1' })).text, /Seat accepted/); const r = await office.post(`/admissions/${a.id}`, { do: 'admit', admission_no: 'N1', class: await klass('Class 9'), relation: 'Mother' }); assert.match(r.to, /^\/students\//);
  assert.equal((await t.sql(`select count(*) n from student where admission_no='N1'`))[0].n, 1); assert.match((await office.post(`/admissions/${a.id}`, { do: 'admit', admission_no: 'N2', class: await klass('Class 9'), relation: 'Mother' })).text, /not accepted/);
  await t.sql(`delete from enrolment where student_id=(select person_id from student where admission_no='N1')`);   // keep the class as the other tests expect it
});

test('homework: only the class sees it, the student answers, the teacher checks', async () => {
  const h = (await t.sql(`select h.*,b.name from homework h join subject b on b.id=h.subject_id where h.institution_id=$1 order by due_on limit 1`, [t.inst.sunrise]))[0], tch = await signIn(t.url, await loginOf(h.by_person));
  assert.match((await mum.go('/homework')).text, new RegExp(h.title)); assert.equal((await other.go(`/homework/${h.id}`)).status, 404, 'a parent of another class');
  assert.match((await son.send(`/homework/${h.id}`, { body: '' })).text, /Write an answer/); assert.match((await son.send(`/homework/${h.id}`, { body: 'My page <b>x</b>' })).text, /&lt;b&gt;x/);
  const a = (await t.sql('select id from homework_answer where homework_id=$1 and student_id=$2', [h.id, await t.id('Aarav Patil')]))[0].id; assert.equal((await mum.post(`/homework/check/${a}`, { ok: '1' })).status, 403);
  await assert.rejects(asPerson(t.p, await as('parent', 'Sunita Patil'), q => q('select check_homework($1,true,$2)', [a, ''])), /Only the teacher/);
  assert.match((await tch.send(`/homework/check/${a}`, { ok: '0', note: '' })).text, /what to do again/); await tch.post(`/homework/check/${a}`, { ok: '1', note: 'Good' }); assert.match((await mum.go(`/homework/${h.id}`)).text, /Good/); assert.match((await son.send(`/homework/${h.id}`, { body: 'again' })).text, /already checked/);
});

test('marks: draft, sent, published, corrected; each step is guarded', async () => {
  const k = await klass('Class 9', 'A'), rule = (await t.sql(`select id from template where institution_id=$1 and code='cbse-9-10'`, [t.inst.sunrise]))[0].id, tc = (await t.sql('select * from teaching where class_id=$1 limit 2', [k]));
  const e = (await office.post('/exams', { class: k, name: 'Pre-board' })).to.split('/')[2]; for (const x of tc) assert.equal((await office.post(`/exams/${e}`, { subject: x.subject_id, pick: rule + '|', role: '', day: '2027-01-20', time: '10:00' })).status, 303);
  const P = await t.sql('select * from paper where exam_id=$1', [e]), st = await t.sql('select student_id id from enrolment where class_id=$1 and ended is null order by roll_no', [k]), of = (sid: string, ex: string) => Object.fromEntries(Object.entries({ t1: '10', t2: '12', t3: 'ab', ma: '4', pf: '4', se: '4', ex }).map(([a, v]) => [`s_${sid}_${a}`, v]));
  const T = new Map<string, Browser>(); for (const p of P) { const id = tc.find(x => x.subject_id === p.subject_id)!.teacher_id; T.set(p.id, await signIn(t.url, await loginOf(id))); }
  const [p1, p2] = P, t1 = T.get(p1.id)!, wrong = await signIn(t.url, await loginOf((await t.sql(`select m.person_id p from membership m where m.institution_id=$1 and m.role='teacher' and m.person_id<>$2 limit 1`, [t.inst.sunrise, tc.find(x => x.subject_id === p1.subject_id)!.teacher_id]))[0].p));
  assert.match((await t1.post(`/papers/${p1.id}`, of(st[0].id, '81'))).text, /0 to 80/); assert.match((await wrong.post(`/papers/${p1.id}`, of(st[0].id, '50'))).text, /Only the teacher|not found/); assert.equal((await office.post(`/papers/${p1.id}`, of(st[0].id, '50'))).status, 403, 'the office cannot type marks');
  await t1.post(`/papers/${p1.id}`, of(st[0].id, '50')); assert.match((await t1.send(`/papers/${p1.id}/send`)).text, /missing marks/); assert.equal((await mum.go('/exams')).text.includes('Pre-board, '), false);
  for (const p of P) { await T.get(p.id)!.post(`/papers/${p.id}`, Object.assign({}, ...st.map(s => of(s.id, '50')))); if (p === p1) { assert.equal((await t1.post(`/papers/${p.id}/send`)).status, 303); assert.match((await t1.send(`/papers/${p.id}`, of(st[0].id, '60'))).text, /locked/); assert.match((await office.send(`/exams/${e}/publish`)).text, /not sent yet/); } }
  await assert.rejects(asPerson(t.p, await as('teacher', 'Anita Deshmukh'), q => q('select publish_exam($1)', [e])), /Only the office/);
  assert.equal((await mum.go(`/exams`)).text.includes('/results/' + e), false); await T.get(p2.id)!.post(`/papers/${p2.id}/send`); assert.equal((await office.post(`/exams/${e}/publish`)).status, 303);
  const son1 = await t.id('Aarav Patil'), res = async () => t.sql('select * from result where exam_id=$1 and student_id=$2 order by version', [e, son1]), r1 = await res(); assert.equal(r1.length, 1); assert.equal(r1[0].body.lines[0].total, 65);  // 22 of 40 gives 2.75; 2.75 + 12 + 50 = 64.75
  assert.equal((await mum.go(`/results/${r1[0].id}`)).status, 200); assert.equal((await other.go(`/results/${r1[0].id}`)).status, 404, 'another family');
  // published marks change only by a correction decided by the office
  assert.match((await t1.send(`/papers/${p1.id}/back`)).text, /published/); assert.match((await t1.send(`/papers/${p1.id}`, of(son1, '70'))).text, /locked/);
  assert.match((await t1.send(`/papers/${p1.id}/fix`, { student: son1, ...of(son1, '50'), reason: 'same' })).text, /Nothing is different/); assert.equal((await t1.post(`/papers/${p1.id}/fix`, { student: son1, ...of(son1, '70'), reason: 'Added wrongly' })).status, 303);
  const fx = (await t.sql(`select id from mark_fix where status='waiting' and paper_id=$1`, [p1.id]))[0].id; assert.equal((await t1.post(`/fixes/${fx}`, { ok: '1' })).status, 403); assert.equal((await res()).length, 1); assert.equal((await office.post(`/fixes/${fx}`, { ok: '1' })).status, 303);
  const r2 = await res(); assert.equal(r2.length, 2); assert.deepEqual(r2[0].body, r1[0].body, 'the first report card stays as it was'); assert.equal(r2[1].body.lines.find((l: any) => l.paper === p1.id).total, 85); assert.deepEqual(r2[1].body.lines.filter((l: any) => l.paper !== p1.id), r1[0].body.lines.filter((l: any) => l.paper !== p1.id));
  assert.match((await mum.go(`/results/${r1[0].id}`)).text, /earlier version/); await mum.post(`/results/${r2[1].id}/seen`); assert.equal((await t.sql('select count(*) n from result_seen where result_id=$1', [r2[1].id]))[0].n, 1);
  for (const role of ['office', 'teacher'] as const) for (const s of ['update result set version=9', 'delete from result', `update mark set scores='{}'`, 'delete from mark']) await assert.rejects(asPerson(t.p, { inst: t.inst.sunrise, person: tc[0].teacher_id, role }, q => q(s)), /permission denied/, s);
});
test('rules: a new version is off until checked, and old results keep their version', async () => {
  const r = (await t.sql(`select * from template where institution_id=$1 and code='cbse-9-10'`, [t.inst.sunrise]))[0], b = r.body, form = { ...Object.fromEntries(b.groups.map((g: any, i: number) => ['o' + i, String(g.out)])), ...Object.fromEntries(b.parts.map((p: any, i: number) => ['m' + i, String(p.max)])), pass: '35', starts: '2027-01-01', grades: '50 A\n0 B', source: 'Test circular 1' };
  assert.match((await office.send(`/rules/${r.id}`, { ...form, o0: '6' })).text, /add up to 100/); assert.match((await office.send(`/rules/${r.id}`, { ...form, grades: '50 A' })).text, /last must start at 0/); const before = JSON.stringify(await t.sql('select id,body from result order by id')), n = (await office.post(`/rules/${r.id}`, form)).to.split('/')[2];
  assert.equal((await t.sql('select active,version from template where id=$1', [n]))[0].active, false); assert.match((await office.send(`/rules/${n}/set`)).text, /Compare the rule/); await office.post(`/rules/${n}/set`, { ok: '1' }); assert.equal((await t.sql('select active from template where id=$1', [n]))[0].active, true);
  assert.equal(JSON.stringify(await t.sql('select id,body from result order by id')), before); await assert.rejects(asPerson(t.p, await as('office', 'Meera Kulkarni'), q => q(`update template set body='{}'`)), /permission denied/);
});
test('progress card for a small class: skills, family words, no marks', async () => {
  const p = await t.sql(`select p.*,t.body from paper p join template t on t.id=p.template_id where t.kind='skills'`), e = p[0].exam_id, lead = (await t.sql('select c.lead_id from exam e join class_group c on c.id=e.class_id where e.id=$1', [e]))[0].lead_id, tb = await signIn(t.url, await loginOf(lead)), kids = await t.sql('select n.student_id id from enrolment n join exam e on e.class_id=n.class_id where e.id=$1', [e]);
  const dad = await signIn(t.url, '9000000102'); assert.equal((await dad.post(`/voice/${e}`, { student: await t.id('Mira Nair'), a0: 'Yes' })).status, 303); assert.notEqual((await mum.post(`/voice/${e}`, { student: await t.id('Mira Nair'), a0: 'No' })).status, 303, 'another family cannot write');
  assert.equal((await tb.go(`/remarks/${e}`)).status, 200); await tb.post(`/remarks/${e}`, { ['n_' + kids[0].id]: 'Reads with joy' });
  for (const x of p) { for (const s of kids) assert.equal((await tb.post(`/papers/${x.id}`, { one: s.id, ...Object.fromEntries(x.body.subjects[x.area].map((_: any, i: number) => [`s_${s.id}_c${i}`, '2'])) })).status, 303); assert.equal((await tb.post(`/papers/${x.id}/send`)).status, 303); }
  assert.equal((await office.post(`/exams/${e}/publish`)).status, 303); const r = (await t.sql('select id from result where exam_id=$1 and student_id=$2', [e, await t.id('Mira Nair')]))[0].id, page = (await dad.go(`/results/${r}`)).text; assert.match(page, /Proficient/); assert.doesNotMatch(page, /of 100/); assert.match(page, /Family’s view/);
});
test('outside exams: a student asks, a parent agrees, the office registers', async () => {
  const o = (await t.sql(`select id from outside_exam where institution_id=$1 and name like 'State scholarship%'`, [t.inst.sunrise]))[0].id, s = await t.id('Aarav Patil'); await son.post(`/outside/${o}/ask`, { student: s }); const x = (await t.sql('select * from exam_entry where student_id=$1', [s]))[0]; assert.equal(x.status, 'asked');
  assert.match((await office.send(`/entries/${x.id}/office`, { do: 'registered' })).text, /not possible now/); await assert.rejects(asPerson(t.p, await as('student', 'Aarav Patil'), q => q(`insert into exam_entry(institution_id,outside_id,student_id,status,asked_by) select institution_id,id,$1,'agreed',$1 from outside_exam where name like 'National%'`, [s])), /row-level/, 'a child cannot agree for the parent');
  await mum.post(`/entries/${x.id}`, { ok: '1' }); await office.post(`/entries/${x.id}/office`, { do: 'registered', number: 'A-77' }); assert.match((await mum.go('/outside')).text, /A-77/); const old = (await t.sql(`select id from outside_exam where institution_id=$1 and last_day<today()`, [t.inst.sunrise]))[0].id; assert.match((await mum.send(`/outside/${old}/ask`, { student: s })).text, /has passed/);
});
test('aptitude: both must agree, and nothing shows until it is shared', async () => {
  const a = (await t.sql('select id from apt_test where institution_id=$1', [t.inst.sunrise]))[0].id, s = await t.id('Aarav Patil'), score = (x: object = {}) => office.send(`/aptitude/${a}/score`, { student: s, ...Object.fromEntries(APT.map((_, i) => ['r' + i, '20'])), compare: 'own', remarks: 'Enjoys building things.', ...x });
  await son.post(`/aptitude/${a}/answer`, { student: s, answer: 'yes' }); assert.match((await score()).text, /open on the test day/); await t.sql('alter table apt_test disable trigger all'); await t.sql('update apt_test set day=today() where id=$1', [a]); assert.match((await score()).text, /Both the student and a parent/);
  await t.sql('update apt_test set day=today()+1 where id=$1', [a]); await mum.post(`/aptitude/${a}/answer`, { student: s, answer: 'yes' }); await t.sql('update apt_test set day=today() where id=$1', [a]); assert.match((await score()).text, /Saved/); assert.doesNotMatch((await mum.go('/aptitude')).text, /Enjoys building/);
  assert.equal((await asPerson(t.p, await as('parent', 'Sunita Patil'), q => q('select * from apt_entry'))).length, 0, 'the database hides scores that are not shared'); const seen = JSON.stringify(await asPerson(t.p, await as('parent', 'Sunita Patil'), q => q('select apt_mine($1) a', [s]))); assert.match(seen, /"test"/); assert.doesNotMatch(seen, /raw|remarks/, 'nor through the function'); assert.match((await score({ share: '1', r0: '31' })).text, /0 to 30/); await score({ share: '1' }); assert.match((await mum.go('/aptitude')).text, /Enjoys building/); assert.match((await score()).text, /cannot be changed/);
  assert.equal((await asPerson(t.p, await as('teacher', 'Anita Deshmukh'), q => q('select * from apt_entry'))).length, 0, 'teachers do not see scores');
});
test('UDISE+ list: differences, decisions, Aadhaar refused; APAAR only with consent', async () => {
  const c = (d: object, keep: string[] = []) => Object.fromEntries(compare({ name: 'Diya  Nair', dob: '2012-02-04', gender: 'Female', mother: null, father: 'Ramesh Nair', mobile: '', data: { name: 'diya nair', dob: '2012-04-02', gender: '2', mother: '', father: '', mobile: '9', ...d }, keep_ours: keep }).map(x => [x.k, x.state]));
  assert.deepEqual(c({}), { name: 'Same', dob: 'Different', gender: 'Same', mother: 'Missing in both', father: 'Missing in UDISE+', mobile: 'Missing here' }); assert.equal(c({}, ['dob']).dob, 'Correct UDISE+');
  await office.go('/udise'); const head = 'admission_no,name,dob,gender,mother,father,mobile\n'; assert.match((await office.go('/udise', fileForm(office, {}, 'list', head.replace('mobile', 'mobile,aadhaar') + '1001,A,2012-01-01,M,,,9000000101,x\n'))).text, /Aadhaar numbers/); assert.match((await office.go('/udise', fileForm(office, {}, 'list', head + '1001,234123412346,2012-01-01,M,,,9000000101\n'))).text, /Aadhaar numbers/);
  const r = await office.go('/udise', fileForm(office, {}, 'list', head + '1001,Aarav Patel,01/02/2012,M,Sunita Patil,,9000000101\n9999,Nobody,2012-01-01,F,,,9\n')); assert.equal(r.status, 303); assert.match((await office.go('/udise')).text, /9999/);
  const s = await t.id('Aarav Patil'); await office.post(`/udise/${s}`, { field: 'name', do: 'ours' }); await office.post(`/udise/${s}`, { field: 'dob', do: 'theirs' }); assert.equal((await t.sql('select dob::text from person_detail where person_id=$1', [s]))[0].dob, '2012-02-01'); assert.match((await office.go('/udise')).text, /Type these on the UDISE\+ portal/);
  const id = { apaar: '1111 2222 3333', sure: '1' }; assert.match((await office.send(`/udise/${s}/apaar`, id)).text, /has not agreed/); const u = (await t.sql(`select id from consent_purpose where institution_id=$1 and code='apaar'`, [t.inst.sunrise]))[0].id, page = await mum.go('/consent'); assert.match(page.text, /APAAR/);
  await t.sql(`insert into consent(institution_id,student_id,purpose_id,answer,by_person) values($1,$2,$3,'yes',$4)`, [t.inst.sunrise, s, u, await t.id('Sunita Patil')]);
  assert.match((await office.send(`/udise/${s}/apaar`, { ...id, sure: '' })).text, /not the Aadhaar number/); assert.equal((await office.post(`/udise/${s}/apaar`, id)).status, 303); assert.equal((await t.sql('select apaar_id from student where person_id=$1', [s]))[0].apaar_id, '111122223333');
});
test('activities: the person who adds an entry cannot approve it', async () => {
  const f = { student: await t.id('Aarav Patil'), kind: 'sports', title: 'School run', day: '2026-11-01', result: 'First' }; await office.post('/achievements', f); const a = (await t.sql(`select id from achievement where title='School run'`))[0].id; assert.match((await office.send(`/achievements/${a}`, { ok: '1' })).text, /another person/); await second.post(`/achievements/${a}`, { ok: '1' }); assert.equal((await t.sql('select status from achievement where id=$1', [a]))[0].status, 'approved');
  assert.match((await mum.send('/achievements', { ...f, day: '2099-01-01' })).text, /future/);
});
