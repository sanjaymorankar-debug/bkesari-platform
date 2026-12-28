import { Forbidden, NotFound, UserError } from '../db.ts';
import { ALL, f, get, one, postTo, type Ctx } from '../http.ts';
import { check, clock, day, DAYS, facts, field, html, more, post, table, tag, today, when } from '../ui.ts';
import { date, FIELDS, fieldValue, GENDERS, mobile } from '../rules.ts';
import { changeNumber, giveLogin, isMobile, loginsOf, note, resetPassword } from '../auth.ts';

export const className = `c.name||' '||c.division`;
export const classes = async (c: Ctx, mine = false) => (await c.q(`select c.id,${className} t from class_group c join academic_year y on y.institution_id=c.institution_id and y.id=c.year_id and y.current ${mine && c.who!.role === 'teacher' ? 'where teaches_class(c.id)' : ''} order by c.sort,c.name,c.division`)).map(r => [r.id, r.t] as [string, string]);
export const myStudents = (c: Ctx) => c.q(`select p.id,p.full_name,s.admission_no,e.roll_no,e.class_id,${className} cls from student s join person p on p.id=s.person_id left join enrolment e on e.student_id=s.person_id and e.ended is null left join class_group c on c.id=e.class_id order by p.full_name`);
const RELATIONS: [string, string][] = ['Mother', 'Father', 'Guardian', 'Grandparent', 'Other'].map(x => [x, x]);

get('/students', ALL, async c => {
  const role = c.who!.role;
  if (role === 'student') return { to: `/students/${c.who!.person}` };
  if (role === 'parent') { const r = await myStudents(c);
    return { title: 'My children', body: html`${r.map(s => html`<div class="item"><div><h2><a href="/students/${s.id}">${s.full_name}</a></h2><p>${s.cls ?? 'No class yet'} · Admission no. ${s.admission_no}</p></div></div>`)}${r.length ? '' : html`<p>No child is linked to your sign-in now. Once a student turns 18, the student decides who can see the record.</p>`}` }; }
  const q = (c.url.searchParams.get('q') ?? '').slice(0, 80), k = c.url.searchParams.get('class') ?? '', cl = await classes(c, true);
  const rows = await c.q(`select p.id,p.full_name,s.admission_no,e.roll_no,${className} cls from student s join person p on p.id=s.person_id left join enrolment e on e.student_id=s.person_id and e.ended is null left join class_group c on c.id=e.class_id
    where ($1='' or p.full_name ilike '%'||$1||'%' or s.admission_no ilike $1||'%') and ($2='' or e.class_id::text=$2) order by c.sort nulls last,c.division,e.roll_no,p.full_name limit 201`, [q.replace(/[%_\\]/g, '\\$&'), k]);
  return { title: role === 'office' ? 'Students' : 'My students', body: html`${role === 'office' ? html`<p><a class="btn" href="/students/new">Add a student</a></p>` : ''}
  <form class="grid" method="get">${field('Name or admission number', 'q', { value: q, required: false })}${field('Class', 'class', { options: cl, value: k, blank: 'All classes', required: false })}<p><button class="alt">Search</button></p></form>
  ${table(['Name', 'Class', 'Roll no.', 'Admission no.'], rows.slice(0, 200).map(r => [html`<a href="/students/${r.id}">${r.full_name}</a>`, r.cls ?? 'No class', r.roll_no ?? '', r.admission_no]), 'No students match.')}${rows.length > 200 ? html`<p>Only the first 200 are shown. Search by name to narrow the list.</p>` : ''}` };
});

get('/students/new', ['office'], async c => ({ title: 'Add a student', body: post(c, '/students/new', html`<h2>Student</h2><div class="grid">${field('Full name', 'full_name')}${field('Admission number', 'admission_no', { attrs: 'maxlength="30"' })}${field('Date of birth', 'dob', { type: 'date' })}${field('Gender', 'gender', { options: GENDERS, blank: 'Choose' })}
  ${field('Class', 'class', { options: await classes(c), blank: 'Choose' })}${field('Roll number', 'roll', { type: 'number', attrs: 'min="1"', required: false, hint: 'Leave empty for the next free number.' })}${field('Student mobile', 'mobile', { type: 'tel', required: false })}${field('Address', 'address', { required: false })}</div>
  <h2>Parent or guardian</h2><div class="grid">${field('Full name', 'g_name')}${field('Relation', 'relation', { options: RELATIONS })}${field('Mobile', 'g_mobile', { type: 'tel', hint: 'Used to sign in.' })}</div>`, 'Add student') }));
