set role erp_owner;
set search_path = erp;

-- ---------- accounts staff: fees only ----------
alter table membership drop constraint membership_role_check;
alter table membership add constraint membership_role_check check(role in('office','teacher','student','parent','support','accounts'));
alter table institution add column pay_provider text not null default 'none' check(pay_provider in('none','practice'));

create function fin() returns boolean language sql stable set search_path=erp,pg_temp as $$ select ctx_role() in('office','accounts') $$;
create function can_see_fees(sid uuid) returns boolean language sql stable security definer set search_path=erp,pg_temp as $$
  select exists(select 1 from student where institution_id=ctx_inst() and person_id=sid) and (fin() or (ctx_role() in('parent','student') and can_see_student(sid))) $$;
create function can_pay(sid uuid) returns boolean language sql stable security definer set search_path=erp,pg_temp as $$
  select exists(select 1 from student where institution_id=ctx_inst() and person_id=sid) and ((ctx_role()='parent' and can_see_student(sid)) or (ctx_role()='student' and sid=ctx_person() and is_adult(sid))) $$;
create policy acc on person for select to erp_app using(institution_id=ctx_inst() and ctx_role()='accounts' and kind='student');
create policy acc on student for select to erp_app using(institution_id=ctx_inst() and ctx_role()='accounts');
create policy acc on enrolment for select to erp_app using(institution_id=ctx_inst() and ctx_role()='accounts');

-- ---------- fees. All amounts are whole paise. ----------
create table fee(
  institution_id uuid not null, id uuid not null default gen_random_uuid(), year_id uuid not null, name text not null check(length(name) between 3 and 80),
  amount bigint not null check(amount between 100 and 1000000000), due_on date not null, late_fee bigint not null default 0 check(late_fee between 0 and 100000000),
  published_at timestamptz, made_by uuid not null, primary key(institution_id,id), unique(institution_id,year_id,name),
  foreign key(institution_id,year_id) references academic_year(institution_id,id), foreign key(institution_id,made_by) references person(institution_id,id));
create table fee_class(institution_id uuid not null, fee_id uuid not null, class_id uuid not null, primary key(institution_id,fee_id,class_id),
  foreign key(institution_id,fee_id) references fee(institution_id,id), foreign key(institution_id,class_id) references class_group(institution_id,id));
create table due(
  institution_id uuid not null, id uuid not null default gen_random_uuid(), student_id uuid not null, fee_id uuid, title text not null check(length(title) between 3 and 80),
  due_on date not null, late_fee bigint not null default 0, at timestamptz not null default clock_timestamp(), primary key(institution_id,id), unique(institution_id,fee_id,student_id),
  foreign key(institution_id,student_id) references student(institution_id,person_id), foreign key(institution_id,fee_id) references fee(institution_id,id));
create table payment(
  institution_id uuid not null, id uuid not null default gen_random_uuid(), student_id uuid not null, amount bigint not null check(amount>=100),
  mode text not null check(mode in('cash','cheque','transfer','upi','online')), status text not null check(status in('started','paid','failed','problem','cancelled')),
  reference text not null default '' check(length(reference)<=80), payer text not null default '' check(length(payer)<=120), started_by uuid, created_at timestamptz not null default now(),
  paid_on date, receipt_no text, provider_ref text, received bigint, primary key(institution_id,id), unique(institution_id,receipt_no), unique(institution_id,provider_ref),
  check((status in('paid','cancelled'))=(receipt_no is not null)),
  foreign key(institution_id,student_id) references student(institution_id,person_id), foreign key(institution_id,started_by) references person(institution_id,id));
create unique index one_reference on payment(institution_id,mode,lower(reference)) where status='paid' and mode in('transfer','upi');
-- The ledger is only ever added to. Plus means owed, minus means paid or reduced. No due_id means credit held for the student.
create table ledger(
  institution_id uuid not null, id bigint generated always as identity, student_id uuid not null, due_id uuid, payment_id uuid,
  kind text not null check(kind in('due','late','concession','payment','transfer','removed','refund','cancel')), amount bigint not null check(amount<>0),
  by_person uuid, at timestamptz not null default clock_timestamp(), note text not null default '', primary key(institution_id,id),
  foreign key(institution_id,student_id) references student(institution_id,person_id), foreign key(institution_id,due_id) references due(institution_id,id), foreign key(institution_id,payment_id) references payment(institution_id,id));
create index on ledger(institution_id,student_id); create index on ledger(institution_id,due_id); create index on ledger(institution_id,payment_id);
create function no_edit() returns trigger language plpgsql as $$ begin raise exception 'Ledger entries are never edited or removed.'; end $$;
create trigger keep before update or delete on ledger for each row execute function no_edit();
create table concession(
  institution_id uuid not null, id uuid not null default gen_random_uuid(), student_id uuid not null, reason text not null check(length(reason) between 3 and 300),
  status text not null default 'waiting' check(status in('waiting','approved','refused')), percent int check(percent between 1 and 100), given bigint, asked_by uuid not null, asked_at timestamptz not null default now(),
  decided_by uuid, decided_at timestamptz, decision_note text not null default '', primary key(institution_id,id),
  foreign key(institution_id,student_id) references student(institution_id,person_id), foreign key(institution_id,asked_by) references person(institution_id,id));
