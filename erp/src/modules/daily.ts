import { UserError } from '../db.ts';
import { ALL, HELPERS, f, get, one, postTo, type Ctx } from '../http.ts';
import { check, day, DAYS, facts, field, html, more, post, table, tag, today, weekday, when, Html } from '../ui.ts';
import { date } from '../rules.ts';
import { rs } from './fees.ts';
import { classes, className, myStudents, seq, verdict } from './students.ts';

const inst = (c: Ctx) => one(c, 'select * from institution');
const addDays = (d: string, n: number) => { const x = new Date(d + 'T00:00:00Z'); x.setUTCDate(x.getUTCDate() + n); return x.toISOString().slice(0, 10); };
async function closed(c: Ctx, d: string): Promise<string> {
  const h = (await c.q('select name from holiday where day=$1', [d]))[0]; if (h) return `Holiday: ${h.name}`;
  return (await inst(c)).work_days.includes(weekday(d)) ? '' : `${DAYS[weekday(d)]} is not a working day`;
}

// ---------- attendance ----------
get('/attendance', ALL, async c => {
  const role = c.who!.role, i = await inst(c);
  if (role === 'parent' || role === 'student') { const s = await myStudents(c);
    return { title: 'Attendance', body: html`${s.length ? '' : html`<p>No student record is open to you.</p>`}${await seq(s, async x => {
      const m = await c.q(`select s.day::text,s.period,k.mark,b.name sub from attendance_mark k join attendance_sheet s on s.id=k.sheet_id left join subject b on b.id=s.subject_id where k.student_id=$1 order by s.day desc,s.period limit 60`, [x.id]);
      const t = (await c.q('select * from year_marks($1)', [x.id]))[0], pc = t.n ? Math.round(t.ok * 100 / t.n) : null;
      return html`<h2>${x.full_name}</h2>${pc == null ? html`<p>No attendance taken yet.</p>` : html`<p class="big">${pc}%</p><p>Present ${t.ok} of ${t.n} ${i.kind === 'college' ? 'classes' : 'days'} this year. ${pc < i.min_attendance ? html`<b class="err">Below the ${i.min_attendance}% needed.</b>` : `At least ${i.min_attendance}% is needed.`}</p>${table(i.kind === 'college' ? ['Date', 'Period', 'Subject', 'Mark'] : ['Date', 'Day', 'Mark'], m.map(r => i.kind === 'college' ? [day(r.day), r.period, r.sub ?? '', tag(r.mark)] : [day(r.day), DAYS[weekday(r.day)], tag(r.mark)]))}`}`; })}` }; }
  const cl = await classes(c, true), k = c.url.searchParams.get('class') || cl[0]?.[0] || '', d = date(c.url.searchParams.get('day') || today()), college = i.kind === 'college', per = college ? Math.min(i.periods, Math.max(1, Number(c.url.searchParams.get('period')) || 1)) : 0;
  const pick = html`<form method="get" class="grid">${field('Class', 'class', { options: cl, value: k })}${field('Date', 'day', { type: 'date', value: d, attrs: `max="${today()}"` })}${college ? field('Period', 'period', { options: Array.from({ length: i.periods }, (_, n) => [String(n + 1), `Period ${n + 1}`]), value: per }) : ''}<p><button class="alt">Open</button></p></form>`;
  if (!cl.length) return { title: 'Attendance', body: html`<p>${role === 'office' ? 'Add a class first, under Setup.' : 'No class is given to you yet. Ask the office.'}</p>` };
  if (!cl.some(x => x[0] === k)) throw new UserError('Choose one of your classes.');
  const no = d > today() ? 'This date is in the future' : await closed(c, d);
  if (no) return { title: 'Attendance', body: html`${pick}<p class="note">${no}. No attendance is taken.</p>` };
  const sh = (await c.q('select s.*,p.full_name from attendance_sheet s left join person p on p.id=s.taken_by where class_id=$1 and day=$2 and period=$3', [k, d, per]))[0];
  const st = await c.q(`select p.id,p.full_name,e.roll_no,on_leave(p.id,$2) lv,(select mark from attendance_mark m where m.student_id=p.id and m.sheet_id=$3) mark from enrolment e join person p on p.id=e.student_id where e.class_id=$1 and e.started<=$2 and (e.ended is null or e.ended>$2) order by e.roll_no`, [k, d, sh?.id ?? null]);
  const sub = college ? (await c.q('select subject_id from timetable_slot where class_id=$1 and weekday=$2 and period=$3', [k, weekday(d), per]))[0]?.subject_id : null;
  const locked = role === 'teacher' && d !== today();
  const n = (x: string) => st.filter(s => s.mark === x).length;
  return { title: 'Attendance', body: html`${pick}<h2>${cl.find(x => x[0] === k)![1]}, ${day(d)}${college ? `, period ${per}` : ''}</h2>
  ${sh ? html`<p>Taken by ${sh.full_name}, ${when(sh.taken_at)}. Present ${n('P')}, late ${n('L')}, absent ${n('A')}, on leave ${n('E')}.</p>` : html`<p><b>Not taken yet.</b></p>`}
  ${locked ? html`<p class="note">Teachers can mark or correct only today’s attendance. Ask the office to correct an earlier day.</p>${table(['Roll no.', 'Name', 'Mark'], st.map(s => [s.roll_no, s.full_name, s.mark ? tag(s.mark) : 'Not marked']))}` : !st.length ? html`<p>No students are in this class.</p>` : post(c, '/attendance', html`<input type="hidden" name="class" value="${k}"><input type="hidden" name="day" value="${d}"><input type="hidden" name="period" value="${per}">
    ${college ? field('Subject', 'subject', { options: (await c.q('select b.id,b.name from teaching t join subject b on b.id=t.subject_id where t.class_id=$1 order by b.name', [k])).map(x => [x.id, x.name]), value: sh?.subject_id ?? sub ?? '', blank: 'Choose' }) : ''}
    <p><button type="button" class="alt" data-all="P">Mark everyone present</button></p>
    <div class="marks">${st.map(s => { const v = s.mark ?? (s.lv ? 'E' : ''); return html`<fieldset class="item"><legend class="hid">${s.roll_no}. ${s.full_name}</legend><div aria-hidden="true"><b>${s.roll_no}. ${s.full_name}</b>${s.lv ? html` <small class="soft">on approved leave</small>` : ''}</div><div>${([['P', 'Present'], ['A', 'Absent'], ['L', 'Late'], ['E', 'Leave']]).map(([m, t]) => html`<label><input type="radio" name="m_${s.id}" value="${m}" required${v === m ? new Html(' checked') : ''}> ${t}</label>`)}</div></fieldset>`; })}</div>
    ${sh && (role === 'office') ? field('Reason for correcting', 'why', { required: d !== today() }) : ''}`, sh ? 'Save correction' : 'Save attendance')}` };
});
postTo('/attendance', ['office', 'teacher'], async c => {
  const k = f(c, 'class'), d = date(f(c, 'day')), i = await inst(c), per = i.kind === 'college' ? Number(f(c, 'period')) : 0, why = f(c, 'why', { max: 300 });
  if (per < 0 || per > i.periods || !Number.isInteger(per)) throw new UserError('Choose a period.');
  if (d > today()) throw new UserError('Attendance cannot be taken for a future date.');
  const no = await closed(c, d); if (no) throw new UserError(`${no}. No attendance is taken.`);
  if (c.who!.role === 'teacher' && d !== today()) throw new UserError('Teachers can mark only today’s attendance. Ask the office.');
  const sub = i.kind === 'college' ? f(c, 'subject', { need: 'Subject' }) : null;
  const st = await c.q('select student_id id from enrolment where class_id=$1 and started<=$2 and (ended is null or ended>$2)', [k, d]);
  if (!st.length) throw new UserError('No students are in this class.');
  const marks = st.map(s => [s.id, f(c, 'm_' + s.id)]); if (marks.some(m => !['P', 'A', 'L', 'E'].includes(m[1]))) throw new UserError('Mark every student before saving.');
  const old = (await c.q('select id from attendance_sheet where class_id=$1 and day=$2 and period=$3', [k, d, per]))[0];
  if (old && d !== today() && !why) throw new UserError('Write the reason for correcting an earlier day.');
  const sh = old ?? (await c.q('insert into attendance_sheet(institution_id,class_id,day,period,subject_id,taken_by,fix_reason) values($1,$2,$3,$4,$5,$6,$7) returning id', [c.who!.inst, k, d, per, sub, c.who!.person, why]))[0];
  if (old) await c.q('update attendance_sheet set subject_id=$2,fix_reason=case when $3=\'\' then fix_reason else $3 end where id=$1', [old.id, sub, why]);
  await c.q(`insert into attendance_mark(institution_id,sheet_id,student_id,mark) select $1,$2,u.s,u.m from unnest($3::uuid[],$4::text[]) u(s,m) on conflict(institution_id,sheet_id,student_id) do update set mark=excluded.mark`, [c.who!.inst, sh.id, marks.map(m => m[0]), marks.map(m => m[1])]);
  return { to: `/attendance?class=${k}&day=${d}&period=${per}`, flash: 'Attendance saved. Families can see it now.' };
});

