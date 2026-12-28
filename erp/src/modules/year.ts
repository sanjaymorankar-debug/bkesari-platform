// Moving every class to a new year: prepare classes, plan each student, then start the year in one step.
import { UserError, type Row } from '../db.ts';
import { f, get, one, postTo, type Ctx } from '../http.ts';
import { check, day, field, html, post, table, today } from '../ui.ts';
import { className } from './students.ts';

const LEAVE = 'leave';
async function years(c: Ctx) {
  const cur = (await c.q('select * from academic_year where current'))[0], next = cur && (await c.q('select * from academic_year where not current and starts>$1 order by starts limit 1', [cur.starts]))[0];
  return { cur, next };
}
const classesOf = (c: Ctx, year: string) => c.q(`select c.*,${className} t from class_group c where year_id=$1 order by c.sort,c.name,c.division`, [year]);
/** Class 9 A goes to Class 10 A. Nothing is suggested when there is no clear next class. */
export function nextClass(name: string, division: string, list: Row[]): string {
  const up = name.replace(/\d+(?!.*\d)/, n => String(Number(n) + 1)); if (up === name) return '';
  const to = list.filter(x => x.name.toLowerCase() === up.toLowerCase()); return (to.find(x => x.division === division) ?? (to.length === 1 ? to[0] : undefined))?.id ?? '';
}
/** Everything that must be put right before the year can start. */
async function problems(c: Ctx, cur: string, next: string): Promise<string[]> {
  const un = await c.q(`select ${className} t,count(*) n from enrolment e join class_group c on c.id=e.class_id left join year_move m on m.student_id=e.student_id left join class_group k on k.id=m.to_class where e.ended is null and c.year_id=$1 and (m.student_id is null or (m.to_class is not null and k.year_id<>$2)) group by c.id,c.name,c.division,c.sort order by c.sort,c.division`, [cur, next]);
  const full = await c.q(`select ${className} t,c.seats,count(*) n from year_move m join class_group c on c.id=m.to_class join enrolment e on e.student_id=m.student_id and e.ended is null join class_group o on o.id=e.class_id and o.year_id=$1 group by c.id,c.name,c.division,c.seats having count(*)>c.seats`, [cur]);
  return [...un.map(x => `${x.t}: ${x.n} ${x.n === 1 ? 'student is' : 'students are'} not planned.`), ...full.map(x => `${x.t} in the new year: ${x.n} students planned, but only ${x.seats} seats.`)];
}