create unique index one_concession on concession(institution_id,student_id) where status='waiting';
create table money_back(
  institution_id uuid not null, id uuid not null default gen_random_uuid(), student_id uuid not null, payment_id uuid not null, kind text not null check(kind in('refund','cancel')), amount bigint not null check(amount>0),
  reason text not null check(length(reason) between 3 and 300), status text not null default 'waiting' check(status in('waiting','refused','sending','done','failed')), asked_by uuid not null, asked_at timestamptz not null default now(),
  decided_by uuid, decided_at timestamptz, decision_note text not null default '', provider_ref text, primary key(institution_id,id), check(decided_by is null or decided_by<>asked_by),
  foreign key(institution_id,student_id) references student(institution_id,person_id), foreign key(institution_id,payment_id) references payment(institution_id,id), foreign key(institution_id,asked_by) references person(institution_id,id));
create table day_match(
  institution_id uuid not null, id uuid not null default gen_random_uuid(), day date not null check(day<=today()), mode text not null, ours bigint not null, report bigint, charges bigint not null default 0 check(charges>=0), bank bigint not null check(bank>=0),
  note text not null default '' check(length(note)<=300), by_person uuid not null, at timestamptz not null default clock_timestamp(), primary key(institution_id,id), foreign key(institution_id,by_person) references person(institution_id,id));
create table counter(institution_id uuid not null references institution, name text not null, last int not null, primary key(institution_id,name));

create function next_no(prefix text) returns text language plpgsql security definer set search_path=erp,pg_temp as $$ declare y text; n int; begin
  select name into y from academic_year where institution_id=ctx_inst() and current;
  insert into counter values(ctx_inst(),prefix||'/'||coalesce(y,'-'),1) on conflict(institution_id,name) do update set last=counter.last+1 returning last into n;
  return prefix||'/'||coalesce(y,'-')||'/'||lpad(n::text,5,'0'); end $$;
-- One change of money at a time for each student.
create function lock_money(sid uuid) returns void language plpgsql security definer set search_path=erp,pg_temp as $$ begin
  perform 1 from student where institution_id=ctx_inst() and person_id=sid for update; if not found then raise exception 'This student was not found.'; end if; end $$;
create function owed(sid uuid) returns bigint language sql stable security definer set search_path=erp,pg_temp as $$
  select coalesce(sum(b),0)::bigint from (select sum(amount) b from ledger where institution_id=ctx_inst() and student_id=sid and due_id is not null group by due_id) x where b>0 and (can_see_fees(sid) or ctx_role()='payments') $$;
-- Credit that is free to use: money asked back is set aside.
create function credit(sid uuid) returns bigint language sql stable security definer set search_path=erp,pg_temp as $$
  select (-coalesce((select sum(amount) from ledger where institution_id=ctx_inst() and student_id=sid and due_id is null),0)
    -coalesce((select sum(amount) from money_back where institution_id=ctx_inst() and student_id=sid and kind='refund' and status in('waiting','sending')),0))::bigint where can_see_fees(sid) or ctx_role()='payments' $$;

create function spread(sid uuid, total bigint, pid uuid, k text) returns bigint language plpgsql security definer set search_path=erp,pg_temp as $$
declare d record; rest bigint:=total; x bigint; begin   -- oldest fee first; returns what is left over
  for d in select u.id,sum(l.amount)::bigint b from due u join ledger l on l.institution_id=u.institution_id and l.due_id=u.id where u.institution_id=ctx_inst() and u.student_id=sid group by u.id,u.due_on,u.at having sum(l.amount)>0 order by u.due_on,u.at,u.id loop
    exit when rest=0; x:=least(rest,d.b); rest:=rest-x;
    insert into ledger(institution_id,student_id,due_id,payment_id,kind,amount,by_person) values(ctx_inst(),sid,d.id,pid,k,-x,ctx_person()); end loop;
  return rest; end $$;
create function settle(pid uuid, d date) returns void language plpgsql security definer set search_path=erp,pg_temp as $$ declare p payment; rest bigint; begin
  select * into p from payment where institution_id=ctx_inst() and id=pid; perform lock_money(p.student_id);
  rest:=spread(p.student_id,p.amount,pid,'payment');
  if rest>0 then insert into ledger(institution_id,student_id,payment_id,kind,amount,by_person,note) values(ctx_inst(),p.student_id,pid,'payment',-rest,ctx_person(),'More than was owed'); end if;
  update payment set status='paid',paid_on=d,receipt_no=next_no('R') where institution_id=ctx_inst() and id=pid; end $$;