// ---------- timetable ----------
get('/timetable', ALL, async c => {
  const role = c.who!.role, i = await inst(c), cl = role === 'office' || role === 'teacher' ? await classes(c) : (await myStudents(c)).filter(s => s.class_id).map(s => [s.class_id, s.cls] as [string, string]).filter((x, n, a) => a.findIndex(y => y[0] === x[0]) === n);
  const mine = role === 'teacher' && !c.url.searchParams.get('class'), k = c.url.searchParams.get('class') || cl[0]?.[0] || '';
  if (!cl.length) return { title: 'Timetable', body: html`<p>No class yet.</p>` };
  if (!cl.some(x => x[0] === k)) throw new UserError('Choose one of the classes.');
  const r = await c.q(`select t.*,b.name sub,p.full_name who,${className} cls from timetable_slot t join subject b on b.id=t.subject_id join person p on p.id=t.teacher_id join class_group c on c.id=t.class_id where ${mine ? 't.teacher_id' : 't.class_id'}=$1`, [mine ? c.who!.person : k]);
  const cell = (d: number, p: number) => { const x = r.find(s => s.weekday === d && s.period === p); return x ? html`<b>${x.sub}</b><br><small>${mine ? x.cls : x.who}${x.room ? `, ${x.room}` : ''}</small>${role === 'office' ? html`<br><a href="/timetable/${x.id}" aria-label="Remove ${x.sub}, ${DAYS[d]} period ${p}">Remove</a>` : ''}` : html`<span class="soft">Free</span>`; };
  return { title: mine ? 'My timetable' : 'Timetable', body: html`${cl.length > 1 || role === 'teacher' ? html`<form method="get" class="grid">${field('Class', 'class', { options: cl, value: mine ? '' : k, required: false, ...(role === 'teacher' ? { blank: 'My own lessons' } : {}) })}<p><button class="alt">Show</button></p></form>` : html`<p>${cl[0][1]}</p>`}
  ${table(['Period', ...i.work_days.map((d: number) => DAYS[d])], Array.from({ length: i.periods }, (_, p) => [p + 1, ...i.work_days.map((d: number) => cell(d, p + 1))]))}
  ${role === 'office' ? more('Add a lesson', post(c, '/timetable', html`<input type="hidden" name="class" value="${k}"><div class="grid">${field('Day', 'weekday', { options: i.work_days.map((d: number) => [String(d), DAYS[d]]) })}${field('Period', 'period', { type: 'number', attrs: `min="1" max="${i.periods}"` })}${field('Subject and teacher', 'teaching', { options: (await c.q('select t.id,b.name||\', \'||p.full_name t from teaching t join subject b on b.id=t.subject_id join person p on p.id=t.teacher_id where t.class_id=$1 order by 2', [k])).map(x => [x.id, x.t]), blank: 'Choose', hint: 'Set these under Setup, Classes.' })}${field('Room', 'room', { required: false })}</div>`, 'Add lesson'), true) : ''}` };
});
postTo('/timetable', ['office'], async c => { const i = await inst(c), w = Number(f(c, 'weekday')), p = Number(f(c, 'period')); if (!i.work_days.includes(w) || !(p >= 1 && p <= i.periods)) throw new UserError('Choose a working day and a period.');
  const t = await one(c, 'select * from teaching where id::text=$1 and class_id::text=$2', [f(c, 'teaching', { need: 'Subject and teacher' }), f(c, 'class')]);
  await c.q('insert into timetable_slot(institution_id,class_id,weekday,period,subject_id,teacher_id,room) values($1,$2,$3,$4,$5,$6,$7)', [c.who!.inst, t.class_id, w, p, t.subject_id, t.teacher_id, f(c, 'room', { max: 40 })]);
  return { to: `/timetable?class=${t.class_id}`, flash: 'Lesson added.' }; });
