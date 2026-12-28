// The gate for release 1: no institution can see or change another institution's data.
import { after, before, test } from 'node:test';
import assert from 'node:assert/strict';
import { asPerson, type Role } from '../src/db.ts';
import { routes } from '../src/app.ts';
import { setup, signIn, type Browser } from './help.ts';
let t: Awaited<ReturnType<typeof setup>>, tables: string[] = [];
const AUTH = ['account', 'session', 'otp', 'attempt', 'membership'];
before(async () => { t = await setup('erp_test_a');
  // Give the college one row in every table, so an empty table cannot pass by accident.
  const c = t.inst.riverside, st = await t.id('Nikhil Patil', 'riverside'), of = await t.id('Prakash Menon', 'riverside');
  await t.sql(`insert into file(institution_id,student_id,name,mime,bytes,added_by) values($1,$2,'x.pdf','application/pdf','x',$3)`, [c, st, of]);
  await t.sql(`insert into change_request(institution_id,student_id,field,old_value,new_value,asked_by) values($1,$2,'address','a','b',$2)`, [c, st]);
  await t.sql(`insert into coaching(institution_id,student_id,kind,subject,centre,days,from_time,to_time,updated_by) values($1,$2,'sports','Hockey','Club','{1}','06:00','07:00',$2)`, [c, st]);
  await t.sql(`insert into leave_request(institution_id,person_id,student,from_day,to_day,reason,asked_by) values($1,$2,true,today(),today(),'travel',$2)`, [c, st]);
  await t.sql(`insert into consent(institution_id,student_id,purpose_id,answer,by_person) select $1,$2,id,'yes',$2 from consent_purpose where institution_id=$1 limit 1`, [c, st]);
  await t.sql(`insert into notice_read(institution_id,notice_id,person_id) select $1,id,$2 from notice where institution_id=$1 limit 1`, [c, st]);
  await t.sql(`insert into year_move(institution_id,student_id,set_by) values($1,$2,$3)`, [c, st, of]);
  const oth = await t.id('Fatima Ansari', 'riverside'), pay = (await t.sql(`select id from payment where institution_id=$1 and status='paid' limit 1`, [c]))[0].id;
  await t.sql(`insert into money_back(institution_id,student_id,payment_id,kind,amount,reason,asked_by) select institution_id,student_id,id,'cancel',amount,'Wrong entry',$2 from payment where id=$1`, [pay, of]);
  await t.sql(`insert into day_match(institution_id,day,mode,ours,bank,by_person) values($1,today(),'cash',100,100,$2)`, [c, of]);
  await t.sql(`insert into cert_request(institution_id,student_id,type,purpose,asked_by) values($1,$2,'character','Hostel',$2)`, [c, oth]);
  const kl = (await t.sql('select id from class_group where institution_id=$1 order by sort limit 1', [c]))[0].id, su = (await t.sql('select id from subject where institution_id=$1 limit 1', [c]))[0].id;
  const tp = (await t.sql(`insert into template(institution_id,code,kind,title,body,source,starts) values($1,'x','marks','Test rule','{}','none here',today()) returning id`, [c]))[0].id, ex = (await t.sql(`insert into exam(institution_id,class_id,name,made_by) values($1,$2,'Exam',$3) returning id`, [c, kl, of]))[0].id, pp = (await t.sql(`insert into paper(institution_id,exam_id,subject_id,template_id) values($1,$2,$3,$4) returning id`, [c, ex, su, tp]))[0].id;
  await t.sql(`insert into mark values($1,$2,$3,'{}',$4)`, [c, pp, st, of]); await t.sql(`insert into report_note values($1,$2,$3,'{}',$4)`, [c, ex, st, of]); await t.sql(`insert into voice values($1,$2,$3,'student','{}',$3)`, [c, ex, st]); await t.sql(`insert into mark_fix(institution_id,paper_id,student_id,scores,reason,asked_by) values($1,$2,$3,'{}','wrong',$4)`, [c, pp, st, of]);
  const rs = (await t.sql(`insert into result(institution_id,exam_id,student_id,body,by_person) values($1,$2,$3,'{}',$4) returning id`, [c, ex, st, of]))[0].id; await t.sql(`insert into result_seen values($1,$2,$3)`, [c, rs, of]);
  await t.sql(`insert into application_doc(institution_id,application_id,kind,mime,bytes) select institution_id,id,'photo','image/png','x' from application where institution_id=$1 limit 1`, [c]); await t.sql(`insert into exam_entry(institution_id,outside_id,student_id,asked_by) select institution_id,id,$2,$2 from outside_exam where institution_id=$1 limit 1`, [c, st]);
  const ap = (await t.sql(`insert into apt_test(institution_id,class_id,level,day,made_by) values($1,$2,'9',today()+5,$3) returning id`, [c, kl, of]))[0].id; await t.sql(`insert into apt_entry(institution_id,test_id,student_id) values($1,$2,$3)`, [c, ap, st]); await t.sql(`insert into career_pick values($1,$2,'Pilot')`, [c, st]); await t.sql(`insert into career_meeting(institution_id,student_id,asked_by,question) values($1,$2,$2,'What next?')`, [c, st]); await t.sql(`insert into gov_row(institution_id,student_id,data,by_person) values($1,$2,'{}',$3)`, [c, st, of]);
  await t.sql(`insert into hold select $1,id,$2 from lib_book where institution_id=$1 order by title desc limit 1`, [c, st]); await t.sql(`insert into boarding(institution_id,student_id,leg,state,by_person) values($1,$2,'to','on',$3)`, [c, st, of]);
  const cr = (await t.sql('select * from course_result where institution_id=$1 limit 1', [c]))[0]; await t.sql(`insert into exam_allow values($1,$2,$3,'Test reason',$4)`, [c, cr.offering_id, cr.student_id, of]); await t.sql(`insert into exam_change(institution_id,result_id,student_id,kind,asked_by) values($1,$2,$3,'fix',$4)`, [c, cr.id, cr.student_id, of]); await t.sql(`insert into job_entry(institution_id,job_id,student_id,cv_mime,cv) select $1,id,$2,'application/pdf','x' from job where institution_id=$1 limit 1`, [c, st]);
  tables = (await t.sql(`select table_name n from information_schema.columns where table_schema='erp' and column_name='institution_id' order by 1`)).map(r => r.n).filter(n => !AUTH.includes(n));
});
after(() => t.end());
const people: [Role, string | null][] = [['office', 'Meera Kulkarni'], ['teacher', 'Anita Deshmukh'], ['parent', 'Sunita Patil'], ['student', 'Aarav Patil'], ['support', null], ['accounts', 'Kavita Desai'], ['payments', null], ['applicant', null], ['nurse', 'Rekha Pillai'], ['counsellor', 'Arvind Bose'], ['librarian', 'Gita Rane'], ['transport', 'Salim Mulla'], ['warden', 'Gita Rane']];