create function publish_fee(fid uuid) returns int language plpgsql security definer set search_path=erp,pg_temp as $$ declare f fee; n int; begin
  if not fin() then raise exception 'Only the accounts office can do this.' using errcode='42501'; end if;
  select * into f from fee where institution_id=ctx_inst() and id=fid for update; if not found then raise exception 'This fee was not found.'; end if;
  with s as(insert into due(institution_id,student_id,fee_id,title,due_on,late_fee) select ctx_inst(),e.student_id,f.id,f.name,f.due_on,f.late_fee from enrolment e join fee_class k on k.institution_id=e.institution_id and k.class_id=e.class_id and k.fee_id=f.id
      where e.institution_id=ctx_inst() and e.ended is null on conflict do nothing returning id,student_id),
    l as(insert into ledger(institution_id,student_id,due_id,kind,amount,by_person) select ctx_inst(),student_id,id,'due',f.amount,ctx_person() from s returning 1) select count(*) into n from l;
  update fee set published_at=coalesce(published_at,now()) where institution_id=ctx_inst() and id=fid; return n; end $$;
create function add_due(did uuid, sid uuid, t text, a bigint, d date) returns void language plpgsql security definer set search_path=erp,pg_temp as $$ begin
  if not fin() then raise exception 'Only the accounts office can do this.' using errcode='42501'; end if; perform lock_money(sid);
  insert into due(institution_id,id,student_id,title,due_on) values(ctx_inst(),did,sid,t,d); insert into ledger(institution_id,student_id,due_id,kind,amount,by_person) values(ctx_inst(),sid,did,'due',a,ctx_person()); end $$;
create function add_late_fees() returns int language plpgsql security definer set search_path=erp,pg_temp as $$ declare n int; begin
  if not fin() then raise exception 'Only the accounts office can do this.' using errcode='42501'; end if;
  perform 1 from student where institution_id=ctx_inst() order by person_id for update;
  insert into ledger(institution_id,student_id,due_id,kind,amount,by_person) select ctx_inst(),u.student_id,u.id,'late',u.late_fee,ctx_person() from due u join ledger l on l.institution_id=u.institution_id and l.due_id=u.id
    where u.institution_id=ctx_inst() and u.late_fee>0 and u.due_on<today() group by u.institution_id,u.id,u.student_id,u.late_fee having sum(l.amount)>0 and count(*) filter(where l.kind='late')=0;
  get diagnostics n=row_count; return n; end $$;
create function remove_due(did uuid, why text) returns void language plpgsql security definer set search_path=erp,pg_temp as $$ declare u due; c bigint; p bigint; begin
  if ctx_role()<>'office' then raise exception 'Only the office can remove a fee.' using errcode='42501'; end if;
  select * into u from due where institution_id=ctx_inst() and id=did; if not found then raise exception 'This fee was not found.'; end if; perform lock_money(u.student_id);
  select coalesce(sum(amount) filter(where kind in('due','late','concession')),0),-coalesce(sum(amount) filter(where kind in('payment','transfer','cancel')),0) into c,p from ledger where institution_id=ctx_inst() and due_id=did;
  if exists(select 1 from ledger where institution_id=ctx_inst() and due_id=did and kind='removed') then raise exception 'This fee is already removed.'; end if;
  if c>0 then insert into ledger(institution_id,student_id,due_id,kind,amount,by_person,note) values(ctx_inst(),u.student_id,did,'removed',-c,ctx_person(),why); end if;
  if p>0 then insert into ledger(institution_id,student_id,due_id,kind,amount,by_person,note) values(ctx_inst(),u.student_id,did,'transfer',p,ctx_person(),'Fee removed'),(ctx_inst(),u.student_id,null,'transfer',-p,ctx_person(),'From '||u.title); end if; end $$;
create function use_credit(sid uuid) returns bigint language plpgsql security definer set search_path=erp,pg_temp as $$ declare c bigint; r bigint; begin
  if not(fin() or can_pay(sid)) then raise exception 'You cannot do this.' using errcode='42501'; end if; perform lock_money(sid);
  c:=credit(sid); if c<=0 then raise exception 'There is no credit to use.'; end if; r:=spread(sid,c,null,'transfer'); if r=c then raise exception 'Nothing is owed now.'; end if;
  insert into ledger(institution_id,student_id,kind,amount,by_person,note) values(ctx_inst(),sid,'transfer',c-r,ctx_person(),'Used for fees'); return c-r; end $$;

create function record_payment(pid uuid, sid uuid, a bigint, m text, ref text, who text, d date) returns void language plpgsql security definer set search_path=erp,pg_temp as $$ begin
  if not fin() then raise exception 'Only the accounts office can do this.' using errcode='42501'; end if; perform lock_money(sid);
  if m='online' then raise exception 'Online payments are recorded by the payment company only.'; end if;
  if exists(select 1 from payment where institution_id=ctx_inst() and id=pid) then raise exception 'This payment is already recorded.'; end if;
  if m<>'cash' and ref='' then raise exception 'Write the cheque or bank reference number.'; end if;
  if d>today() or d<today()-60 then raise exception 'The payment date must be within the last 60 days.'; end if;
  if a>owed(sid) then raise exception 'This is more than the amount owed.'; end if;
  insert into payment(institution_id,id,student_id,amount,mode,status,reference,payer,started_by) values(ctx_inst(),pid,sid,a,m,'started',ref,who,ctx_person()); perform settle(pid,d); end $$;