get('/timetable/:id', ['office'], async c => { const x = await one(c, `select t.*,b.name sub,${className} cls from timetable_slot t join subject b on b.id=t.subject_id join class_group c on c.id=t.class_id where t.id=$1`, c.params); return { title: 'Remove this lesson?', body: html`<p>${x.sub}, ${x.cls}, ${DAYS[x.weekday]} period ${x.period}.</p>${post(c, `/timetable/${x.id}/remove`, '', 'Remove lesson')}<p><a href="/timetable?class=${x.class_id}">Keep it</a></p>` }; });
postTo('/timetable/:id/remove', ['office'], async c => { const x = await one(c, 'delete from timetable_slot where id=$1 returning class_id', c.params); return { to: `/timetable?class=${x.class_id}`, flash: 'Lesson removed.' }; });

// ---------- leave ----------
get('/leave', ALL, async c => {
  const role = c.who!.role, me = c.who!.person, staff = role === 'office' || role === 'teacher';
  const kids = staff ? [] : (await seq(await myStudents(c), async s => ({ ...s, sp: (await c.q('select speaks_for($1) a', [s.id]))[0].a } as any))).filter(s => s.sp);
  const r = await c.q(`select l.*,p.full_name from leave_request l join person p on p.id=l.person_id ${role === 'teacher' ? 'where l.person_id=$1' : 'where $1::uuid is not null'} order by l.from_day desc limit 100`, [me]);
  return { title: 'Leave', body: html`${staff || kids.length ? post(c, '/leave', html`<div class="grid">${staff ? html`<input type="hidden" name="person" value="${me}">` : field('Student', 'person', { options: kids.map(s => [s.id, s.full_name]) })}${field('First day', 'from', { type: 'date' })}${field('Last day', 'to', { type: 'date' })}${field('Reason', 'reason', { hint: 'Do not write private medical details.' })}</div>`, staff ? 'Ask for my leave' : 'Ask for leave') : html`<p>${role === 'student' ? 'Your parent or guardian asks for your leave until you are 18.' : 'No leave can be asked from this sign-in.'}</p>`}
  <h2>${role === 'office' ? 'All leave' : 'Leave requests'}</h2>${role === 'office' || role === 'teacher' ? html`<p><a href="/approvals">Decide waiting requests</a></p>` : ''}${table(['Name', 'Dates', 'Reason', 'Result', ''], r.map(l => [l.full_name, day(l.from_day) + (l.to_day !== l.from_day ? ` to ${day(l.to_day)}` : ''), l.reason, html`${tag(l.status)} ${l.decision_note}`, l.status === 'waiting' && l.asked_by === me ? post(c, `/leave/${l.id}/cancel`, '', 'Cancel', { alt: true, label: `Cancel leave from ${day(l.from_day)}` }) : '']))}` };
});
postTo('/leave', ALL, async c => { const a = date(f(c, 'from'), 'First day'), b = date(f(c, 'to'), 'Last day'), who = f(c, 'person'), student = c.who!.role === 'parent' || c.who!.role === 'student';
  if (b < a) throw new UserError('The last day must not be before the first day.'); if (a < addDays(today(), -15)) throw new UserError('Leave can be asked for up to 15 days back.'); if (b > addDays(a, 90)) throw new UserError('One request can cover up to 90 days.');
  if ((await c.q(`select 1 from leave_request where person_id::text=$1 and status in('waiting','approved') and from_day<=$3 and to_day>=$2`, [who, a, b])).length) throw new UserError('There is already a leave request for these days.');
  await c.q('insert into leave_request(institution_id,person_id,student,from_day,to_day,reason,asked_by) values($1,$2,$3,$4,$5,$6,$7)', [c.who!.inst, who, student, a, b, f(c, 'reason', { need: 'Reason', max: 500 }), c.who!.person]);
  return { to: '/leave', flash: 'Leave request sent.' }; });