postTo('/students/new', ['office'], async c => {
  const id = await addStudent(c, { full_name: f(c, 'full_name', { need: 'Student name', max: 120 }), admission_no: f(c, 'admission_no', { need: 'Admission number', max: 30 }), dob: date(f(c, 'dob'), 'Date of birth'), gender: fieldValue('gender', f(c, 'gender')), class_id: f(c, 'class', { need: 'Class' }), roll_no: Number(f(c, 'roll')) || 0,
    mobile: mobile(f(c, 'mobile'), 'Student mobile', false), address: f(c, 'address'), g_name: f(c, 'g_name', { need: 'Parent name', max: 120 }), relation: f(c, 'relation', { need: 'Relation' }), g_mobile: mobile(f(c, 'g_mobile'), 'Parent mobile') });
  return { to: `/students/${id}`, flash: 'Student added. Now give the family their sign-ins below.' };
});
export type NewStudent = { full_name: string; admission_no: string; dob: string; gender: string; class_id: string; roll_no: number; mobile: string; address: string; g_name: string; relation: string; g_mobile: string; started?: string };
/** Adds a student with a class place and a parent. A parent already known here by mobile number is linked, not added twice. */
export async function addStudent(c: Pick<Ctx, 'q' | 'who'>, s: NewStudent): Promise<string> {
  if (s.dob >= today()) throw new UserError('Date of birth must be in the past.');
  const inst = c.who!.inst, id = (await c.q(`insert into person(institution_id,full_name,kind) values($1,$2,'student') returning id`, [inst, s.full_name]))[0].id;
  await c.q('insert into person_detail(institution_id,person_id,dob,gender,mobile,address) values($1,$2,$3,$4,$5,$6)', [inst, id, s.dob, s.gender, s.mobile, s.address]);
  await c.q('insert into student(institution_id,person_id,admission_no) values($1,$2,$3)', [inst, id, s.admission_no]);
  await c.q('insert into enrolment(institution_id,student_id,class_id,roll_no,started) values($1,$2,$3,coalesce(nullif($4,0),(select coalesce(max(roll_no),0)+1 from enrolment where class_id=$3 and ended is null)),coalesce($5,today()))', [inst, id, s.class_id, s.roll_no, s.started ?? null]);
  if (s.g_name) await linkFamily(c, id, s.g_name, s.relation, s.g_mobile);
  return id;
}
async function linkFamily(c: Pick<Ctx, 'q' | 'who'>, student: string, name: string, relation: string, mob: string) {
  const inst = c.who!.inst; let g = (await c.q(`select p.id,p.full_name from person p join person_detail d on d.person_id=p.id where p.kind in('guardian','staff') and d.mobile=$1`, [mob]))[0];
  if (g && g.full_name.toLowerCase() !== name.toLowerCase()) throw new UserError(`This mobile number already belongs to ${g.full_name} here. Use the same name, or check the number.`);
  if (!g) { g = (await c.q(`insert into person(institution_id,full_name,kind) values($1,$2,'guardian') returning id`, [inst, name]))[0]; await c.q('insert into person_detail(institution_id,person_id,mobile) values($1,$2,$3)', [inst, g.id, mob]); }
  await c.q('insert into family_link(institution_id,student_id,guardian_id,relation) values($1,$2,$3,$4)', [inst, student, g.id, relation]);
}