create function start_online(sid uuid, a bigint) returns uuid language plpgsql security definer set search_path=erp,pg_temp as $$ declare r uuid; begin
  if not can_pay(sid) then raise exception 'You cannot pay for this student.' using errcode='42501'; end if;
  if (select pay_provider from institution where id=ctx_inst())='none' then raise exception 'Online payment is not set up here yet. Pay at the office.'; end if;
  if a>owed(sid) then raise exception 'This is more than the amount owed.'; end if;
  insert into payment(institution_id,student_id,amount,mode,status,payer,started_by) select ctx_inst(),sid,a,'online','started',full_name,id from person where institution_id=ctx_inst() and id=ctx_person() returning id into r; return r; end $$;
-- Called only for a message from the payment company whose signature has been checked.
create function settle_online(pid uuid, ok boolean, a bigint, ref text) returns text language plpgsql security definer set search_path=erp,pg_temp as $$ declare p payment; n uuid; begin
  if ctx_role()<>'payments' then raise exception 'Only the payment company can confirm this.' using errcode='42501'; end if;
  select * into p from payment where institution_id=ctx_inst() and id=pid and mode='online' for update; if not found then return 'unknown'; end if;
  if ref is null or ref='' then return 'unknown'; end if;
  if exists(select 1 from payment where institution_id=ctx_inst() and provider_ref=ref and (id<>pid or status in('paid','problem'))) then return 'already'; end if;
  if not ok then if p.status='started' then update payment set status='failed' where institution_id=ctx_inst() and id=pid; return 'failed'; end if; return 'already'; end if;
  if p.status in('paid','problem') then   -- the family was charged twice for one order: the second amount is kept as its own payment
    insert into payment(institution_id,student_id,amount,mode,status,payer,started_by,provider_ref,received) values(ctx_inst(),p.student_id,a,'online','started',p.payer,p.started_by,ref,a) returning id into n; perform settle(n,today()); return 'second'; end if;
  update payment set provider_ref=ref,received=a where institution_id=ctx_inst() and id=pid;
  if a<>p.amount then update payment set status='problem' where institution_id=ctx_inst() and id=pid; return 'problem'; end if;
  perform settle(pid,today()); return 'paid'; end $$;
create function accept_payment(pid uuid) returns void language plpgsql security definer set search_path=erp,pg_temp as $$ declare p payment; begin
  if not fin() then raise exception 'Only the accounts office can do this.' using errcode='42501'; end if;
  select * into p from payment where institution_id=ctx_inst() and id=pid and status='problem' for update; if not found then raise exception 'This payment does not need a decision.'; end if;
  update payment set amount=received where institution_id=ctx_inst() and id=pid; perform settle(pid,today()); end $$;

create function decide_concession(cid uuid, ok boolean, pct int, dues uuid[], n text) returns bigint language plpgsql security definer set search_path=erp,pg_temp as $$ declare c concession; d record; x bigint; t bigint:=0; begin
  if ctx_role()<>'office' then raise exception 'Only the office can decide this.' using errcode='42501'; end if;
  select * into c from concession where institution_id=ctx_inst() and id=cid for update; if not found then raise exception 'This request was not found.'; end if;
  if c.status<>'waiting' then raise exception 'This request is already decided.'; end if; if c.asked_by=ctx_person() then raise exception 'You asked for this, so another person must decide it.'; end if;
  if ok then perform lock_money(c.student_id); if pct is null or pct not between 1 and 100 then raise exception 'Write a percent from 1 to 100.'; end if;
    for d in select u.id,sum(l.amount)::bigint b from due u join ledger l on l.institution_id=u.institution_id and l.due_id=u.id where u.institution_id=ctx_inst() and u.student_id=c.student_id and u.id=any(dues) group by u.id having sum(l.amount)>0 loop
      x:=round(d.b*pct/100.0); if x>0 then insert into ledger(institution_id,student_id,due_id,kind,amount,by_person,note) values(ctx_inst(),c.student_id,d.id,'concession',-x,ctx_person(),pct||'%'); t:=t+x; end if; end loop;
    if t=0 then raise exception 'Choose at least one unpaid fee.'; end if; end if;
  update concession set status=case when ok then 'approved' else 'refused' end,percent=case when ok then pct end,given=case when ok then t end,decided_by=ctx_person(),decided_at=now(),decision_note=n where institution_id=ctx_inst() and id=cid; return t; end $$;