postTo('/leave/:id/cancel', ALL, async c => { await c.q('select cancel_leave($1)', c.params); return { to: '/leave', flash: 'Request cancelled.' }; });
postTo('/leave/:id/decide', ['office', 'teacher'], async c => { const [ok, n] = verdict(c); await c.q('select decide_leave($1,$2,$3)', [c.params[0], ok, n]); return { to: '/approvals', flash: ok ? 'Leave approved.' : 'Leave refused.' }; });

// ---------- notices ----------
const AUD: Record<string, string> = { all: 'Everyone', staff: 'Staff', families: 'Students and parents', class: 'One class' };
get('/notices', ALL, async c => { const role = c.who!.role, w = role === 'office' || role === 'teacher';
  const r = await c.q(`select n.*,p.full_name who,${className} cls,(select 1 from notice_read x where x.notice_id=n.id and x.person_id=$1) seen from notice n left join person p on p.id=n.by_person left join class_group c on c.id=n.class_id where not withdrawn order by show_from desc,at desc limit 100`, [c.who!.person]);
  return { title: 'Notices', body: html`${w ? more('Write a notice', post(c, '/notices', html`${field('Title', 'title', { attrs: 'maxlength="120"' })}${field('Notice', 'body', { area: true })}${role === 'office' ? field('Who sees it', 'audience', { options: Object.entries(AUD) }) : html`<input type="hidden" name="audience" value="class">`}${field('Class', 'class', { options: await classes(c, true), blank: role === 'office' ? 'Only for one class' : 'Choose', required: role !== 'office' })}${field('Show from', 'show', { type: 'date', value: today() })}`, 'Send notice', { cls: 'stack' })) : ''}
  ${r.map(n => html`<div class="item"><div><h2><a href="/notices/${n.id}">${n.title}</a></h2><p class="soft">${day(n.show_from)} · ${n.cls ?? AUD[n.audience]}${n.who ? ` · ${n.who}` : ''}</p></div>${!n.seen && n.by_person !== c.who!.person ? html`<b class="wait">New</b>` : ''}</div>`)}${r.length ? '' : html`<p class="soft">No notices yet.</p>`}` }; });