async function record(c: Ctx, id: string) {
  const s = await one(c, `select p.full_name,s.*,e.roll_no,e.class_id,${className} cls,can_see_detail(s.person_id) detail,is_adult(s.person_id) adult,speaks_for(s.person_id) speaks from student s join person p on p.id=s.person_id left join enrolment e on e.student_id=s.person_id and e.ended is null left join class_group c on c.id=e.class_id where s.person_id=$1`, [id]);
  return s;
}
get('/students/:id', ALL, async c => {
  const id = c.params[0], s = await record(c, id), role = c.who!.role, office = role === 'office';
  const at = (await c.q('select * from year_marks($1)', [id]))[0];
  const head = html`<p>${s.cls ? `${s.cls} · Roll no. ${s.roll_no}` : 'No class now'} · Admission no. ${s.admission_no}${at.n ? ` · Attendance this year ${Math.round(at.ok * 100 / at.n)}%` : ''}</p>`;
  if (!s.detail) { await c.q('select log_view($1,$2,$3)', ['student', id, 'short record']); return { title: s.full_name, body: html`${head}<p>You teach this student. Contact and family details are open to the class teacher and the office only.</p>` }; }
  const d = await one(c, 'select * from person_detail where person_id=$1', [id]);
  const fam = await c.q(`select l.*,p.full_name,d.mobile from family_link l join person p on p.id=l.guardian_id left join person_detail d on d.person_id=p.id where l.student_id=$1 and l.ends is null order by l.starts`, [id]);
  const ch = await c.q(`select r.*,p.full_name by_name from change_request r left join person p on p.id=r.asked_by where r.student_id=$1 order by r.asked_at desc limit 20`, [id]);
  const cons = await c.q(`select u.title,x.answer a,x.signed_on,x.paper_note,x.file_id,x.at from consent_purpose u left join lateral(select * from consent x where x.purpose_id=u.id and x.student_id=$1 order by at desc limit 1) x on true where not u.retired order by u.needed desc,u.title`, [id]);
  await c.q('select log_view($1,$2,$3)', ['student', id, 'full record']);
  const logins = office ? { self: await loginsOf(c.p, c.who!.inst, id), fam: await Promise.all(fam.map(g => loginsOf(c.p, c.who!.inst, g.guardian_id))) } : null;
  const show = (k: string, v: any) => k === 'dob' ? day(v) : v;
  return { title: s.full_name, body: html`${head}
  <h2>Personal details</h2>${facts([['Full name', s.full_name], ...Object.keys(FIELDS).filter(k => k !== 'full_name').map(k => [FIELDS[k], show(k, d[k])] as [string, unknown]), ['Identity document', s.id_seen ? `${s.id_seen}, checked ${day(s.id_seen_on)}` : 'Not checked yet']])}
  ${more(office ? 'Correct a detail' : 'Ask to change a detail', html`<p>${office ? 'The change is saved at once and written to the activity log.' : 'The office checks your proof before the record changes.'}</p>${post(c, `/students/${id}/change`, html`${field('Detail', 'field', { options: Object.entries(FIELDS), blank: 'Choose' })}${field('New detail', 'value', { hint: 'For a date, write it as 09/04/2012.' })}${field(office ? 'Reason' : 'Why is it changing?', 'reason')}${office ? '' : html`<label><span>Proof (PDF or photo, up to 2 MB)</span><input type="file" name="proof" accept="application/pdf,image/png,image/jpeg"><small class="soft">Needed for name and date of birth. Cover the Aadhaar number if your proof shows it.</small></label>`}`, office ? 'Save correction' : 'Send to office', { cls: 'stack', file: !office })}`)}
  ${ch.length ? more(`Change history (${ch.length})`, table(['Detail', 'From', 'To', 'Asked by', 'Result'], ch.map(r => [FIELDS[r.field], r.old_value, r.new_value, r.by_name ?? 'Family', html`${tag(r.status)} ${r.decision_note}`]))) : ''}
  <h2>Coaching classes</h2>${await coachingList(c, id, true)}
  <h2>Family</h2>${role === 'parent' ? html`<p>${fam.map(g => g.full_name + ' (' + g.relation + ')').join(', ')}</p>` : table(['Name', 'Relation', 'Mobile', 'Can see record', 'Can collect', ''], fam.map((g, i) => [g.full_name, g.relation, g.mobile ?? '', s.adult ? (g.adult_ok ? 'Yes, student agreed' : 'No, student is 18 or over') : g.may_view ? 'Yes' : 'No', g.may_collect ? 'Yes' : 'No', office ? html`<a href="/family/${g.id}">Change</a>` : role === 'student' && s.adult ? post(c, `/family/${g.id}/share`, html`<input type="hidden" name="ok" value="${g.adult_ok ? '0' : '1'}">`, g.adult_ok ? 'Stop sharing' : 'Share my record', { alt: true, label: `${g.adult_ok ? 'Stop sharing with' : 'Share my record with'} ${g.full_name}` }) : '']), 'No parent or guardian is linked.')}
  ${office ? more('Add a parent or guardian', post(c, `/students/${id}/family`, html`<div class="grid">${field('Full name', 'g_name')}${field('Relation', 'relation', { options: RELATIONS })}${field('Mobile', 'g_mobile', { type: 'tel' })}</div>`, 'Add')) : ''}
  <h2>Consent</h2>${table(['Purpose', 'Answer', 'How'], cons.map(x => [x.title, x.a === 'yes' ? 'Agreed' : x.a === 'no' ? 'Refused' : 'Not answered', !x.a ? '' : x.signed_on ? html`Paper form signed ${day(x.signed_on)}${office && x.file_id ? html`<br><a href="/file/${x.file_id}">Download scan</a>` : ''}${office && x.paper_note ? html`<br><small>Kept at: ${x.paper_note}</small>` : ''}` : `Online, ${when(x.at)}`]))}${office ? html`<p><a href="/students/${id}/consent">Record a signed paper form</a></p>` : ''}${s.speaks ? html`<p><a href="/consent">Give or change consent</a></p>` : ''}
  ${office ? html`<h2>Office work</h2><p class="row"><a class="btn alt" href="/fees/${id}">Fees</a><a class="btn alt" href="/students/${id}/certificate">Issue a certificate</a><a class="btn alt" href="/students/${id}/card">Photo and ID card</a></p>
    ${more('Class and roll number', post(c, `/students/${id}/class`, html`<div class="grid">${field('Class', 'class', { options: await classes(c), value: s.class_id, blank: 'Leaving, no class' , required: false })}${field('Roll number', 'roll', { type: 'number', required: false, attrs: 'min="1"', hint: 'Leave empty for the next free number.' })}</div>`, 'Save class'))}
    ${more('Record that an identity document was checked', html`<p>Look at the document and give it back. Do not write its number here.</p>${post(c, `/students/${id}/identity`, field('Document seen', 'doc', { options: ['Aadhaar card', 'Birth certificate', 'Passport', 'Transfer certificate', 'Other government proof'].map(x => [x, x]), blank: 'Choose' }), 'Save check', { cls: 'stack' })}`)}
    ${more('Sign-ins', html`${table(['Person', 'Signs in with', ''], [[s.full_name, logins!.self[0]?.login ?? 'No sign-in', signIn(c, id, id, logins!.self[0])], ...fam.map((g, i) => [g.full_name, logins!.fam[i][0]?.login ?? 'No sign-in', signIn(c, id, g.guardian_id, logins!.fam[i][0])])])}`)}` : ''}` };
});
const signIn = (c: Ctx, student: string, person: string, l?: { login: string; pw: boolean }) => !l ? post(c, `/students/${student}/signin`, html`<input type="hidden" name="person" value="${person}">`, 'Give sign-in', { alt: true })
  : l.pw && !isMobile(l.login) ? post(c, `/students/${student}/reset`, html`<input type="hidden" name="person" value="${person}">`, 'New password', { alt: true })
  : post(c, `/students/${student}/number`, html`<input type="hidden" name="person" value="${person}">${field('New sign-in number', 'mobile', { type: 'tel', hint: 'Check who the person is first.' })}`, 'Change number', { alt: true });
/** The person must be this student or somebody linked to them. */
async function near(c: Ctx) { const s = c.params[0], p = f(c, 'person'); await one(c, 'select 1 from student where person_id=$1', [s]); if (p !== s) await one(c, 'select 1 from family_link where student_id=$1 and guardian_id::text=$2 and ends is null', [s, p]); return p; }