create function ask_back(pid uuid, k text, a bigint, why text) returns void language plpgsql security definer set search_path=erp,pg_temp as $$ declare p payment; begin
  if not fin() then raise exception 'Only the accounts office can do this.' using errcode='42501'; end if;
  select * into p from payment where institution_id=ctx_inst() and id=pid; if not found then raise exception 'This payment was not found.'; end if; perform lock_money(p.student_id);
  select * into p from payment where institution_id=ctx_inst() and id=pid; if p.status<>'paid' then raise exception 'This receipt is not active.'; end if;
  if exists(select 1 from money_back where institution_id=ctx_inst() and payment_id=pid and (status in('waiting','sending') or (k='cancel' and status='done'))) then raise exception 'There is already a request or a refund on this receipt.'; end if;
  if k='cancel' then if p.mode='online' then raise exception 'An online payment cannot be cancelled. Refund it instead.'; end if; a:=p.amount;
  else if a>credit(p.student_id) then raise exception 'Only credit can be refunded. Remove the fee first, then the money paid for it becomes credit.'; end if;
    if a>p.amount-(select coalesce(sum(amount),0) from money_back where institution_id=ctx_inst() and payment_id=pid and status='done') then raise exception 'This is more than the payment itself.'; end if; end if;
  insert into money_back(institution_id,student_id,payment_id,kind,amount,reason,asked_by) values(ctx_inst(),p.student_id,pid,k,a,why,ctx_person()); end $$;
create function decide_back(mid uuid, ok boolean, n text) returns text language plpgsql security definer set search_path=erp,pg_temp as $$ declare m money_back; p payment; s text; begin
  if not fin() then raise exception 'Only the accounts office can do this.' using errcode='42501'; end if;
  select * into m from money_back where institution_id=ctx_inst() and id=mid; if not found then raise exception 'This request was not found.'; end if; perform lock_money(m.student_id);
  select * into m from money_back where institution_id=ctx_inst() and id=mid for update; if m.status<>'waiting' then raise exception 'This request is already decided.'; end if;
  if m.asked_by=ctx_person() then raise exception 'You asked for this, so another person must decide it.'; end if;
  select * into p from payment where institution_id=ctx_inst() and id=m.payment_id; s:=case when not ok then 'refused' when m.kind='refund' and p.mode='online' then 'sending' else 'done' end;
  update money_back set status=s,decided_by=ctx_person(),decided_at=now(),decision_note=n where institution_id=ctx_inst() and id=mid;
  if s='done' and m.kind='refund' then insert into ledger(institution_id,student_id,payment_id,kind,amount,by_person,note) values(ctx_inst(),m.student_id,p.id,'refund',m.amount,ctx_person(),n);
  elsif s='done' then
    insert into ledger(institution_id,student_id,due_id,payment_id,kind,amount,by_person,note) select ctx_inst(),m.student_id,case when exists(select 1 from ledger r where r.institution_id=ctx_inst() and r.due_id=l.due_id and r.kind='removed') then null else l.due_id end,p.id,'cancel',-l.amount,ctx_person(),m.reason
      from ledger l where l.institution_id=ctx_inst() and l.payment_id=p.id and l.kind='payment';
    if credit(m.student_id)<0 then raise exception 'The money from this receipt was already used or given back.'; end if;
    update payment set status='cancelled' where institution_id=ctx_inst() and id=p.id; end if;
  return s; end $$;
create function settle_refund(mid uuid, ok boolean, ref text) returns text language plpgsql security definer set search_path=erp,pg_temp as $$ declare m money_back; begin
  if ctx_role()<>'payments' then raise exception 'Only the payment company can confirm this.' using errcode='42501'; end if;
  select * into m from money_back where institution_id=ctx_inst() and id=mid for update; if not found then return 'unknown'; end if; if m.status<>'sending' then return 'already'; end if;
  update money_back set status=case when ok then 'done' else 'failed' end,provider_ref=ref where institution_id=ctx_inst() and id=mid;
  if ok then insert into ledger(institution_id,student_id,payment_id,kind,amount,note) values(ctx_inst(),m.student_id,m.payment_id,'refund',m.amount,ref); end if; return case when ok then 'done' else 'failed' end; end $$;

-- ---------- certificates and ID cards ----------
create table cert_request(
  institution_id uuid not null, id uuid not null default gen_random_uuid(), student_id uuid not null, type text not null check(type in('bonafide','character','fee','transfer')), purpose text not null check(length(purpose) between 3 and 200),
  status text not null default 'waiting' check(status in('waiting','issued','refused')), asked_by uuid not null, asked_at timestamptz not null default now(), decided_by uuid, decided_at timestamptz, decision_note text not null default '', primary key(institution_id,id),
  foreign key(institution_id,student_id) references student(institution_id,person_id), foreign key(institution_id,asked_by) references person(institution_id,id));
create unique index one_cert_request on cert_request(institution_id,student_id,type) where status='waiting';
create table certificate(
  institution_id uuid not null, id uuid not null default gen_random_uuid(), student_id uuid not null, type text not null, number text not null, body jsonb not null, code text not null unique default replace(gen_random_uuid()::text,'-',''),
  issued_by uuid not null, issued_on date not null default today(), withdrawn_on date, withdrawn_note text not null default '', primary key(institution_id,id), unique(institution_id,number),
  foreign key(institution_id,student_id) references student(institution_id,person_id), foreign key(institution_id,issued_by) references person(institution_id,id));
