-- Two checks keep institutions apart. This file is the second one: even if the
-- program asks for the wrong thing, the database returns only rows of the
-- institution (and the people) set for the current request.
create schema erp authorization erp_owner;
set role erp_owner;
set search_path = erp;

create function ctx_inst()   returns uuid language sql stable as $$ select nullif(current_setting('app.inst',true),'')::uuid $$;
create function ctx_person() returns uuid language sql stable as $$ select nullif(current_setting('app.person',true),'')::uuid $$;
create function ctx_role()   returns text language sql stable as $$ select coalesce(current_setting('app.role',true),'') $$;
create function today()      returns date language sql stable as $$ select (now() at time zone 'Asia/Kolkata')::date $$;

create table institution(
  id uuid primary key default gen_random_uuid(),
  name text not null check(length(name) between 3 and 120),
  kind text not null check(kind in('school','college')),
  code text not null unique check(code ~ '^[a-z0-9]{3,16}$'),   -- ends the user names of its students
  board text not null, city text not null default '',
  work_days int[] not null default '{1,2,3,4,5,6}',   -- 1 Monday .. 7 Sunday
  periods int not null default 8 check(periods between 1 and 12),
  min_attendance int not null default 75 check(min_attendance between 0 and 100),
  created_at timestamptz not null default now());

-- ---------- sign-in tables: only the sign-in connection can touch these ----------
create table account(
  id uuid primary key default gen_random_uuid(),
  login text not null unique,                 -- mobile number, or a school-made user name
  password_hash text, must_change boolean not null default false,
  is_platform boolean not null default false,
  created_at timestamptz not null default now());

create table person(
  institution_id uuid not null references institution, id uuid not null default gen_random_uuid(),
  full_name text not null check(length(full_name) between 2 and 120),
  kind text not null check(kind in('staff','student','guardian')),
  job text not null default '', active boolean not null default true,
  primary key(institution_id,id));

create table membership(
  id uuid primary key default gen_random_uuid(),
  account_id uuid not null references account, institution_id uuid not null references institution,
  person_id uuid, role text not null check(role in('office','teacher','student','parent','support')),
  expires_at timestamptz, created_at timestamptz not null default now(),
  foreign key(institution_id,person_id) references person(institution_id,id),
  check(role='support' or person_id is not null), check(role<>'support' or expires_at is not null));
create unique index on membership(account_id,institution_id,role,person_id) nulls not distinct;

create table session(
  token_hash text primary key, account_id uuid not null references account,
  membership_id uuid references membership, csrf text not null,
  expires_at timestamptz not null, seen_at timestamptz not null default now());
create table otp(
  id uuid primary key default gen_random_uuid(), account_id uuid references account,
  code_hash text not null, tries int not null default 0, expires_at timestamptz not null);
create table attempt(key text not null, at timestamptz not null default now());
create index on attempt(key,at);

-- ---------- institution setup ----------
create table academic_year(
  institution_id uuid not null references institution, id uuid not null default gen_random_uuid(),
  name text not null, starts date not null, ends date not null check(ends>starts), current boolean not null default false,
  primary key(institution_id,id), unique(institution_id,name));
create unique index one_current_year on academic_year(institution_id) where current;

create table class_group(
  institution_id uuid not null, id uuid not null default gen_random_uuid(), year_id uuid not null,
  name text not null check(length(name) between 1 and 60), division text not null default 'A' check(length(division) between 1 and 10),
  seats int not null check(seats between 1 and 500), lead_id uuid, sort int not null default 0,
  primary key(institution_id,id), unique(institution_id,year_id,name,division),
  foreign key(institution_id,year_id) references academic_year(institution_id,id),
  foreign key(institution_id,lead_id) references person(institution_id,id));

create table subject(
  institution_id uuid not null references institution, id uuid not null default gen_random_uuid(),
  name text not null check(length(name) between 2 and 80), primary key(institution_id,id), unique(institution_id,name));

