import { asPerson, type Pools, type Q, type Who } from './db.ts';
import { giveLogin, hashPassword } from './auth.ts';
import { addStudent } from './modules/students.ts';
import { newInstitution } from './modules/office.ts';
import { PASSWORD } from './samples.ts';
import { today, weekday } from './ui.ts';
import { topUp } from './topup.ts';

/** Fills an empty database with two invented institutions. */
export async function seed(p: Pools) {
  const h = await hashPassword(PASSWORD), ready = (logins: string[]) => p.auth.query('update account set password_hash=$2,must_change=false where login=any($1)', [logins, h]);
  await p.auth.query('insert into account(login,password_hash,is_platform) values($1,$2,true)', ['9000000900', h]);
  const add = (d: number) => { const x = new Date(today() + 'T00:00:00Z'); x.setUTCDate(x.getUTCDate() + d); return x.toISOString().slice(0, 10); };
  const born = (age: number, n: number) => `${Number(today().slice(0, 4)) - age}-${String(n % 9 + 1).padStart(2, '0')}-${String(n * 3 % 27 + 1).padStart(2, '0')}`;
  async function place(x: { name: string; kind: string; board: string; city: string; code: string; base: number; staff: string[]; classes: [string, string][]; subjects: string[]; students: [string, string, string, number][]; age: number; adm: number }) {
    const { inst, id: office } = await newInstitution(p, { name: x.name, kind: x.kind, board: x.board, city: x.city, code: x.code, person: x.staff[0], mobile: String(9000000000 + x.base) }), who: Who = { inst, person: office, role: 'office' };
    const r = await asPerson(p, who, async q => {
      const staff = [office]; for (const [i, n] of x.staff.slice(1).entries()) { const id = (await q(`insert into person(institution_id,full_name,kind,job) values($1,$2,'staff',$3) returning id`, [inst, n, i === 0 ? 'Office' : 'Teacher']))[0].id; await q('insert into person_detail(institution_id,person_id,mobile) values($1,$2,$3)', [inst, id, String(9000000001 + x.base + i)]); staff.push(id); }
      const y = (await q('select id from academic_year'))[0].id, cl: string[] = [], sub: string[] = [];
      for (const [i, [n, d]] of x.classes.entries()) cl.push((await q('insert into class_group(institution_id,year_id,name,division,seats,lead_id,sort) values($1,$2,$3,$4,30,$5,$6) returning id', [inst, y, n, d, staff[2 + i % (staff.length - 2)], i]))[0].id);
      for (const s of x.subjects) sub.push((await q('insert into subject(institution_id,name) values($1,$2) returning id', [inst, s]))[0].id);
      for (const [i, k] of cl.entries()) for (const [j, s] of sub.entries()) { const t = staff[2 + (i + j) % (staff.length - 2)]; if (i < 2) await q('insert into teaching(institution_id,class_id,subject_id,teacher_id) values($1,$2,$3,$4)', [inst, k, s, t]);
        if (i < 2) for (const d of [1, 2, 3, 4, 5, 6]) await q('insert into timetable_slot(institution_id,class_id,weekday,period,subject_id,teacher_id,room) values($1,$2,$3,$4,$5,$6,$7)', [inst, k, d, j + 1, s, t, `Room ${i + 1}`]); }
      const c = { q, who }, st: string[] = [];
      for (const [i, [n, g, parent, mob]] of x.students.entries()) st.push(await addStudent(c, { full_name: n, admission_no: String(x.adm + i), dob: born(x.age, i), gender: g, class_id: cl[i % 2], roll_no: 0, mobile: x.kind === 'college' ? String(9000000201 + i) : '', address: `${12 + i}, Lake Road, ${x.city}`, g_name: parent, relation: i % 2 ? 'Father' : 'Mother', g_mobile: String(mob), started: add(-60) }));
      for (const [d, n] of [['01-26', 'Republic Day'], ['08-15', 'Independence Day'], ['10-02', 'Gandhi Jayanti']]) await q('insert into holiday(institution_id,day,name) values($1,$2,$3)', [inst, `${Number(today().slice(0, 4)) + (d < today().slice(5) ? 1 : 0)}-${d}`, n]);
      await q(`insert into notice(institution_id,title,body,audience,by_person) values($1,'Parent and teacher meeting','The meeting is on Saturday from 9 am to 12 noon. Please bring the student diary.','all',$2),($1,'Staff meeting','Staff meet in the library at 3 pm on Friday.','staff',$2)`, [inst, office]);
      return { staff, cl, sub, st };
    });
    for (const [i, id] of r.staff.entries()) await giveLogin(p, inst, id, i < 2 ? 'office' : 'teacher', String(9000000000 + x.base + i), true);
    await ready(r.staff.map((_, i) => String(9000000000 + x.base + i)));
    return { inst, who, ...r };
  }
  const s = await place({ name: 'Sunrise Public School', kind: 'school', board: 'CBSE', city: 'Pune', code: 'sunrise', base: 1, age: 14, adm: 1001, staff: ['Meera Kulkarni', 'Joseph Pinto', 'Anita Deshmukh', 'Farhan Shaikh', 'Lakshmi Iyer'], classes: [['Class 9', 'A'], ['Class 9', 'B'], ['Class 10', 'A']], subjects: ['English', 'Mathematics', 'Science', 'Social Science', 'Hindi'],
    students: [['Aarav Patil', 'Male', 'Sunita Patil', 9000000101], ['Diya Nair', 'Female', 'Ramesh Nair', 9000000102], ['Kabir Khan', 'Male', 'Ayesha Khan', 9000000103], ['Ananya Rao', 'Female', 'Vikram Rao', 9000000104], ['Rohan Joshi', 'Male', 'Neha Joshi', 9000000105], ['Sara Fernandes', 'Female', 'Paul Fernandes', 9000000106], ['Ishaan Gupta', 'Male', 'Pooja Gupta', 9000000107], ['Tara Singh', 'Female', 'Harjit Singh', 9000000108]] });
  const u = await place({ name: 'Riverside College', kind: 'college', board: 'University affiliated', city: 'Nashik', code: 'riverside', base: 11, age: 19, adm: 5001, staff: ['Prakash Menon', 'Leela Thomas', 'Sanjana Bhat', 'Imran Qureshi'], classes: [['B.Com Semester 1', 'A'], ['B.Sc Semester 1', 'A']], subjects: ['Accounting', 'Economics', 'Statistics', 'Environmental Studies'],
    students: [['Nikhil Patil', 'Male', 'Sunita Patil', 9000000101], ['Fatima Ansari', 'Female', 'Salim Ansari', 9000000112], ['Vivek More', 'Male', 'Asha More', 9000000113], ['Grace Dsouza', 'Female', 'Alan Dsouza', 9000000114]] });
  // sign-ins for families and students
  await asPerson(p, s.who, async q => { for (const [i, id] of s.st.entries()) await giveLogin(p, s.inst, id, 'student', `${1001 + i}.sunrise`, true); for (const g of await q(`select l.guardian_id id,d.mobile m from family_link l join person_detail d on d.person_id=l.guardian_id`)) await giveLogin(p, s.inst, g.id, 'parent', g.m, false); });
  await ready(s.st.map((_, i) => `${1001 + i}.sunrise`));
  await asPerson(p, u.who, async q => { for (const [i, id] of u.st.entries()) await giveLogin(p, u.inst, id, 'student', String(9000000201 + i), false); for (const g of await q(`select l.guardian_id id,d.mobile m from family_link l join person_detail d on d.person_id=l.guardian_id`)) await giveLogin(p, u.inst, g.id, 'parent', g.m, false); });
  // some past attendance, one request, coaching
  const past = async (x: typeof s, q: Q, period: number, sub: string | null) => { for (let d = -14; d < 0; d++) { const day = add(d); if (weekday(day) === 7) continue; for (const [k, cl] of x.cl.slice(0, 2).entries()) { const sh = (await q('insert into attendance_sheet(institution_id,class_id,day,period,subject_id,taken_by) values($1,$2,$3,$4,$5,$6) returning id', [x.inst, cl, day, period, sub, x.who.person]))[0].id; for (const [i, id] of x.st.entries()) if (i % 2 === k) await q('insert into attendance_mark values($1,$2,$3,$4)', [x.inst, sh, id, (i * 5 - d) % 11 === 0 ? 'A' : (i - d) % 9 === 0 ? 'L' : 'P']); } } };
  await asPerson(p, s.who, q => past(s, q, 0, null)); await asPerson(p, u.who, q => past(u, q, 1, u.sub[0]));
  const mum = (await asPerson(p, s.who, q => q('select guardian_id g from family_link where student_id=$1', [s.st[0]])))[0].g;
  await asPerson(p, { inst: s.inst, person: mum, role: 'parent' }, async q => {
    await q(`insert into coaching(institution_id,student_id,kind,subject,centre,coach,coach_phone,place,days,from_time,to_time,started,updated_by) values($1,$2,'education','Mathematics','Bright Path Classes','Mr Kale','9000000301','FC Road','{1,3,5}','17:00','18:30',$3,$4),($1,$2,'sports','Cricket','City Cricket Academy','Ms Rane','9000000302','Nehru Stadium','{2,6}','06:30','08:00',$3,$4)`, [s.inst, s.st[0], add(-50), mum]);
    await q(`insert into change_request(institution_id,student_id,field,old_value,new_value,reason,asked_by) select $1,$2,'address',address,'7, Hill View, Pune','We moved to a new house',$3 from person_detail where person_id=$2`, [s.inst, s.st[0], mum]);
    await q(`insert into leave_request(institution_id,person_id,student,from_day,to_day,reason,asked_by) values($1,$2,true,$3,$3,'Family function',$4)`, [s.inst, s.st[0], add(3), mum]); });
  await topUp(p);
}