/** Reads an upload. The type is read from the file itself, not from its name. */
export async function saveKind(c: Ctx, input: string, word: string): Promise<{ bytes: Buffer; mime: string; name: string }> {
  const up = c.form.get(input); if (!(up instanceof File) || !up.size) throw new UserError(`Choose the ${word} first.`);
  if (up.size > 2097152) throw new UserError(`The ${word} is larger than 2 MB.`);
  const b = Buffer.from(await up.arrayBuffer()), mime = b.subarray(0, 5).toString('latin1') === '%PDF-' ? 'application/pdf' : b.subarray(0, 8).toString('hex') === '89504e470d0a1a0a' ? 'image/png' : b.subarray(0, 3).toString('hex') === 'ffd8ff' ? 'image/jpeg' : null;
  if (!mime) throw new UserError(`The ${word} must be a PDF, PNG or JPEG file.`);
  return { bytes: b, mime, name: up.name.slice(-100) };
}
/** Saves an uploaded PDF or photo for a student, if one was given. */
async function saveScan(c: Ctx, student: string, input: string, word: string): Promise<string | null> {
  const up = c.form.get(input); if (!(up instanceof File) || !up.size) return null; const x = await saveKind(c, input, word);
  return (await c.q('insert into file(institution_id,student_id,name,mime,bytes,added_by) values($1,$2,$3,$4,$5,$6) returning id', [c.who!.inst, student, x.name, x.mime, x.bytes, c.who!.person]))[0].id;
}
postTo('/students/:id/change', ALL, async c => {
  const id = c.params[0], s = await record(c, id); if (!s.detail) throw new Forbidden();
  const name = f(c, 'field', { need: 'Detail' }), value = fieldValue(name, f(c, 'value', { need: 'New detail', max: 300 })), reason = f(c, 'reason', { need: 'Reason', max: 300 }), inst = c.who!.inst, me = c.who!.person;
  const old = name === 'full_name' ? s.full_name : (await one(c, `select coalesce(${name}::text,'') v from person_detail where person_id=$1`, [id])).v;   // name was checked against the fixed list
  if (old === value) throw new UserError('This is the same as the present detail.');
  if (c.who!.role === 'office') { await c.q('select set_field($1,$2,$3)', [id, name, value]);
    await c.q(`insert into change_request(institution_id,student_id,field,old_value,new_value,reason,status,asked_by,decided_by,decided_at) values($1,$2,$3,$4,$5,$6,'direct',$7,$7,now())`, [inst, id, name, old, value, reason, me]);
    return { to: `/students/${id}`, flash: 'The correction is saved.' }; }
  const file = await saveScan(c, id, 'proof', 'proof');
  if (!file && (name === 'full_name' || name === 'dob')) throw new UserError('Add a proof for a change of name or date of birth.');
  await c.q('insert into change_request(institution_id,student_id,field,old_value,new_value,reason,file_id,asked_by) values($1,$2,$3,$4,$5,$6,$7,$8)', [inst, id, name, old, value, reason, file, me]);
  return { to: `/students/${id}`, flash: 'Sent to the office. The record changes after they approve it.' };
});
postTo('/students/:id/family', ['office'], async c => { await one(c, 'select 1 from student where person_id=$1', [c.params[0]]); await linkFamily(c, c.params[0], f(c, 'g_name', { need: 'Name', max: 120 }), f(c, 'relation', { need: 'Relation' }), mobile(f(c, 'g_mobile'))); return { to: `/students/${c.params[0]}`, flash: 'Added. Give them a sign-in if they need one.' }; });
get('/family/:id', ['office'], async c => { const l = await one(c, `select l.*,g.full_name g,s.full_name s from family_link l join person g on g.id=l.guardian_id join person s on s.id=l.student_id where l.id=$1 and l.ends is null`, c.params);
  return { title: `${l.g}, ${l.relation.toLowerCase()} of ${l.s}`, body: html`<p>Use this for separated parents or a court order. The change works at once.</p>${post(c, `/family/${l.id}`, html`${check('May see the student record', 'view', l.may_view)}${check('May collect the student', 'collect', l.may_collect)}${check('End this link', 'end')}`, 'Save')}` }; });
postTo('/family/:id', ['office'], async c => { const l = await one(c, 'select student_id from family_link where id=$1 and ends is null', c.params); await c.q('update family_link set may_view=$2,may_collect=$3,ends=case when $4 then today() end where id=$1', [c.params[0], !!f(c, 'view'), !!f(c, 'collect'), !!f(c, 'end')]); return { to: `/students/${l.student_id}`, flash: 'Saved.' }; });
postTo('/family/:id/share', ['student'], async c => { await c.q('select set_adult_ok($1,$2)', [c.params[0], f(c, 'ok') === '1']); return { to: `/students/${c.who!.person}`, flash: f(c, 'ok') === '1' ? 'They can now see your record.' : 'They can no longer see your record.' }; });
postTo('/students/:id/class', ['office'], async c => { const id = c.params[0], k = f(c, 'class'), roll = Number(f(c, 'roll')) || 0; await one(c, 'select 1 from student where person_id=$1', [id]);
  await c.q('update enrolment set ended=today() where student_id=$1 and ended is null', [id]);
  if (k) await c.q('insert into enrolment(institution_id,student_id,class_id,roll_no) values($1,$2,$3,coalesce(nullif($4,0),(select coalesce(max(roll_no),0)+1 from enrolment where class_id=$3 and ended is null)))', [c.who!.inst, id, k, roll]);
  return { to: `/students/${id}`, flash: k ? 'Class saved. The earlier class stays in the history.' : 'The student has left the class.' }; });
postTo('/students/:id/identity', ['office'], async c => { await one(c, 'update student set id_seen=$2,id_seen_on=today(),id_seen_by=$3 where person_id=$1 returning 1', [c.params[0], f(c, 'doc', { need: 'Document' }), c.who!.person]); return { to: `/students/${c.params[0]}`, flash: 'The check is saved. No document number was kept.' }; });