create table teaching(
  institution_id uuid not null, id uuid not null default gen_random_uuid(),
  class_id uuid not null, subject_id uuid not null, teacher_id uuid not null,
  primary key(institution_id,id), unique(institution_id,class_id,subject_id),
  foreign key(institution_id,class_id) references class_group(institution_id,id),
  foreign key(institution_id,subject_id) references subject(institution_id,id),
  foreign key(institution_id,teacher_id) references person(institution_id,id));

-- ---------- people ----------
create table person_detail(
  institution_id uuid not null, person_id uuid not null,
  dob date, gender text not null default '', mobile text not null default '', email text not null default '',
  address text not null default '', mother_tongue text not null default '', emergency text not null default '',
  primary key(institution_id,person_id), foreign key(institution_id,person_id) references person(institution_id,id));

create table student(
  institution_id uuid not null, person_id uuid not null, admission_no text not null check(length(admission_no) between 1 and 30),
  admitted_on date not null default today(),
  -- The Aadhaar number itself is never stored: only that a document was seen, when and by whom.
  id_seen text not null default '', id_seen_on date, id_seen_by uuid,
  primary key(institution_id,person_id), unique(institution_id,admission_no),
  foreign key(institution_id,person_id) references person(institution_id,id),
  foreign key(institution_id,id_seen_by) references person(institution_id,id));

create table enrolment(
  institution_id uuid not null, id uuid not null default gen_random_uuid(),
  student_id uuid not null, class_id uuid not null, roll_no int not null check(roll_no>0),
  started date not null default today(), ended date,
  primary key(institution_id,id),
  foreign key(institution_id,student_id) references student(institution_id,person_id),
  foreign key(institution_id,class_id) references class_group(institution_id,id));
create unique index one_class_now on enrolment(institution_id,student_id) where ended is null;
create unique index one_roll_now on enrolment(institution_id,class_id,roll_no) where ended is null;

create table family_link(
  institution_id uuid not null, id uuid not null default gen_random_uuid(),
  student_id uuid not null, guardian_id uuid not null, relation text not null,
  may_view boolean not null default true, may_collect boolean not null default true,
  adult_ok boolean not null default false,        -- set by the student after turning 18
  starts date not null default today(), ends date, primary key(institution_id,id),
  foreign key(institution_id,student_id) references student(institution_id,person_id),
  foreign key(institution_id,guardian_id) references person(institution_id,id));
create unique index one_link_now on family_link(institution_id,student_id,guardian_id) where ends is null;

create function seats_check() returns trigger language plpgsql security definer set search_path=erp,pg_temp as $$
declare s int; n int; begin
  if new.ended is not null then return new; end if;
  select seats into s from class_group where institution_id=new.institution_id and id=new.class_id for update;
  select count(*) into n from enrolment where institution_id=new.institution_id and class_id=new.class_id and ended is null and id<>new.id;
  if n>=s then raise exception 'This class is full: all % seats are taken.',s using errcode='P0001'; end if;
  return new; end $$;
create trigger seats before insert or update on enrolment for each row execute function seats_check();

-- ---------- who may see which student ----------
create function is_adult(sid uuid) returns boolean language sql stable security definer set search_path=erp,pg_temp as $$
  select coalesce((select dob <= today() - interval '18 years' from person_detail where institution_id=ctx_inst() and person_id=sid),false) $$;
create function leads_class(cid uuid) returns boolean language sql stable security definer set search_path=erp,pg_temp as $$
  select ctx_role()='teacher' and exists(select 1 from class_group where institution_id=ctx_inst() and id=cid and lead_id=ctx_person()) $$;
create function teaches_class(cid uuid) returns boolean language sql stable security definer set search_path=erp,pg_temp as $$
  select ctx_role()='teacher' and (leads_class(cid) or exists(select 1 from teaching where institution_id=ctx_inst() and class_id=cid and teacher_id=ctx_person())) $$;