create unique index one_transfer on certificate(institution_id,student_id) where type='transfer' and withdrawn_on is null;
create function issue_certificate(sid uuid, t text, b jsonb, rid uuid, leaving boolean) returns uuid language plpgsql security definer set search_path=erp,pg_temp as $$ declare r uuid; begin
  if ctx_role()<>'office' then raise exception 'Only the office can issue certificates.' using errcode='42501'; end if;
  if not exists(select 1 from student where institution_id=ctx_inst() and person_id=sid) then raise exception 'This student was not found.'; end if;
  if rid is not null then update cert_request set status='issued',decided_by=ctx_person(),decided_at=now() where institution_id=ctx_inst() and id=rid and student_id=sid and type=t and status='waiting'; if not found then raise exception 'This request is already decided.'; end if; end if;
  insert into certificate(institution_id,student_id,type,number,body,issued_by) values(ctx_inst(),sid,t,next_no(case t when 'bonafide' then 'BON' when 'character' then 'CHR' when 'fee' then 'FEE' else 'TC' end),b,ctx_person()) returning id into r;
  if t='transfer' and leaving then update enrolment set ended=today() where institution_id=ctx_inst() and student_id=sid and ended is null; end if; return r; end $$;
create function withdraw_certificate(cid uuid, why text) returns void language plpgsql security definer set search_path=erp,pg_temp as $$ begin
  if ctx_role()<>'office' then raise exception 'Only the office can do this.' using errcode='42501'; end if;
  update certificate set withdrawn_on=today(),withdrawn_note=why where institution_id=ctx_inst() and id=cid and withdrawn_on is null; if not found then raise exception 'This certificate is already withdrawn.'; end if; end $$;
-- Anyone holding the paper can check it. Only the initials are shown.
create function verify_certificate(c text) returns table(place text,type text,number text,issued_on date,withdrawn boolean,initials text) language sql stable security definer set search_path=erp,pg_temp as $$
  select i.name,x.type,x.number,x.issued_on,x.withdrawn_on is not null,(select string_agg(left(w,1),'. ' order by n)||'.' from regexp_split_to_table(trim(p.full_name),'\s+') with ordinality z(w,n))
  from certificate x join institution i on i.id=x.institution_id join person p on p.institution_id=x.institution_id and p.id=x.student_id where x.code=c and length(c)=32 $$;

create table photo(institution_id uuid not null, student_id uuid not null, mime text not null check(mime in('image/png','image/jpeg')), bytes bytea not null check(length(bytes)<=2097152), by_person uuid not null, at timestamptz not null default now(), primary key(institution_id,student_id),
  foreign key(institution_id,student_id) references student(institution_id,person_id), foreign key(institution_id,by_person) references person(institution_id,id));
create table id_card(
  institution_id uuid not null, id uuid not null default gen_random_uuid(), student_id uuid not null, year_id uuid not null, copy int not null, status text not null default 'valid' check(status in('valid','lost')), made_by uuid not null, made_on date not null default today(), lost_on date,
  primary key(institution_id,id), unique(institution_id,student_id,year_id,copy), foreign key(institution_id,student_id) references student(institution_id,person_id), foreign key(institution_id,year_id) references academic_year(institution_id,id), foreign key(institution_id,made_by) references person(institution_id,id));
create unique index one_card on id_card(institution_id,student_id,year_id) where status='valid';
create function lost_card(cid uuid) returns void language plpgsql security definer set search_path=erp,pg_temp as $$ begin
  update id_card set status='lost',lost_on=today() where institution_id=ctx_inst() and id=cid and status='valid' and (ctx_role()='office' or (ctx_role() in('parent','student') and can_see_student(student_id)));
  if not found then raise exception 'This card was not found.' using errcode='42501'; end if; end $$;

-- ---------- help desk ----------
create table safety_team(institution_id uuid not null, person_id uuid not null, primary key(institution_id,person_id), foreign key(institution_id,person_id) references person(institution_id,id));
create table ticket(
  institution_id uuid not null references institution, id uuid not null default gen_random_uuid(), kind text not null check(kind in('bullying','abuse','ragging','danger','fees','records','teaching','transport','other')),
  safety boolean not null generated always as(kind in('bullying','abuse','ragging','danger')) stored, hidden boolean not null, about_person uuid, status text not null default 'open' check(status in('open','answered','closed')),
  at timestamptz not null default now(), last_at timestamptz not null default now(), primary key(institution_id,id), foreign key(institution_id,about_person) references person(institution_id,id));
-- Kept apart from the ticket, so a hidden name cannot be read together with it.
create table ticket_sender(institution_id uuid not null, ticket_id uuid not null, person_id uuid not null, primary key(institution_id,ticket_id), foreign key(institution_id,ticket_id) references ticket(institution_id,id), foreign key(institution_id,person_id) references person(institution_id,id));
create table ticket_msg(institution_id uuid not null, id uuid not null default gen_random_uuid(), ticket_id uuid not null, by_staff uuid, body text not null check(length(body) between 1 and 4000), at timestamptz not null default clock_timestamp(), primary key(institution_id,id),
  foreign key(institution_id,ticket_id) references ticket(institution_id,id), foreign key(institution_id,by_staff) references person(institution_id,id));