postTo('/notices', ['office', 'teacher'], async c => { const a = c.who!.role === 'office' ? f(c, 'audience') : 'class', k = f(c, 'class'); if (!(a in AUD)) throw new UserError('Choose who sees it.'); if (a === 'class' && !k) throw new UserError('Choose the class.');
  await c.q('insert into notice(institution_id,title,body,audience,class_id,show_from,by_person) values($1,$2,$3,$4,$5,$6,$7)', [c.who!.inst, f(c, 'title', { need: 'Title', max: 120 }), f(c, 'body', { need: 'Notice', max: 4000 }), a, a === 'class' ? k : null, date(f(c, 'show')), c.who!.person]); return { to: '/notices', flash: 'Notice saved.' }; });
get('/notices/:id', ALL, async c => { const n = await one(c, `select n.*,p.full_name who,${className} cls from notice n left join person p on p.id=n.by_person left join class_group c on c.id=n.class_id where n.id=$1`, c.params); await c.q('insert into notice_read(institution_id,notice_id,person_id) values($1,$2,$3) on conflict do nothing', [c.who!.inst, n.id, c.who!.person]);
  const own = c.who!.role === 'office' || n.by_person === c.who!.person, seen = c.who!.role === 'office' ? (await one(c, 'select count(*) k from notice_read where notice_id=$1 and person_id<>$2', [n.id, n.by_person])).k : null;
  return { title: n.title, body: html`<p class="soft">${day(n.show_from)} · ${n.cls ?? AUD[n.audience]}${n.who ? ` · ${n.who}` : ''}${seen != null ? ` · Opened by ${seen}` : ''}</p><p class="body">${n.body}</p>${own && !n.withdrawn ? more('Withdraw this notice', html`<p>Nobody will see it after this. A copy stays in the records.</p>${post(c, `/notices/${n.id}/withdraw`, '', 'Withdraw notice')}`) : n.withdrawn ? html`<p><b>This notice is withdrawn.</b></p>` : ''}` }; });