test('every table that belongs to an institution has row rules', async () => {
  assert.ok(tables.length >= 85, `only ${tables.length} tables found`);
  const r = await t.sql(`select relname n from pg_class where relnamespace='erp'::regnamespace and relkind='r' and relrowsecurity`);
  for (const n of [...tables, 'institution']) assert.ok(r.some(x => x.n === n), `${n} has no row rules`);
  for (const n of tables) assert.ok((await t.sql(`select count(*) n from ${n} where institution_id=$1`, [t.inst.riverside]))[0].n > 0, `${n} has no college row, so this test would prove nothing`);
});
test('the program connection cannot bypass the rules or reach sign-in tables', async () => {
  const r = (await t.sql(`select rolsuper,rolbypassrls from pg_roles where rolname in('erp_app','erp_auth')`)); assert.ok(r.every(x => !x.rolsuper && !x.rolbypassrls));
  for (const n of AUTH) await assert.rejects(t.p.app.query(`select 1 from ${n}`), /permission denied/, n);
  for (const n of ['person_detail', 'student', 'file', 'attendance_mark', 'coaching', 'consent', 'ledger', 'payment', 'ticket_msg']) await assert.rejects(t.p.auth.query(`select 1 from ${n}`), /permission denied/, n);
  await assert.rejects(t.p.app.query('delete from activity_log'), /permission denied/); await assert.rejects(t.p.app.query(`update activity_log set note=''`), /permission denied/);
});
test('without a chosen institution nothing can be read', async () => { for (const n of tables) assert.equal((await t.p.app.query(`select count(*) n from ${n}`)).rows[0].n, 0, n); });
test('no role can read, change, remove or add rows of another institution', async () => {
  for (const [role, name] of people) { const who = { inst: t.inst.sunrise, person: name ? await t.id(name) : null, role };
    for (const n of tables) {
      assert.equal(await asPerson(t.p, who, async q => (await q(`select count(*) n from ${n} where institution_id=$1`, [t.inst.riverside]))[0].n), 0, `${role} reads ${n}`);
      const before = await t.sql(`select md5(string_agg(x::text,'|' order by x::text)) h from ${n} x where institution_id=$1`, [t.inst.riverside]);
      for (const s of [`update ${n} set institution_id=institution_id where institution_id=$1`, `delete from ${n} where institution_id=$1`]) await asPerson(t.p, who, q => q(s, [t.inst.riverside])).catch(e => assert.match(e.message, /permission denied/, `${role} ${n}`));
      assert.deepEqual(await t.sql(`select md5(string_agg(x::text,'|' order by x::text)) h from ${n} x where institution_id=$1`, [t.inst.riverside]), before, `${role} changed ${n}`);
      const gen = n === 'activity_log' ? [] : (await t.sql(`select column_name c from information_schema.columns where table_schema='erp' and table_name=$1 order by ordinal_position`, [n])).map(r => r.c);
      // The database fills some columns itself and stops earlier with another message, so the right to add is checked directly there.
      const own = (await t.sql(`select 1 from information_schema.columns where table_schema='erp' and table_name=$1 and (is_generated='ALWAYS' or identity_generation='ALWAYS')`, [n])).length;
      if (own && gen.length) assert.equal((await t.sql(`select has_table_privilege('erp_app','erp.${n}','insert') p`))[0].p, false, `${n} can be added to`);
      else if (gen.length) { const row = (await t.sql(`select to_jsonb(x) j from ${n} x where institution_id=$1 limit 1`, [t.inst.riverside]))[0].j; if ('id' in row) row.id = crypto.randomUUID();
        await assert.rejects(asPerson(t.p, who, q => q(`insert into ${n} select * from jsonb_populate_record(null::${n},$1)`, [JSON.stringify(row)])), /row-level security|permission denied/, `${role} adds to ${n}`); }
    } }
});
test('a row cannot point at a person of another institution', async () => {
  const st = await t.id('Nikhil Patil', 'riverside'), who = { inst: t.inst.sunrise, person: await t.id('Meera Kulkarni'), role: 'office' as Role };
  await assert.rejects(asPerson(t.p, who, q => q(`insert into family_link(institution_id,student_id,guardian_id,relation) values($1,$2,$2,'x')`, [t.inst.sunrise, st])), /foreign key/);
});
test('screens: every address with another institution\'s id is refused, for every role', async () => {
  const ids = new Set<string>(); for (const n of tables) if ((await t.sql(`select 1 from information_schema.columns where table_schema='erp' and table_name=$1 and column_name='id' and data_type='uuid'`, [n])).length) ids.add((await t.sql(`select id from ${n} where institution_id=$1 limit 1`, [t.inst.riverside]))[0].id);
  ids.add(await t.id('Nikhil Patil', 'riverside')); for (const n of ['checkup', 'visit', 'record', 'talk']) ids.add((await t.sql(`select id from health.${n} where institution_id=$1 limit 1`, [t.inst.riverside]))[0].id);
  const sum = async () => JSON.stringify(await Promise.all(tables.map(n => t.sql(`select '${n}' n,md5(string_agg(x::text,'|' order by x::text)) h from ${n} x where institution_id=$1`, [t.inst.riverside]))));
  const was = await sum(); let tried = 0;
  const b: [string, Browser][] = [['office', await signIn(t.url, '9000000001')], ['teacher', await signIn(t.url, '9000000003')], ['parent', await signIn(t.url, '9000000101', 'Parent', 'Sunrise')], ['student', await signIn(t.url, '1001.sunrise')], ['accounts', await signIn(t.url, '9000000009')], ['nurse', await signIn(t.url, '9000000021')], ['counsellor', await signIn(t.url, '9000000022')], ['librarian', await signIn(t.url, '9000000023')], ['transport', await signIn(t.url, '9000000024')]];
  const fill = { ok: '1', note: 'x', reason: 'test reason', field: 'address', value: 'Changed here', g_name: 'New Person', relation: 'Father', g_mobile: '9000000777', view: '1', class: '', doc: 'Passport', person: [...ids].at(-1)!, mobile: '9000000778', kind: 'sports', subject: 'Tennis', centre: 'Club', day1: '1', from_time: '06:00', to_time: '07:00', title: 'New title', body: 'New wording here', seats: '30', teacher: [...ids][0], answer: 'yes', student: [...ids].at(-1)!, purpose: [...ids][0], amount: '100', mode: 'cash', ref: '', day: '2026-12-01', due: '2027-01-01', once: crypto.randomUUID(), why: 'test reason', pct: '10', name: 'Test fee', type: 'bonafide', do: 'offer', done: '', by: '2027-12-01', starts: '2027-01-01', source: 'test source', grades: '33 P\n0 F', pass: '33', o0: '100', m0: '100', due_on: '2027-12-01', question: 'What next?', reply: '', time: '10:00', number: '1', result: 'x', apaar: '123412341234', sure: '1', job: 'Pilot', code: 'X1', lec: '30', pr: '0', rule: [...ids][0], till: '2027-01-01', i: '10', e: '40', hostel: 'River House', from: '2027-01-01', beds: '2', phone: '9000000777', company: 'Test', last: '2027-01-01', open: '0', agree: '1', n: '5', price: '10', stock: '1', copies: '3', who: '1001', lost: '', vehicle: '', on: '1', pick_time: '07:00', drop: '15:00', stop: [...ids][0], problem: 'Fever', care: 'Rest', outcome: 'class', to: 'fixed', h: '150', w: '40', left: '6/6', right: '6/6', teeth: 'Healthy', ears: 'Normal', leg: 'to', days: '14', max: '2', fine: '1', pick: [...ids][0] + '|', r0: '1' };
  const jobs = b.flatMap(([role, w]) => routes.filter(r => Array.isArray(r.access) && r.path.includes(':id')).flatMap(r => [...ids].map(id => async () => {
    const path = r.path.replace(':id', id), x = r.method === 'GET' ? await w.go(path) : await w.post(path, fill); tried++;
    assert.ok(x.status >= 400 && x.status < 500, `${role} ${r.method} ${path} gave ${x.status} ${x.text.slice(-250)}`); assert.ok(!/Nikhil|Fatima|Prakash/.test(x.text), `${role} ${path} shows a college name`);
  }))); let at = 0; await Promise.all(Array.from({ length: 8 }, async () => { while (at < jobs.length) await jobs[at++](); }));
  assert.equal(await sum(), was, 'college data changed'); assert.ok(tried > 1000, String(tried)); console.log(`   ${tried} cross-institution requests refused`);
});
test('screens: every address refuses roles that are not on its list', async () => {
  const all: [string, Browser][] = [['office', await signIn(t.url, '9000000001')], ['teacher', await signIn(t.url, '9000000003')], ['parent', await signIn(t.url, '9000000101', 'Parent', 'Sunrise')], ['student', await signIn(t.url, '1001.sunrise')], ['accounts', await signIn(t.url, '9000000009')], ['nurse', await signIn(t.url, '9000000021')], ['counsellor', await signIn(t.url, '9000000022')], ['librarian', await signIn(t.url, '9000000023')], ['transport', await signIn(t.url, '9000000024')]]; let n = 0;
  for (const [role, w] of all) for (const r of routes) { if (r.access === 'open' || r.access === 'account' || (Array.isArray(r.access) && r.access.includes(role as Role))) continue; n++;
    const path = r.path.replace(':id', await t.id('Diya Nair')), x = r.method === 'GET' ? await w.go(path) : await w.post(path); assert.equal(x.status, 403, `${role} ${r.method} ${r.path}`); }
  const out = new (all[0][1].constructor as any)(t.url) as Browser; for (const r of routes.filter(r => r.access !== 'open')) { const x = r.method === 'GET' ? await out.go(r.path.replace(':id', crypto.randomUUID())) : await out.post(r.path.replace(':id', crypto.randomUUID())); assert.ok(x.status === 403 || (x.status === 303 && x.to === '/login'), `signed out ${r.method} ${r.path} gave ${x.status}`); n++; }
  console.log(`   ${n} wrong-role requests refused`);
});
test('inside one institution the database itself also limits each role', async () => {
  const w = async (role: Role, name: string) => ({ inst: t.inst.sunrise, person: await t.id(name), role }), aarav = await t.id('Aarav Patil');
  const [teacher, parent, student] = [await w('teacher', 'Anita Deshmukh'), await w('parent', 'Sunita Patil'), await w('student', 'Aarav Patil')];
  // null means the database refused the command outright
  const rows = (who: any, q: string, v: unknown[] = []) => asPerson(t.p, who, async x => (await x(q + ' returning 1', v)).length).catch(e => { assert.match(e.message, /permission denied|row-level/); return 0; });
  for (const who of [teacher, parent, student]) {
    assert.equal(await rows(who, `update attendance_mark set mark='P'`), 0, `${who.role} edits past marks`);
    for (const q of [`update person set full_name='x'`, `update student set id_seen='x'`, `update family_link set may_view=true`, `delete from holiday`, `update class_group set seats=1`, `update enrolment set ended=today()`]) assert.equal(await rows(who, q), 0, `${who.role}: ${q}`);
    await assert.rejects(asPerson(t.p, who, q => q(`select set_field($1,'address','x')`, [aarav])), /Only the office/);
  }
  assert.ok((await asPerson(t.p, teacher, q => q('select 1 from attendance_mark'))).length > 0, 'the teacher can read marks, so the check above means something');
  await assert.rejects(asPerson(t.p, parent, q => q(`insert into notice(institution_id,title,body,audience,by_person) values($1,'xxx','xxx','all',$2)`, [t.inst.sunrise, parent.person])), /row-level/);
  await assert.rejects(asPerson(t.p, teacher, q => q(`insert into notice(institution_id,title,body,audience,by_person) values($1,'xxx','xxx','all',$2)`, [t.inst.sunrise, teacher.person])), /row-level/);
});