postTo('/students/:id/signin', ['office'], async c => { const id = c.params[0], person = await near(c), s = await record(c, id), inst = c.who!.inst, code = (await one(c, 'select code from institution')).code;
  const mob = (await one(c, 'select mobile from person_detail where person_id=$1', [person])).mobile, self = person === id, byCode = !self || (s.adult && isMobile(mob));
  if (byCode && !isMobile(mob)) throw new UserError('Add a mobile number first. It is used to sign in.');
  const login = byCode ? mob : `${s.admission_no.toLowerCase().replace(/[^a-z0-9]/g, '')}.${code}`, pw = await giveLogin(c.p, inst, person, self ? 'student' : 'parent', login, !byCode);
  await note(c, 'sign-in', person, 'given');
  return pw ? { title: 'Sign-in ready', body: showOnce(login, pw, `/students/${id}`) } : { to: `/students/${id}`, flash: `They can now sign in with ${login}${byCode ? ' and a code sent to it' : ''}.` }; });
export const showOnce = (login: string, pw: string, back: string) => html`<p>Give these to the person. The password is shown only once, and they must choose their own when they first sign in.</p>${facts([['User name', login], ['One-time password', html`<code id="once">${pw}</code>`]])}<p><a href="${back}">Done</a></p>`;
postTo('/students/:id/reset', ['office'], async c => { const p = await near(c), l = (await loginsOf(c.p, c.who!.inst, p))[0], pw = await resetPassword(c.p, c.who!.inst, p); await note(c, 'sign-in', p, 'new password'); return { title: 'New password', body: showOnce(l.login, pw, `/students/${c.params[0]}`) }; });
postTo('/students/:id/number', ['office'], async c => { const p = await near(c), m = mobile(f(c, 'mobile')); await changeNumber(c.p, c.who!.inst, p, m); await c.q('update person_detail set mobile=$2 where person_id=$1', [p, m]).catch(() => { throw new UserError('The number could not be changed.'); }); await note(c, 'sign-in', p, 'number changed'); return { to: `/students/${c.params[0]}`, flash: 'The sign-in number is changed. Old devices are signed out.' }; });

// ---------- coaching: kept up to date by the family, no approval needed ----------
const KIND: [string, string][] = [['education', 'Education'], ['sports', 'Sports']];
const daysText = (d: number[]) => d.length === 7 ? 'Every day' : [...d].sort().map(x => DAYS[x].slice(0, 3)).join(', ');
async function coachingList(c: Ctx, student: string, add: boolean) {
  const r = await c.q('select * from coaching where student_id=$1 order by (ended is not null and ended<today()),kind,subject', [student]);
  return html`${table(['Class', 'Type', 'Centre', 'Coach', 'Days and time', 'Dates', ''], r.map(x => [html`<b>${x.subject}</b>${x.note ? html`<br><small>${x.note}</small>` : ''}`, x.kind === 'sports' ? 'Sports' : 'Education', html`${x.centre}${x.place ? html`<br><small>${x.place}</small>` : ''}`, html`${x.coach || 'Not given'}${x.coach_phone ? html`<br><small>${x.coach_phone}</small>` : ''}`, `${daysText(x.days)}, ${clock(x.from_time)} to ${clock(x.to_time)}`, x.ended && x.ended < today() ? `Ended ${day(x.ended)}` : x.started ? `From ${day(x.started)}` : 'Attending now', html`<a href="/coaching/${x.id}" aria-label="Update ${x.subject}">Update</a>`]), 'No coaching classes added.')}${add ? html`<p><a class="btn alt" href="/students/${student}/coaching">Add a coaching class</a></p>` : ''}`;
}
get('/coaching', ['office', 'parent', 'student'], async c => {
  if (c.who!.role === 'office') { const k = c.url.searchParams.get('kind') ?? '';
    const r = await c.q(`select x.*,p.full_name,${className} cls from coaching x join person p on p.id=x.student_id left join enrolment e on e.student_id=p.id and e.ended is null left join class_group c on c.id=e.class_id where (x.ended is null or x.ended>=today()) and ($1='' or x.kind=$1) order by p.full_name limit 500`, [k]);
    return { title: 'Coaching classes', body: html`<form class="grid" method="get">${field('Type', 'kind', { options: KIND, blank: 'Education and sports', value: k, required: false })}<p><button class="alt">Show</button></p></form>${table(['Student', 'Class', 'Coaching', 'Type', 'Centre', 'Days and time'], r.map(x => [html`<a href="/students/${x.student_id}">${x.full_name}</a>`, x.cls ?? '', x.subject, x.kind === 'sports' ? 'Sports' : 'Education', x.centre, `${daysText(x.days)}, ${clock(x.from_time)} to ${clock(x.to_time)}`]), 'No coaching classes added yet.')}` }; }
  const s = await myStudents(c); return { title: 'Coaching classes', body: html`<p>Add sports and education classes outside ${c.kind === 'school' ? 'school' : 'college'}. You can update them any time.</p>${await seq(s, async x => html`${s.length > 1 || c.who!.role === 'parent' ? html`<h2>${x.full_name}</h2>` : ''}${await coachingList(c, x.id, true)}`)}` };
});
export async function seq<T, R>(a: T[], fn: (x: T) => Promise<R>) { const o: R[] = []; for (const x of a) o.push(await fn(x)); return o; }
const coachForm = (x: any = {}) => html`<div class="grid">${field('Type', 'kind', { options: KIND, value: x.kind, blank: 'Choose' })}${field('Subject or sport', 'subject', { value: x.subject, hint: 'For example Mathematics, or Cricket.' })}${field('Coaching centre', 'centre', { value: x.centre })}${field('Place', 'place', { value: x.place, required: false })}${field('Coach or teacher', 'coach', { value: x.coach, required: false })}${field('Coach phone', 'coach_phone', { type: 'tel', value: x.coach_phone, required: false })}${field('From', 'from_time', { type: 'time', value: x.from_time?.slice(0, 5) })}${field('To', 'to_time', { type: 'time', value: x.to_time?.slice(0, 5) })}${field('Started on', 'started', { type: 'date', value: x.started, required: false })}${field('Ended on', 'ended', { type: 'date', value: x.ended, required: false, hint: 'Fill this when the student stops.' })}</div>
  <fieldset><legend>Days</legend><div class="row">${[1, 2, 3, 4, 5, 6, 7].map(d => check(DAYS[d], 'day' + d, x.days?.includes(d)))}</div></fieldset>${field('Note', 'note', { value: x.note, required: false })}`;