get('/year', ['office'], async c => {
  const { cur, next } = await years(c);
  if (!cur) return { title: 'New year', body: html`<p>No current academic year is set.</p>` };
  if (!next) return { title: 'New year', body: html`<p>The current year is <b>${cur.name}</b>, until ${day(cur.ends)}. Add the next year first.</p>${post(c, '/setup/year', html`<input type="hidden" name="back" value="year">${field('Name', 'name', { hint: 'For example 2027-28' })}${field('Starts', 'starts', { type: 'date' })}${field('Ends', 'ends', { type: 'date' })}`, 'Add year', { cls: 'stack' })}` };
  const old = await c.q(`select c.id,${className} t,count(e.id) n,count(m.student_id) p,count(m.student_id) filter(where m.to_class is null) l from class_group c left join enrolment e on e.class_id=c.id and e.ended is null left join year_move m on m.student_id=e.student_id where c.year_id=$1 group by c.id,c.name,c.division,c.sort,c.seats order by c.sort,c.name,c.division`, [cur.id]);
  const neu = await c.q(`select c.id,${className} t,c.seats,count(e.id) n from class_group c left join year_move m on m.to_class=c.id left join enrolment e on e.student_id=m.student_id and e.ended is null where c.year_id=$1 group by c.id,c.name,c.division,c.sort,c.seats order by c.sort,c.name,c.division`, [next.id]);
  const bad = await problems(c, cur.id, next.id);
  return { title: `Move from ${cur.name} to ${next.name}`, body: html`<p>Nothing changes for teachers and families until you start the new year in step 3.</p>
  <h2>1. Classes in ${next.name}</h2>${neu.length ? table(['Class', 'Seats', 'Students planned', ''], neu.map(x => [x.t, x.seats, x.n, html`<a href="/classes/${x.id}" aria-label="Change ${x.t} in ${next.name}">Change</a>`])) : html`<p>Copy this year’s classes with their seats, class teachers and subjects. You can change them afterwards.</p>${post(c, '/year/prepare', '', 'Copy the classes')}`}
  ${neu.length ? html`<h3>Add another class to ${next.name}</h3>${post(c, '/classes', html`<input type="hidden" name="year" value="${next.id}"><div class="grid">${field('Class or course', 'name')}${field('Division', 'division', { value: 'A', attrs: 'maxlength="10"' })}${field('Seats', 'seats', { type: 'number', value: 40, attrs: 'min="1" max="500"' })}</div>`, 'Add class', { alt: true })}
  <h2>2. Where each student goes</h2>${table(['Class now', 'Students', 'Planned', 'Leaving', ''], old.map(x => [x.t, x.n, x.p, x.l, x.n ? html`<a href="/year/${x.id}" aria-label="Plan ${x.t}">Plan</a>` : '']))}
  <h2>3. Start ${next.name}</h2>${bad.length ? html`<p>Put these right first:</p><ul>${bad.map(b => html`<li>${b}</li>`)}</ul>` : html`
  ${today() < next.starts ? html`<p class="note">${next.name} starts on ${day(next.starts)}. If you start it now, attendance and timetables move to the new classes today.</p>` : ''}
  <p>All students move at once. Their old class stays in the history. New roll numbers follow the order of names. <b>There is no undo button.</b></p>
  ${post(c, '/year/start', html`<input type="hidden" name="next" value="${next.id}">${check('Keep this year’s timetable as a starting point', 'keep', true)}${check(`I have checked the plan. Start ${next.name} now.`, 'sure')}`, `Start ${next.name}`)}`}` : ''}` };
});
postTo('/year/prepare', ['office'], async c => {
  const { cur, next } = await years(c); if (!cur || !next) throw new UserError('Add the next year first.');
  await c.q('insert into class_group(institution_id,year_id,name,division,seats,lead_id,sort) select c.institution_id,$2,c.name,c.division,c.seats,p.id,c.sort from class_group c left join person p on p.id=c.lead_id and p.active where c.year_id=$1 on conflict do nothing', [cur.id, next.id]);
  await c.q('insert into teaching(institution_id,class_id,subject_id,teacher_id) select t.institution_id,n.id,t.subject_id,t.teacher_id from teaching t join class_group o on o.id=t.class_id and o.year_id=$1 join class_group n on n.year_id=$2 and n.name=o.name and n.division=o.division join person p on p.id=t.teacher_id and p.active on conflict do nothing', [cur.id, next.id]);
  return { to: '/year', flash: 'Classes copied. Now plan where each student goes.' };
});