postTo('/notices/:id/withdraw', ['office', 'teacher'], async c => { if (!(await c.q('update notice set withdrawn=true where id=$1 returning 1', c.params)).length) throw new UserError('You cannot withdraw this notice.'); return { to: '/notices', flash: 'Notice withdrawn.' }; });

// ---------- holidays ----------
get('/holidays', ALL, async c => { const r = await c.q('select * from holiday order by day'), o = c.who!.role === 'office'; return { title: 'Holidays', body: html`${table(['Date', 'Day', 'Holiday', ...(o ? [''] : [])], r.map(h => [day(h.day), DAYS[weekday(h.day)], h.name, ...(o ? [post(c, `/holidays/${h.id}/remove`, '', 'Remove', { alt: true, label: `Remove ${h.name}` })] : [])]))}${o ? html`<h2>Add a holiday</h2>${post(c, '/holidays', html`${field('Date', 'day', { type: 'date' })}${field('Name', 'name')}`, 'Add holiday', { cls: 'stack' })}` : ''}` }; });
postTo('/holidays', ['office'], async c => { const d = date(f(c, 'day')); if ((await c.q('select 1 from attendance_sheet where day=$1 limit 1', [d])).length) throw new UserError('Attendance is already taken on this date, so it cannot be made a holiday.'); await c.q('insert into holiday(institution_id,day,name) values($1,$2,$3)', [c.who!.inst, d, f(c, 'name', { need: 'Name', max: 100 })]); return { to: '/holidays', flash: 'Holiday added.' }; });
postTo('/holidays/:id/remove', ['office'], async c => { await one(c, 'delete from holiday where id=$1 returning 1', c.params); return { to: '/holidays', flash: 'Holiday removed.' }; });