function coachValues(c: Ctx) {
  const kind = f(c, 'kind'), t = (n: string, l: string) => { const v = f(c, n); if (!/^([01]\d|2[0-3]):[0-5]\d$/.test(v)) throw new UserError(`${l} time is needed.`); return v; };
  if (!['education', 'sports'].includes(kind)) throw new UserError('Choose education or sports.');
  const days = [1, 2, 3, 4, 5, 6, 7].filter(d => f(c, 'day' + d)); if (!days.length) throw new UserError('Choose at least one day.');
  const a = t('from_time', 'Start'), b = t('to_time', 'End'); if (b <= a) throw new UserError('The end time must be after the start time.');
  const s = f(c, 'started'), e = f(c, 'ended'), sd = s ? date(s, 'Start date') : null, ed = e ? date(e, 'End date') : null; if (sd && ed && ed < sd) throw new UserError('The end date must be after the start date.');
  return [kind, f(c, 'subject', { need: 'Subject or sport', max: 80 }), f(c, 'centre', { need: 'Coaching centre', max: 120 }), f(c, 'coach', { max: 120 }), mobile(f(c, 'coach_phone'), 'Coach phone', false), f(c, 'place'), days, a, b, sd, ed, f(c, 'note', { max: 500 }), c.who!.person];
}
get('/students/:id/coaching', ALL, async c => { const s = await record(c, c.params[0]); if (!s.detail) throw new Forbidden(); return { title: `Coaching class for ${s.full_name}`, body: post(c, `/students/${c.params[0]}/coaching`, coachForm(), 'Save coaching class') }; });
postTo('/students/:id/coaching', ALL, async c => { await c.q('insert into coaching(institution_id,student_id,kind,subject,centre,coach,coach_phone,place,days,from_time,to_time,started,ended,note,updated_by) values($1,$2,$3,$4,$5,$6,$7,$8,$9,$10,$11,$12,$13,$14,$15)', [c.who!.inst, c.params[0], ...coachValues(c)]); return { to: `/students/${c.params[0]}`, flash: 'Coaching class saved.' }; });
get('/coaching/:id', ALL, async c => { const x = await one(c, 'select x.*,p.full_name,u.full_name by_name from coaching x join person p on p.id=x.student_id left join person u on u.id=x.updated_by where x.id=$1', c.params); return { title: `${x.subject}, ${x.full_name}`, body: html`<p class="soft">Last updated ${when(x.updated_at)}${x.by_name ? ` by ${x.by_name}` : ''}.</p>${post(c, `/coaching/${x.id}`, coachForm(x), 'Save changes')}` }; });
postTo('/coaching/:id', ALL, async c => { const r = (await c.q('update coaching set kind=$2,subject=$3,centre=$4,coach=$5,coach_phone=$6,place=$7,days=$8,from_time=$9,to_time=$10,started=$11,ended=$12,note=$13,updated_by=$14,updated_at=now() where id=$1 returning student_id', [c.params[0], ...coachValues(c)]))[0]; if (!r) throw new NotFound(); return { to: `/students/${r.student_id}`, flash: 'Coaching class updated.' }; });

// ---------- approvals ----------
get('/approvals', ['office', 'teacher'], async c => {
  const office = c.who!.role === 'office';
  const ch = office ? await c.q(`select r.*,p.full_name,a.full_name by_name from change_request r join person p on p.id=r.student_id left join person a on a.id=r.asked_by where r.status='waiting' order by r.asked_at`) : [];
  const lv = await c.q(`select l.*,p.full_name,on_leave(l.person_id,l.from_day) x from leave_request l join person p on p.id=l.person_id where l.status='waiting' and l.person_id<>$1 order by l.from_day`, [c.who!.person]);
  return { title: 'Approvals', body: html`${office ? html`<h2>Changes to student details</h2>${ch.map(r => html`<div class="item"><div><h3>${r.full_name}: ${FIELDS[r.field]}</h3><p>From <b>${r.field === 'dob' ? day(r.old_value) : r.old_value || 'empty'}</b> to <b>${r.field === 'dob' ? day(r.new_value) : r.new_value}</b></p><p>${r.reason}. Asked by ${r.by_name}, ${when(r.asked_at)}.</p><p>${r.file_id ? html`<a href="/file/${r.file_id}">Download proof</a>` : 'No proof attached'}</p></div>${decideForm(c, `/changes/${r.id}`, r.full_name)}</div>`)}${ch.length ? '' : html`<p class="soft">No changes are waiting.</p>`}` : ''}
  <h2>Leave</h2>${lv.map(l => html`<div class="item"><div><h3>${l.full_name}</h3><p>${day(l.from_day)}${l.to_day !== l.from_day ? ` to ${day(l.to_day)}` : ''} · ${l.student ? 'Student' : 'Staff'}</p><p>${l.reason}</p></div>${decideForm(c, `/leave/${l.id}/decide`, l.full_name)}</div>`)}${lv.length ? '' : html`<p class="soft">No leave is waiting.</p>`}` };
});
const decideForm = (c: Ctx, url: string, who: string) => html`<form method="post" action="${url}"><input type="hidden" name="csrf" value="${c.csrf}">${field(`Note for ${who}`, 'note', { required: false })}<div class="row" ><button name="ok" value="1">Approve</button><button class="alt" name="ok" value="0">Refuse</button></div></form>`;
export const verdict = (c: Ctx) => { const ok = f(c, 'ok') === '1', n = f(c, 'note', { max: 300 }); if (!ok && !n) throw new UserError('Write a short note when you refuse, so the person knows why.'); return [ok, n] as const; };
postTo('/changes/:id', ['office'], async c => { const [ok, n] = verdict(c); await c.q('select decide_change($1,$2,$3)', [c.params[0], ok, n]); return { to: '/approvals', flash: ok ? 'Approved. The record is updated.' : 'Refused. The record is unchanged.' }; });
get('/file/:id', ['office', 'parent', 'student', 'teacher'], async c => { const x = await one(c, 'select * from file where id=$1', c.params); await c.q('select log_view($1,$2,$3)', ['file', x.id, 'downloaded']); return { mime: x.mime, name: x.name, bytes: x.bytes }; });