create function can_see_student(sid uuid) returns boolean language sql stable security definer set search_path=erp,pg_temp as $$
  select case ctx_role()
    when 'office'  then true
    when 'student' then sid=ctx_person()
    when 'parent'  then exists(select 1 from family_link f where f.institution_id=ctx_inst() and f.student_id=sid and f.guardian_id=ctx_person()
                         and f.may_view and f.starts<=today() and (f.ends is null or f.ends>today()) and (f.adult_ok or not is_adult(sid)))
    when 'teacher' then exists(select 1 from enrolment e where e.institution_id=ctx_inst() and e.student_id=sid and e.ended is null and teaches_class(e.class_id))
    else false end $$;
-- Contact and birth details: a subject teacher does not need them, the class teacher does.
create function can_see_detail(sid uuid) returns boolean language sql stable security definer set search_path=erp,pg_temp as $$
  select can_see_student(sid) and (ctx_role()<>'teacher' or exists(select 1 from enrolment e where e.institution_id=ctx_inst() and e.student_id=sid and e.ended is null and leads_class(e.class_id))) $$;
create function in_class(cid uuid) returns boolean language sql stable security definer set search_path=erp,pg_temp as $$
  select teaches_class(cid) or exists(select 1 from enrolment e where e.institution_id=ctx_inst() and e.class_id=cid and e.ended is null and ctx_role() in('student','parent') and can_see_student(e.student_id)) $$;
create function sees_guardian(gid uuid) returns boolean language sql stable security definer set search_path=erp,pg_temp as $$
  select ctx_role()='teacher' and exists(select 1 from family_link f where f.institution_id=ctx_inst() and f.guardian_id=gid and f.ends is null and can_see_detail(f.student_id)) $$;
create function speaks_for(sid uuid) returns boolean language sql stable security definer set search_path=erp,pg_temp as $$
  select case when is_adult(sid) then ctx_role()='student' and sid=ctx_person() else ctx_role()='parent' and can_see_student(sid) end $$;

-- ---------- files, requests, consent ----------
create table file(
  institution_id uuid not null, id uuid not null default gen_random_uuid(), student_id uuid not null,
  name text not null, mime text not null check(mime in('application/pdf','image/png','image/jpeg')),
  bytes bytea not null check(length(bytes)<=2097152), added_by uuid not null, added_at timestamptz not null default now(),
  primary key(institution_id,id),
  foreign key(institution_id,student_id) references student(institution_id,person_id),
  foreign key(institution_id,added_by) references person(institution_id,id));

create table change_request(
  institution_id uuid not null, id uuid not null default gen_random_uuid(), student_id uuid not null,
  field text not null check(field in('full_name','dob','gender','mobile','email','address','mother_tongue','emergency')),
  old_value text not null, new_value text not null, reason text not null default '', file_id uuid,
  status text not null default 'waiting' check(status in('waiting','approved','refused','direct')),
  asked_by uuid not null, asked_at timestamptz not null default now(), decided_by uuid, decided_at timestamptz, decision_note text not null default '',
  primary key(institution_id,id),
  foreign key(institution_id,student_id) references student(institution_id,person_id),
  foreign key(institution_id,file_id) references file(institution_id,id),
  foreign key(institution_id,asked_by) references person(institution_id,id));
create unique index one_waiting on change_request(institution_id,student_id,field) where status='waiting';

create table consent_purpose(
  institution_id uuid not null references institution, id uuid not null default gen_random_uuid(),
  code text not null, version int not null default 1, title text not null check(length(title) between 3 and 120),
  body text not null check(length(body) between 10 and 2000), needed boolean not null default false,
  created_at timestamptz not null default now(), retired boolean not null default false,
  primary key(institution_id,id), unique(institution_id,code,version));
create table consent(
  institution_id uuid not null, id uuid not null default gen_random_uuid(), student_id uuid not null, purpose_id uuid not null,
  answer text not null check(answer in('yes','no')), by_person uuid not null, at timestamptz not null default clock_timestamp(),
  primary key(institution_id,id),
  foreign key(institution_id,student_id) references student(institution_id,person_id),
  foreign key(institution_id,purpose_id) references consent_purpose(institution_id,id),
  foreign key(institution_id,by_person) references person(institution_id,id));