-- Who may read it: the office for ordinary messages, the safety team for safety reports, never the staff member it is about.
-- If nobody in the team is free to read a safety report, the rest of the office receives it.
create function readers(saf boolean, about uuid) returns setof uuid language sql stable security definer set search_path=erp,pg_temp as $$
  with staff as(select distinct p.id,bool_or(m.role='office') office from person p join membership m on m.institution_id=p.institution_id and m.person_id=p.id and m.role in('office','teacher','accounts') and (m.expires_at is null or m.expires_at>now())
      where p.institution_id=ctx_inst() and p.active and p.id is distinct from about group by p.id),
    team as(select id from staff where id in(select person_id from safety_team where institution_id=ctx_inst()))
  select id from team where saf union select id from staff where office and (not saf or not exists(select 1 from team)) $$;
create function mine_ticket(tid uuid) returns boolean language sql stable security definer set search_path=erp,pg_temp as $$ select exists(select 1 from ticket_sender where institution_id=ctx_inst() and ticket_id=tid and person_id=ctx_person()) $$;
create function reads_ticket(tid uuid) returns boolean language sql stable security definer set search_path=erp,pg_temp as $$
  select ctx_role() in('office','teacher','accounts') and not mine_ticket(tid) and exists(select 1 from ticket t where t.institution_id=ctx_inst() and t.id=tid and ctx_person() in(select readers(t.safety,t.about_person))) $$;
create function ask_help(k text, hide boolean, about uuid, b text) returns uuid language plpgsql security definer set search_path=erp,pg_temp as $$ declare r uuid; s boolean:=k in('bullying','abuse','ragging','danger'); begin
  if ctx_person() is null or ctx_role() not in('office','teacher','accounts','student','parent') then raise exception 'You cannot do this.' using errcode='42501'; end if;
  if not exists(select 1 from readers(s,about) x where x<>ctx_person()) then raise exception 'Nobody else here can receive this message. If someone is in danger, call 112. For a child, call 1098.'; end if;
  insert into ticket(institution_id,kind,hidden,about_person) values(ctx_inst(),k,hide,about) returning id into r; insert into ticket_sender values(ctx_inst(),r,ctx_person()); insert into ticket_msg(institution_id,ticket_id,body) values(ctx_inst(),r,b);
  insert into activity_log(institution_id,role,action,object,note) values(ctx_inst(),'system','insert',case when s then 'safety report' else 'help message' end,''); return r; end $$;
create function reply_help(tid uuid, b text, done boolean) returns void language plpgsql security definer set search_path=erp,pg_temp as $$ declare m boolean:=mine_ticket(tid); begin
  if not(m or reads_ticket(tid)) then raise exception 'You cannot do this.' using errcode='42501'; end if;
  if b='' and not(m and done) then raise exception 'Write an answer.'; end if;
  if b<>'' then insert into ticket_msg(institution_id,ticket_id,by_staff,body) values(ctx_inst(),tid,case when not m then ctx_person() end,b); end if;
  update ticket set status=case when done then 'closed' when m then 'open' else 'answered' end,last_at=now() where institution_id=ctx_inst() and id=tid;
  if not m then insert into activity_log(institution_id,person_id,role,action,object,note) values(ctx_inst(),ctx_person(),ctx_role(),'update','help message','answered'); end if; end $$;
create function keep_team() returns trigger language plpgsql security definer set search_path=erp,pg_temp as $$ begin
  if not exists(select 1 from safety_team where institution_id=old.institution_id and person_id<>old.person_id) then raise exception 'The safety team needs at least one person. Add another first.'; end if; return old; end $$;
create trigger keep before delete on safety_team for each row execute function keep_team();
insert into safety_team select distinct on(m.institution_id) m.institution_id,m.person_id from membership m where m.role='office' and m.expires_at is null order by m.institution_id,m.created_at;

-- ---------- row rules ----------
do $$ declare t text; begin
  foreach t in array array['fee','fee_class','due','payment','ledger','concession','money_back','day_match','counter','cert_request','certificate','photo','id_card','safety_team','ticket','ticket_sender','ticket_msg'] loop execute format('alter table %I enable row level security',t); end loop;
  foreach t in array array['fee','payment','concession','money_back','day_match','cert_request','certificate','photo','id_card'] loop execute format('create trigger log after insert or update or delete on %I for each row execute function log_change()',t); end loop;
  foreach t in array array['due','payment','ledger','concession'] loop execute format('create policy r on %I for select to erp_app using(institution_id=ctx_inst() and can_see_fees(student_id))',t); end loop;
  foreach t in array array['fee_class','money_back','day_match','counter','fee'] loop execute format('create policy r on %I for select to erp_app using(institution_id=ctx_inst() and fin())',t); end loop;
end $$;
create function log_team() returns trigger language plpgsql security definer set search_path=erp,pg_temp as $$ begin
  insert into activity_log(institution_id,person_id,role,action,object,object_id) values(coalesce(new.institution_id,old.institution_id),ctx_person(),coalesce(nullif(ctx_role(),''),'system'),lower(tg_op),'safety team member',coalesce(new.person_id,old.person_id)); return null; end $$;