// ---------- consent ----------
get('/consent', ['office', 'parent', 'student'], async c => {
  if (c.who!.role === 'office') { const u = await c.q(`select u.*,(select count(*) from (select distinct on(student_id) answer from consent x where x.purpose_id=u.id order by student_id,at desc) z where answer='yes') yes,(select count(*) from (select distinct on(student_id) answer from consent x where x.purpose_id=u.id order by student_id,at desc) z where answer='no') no,(select count(*) from student) n from consent_purpose u where not retired order by needed desc,title`);
    return { title: 'Consent', body: html`<p>Parents answer for students under 18. Students aged 18 or over answer for themselves. The office can only record a paper form they have signed.</p>${table(['Purpose', 'Agreed', 'Refused', 'Not answered', ''], u.map(x => [html`<b>${x.title}</b><br><small>${x.body}</small>`, x.yes, x.no, x.n - x.yes - x.no, html`<a href="/consent/${x.id}" aria-label="Change wording of ${x.title}">Change wording</a>`]))}${more('Add a purpose', post(c, '/consent/new', purposeForm(), 'Add purpose', { cls: 'stack' }))}
    <h2>Answers still needed</h2>${table(['Student', 'Class', 'Not answered', ''], (await c.q(`select p.id,p.full_name,${className} cls,(select count(*) from consent_purpose u where not u.retired and not exists(select 1 from consent x where x.purpose_id=u.id and x.student_id=p.id)) n from enrolment e join person p on p.id=e.student_id join class_group c on c.id=e.class_id
      where e.ended is null and exists(select 1 from consent_purpose u where not u.retired and not exists(select 1 from consent x where x.purpose_id=u.id and x.student_id=p.id)) order by c.sort,c.name,c.division,e.roll_no limit 100`)).map(x => [html`<a href="/students/${x.id}">${x.full_name}</a>`, x.cls, x.n, html`<a href="/students/${x.id}/consent" aria-label="Record a paper form for ${x.full_name}">Record paper form</a>`]), 'Everyone has answered.')}<p class="soft">Up to 100 students are shown.</p>` }; }
  const u = await c.q('select * from consent_purpose where not retired order by needed desc,title'), s = (await myStudents(c));
  return { title: 'Consent', body: html`<p>Choose what you agree to. A place here does not depend on the optional ones, and you can change your answer at any time.</p>${await seq(s, async x => { const sp = (await c.q('select speaks_for($1) a', [x.id]))[0].a; if (!sp) return html`<h2>${x.full_name}</h2><p>${x.full_name} is 18 or over and answers personally.</p>`;
    const a = await c.q('select distinct on(purpose_id) purpose_id,answer,at,signed_on from consent where student_id=$1 order by purpose_id,at desc', [x.id]);
    return html`<h2>${x.full_name}</h2>${u.map(p => { const cur = a.find(y => y.purpose_id === p.id); return html`<div class="item"><div><h3>${p.title}</h3><p>${p.body}</p><p>${p.needed ? 'Needed to teach and look after the student.' : 'Optional.'} ${cur ? html`<b>${cur.answer === 'yes' ? 'You agreed' : 'You refused'}</b> ${cur.signed_on ? `on a paper form signed ${day(cur.signed_on)}` : `on ${when(cur.at)}`}.` : html`<b>Not answered yet.</b>`}</p></div><form method="post" action="/consent"><input type="hidden" name="csrf" value="${c.csrf}"><input type="hidden" name="student" value="${x.id}"><input type="hidden" name="purpose" value="${p.id}"><div class="row"><button name="answer" value="yes" aria-label="I agree: ${p.title}, ${x.full_name}">I agree</button><button class="alt" name="answer" value="no" aria-label="I do not agree: ${p.title}, ${x.full_name}">I do not agree</button></div></form></div>`; })}`; })}` };
});
postTo('/consent', ['parent', 'student'], async c => { const a = f(c, 'answer'); if (a !== 'yes' && a !== 'no') throw new UserError('Choose an answer.'); await one(c, 'select 1 from consent_purpose where id::text=$1 and not retired', [f(c, 'purpose')]); await c.q('insert into consent(institution_id,student_id,purpose_id,answer,by_person) values($1,$2,$3,$4,$5)', [c.who!.inst, f(c, 'student'), f(c, 'purpose'), a, c.who!.person]); return { to: '/consent', flash: 'Your answer is saved.' }; });
const purposeForm = (x: any = {}) => html`${field('Short title', 'title', { value: x.title })}${field('What it means, in plain words', 'body', { area: true, value: x.body })}${check('Needed to teach and look after the student', 'needed', x.needed)}`;
postTo('/consent/new', ['office'], async c => { await c.q('insert into consent_purpose(institution_id,code,title,body,needed) values($1,gen_random_uuid()::text,$2,$3,$4)', [c.who!.inst, f(c, 'title', { need: 'Title', max: 120 }), f(c, 'body', { need: 'Explanation', max: 2000 }), !!f(c, 'needed')]); return { to: '/consent', flash: 'Added. Families will see it on their Consent page.' }; });
get('/consent/:id', ['office'], async c => { const x = await one(c, 'select * from consent_purpose where id=$1 and not retired', c.params); return { title: 'Change consent wording', body: html`<p>New wording needs new answers. Earlier answers stay in the history with the wording people saw.</p>${post(c, `/consent/${x.id}`, purposeForm(x), 'Save new wording', { cls: 'stack' })}` }; });
postTo('/consent/:id', ['office'], async c => { const x = await one(c, 'update consent_purpose set retired=true where id=$1 and not retired returning *', c.params); await c.q('insert into consent_purpose(institution_id,code,version,title,body,needed) values($1,$2,$3,$4,$5,$6)', [c.who!.inst, x.code, x.version + 1, f(c, 'title', { need: 'Title', max: 120 }), f(c, 'body', { need: 'Explanation', max: 2000 }), !!f(c, 'needed')]); return { to: '/consent', flash: 'New wording saved. Families will be asked again.' }; });