-- Coaching outside the institution. Families keep this up to date themselves, so it needs no approval.
create table coaching(
  institution_id uuid not null, id uuid not null default gen_random_uuid(), student_id uuid not null,
  kind text not null check(kind in('education','sports')),
  subject text not null check(length(subject) between 2 and 80), centre text not null check(length(centre) between 2 and 120),
  coach text not null default '' check(length(coach)<=120), coach_phone text not null default '', place text not null default '' check(length(place)<=200),
  days int[] not null check(cardinality(days) between 1 and 7 and days <@ '{1,2,3,4,5,6,7}'),
  from_time time not null, to_time time not null check(to_time>from_time),
  started date, ended date, note text not null default '' check(length(note)<=500),
  updated_by uuid not null, updated_at timestamptz not null default now(), check(ended is null or started is null or ended>=started),
  primary key(institution_id,id),
  foreign key(institution_id,student_id) references student(institution_id,person_id),
  foreign key(institution_id,updated_by) references person(institution_id,id));

-- ---------- daily work ----------
create table holiday(
  institution_id uuid not null references institution, id uuid not null default gen_random_uuid(),
  day date not null, name text not null check(length(name) between 2 and 100), primary key(institution_id,id), unique(institution_id,day));

create table attendance_sheet(
  institution_id uuid not null, id uuid not null default gen_random_uuid(), class_id uuid not null, day date not null check(day<=today()),
  period int not null default 0, subject_id uuid, taken_by uuid not null, taken_at timestamptz not null default now(), fix_reason text not null default '',
  primary key(institution_id,id), unique(institution_id,class_id,day,period),
  foreign key(institution_id,class_id) references class_group(institution_id,id),
  foreign key(institution_id,subject_id) references subject(institution_id,id),
  foreign key(institution_id,taken_by) references person(institution_id,id));
create table attendance_mark(
  institution_id uuid not null, sheet_id uuid not null, student_id uuid not null,
  mark text not null check(mark in('P','A','L','E')),   -- present, absent, late, approved leave
  primary key(institution_id,sheet_id,student_id),
  foreign key(institution_id,sheet_id) references attendance_sheet(institution_id,id),
  foreign key(institution_id,student_id) references student(institution_id,person_id));

create table timetable_slot(
  institution_id uuid not null, id uuid not null default gen_random_uuid(), class_id uuid not null,
  weekday int not null check(weekday between 1 and 7), period int not null check(period between 1 and 12),
  subject_id uuid not null, teacher_id uuid not null, room text not null default '', primary key(institution_id,id),
  constraint class_clash unique(institution_id,class_id,weekday,period),
  constraint teacher_clash unique(institution_id,teacher_id,weekday,period),
  foreign key(institution_id,class_id) references class_group(institution_id,id),
  foreign key(institution_id,subject_id) references subject(institution_id,id),
  foreign key(institution_id,teacher_id) references person(institution_id,id));
create unique index room_clash on timetable_slot(institution_id,lower(room),weekday,period) where room<>'';

create table leave_request(
  institution_id uuid not null, id uuid not null default gen_random_uuid(), person_id uuid not null, student boolean not null,
  from_day date not null, to_day date not null check(to_day>=from_day and to_day-from_day<=90),
  reason text not null check(length(reason) between 3 and 500),
  status text not null default 'waiting' check(status in('waiting','approved','refused','cancelled')),
  asked_by uuid not null, asked_at timestamptz not null default now(), decided_by uuid, decided_at timestamptz, decision_note text not null default '',
  primary key(institution_id,id), foreign key(institution_id,person_id) references person(institution_id,id),
  foreign key(institution_id,asked_by) references person(institution_id,id));