// ---------- home ----------
get('/', [...ALL, 'support', 'accounts', ...HELPERS], async c => {
  const role = c.who!.role, me = c.who!.person, d = today();
  if (role === 'support') return { title: 'Support access', body: html`<p>You can see the setup and the activity log of this institution. You cannot see student records.</p><p><a class="btn" href="/activity">Open the activity log</a></p>` };
  const own = { accounts: '/fees', nurse: '/health', counsellor: '/talks', librarian: '/library', transport: '/bus', warden: '/hostel' }[role as string]; if (own) return { to: own };
  const hot = role === 'office' || role === 'teacher' ? (await c.q(`select count(*) n,count(*) filter(where safety) s from ticket where status='open' and not mine_ticket(id)`))[0] : { n: 0, s: 0 };
  const shut = await closed(c, d), nw = await c.q('select id,title from notice n where not withdrawn and by_person<>$1 and not exists(select 1 from notice_read r where r.notice_id=n.id and r.person_id=$1) order by at desc limit 5', [me]);
  const news = html`<h2>New notices</h2>${nw.length ? html`<ul>${nw.map(n => html`<li><a href="/notices/${n.id}">${n.title}</a></li>`)}</ul>` : html`<p class="soft">Nothing new.</p>`}`;
  if (role === 'office' || role === 'teacher') {
    const cl = await classes(c, true), done = await c.q('select class_id,count(*) n from attendance_sheet where day=$1 group by 1', [d]), w = (await one(c, `select (select count(*) from change_request where status='waiting' and $2) + (select count(*) from leave_request where status='waiting' and person_id<>$1) n`, [me, role === 'office'])).n;
    const les = role === 'teacher' ? await c.q(`select t.period,b.name sub,t.room,${className} cls from timetable_slot t join subject b on b.id=t.subject_id join class_group c on c.id=t.class_id where t.teacher_id=$1 and t.weekday=$2 order by 1`, [me, weekday(d)]) : [];
    return { title: `${day(d)}`, body: html`${hot.s ? html`<p class="note"><b class="err">${hot.s} safety report${hot.s === 1 ? '' : 's'} to read now.</b> <a href="/help">Open help desk</a></p>` : hot.n ? html`<p class="note"><b>${hot.n} help message${hot.n === 1 ? '' : 's'} to answer.</b> <a href="/help">Open help desk</a></p>` : ''}${w ? html`<p class="note"><b>${w} waiting for a decision.</b> <a href="/approvals">Open approvals</a></p>` : ''}<h2>Attendance today</h2>${shut ? html`<p>${shut}.</p>` : table(['Class', 'Today', ''], cl.map(([k, t]) => { const n = done.find(x => x.class_id === k)?.n; return [t, n ? (c.kind === 'college' ? `${n} period${n > 1 ? 's' : ''} taken` : 'Taken') : html`<b class="wait">Not taken</b>`, html`<a href="/attendance?class=${k}" aria-label="Open attendance for ${t}">Open</a>`]; }), 'No classes yet.')}
    ${role === 'teacher' && !shut ? html`<h2>My lessons today</h2>${table(['Period', 'Subject', 'Class', 'Room'], les.map(l => [l.period, l.sub, l.cls, l.room]), 'No lessons today.')}` : ''}${await learnNote(c)}${news}` }; }
  const owe = new Map((await c.q(`select student_id s,sum(b)::bigint a from (select l.student_id,sum(l.amount) b from ledger l join due u on u.id=l.due_id where u.due_on<today()+15 group by l.student_id,l.due_id) x where b>0 group by 1`)).map(x => [x.s, x.a]));
  const s = await myStudents(c), open = await c.q('select id from consent_purpose where not retired');
  return { title: `Welcome, ${c.name.split(' ')[0]}`, body: html`${shut ? html`<p class="note">Today: ${shut}.</p>` : ''}${await seq(s, async x => {
    const m = await c.q(`select k.mark,s.period from attendance_mark k join attendance_sheet s on s.id=k.sheet_id where k.student_id=$1 and s.day=$2 order by 2`, [x.id, d]), sp = (await c.q('select speaks_for($1) a', [x.id]))[0].a;
    const a = sp ? (await c.q('select count(distinct purpose_id) n from consent where student_id=$1 and purpose_id=any($2)', [x.id, open.map(o => o.id)]))[0].n : open.length, co = await c.q('select subject,kind,from_time from coaching where student_id=$1 and $2=any(days) and (ended is null or ended>=today()) and (started is null or started<=today()) order by from_time', [x.id, weekday(d)]);
    return html`<h2><a href="/students/${x.id}">${x.full_name}</a></h2>${facts([['Class', x.cls ?? 'No class yet'], ['Attendance today', shut ? 'Closed' : m.length ? html`<span class="row">${m.map(k => tag(k.mark))}</span>` : 'Not taken yet'], ['Coaching today', co.length ? co.map(k => k.subject).join(', ') : 'None'], ...(owe.get(x.id) ? [['Fees due', html`<a href="/fees/${x.id}">${rs(owe.get(x.id)!)}</a>`] as [string, unknown]] : [])])}${sp && a < open.length ? html`<p class="note">${open.length - a} consent question${open.length - a > 1 ? 's' : ''} to answer for ${x.full_name}. <a href="/consent">Answer now</a></p>` : ''}${await famNote(c, x)}`; })}${s.length ? '' : html`<p>No student record is open to you now.</p>`}${news}` };
});