async function plan(c: Ctx) {
  const { cur, next } = await years(c), k = await one(c, `select c.*,${className} t from class_group c join academic_year y on y.id=c.year_id and y.current where c.id=$1`, c.params);
  if (!next) throw new UserError('Add the next year first.'); const to = await classesOf(c, next.id); if (!to.length) throw new UserError('Copy the classes first.');
  const st = await c.q('select p.id,p.full_name,e.roll_no,m.student_id is not null planned,m.to_class from enrolment e join person p on p.id=e.student_id left join year_move m on m.student_id=p.id where e.class_id=$1 and e.ended is null order by e.roll_no', c.params);
  return { cur, next, k, to, st, opts: [...to.map(x => [x.id, x.t] as [string, string]), [LEAVE, 'Leaving, no class'] as [string, string]] };
}
get('/year/:id', ['office'], async c => {
  const { next, k, to, st, opts } = await plan(c);
  return { title: `Plan ${k.t} for ${next.name}`, body: html`<p><a href="/year">Back to all classes</a></p>
  <h2>Everyone in this class</h2>${post(c, `/year/${k.id}`, field('Goes to', 'all', { options: opts, blank: 'Choose', value: nextClass(k.name, k.division, to) }), `Set for all ${st.length}`, { cls: 'stack' })}
  <h2>One by one</h2><p>Change only the students who repeat, change division or leave.</p>${post(c, `/year/${k.id}`, html`<div class="grid">${st.map(s => field(`${s.roll_no}. ${s.full_name}`, 's_' + s.id, { options: opts, blank: 'Not decided', required: false, value: !s.planned ? '' : s.to_class ?? LEAVE }))}</div>`, 'Save')}` };
});
postTo('/year/:id', ['office'], async c => {
  const { k, st, opts } = await plan(c), all = f(c, 'all'), set = st.map(s => [s.id, all || f(c, 's_' + s.id)]);
  if (set.some(x => x[1] && !opts.some(o => o[0] === x[1]))) throw new UserError('Choose a class of the new year.');
  const yes = set.filter(x => x[1]), no = set.filter(x => !x[1]).map(x => x[0]);
  await c.q('delete from year_move where student_id=any($1::uuid[])', [no]);
  await c.q('insert into year_move(institution_id,student_id,to_class,set_by) select $1,u.s,u.k,$2 from unnest($3::uuid[],$4::uuid[]) u(s,k) on conflict(institution_id,student_id) do update set to_class=excluded.to_class,set_by=excluded.set_by,set_at=now()', [c.who!.inst, c.who!.person, yes.map(x => x[0]), yes.map(x => x[1] === LEAVE ? null : x[1])]);
  return { to: all ? `/year/${k.id}` : '/year', flash: `Plan saved for ${k.t}.` };
});

postTo('/year/start', ['office'], async c => {
  if (!f(c, 'sure')) throw new UserError('Tick the box to say you have checked the plan.');
  // Locks: a second click, or a student added meanwhile, has to wait and then sees the new year.
  await c.q('select 1 from academic_year order by id for update');
  const { cur, next } = await years(c); if (!cur || !next || next.id !== f(c, 'next')) throw new UserError('This page is out of date. Open New year again.');
  await c.q('select 1 from class_group where year_id=any($1::uuid[]) order by id for update', [[cur.id, next.id]]);
  await c.q('delete from year_move m where not exists(select 1 from enrolment e join class_group k on k.id=e.class_id where e.student_id=m.student_id and e.ended is null and k.year_id=$1)', [cur.id]);
  const bad = await problems(c, cur.id, next.id); if (bad.length) throw new UserError(bad.join(' '));
  await c.q('update academic_year set current=false where id=$1', [cur.id]); await c.q('update academic_year set current=true where id=$1', [next.id]);
  await c.q('update enrolment e set ended=today() from class_group k where k.id=e.class_id and k.year_id=$1 and e.ended is null', [cur.id]);
  await c.q('insert into enrolment(institution_id,student_id,class_id,roll_no) select m.institution_id,m.student_id,m.to_class,row_number() over(partition by m.to_class order by lower(p.full_name),m.student_id) from year_move m join person p on p.id=m.student_id where m.to_class is not null', []);
  // A lesson is kept only where the new class still has the same subject and teacher.
  if (f(c, 'keep')) await c.q('update timetable_slot s set class_id=n.id from class_group o,class_group n,teaching t where o.id=s.class_id and o.year_id=$1 and n.year_id=$2 and n.name=o.name and n.division=o.division and t.class_id=n.id and t.subject_id=s.subject_id and t.teacher_id=s.teacher_id', [cur.id, next.id]);
  await c.q('delete from timetable_slot s using class_group o where o.id=s.class_id and o.year_id=$1', [cur.id]);
  const n = (await c.q('select count(*) n,count(to_class) k from year_move'))[0]; await c.q('delete from year_move');
  await c.q('select log_view($1,$2,$3)', ['academic_year', next.id, `started ${next.name}`]);
  return { to: '/classes', flash: `${next.name} has started. ${n.k} students moved to new classes, and ${n.n - n.k} left.` };
});