create table notice(
  institution_id uuid not null references institution, id uuid not null default gen_random_uuid(),
  title text not null check(length(title) between 3 and 120), body text not null check(length(body) between 3 and 4000),
  audience text not null check(audience in('all','staff','families','class')), class_id uuid, show_from date not null default today(),
  by_person uuid not null, at timestamptz not null default now(), withdrawn boolean not null default false,
  primary key(institution_id,id), check((audience='class')=(class_id is not null)),
  foreign key(institution_id,class_id) references class_group(institution_id,id),
  foreign key(institution_id,by_person) references person(institution_id,id));
create table notice_read(
  institution_id uuid not null, notice_id uuid not null, person_id uuid not null, at timestamptz not null default now(),
  primary key(institution_id,notice_id,person_id),
  foreign key(institution_id,notice_id) references notice(institution_id,id),
  foreign key(institution_id,person_id) references person(institution_id,id));

create table activity_log(
  id bigint generated always as identity primary key, institution_id uuid not null references institution,
  at timestamptz not null default clock_timestamp(), person_id uuid, role text not null, action text not null, object text not null, object_id uuid, note text not null default '');
create index on activity_log(institution_id,at desc);

-- ---------- activity log: written by the database, so no screen can forget it ----------
create function log_change() returns trigger language plpgsql security definer set search_path=erp,pg_temp as $$
declare r jsonb := to_jsonb(coalesce(new,old)); o jsonb; f text := ''; begin
  if tg_op='UPDATE' then o:=to_jsonb(old);
    select coalesce(string_agg(k,', ' order by k),'') into f from jsonb_object_keys(r) k where r->k is distinct from o->k;
    if f='' then return null; end if;
  end if;
  insert into activity_log(institution_id,person_id,role,action,object,object_id,note)
  values(coalesce((r->>'institution_id')::uuid,(r->>'id')::uuid),ctx_person(),coalesce(nullif(ctx_role(),''),'system'),lower(tg_op),tg_table_name,
    coalesce(r->>'id',r->>'person_id',r->>'student_id',r->>'notice_id')::uuid,f);
  return null; end $$;
do $$ declare t text; begin
  foreach t in array array['institution','academic_year','class_group','subject','teaching','person','person_detail','student','enrolment','family_link','file',
    'change_request','consent_purpose','consent','holiday','attendance_sheet','timetable_slot','leave_request','notice','coaching','membership'] loop
    execute format('create trigger log after insert or update or delete on %I for each row execute function log_change()',t);
  end loop; end $$;
create function log_mark() returns trigger language plpgsql security definer set search_path=erp,pg_temp as $$ begin
  if new.mark is distinct from old.mark then
    insert into activity_log(institution_id,person_id,role,action,object,object_id,note)
    values(new.institution_id,ctx_person(),ctx_role(),'update','attendance_mark',new.student_id,old.mark||' to '||new.mark); end if;
  return null; end $$;
create trigger log after update on attendance_mark for each row execute function log_mark();
create function log_view(o text, oid uuid, n text) returns void language sql security definer set search_path=erp,pg_temp as $$
  insert into activity_log(institution_id,person_id,role,action,object,object_id,note) values(ctx_inst(),ctx_person(),ctx_role(),'view',o,oid,n) $$;