/** One line for each kind of school work that waits for this person. */
async function learnNote(c: Ctx) {
  const n = (await one(c, c.who!.role === 'office' ? `select (select count(*) from application where status in('new','accepted')) a,(select count(*) from mark_fix where status='waiting') b,(select count(*) from exam_entry where status='agreed') d,(select count(*) from career_meeting where meet_on is null) e` : `select (select count(*) from paper p join exam e on e.id=p.exam_id where e.status='draft' and p.status='draft' and may_mark_paper(p.id) and (p.day is null or p.day<=today())) f,(select count(*) from homework_answer a join homework h on h.id=a.homework_id where a.status='sent' and h.by_person=$1) g`, c.who!.role === 'office' ? [] : [c.who!.person]));
  const L: [string, string, string, string][] = [['a', '/admissions', 'admission application', 'to work on'], ['b', '/exams', 'marks correction', 'to decide'], ['d', '/outside', 'exam registration', 'to make'], ['e', '/aptitude', 'career meeting', 'to plan'], ['f', '/exams', 'subject', 'needs marks'], ['g', '/homework', 'homework answer', 'to check']], t = L.filter(x => n[x[0]]);
  return t.length ? html`<h2>Also waiting</h2><ul>${t.map(x => html`<li><a href="${x[1]}">${n[x[0]]} ${x[2]}${n[x[0]] === 1 ? '' : 's'} ${n[x[0]] > 1 && x[0] === 'f' ? 'need marks' : x[3]}</a></li>`)}</ul>` : '';
}
async function famNote(c: Ctx, x: any) {
  const n = await one(c, `select (select count(*) from homework h where h.class_id=$2 and h.due_on>=today() and not exists(select 1 from homework_answer a where a.homework_id=h.id and a.student_id=$1 and a.status<>'again')) h,(select count(*) from exam_entry where student_id=$1 and status='asked') e,(select count(*) from (select distinct on(exam_id) id from result where student_id=$1 order by exam_id,version desc) r where not exists(select 1 from result_seen v where v.result_id=r.id and v.person_id=$3)) r`, [x.id, x.class_id, c.who!.person]), par = c.who!.role === 'parent';
  const l = [n.h && html`<li><a href="/homework">${n.h} homework to do</a></li>`, par && n.r && html`<li><a href="/exams">${n.r} new result${n.r === 1 ? '' : 's'} to see</a></li>`, par && n.e && html`<li><a href="/outside">${n.e} exam request${n.e === 1 ? '' : 's'} to agree</a></li>`].filter(Boolean);
  return l.length ? html`<ul>${l}</ul>` : '';
}