create trigger log after insert or delete on safety_team for each row execute function log_team();
create policy i on fee for insert to erp_app with check(institution_id=ctx_inst() and fin() and made_by=ctx_person() and published_at is null);
create policy u on fee for update to erp_app using(institution_id=ctx_inst() and fin() and published_at is null) with check(institution_id=ctx_inst() and fin() and published_at is null);
create policy i on fee_class for insert to erp_app with check(institution_id=ctx_inst() and fin() and exists(select 1 from fee f where f.institution_id=ctx_inst() and f.id=fee_id and f.published_at is null));
create policy d on fee_class for delete to erp_app using(institution_id=ctx_inst() and fin() and exists(select 1 from fee f where f.institution_id=ctx_inst() and f.id=fee_id and f.published_at is null));
create policy i on concession for insert to erp_app with check(institution_id=ctx_inst() and asked_by=ctx_person() and status='waiting' and percent is null and given is null and decided_by is null and (fin() and can_see_fees(student_id) or can_pay(student_id)));
create policy i on day_match for insert to erp_app with check(institution_id=ctx_inst() and fin() and by_person=ctx_person());
create policy r on cert_request for select to erp_app using(institution_id=ctx_inst() and ctx_role() in('office','parent','student') and can_see_student(student_id));
create policy i on cert_request for insert to erp_app with check(institution_id=ctx_inst() and asked_by=ctx_person() and status='waiting' and decided_by is null and speaks_for(student_id));
create policy u on cert_request for update to erp_app using(institution_id=ctx_inst() and ctx_role()='office' and status='waiting') with check(institution_id=ctx_inst() and status='refused' and decided_by=ctx_person());
create policy r on certificate for select to erp_app using(institution_id=ctx_inst() and ctx_role() in('office','parent','student') and can_see_student(student_id));
create policy r on photo for select to erp_app using(institution_id=ctx_inst() and can_see_student(student_id));
create policy w on photo for all to erp_app using(institution_id=ctx_inst() and ctx_role()='office') with check(institution_id=ctx_inst() and ctx_role()='office' and by_person=ctx_person());
create policy r on id_card for select to erp_app using(institution_id=ctx_inst() and ctx_role() in('office','parent','student') and can_see_student(student_id));
create policy i on id_card for insert to erp_app with check(institution_id=ctx_inst() and ctx_role()='office' and made_by=ctx_person() and status='valid');
create policy r on safety_team for select to erp_app using(institution_id=ctx_inst() and ctx_role() in('office','teacher','accounts','student','parent'));
create policy i on safety_team for insert to erp_app with check(institution_id=ctx_inst() and ctx_role()='office' and exists(select 1 from person p where p.institution_id=ctx_inst() and p.id=person_id and p.kind='staff' and p.active));
create policy d on safety_team for delete to erp_app using(institution_id=ctx_inst() and ctx_role()='office');
create policy r on ticket for select to erp_app using(institution_id=ctx_inst() and (mine_ticket(id) or reads_ticket(id)));
create policy r on ticket_msg for select to erp_app using(institution_id=ctx_inst() and (mine_ticket(ticket_id) or reads_ticket(ticket_id)));
create policy r on ticket_sender for select to erp_app using(institution_id=ctx_inst() and (person_id=ctx_person() or (reads_ticket(ticket_id) and exists(select 1 from ticket t where t.institution_id=ctx_inst() and t.id=ticket_id and not t.hidden))));

revoke execute on all functions in schema erp from public;
grant execute on function fin(),can_see_fees(uuid),can_pay(uuid),owed(uuid),credit(uuid),publish_fee(uuid),add_due(uuid,uuid,text,bigint,date),add_late_fees(),remove_due(uuid,text),use_credit(uuid),record_payment(uuid,uuid,bigint,text,text,text,date),start_online(uuid,bigint),
  settle_online(uuid,boolean,bigint,text),accept_payment(uuid),decide_concession(uuid,boolean,int,uuid[],text),ask_back(uuid,text,bigint,text),decide_back(uuid,boolean,text),settle_refund(uuid,boolean,text),issue_certificate(uuid,text,jsonb,uuid,boolean),withdraw_certificate(uuid,text),
  verify_certificate(text),lost_card(uuid),mine_ticket(uuid),reads_ticket(uuid),ask_help(text,boolean,uuid,text),reply_help(uuid,text,boolean) to erp_app;
grant select on fee,fee_class,due,payment,ledger,concession,money_back,day_match,counter,cert_request,certificate,photo,id_card,safety_team,ticket,ticket_sender,ticket_msg to erp_app;
grant insert on fee,fee_class,concession,day_match,cert_request,photo,id_card,safety_team to erp_app;
grant update(name,amount,due_on,late_fee) on fee to erp_app; grant delete on fee_class,safety_team to erp_app; grant update on photo to erp_app;
grant update(status,decided_by,decided_at,decision_note) on cert_request to erp_app; grant update(pay_provider) on institution to erp_app;
reset role;