-- ---------- decisions ----------
create function decide_change(rid uuid, ok boolean, n text) returns text language plpgsql security definer set search_path=erp,pg_temp as $$
declare r change_request; cur text; begin
  if ctx_role()<>'office' then raise exception 'Only the office can decide this.' using errcode='42501'; end if;
  select * into r from change_request where institution_id=ctx_inst() and id=rid for update;
  if not found then raise exception 'This request was not found.'; end if;
  if r.status<>'waiting' then raise exception 'This request is already decided.'; end if;
  if r.asked_by=ctx_person() then raise exception 'You asked for this change, so another person must decide it.'; end if;
  if ok then
    if r.field='full_name' then select full_name into cur from person where institution_id=r.institution_id and id=r.student_id for update;
    else execute format('select coalesce(%I::text,'''') from person_detail where institution_id=$1 and person_id=$2 for update',r.field) into cur using r.institution_id,r.student_id; end if;
    if cur is distinct from r.old_value then raise exception 'The record changed after this request was sent. Refuse it and ask for a new one.'; end if;
    perform set_field(r.student_id,r.field,r.new_value);
  end if;
  update change_request set status=case when ok then 'approved' else 'refused' end,decided_by=ctx_person(),decided_at=now(),decision_note=n where institution_id=ctx_inst() and id=rid;
  return r.field; end $$;
create function set_field(sid uuid, f text, v text) returns void language plpgsql security definer set search_path=erp,pg_temp as $$ begin
  if ctx_role()<>'office' then raise exception 'Only the office can change this.' using errcode='42501'; end if;
  if f='full_name' then update person set full_name=v where institution_id=ctx_inst() and id=sid;
  elsif f='dob' then update person_detail set dob=v::date where institution_id=ctx_inst() and person_id=sid;
  elsif f in('gender','mobile','email','address','mother_tongue','emergency') then execute format('update person_detail set %I=$1 where institution_id=$2 and person_id=$3',f) using v,ctx_inst(),sid;
  else raise exception 'Unknown field'; end if; end $$;
create function decide_leave(rid uuid, ok boolean, n text) returns void language plpgsql security definer set search_path=erp,pg_temp as $$
declare r leave_request; begin
  select * into r from leave_request where institution_id=ctx_inst() and id=rid for update;
  if not found or not (ctx_role()='office' or (r.student and exists(select 1 from enrolment e where e.institution_id=ctx_inst() and e.student_id=r.person_id and e.ended is null and leads_class(e.class_id))))
    then raise exception 'You cannot decide this leave.' using errcode='42501'; end if;
  if r.status<>'waiting' then raise exception 'This leave is already decided.'; end if;
  if ctx_person() in(r.asked_by,r.person_id) then raise exception 'You asked for this leave, so another person must decide it.'; end if;
  update leave_request set status=case when ok then 'approved' else 'refused' end,decided_by=ctx_person(),decided_at=now(),decision_note=n where institution_id=ctx_inst() and id=rid;
  if ok and r.student then
    update attendance_mark m set mark='E' from attendance_sheet s where s.institution_id=ctx_inst() and m.institution_id=ctx_inst() and m.sheet_id=s.id and m.student_id=r.person_id and m.mark='A' and s.day between r.from_day and r.to_day;
  end if; end $$;
create function on_leave(sid uuid, d date) returns boolean language sql stable security definer set search_path=erp,pg_temp as $$
  select can_see_student(sid) and exists(select 1 from leave_request where institution_id=ctx_inst() and person_id=sid and student and status='approved' and d between from_day and to_day) $$;
create function set_adult_ok(link uuid, ok boolean) returns void language plpgsql security definer set search_path=erp,pg_temp as $$ begin
  update family_link set adult_ok=ok where institution_id=ctx_inst() and id=link and student_id=ctx_person() and ctx_role()='student' and is_adult(ctx_person());
  if not found then raise exception 'Only a student aged 18 or over can change this.' using errcode='42501'; end if; end $$;
create function cancel_leave(rid uuid) returns void language plpgsql security definer set search_path=erp,pg_temp as $$ begin
  update leave_request set status='cancelled' where institution_id=ctx_inst() and id=rid and asked_by=ctx_person() and status='waiting';
  if not found then raise exception 'Only your own waiting request can be cancelled.'; end if; end $$;

-- ---------- row rules ----------
do $$ declare t text; begin
  foreach t in array array['institution','person','person_detail','student','enrolment','family_link','academic_year','class_group','subject','teaching','file','change_request',
    'consent_purpose','consent','holiday','attendance_sheet','attendance_mark','timetable_slot','leave_request','notice','notice_read','coaching','activity_log'] loop
    execute format('alter table %I enable row level security',t); end loop;
  -- shared reference lists: every member reads, only the office writes
  foreach t in array array['academic_year','class_group','subject','teaching','consent_purpose','holiday','timetable_slot'] loop
    execute format('create policy r on %I for select to erp_app using(institution_id=ctx_inst())',t);
    execute format('create policy w on %I for all to erp_app using(institution_id=ctx_inst() and ctx_role()=''office'') with check(institution_id=ctx_inst() and ctx_role()=''office'')',t); end loop;
  foreach t in array array['person','person_detail','student','enrolment','family_link'] loop
    execute format('create policy w on %I for all to erp_app using(institution_id=ctx_inst() and ctx_role()=''office'') with check(institution_id=ctx_inst() and ctx_role()=''office'')',t); end loop;
end $$;
create policy r on institution for select to erp_app using(id=ctx_inst());
create policy w on institution for update to erp_app using(id=ctx_inst() and ctx_role()='office') with check(id=ctx_inst() and ctx_role()='office');
create policy r on person for select to erp_app using(institution_id=ctx_inst() and (id=ctx_person() or (kind='staff' and ctx_role()<>'support') or can_see_student(id) and kind='student' or kind='guardian' and sees_guardian(id)));
create policy r on person_detail for select to erp_app using(institution_id=ctx_inst() and (person_id=ctx_person() or can_see_detail(person_id) or sees_guardian(person_id)));
create policy r on student for select to erp_app using(institution_id=ctx_inst() and can_see_student(person_id));
create policy r on enrolment for select to erp_app using(institution_id=ctx_inst() and can_see_student(student_id));
create policy r on family_link for select to erp_app using(institution_id=ctx_inst() and (guardian_id=ctx_person() or (ctx_role()<>'parent' and can_see_detail(student_id))));
create policy r on file for select to erp_app using(institution_id=ctx_inst() and (ctx_role()='office' or added_by=ctx_person()));
create policy i on file for insert to erp_app with check(institution_id=ctx_inst() and can_see_detail(student_id) and added_by=ctx_person());
create policy r on change_request for select to erp_app using(institution_id=ctx_inst() and can_see_detail(student_id));
create policy i on change_request for insert to erp_app with check(institution_id=ctx_inst() and can_see_detail(student_id) and asked_by=ctx_person() and (status='waiting' or (status='direct' and ctx_role()='office')));
create policy r on consent for select to erp_app using(institution_id=ctx_inst() and can_see_student(student_id));
create policy i on consent for insert to erp_app with check(institution_id=ctx_inst() and by_person=ctx_person() and speaks_for(student_id));
create policy r on attendance_sheet for select to erp_app using(institution_id=ctx_inst() and (ctx_role()='office' or in_class(class_id)));
create policy i on attendance_sheet for insert to erp_app with check(institution_id=ctx_inst() and taken_by=ctx_person() and (ctx_role()='office' or (teaches_class(class_id) and day=today())));
create policy u on attendance_sheet for update to erp_app using(institution_id=ctx_inst() and (ctx_role()='office' or (teaches_class(class_id) and day=today()))) with check(institution_id=ctx_inst());
create policy r on attendance_mark for select to erp_app using(institution_id=ctx_inst() and can_see_student(student_id));
create function may_mark(sh uuid, sid uuid) returns boolean language sql stable security definer set search_path=erp,pg_temp as $$
  select exists(select 1 from attendance_sheet s join enrolment e on e.institution_id=s.institution_id and e.class_id=s.class_id and e.student_id=sid
    where s.institution_id=ctx_inst() and s.id=sh and (ctx_role()='office' or (teaches_class(s.class_id) and s.day=today()))) $$;
create policy i on attendance_mark for insert to erp_app with check(institution_id=ctx_inst() and may_mark(sheet_id,student_id));
create policy u on attendance_mark for update to erp_app using(institution_id=ctx_inst() and may_mark(sheet_id,student_id)) with check(institution_id=ctx_inst() and may_mark(sheet_id,student_id));
create policy r on leave_request for select to erp_app using(institution_id=ctx_inst() and (ctx_role()='office' or person_id=ctx_person() or (student and can_see_detail(person_id))));
create policy i on leave_request for insert to erp_app with check(institution_id=ctx_inst() and asked_by=ctx_person() and status='waiting' and
  ((student and speaks_for(person_id)) or (not student and person_id=ctx_person() and ctx_role() in('office','teacher'))));
create policy r on notice for select to erp_app using(institution_id=ctx_inst() and (ctx_role()='office' or by_person=ctx_person() or (not withdrawn and show_from<=today() and
  ((audience='all' and ctx_role()<>'support') or (audience='staff' and ctx_role()='teacher') or (audience='families' and ctx_role() in('parent','student')) or (audience='class' and in_class(class_id))))));
create policy i on notice for insert to erp_app with check(institution_id=ctx_inst() and by_person=ctx_person() and (ctx_role()='office' or (audience='class' and teaches_class(class_id))));
create policy u on notice for update to erp_app using(institution_id=ctx_inst() and (ctx_role()='office' or by_person=ctx_person())) with check(institution_id=ctx_inst());
create policy r on notice_read for select to erp_app using(institution_id=ctx_inst() and (person_id=ctx_person() or ctx_role()='office'));
create policy i on notice_read for insert to erp_app with check(institution_id=ctx_inst() and person_id=ctx_person());
create policy r on coaching for select to erp_app using(institution_id=ctx_inst() and can_see_detail(student_id));
create policy i on coaching for insert to erp_app with check(institution_id=ctx_inst() and can_see_detail(student_id) and updated_by=ctx_person());
create policy u on coaching for update to erp_app using(institution_id=ctx_inst() and can_see_detail(student_id)) with check(institution_id=ctx_inst() and can_see_detail(student_id) and updated_by=ctx_person());
create policy r on activity_log for select to erp_app using(institution_id=ctx_inst() and ctx_role() in('office','support'));

-- ---------- what each connection may do at all ----------
revoke execute on all functions in schema erp from public;
grant usage on schema erp to erp_app, erp_auth;
grant execute on all functions in schema erp to erp_app;
grant execute on function ctx_inst(),ctx_person(),ctx_role(),today() to erp_auth;
grant select on institution,person,person_detail,student,enrolment,family_link,academic_year,class_group,subject,teaching,file,change_request,consent_purpose,consent,
  holiday,attendance_sheet,attendance_mark,timetable_slot,leave_request,notice,notice_read,coaching,activity_log to erp_app;
grant insert on person,person_detail,student,enrolment,family_link,academic_year,class_group,subject,teaching,file,change_request,consent_purpose,consent,
  holiday,attendance_sheet,attendance_mark,timetable_slot,leave_request,notice,notice_read,coaching to erp_app;
grant update(kind,subject,centre,coach,coach_phone,place,days,from_time,to_time,started,ended,note,updated_by,updated_at) on coaching to erp_app;
grant update(name,city,work_days,periods,min_attendance,board) on institution to erp_app;
grant update on academic_year,class_group,subject,teaching,person,student,attendance_sheet,attendance_mark,timetable_slot to erp_app;
grant update(ended) on enrolment to erp_app;
grant update(ends,may_view,may_collect) on family_link to erp_app;
grant update(retired) on consent_purpose to erp_app;
grant update(withdrawn) on notice to erp_app;
grant delete on holiday,timetable_slot,teaching to erp_app;
-- the sign-in connection: accounts and sessions only, no student data
grant select,insert,update on account,membership to erp_auth;
grant select,insert,update,delete on session,otp,attempt to erp_auth;
grant select,insert on institution to erp_auth;
grant select(institution_id,id,full_name),insert on person to erp_auth;
create policy a on institution for all to erp_auth using(true) with check(true);
create policy a on person for all to erp_auth using(true) with check(true);
reset role;
