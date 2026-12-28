set role erp_owner;
set search_path = erp;

-- ---------- consent given on paper ----------
-- by_person is always the person who gave the answer. For paper, the office person who typed it in is recorded_by.
alter table consent add column recorded_by uuid, add column signed_on date, add column file_id uuid,
  add column paper_note text not null default '' check(length(paper_note)<=200),
  add foreign key(institution_id,recorded_by) references person(institution_id,id),
  add foreign key(institution_id,file_id) references file(institution_id,id),
  add constraint paper_or_online check(case when recorded_by is null then signed_on is null and file_id is null and paper_note='' else signed_on is not null and (file_id is not null or paper_note<>'') end);

create function paper_check() returns trigger language plpgsql security definer set search_path=erp,pg_temp as $$
declare d date; begin
  if new.recorded_by is null then return new; end if;
  if ctx_role()<>'office' or new.institution_id is distinct from ctx_inst() then raise exception 'Only the office can record a paper form.' using errcode='42501'; end if;
  if is_adult(new.student_id) then
    if new.by_person<>new.student_id then raise exception 'This student is 18 or over, so the student must sign.'; end if;
  elsif not exists(select 1 from family_link where institution_id=ctx_inst() and student_id=new.student_id and guardian_id=new.by_person and may_view and starts<=today() and (ends is null or ends>today()))
    then raise exception 'A parent or guardian linked to this student must sign.'; end if;
  if new.signed_on>today() then raise exception 'The date signed is in the future.'; end if;
  select (created_at at time zone 'Asia/Kolkata')::date into d from consent_purpose where institution_id=ctx_inst() and id=new.purpose_id and not retired;
  if not found then raise exception 'The wording has changed. Print the form again.'; end if;
  if new.signed_on<d then raise exception 'The present wording was written on %. A form signed before that does not cover it.',to_char(d,'FMDD Mon YYYY'); end if;
  if new.file_id is not null and not exists(select 1 from file where institution_id=ctx_inst() and id=new.file_id and student_id=new.student_id) then raise exception 'The scan belongs to another student.'; end if;
  -- An old paper form must never replace a newer answer.
  if exists(select 1 from consent where institution_id=ctx_inst() and student_id=new.student_id and purpose_id=new.purpose_id
    and (case when recorded_by is null then (at at time zone 'Asia/Kolkata')::date>=new.signed_on else signed_on>new.signed_on end))
    then raise exception 'There is already a newer answer than this form. The newer answer stays.'; end if;
  return new; end $$;
create trigger paper before insert on consent for each row execute function paper_check();
drop policy i on consent;
create policy i on consent for insert to erp_app with check(institution_id=ctx_inst() and recorded_by is null and by_person=ctx_person() and speaks_for(student_id));
create policy p on consent for insert to erp_app with check(institution_id=ctx_inst() and recorded_by=ctx_person() and ctx_role()='office');

-- ---------- moving to a new year ----------
-- The plan for each student. No class means the student is leaving.
create table year_move(
  institution_id uuid not null, student_id uuid not null, to_class uuid, set_by uuid not null, set_at timestamptz not null default now(),
  primary key(institution_id,student_id),
  foreign key(institution_id,student_id) references student(institution_id,person_id),
  foreign key(institution_id,to_class) references class_group(institution_id,id),
  foreign key(institution_id,set_by) references person(institution_id,id));
alter table year_move enable row level security;
create policy w on year_move for all to erp_app using(institution_id=ctx_inst() and ctx_role()='office') with check(institution_id=ctx_inst() and ctx_role()='office' and set_by=ctx_person());

-- Students can only be placed in classes of the current year.
create or replace function seats_check() returns trigger language plpgsql security definer set search_path=erp,pg_temp as $$
declare s int; n int; begin
  if new.ended is not null then return new; end if;
  select seats into s from class_group where institution_id=new.institution_id and id=new.class_id for update;
  if s is not null and not exists(select 1 from class_group c join academic_year y on y.institution_id=c.institution_id and y.id=c.year_id where c.institution_id=new.institution_id and c.id=new.class_id and y.current)
    then raise exception 'This class is not in the current year.'; end if;
  select count(*) into n from enrolment where institution_id=new.institution_id and class_id=new.class_id and ended is null and id<>new.id;
  if n>=s then raise exception 'This class is full: all % seats are taken.',s using errcode='P0001'; end if;
  return new; end $$;

-- Attendance is counted for the current year only.
create function year_marks(sid uuid) returns table(n bigint, ok bigint) language sql stable security definer set search_path=erp,pg_temp as $$
  select count(*),count(*) filter(where m.mark in('P','L')) from attendance_mark m
  join attendance_sheet s on s.institution_id=m.institution_id and s.id=m.sheet_id join class_group c on c.institution_id=s.institution_id and c.id=s.class_id
  join academic_year y on y.institution_id=c.institution_id and y.id=c.year_id and y.current
  where m.institution_id=ctx_inst() and m.student_id=sid and can_see_student(sid) $$;

revoke execute on function paper_check(),year_marks(uuid) from public;
grant execute on function paper_check(),year_marks(uuid) to erp_app;
grant select,insert,update,delete on year_move to erp_app;
reset role;