// ---------- consent on paper: the family answers and signs, the office only records it ----------
const PURPOSES = 'select * from consent_purpose where not retired order by needed desc,title';
const signers = async (c: Ctx, id: string, s: any): Promise<[string, string][]> => s.adult ? [[id, `${s.full_name}, the student`]]
  : (await c.q('select p.id,p.full_name,l.relation from family_link l join person p on p.id=l.guardian_id where l.student_id=$1 and l.ends is null and l.may_view order by l.starts,p.full_name', [id])).map(g => [g.id, `${g.full_name}, ${g.relation.toLowerCase()}`]);
get('/students/:id/consent', ['office'], async c => { const id = c.params[0], s = await record(c, id), who = await signers(c, id, s), u = await c.q(PURPOSES);
  return { title: `Paper consent for ${s.full_name}`, body: html`<p><a href="/students/${id}/consent/print">Open a blank form to print</a></p>
  <p>Copy exactly what was marked and signed. ${s.adult ? 'This student is 18 or over, so only the student can sign.' : 'A parent or guardian must sign for this student.'}</p>
  ${!who.length ? html`<p class="note">No parent or guardian is linked. Add one on the student record first.</p>` : post(c, `/students/${id}/consent`, html`<div class="grid">${field('Who signed', 'signer', { options: who, blank: 'Choose' })}${field('Date signed', 'signed', { type: 'date', attrs: `max="${today()}"` })}</div>
  ${u.map(p => field(p.title, 'p_' + p.id, { options: [['yes', 'Agreed'], ['no', 'Refused']], blank: 'Not marked on the form', required: false, hint: p.body }))}
  <label><span>Scan or photo of the signed form (PDF or photo, up to 2 MB)</span><input type="file" name="scan" accept="application/pdf,image/png,image/jpeg"></label>${field('Or where the paper is kept', 'kept', { required: false, hint: 'For example Consent file 3, page 12. Give a scan, a place, or both.' })}`, 'Save paper form', { cls: 'stack', file: true })}` }; });
postTo('/students/:id/consent', ['office'], async c => { const id = c.params[0]; await record(c, id);
  const signer = f(c, 'signer', { need: 'Who signed' }), signed = date(f(c, 'signed', { need: 'Date signed' }), 'Date signed'), kept = f(c, 'kept', { max: 200 });
  const a = (await c.q(PURPOSES)).map(p => [p.id, f(c, 'p_' + p.id)]).filter(x => x[1]);
  if (!a.length) throw new UserError('Copy at least one answer from the form.'); if (a.some(x => x[1] !== 'yes' && x[1] !== 'no')) throw new UserError('Choose Agreed or Refused.');
  const file = await saveScan(c, id, 'scan', 'scan'); if (!file && !kept) throw new UserError('Add a scan of the signed form, or write where the paper is kept.');
  for (const [p, v] of a) await c.q('insert into consent(institution_id,student_id,purpose_id,answer,by_person,recorded_by,signed_on,file_id,paper_note) values($1,$2,$3,$4,$5,$6,$7,$8,$9)', [c.who!.inst, id, p, v, signer, c.who!.person, signed, file, kept]);
  return { to: `/students/${id}`, flash: 'Paper form recorded. The family can see it and change their answer.' }; });
get('/students/:id/consent/print', ['office'], async c => { const id = c.params[0], s = await record(c, id), u = await c.q(PURPOSES);
  return { title: 'Consent form', body: html`<p class="noprint"><button type="button" data-print>Print</button> <a href="/students/${id}/consent">Back</a></p>
  <p><b>${c.instName}</b></p><p>Student: <b>${s.full_name}</b>. Admission no. ${s.admission_no}${s.cls ? `. ${s.cls}` : ''}.</p><p>Please mark one box for each question. A place here does not depend on the optional ones. You can change your answer at any time by telling the office.</p>
  ${u.map(p => html`<div class="ask"><h3>${p.title}</h3><p>${p.body}</p><p>${p.needed ? 'Needed to teach and look after the student.' : 'Optional.'}</p><p><span class="box"></span> I agree <span class="box"></span> I do not agree</p></div>`)}
  <div class="sign"><p>Name</p><p>${s.adult ? 'Student, 18 or over' : 'Relation to the student'}</p><p>Signature</p><p>Date</p></div>` }; });
