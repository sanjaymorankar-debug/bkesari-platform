import pg from 'pg';
pg.types.setTypeParser(1082, (v: string) => v);          // dates stay as 2027-04-01, no time zone shift
pg.types.setTypeParser(20, (v: string) => Number(v));

export type Role = 'office' | 'teacher' | 'student' | 'parent' | 'support' | 'accounts' | 'payments' | 'applicant' | 'nurse' | 'counsellor' | 'librarian' | 'transport' | 'warden';
export type Who = { inst: string; person: string | null; role: Role };
export type Row = Record<string, any>;
export type Q = (sql: string, params?: unknown[]) => Promise<Row[]>;

/** A problem the person can fix. Its text is shown on screen. */
export class UserError extends Error { status = 400; }
export class NotFound extends UserError { status = 404; constructor(m = 'This page was not found, or you do not have access to it.') { super(m); } }
export class Forbidden extends UserError { status = 403; constructor(m = 'You do not have access to this.') { super(m); } }

export function pools(url: { host: string; port: number; database: string; appPw: string; authPw: string; healthPw: string }) {
  const mk = (user: string, password: string) => new pg.Pool({ host: url.host, port: url.port, database: url.database, user, password, max: 10, options: '-c search_path=erp -c timezone=Asia/Kolkata -c statement_timeout=10000' });
  const app = mk('erp_app', url.appPw), auth = mk('erp_auth', url.authPw), health = mk('erp_health', url.healthPw);
  return { app, auth, health, end: () => Promise.all([app.end(), auth.end(), health.end()]) };
}
export type Pools = ReturnType<typeof pools>;

/** Runs fn in one transaction whose institution, person and role are fixed for the database's row rules. */
export async function asPerson<T>(p: Pools, who: Who, fn: (q: Q) => Promise<T>, store: 'app' | 'health' = 'app'): Promise<T> {
  const c = await p[store].connect();
  try {
    await c.query('begin');
    await c.query(`select set_config('app.inst',$1,true),set_config('app.person',$2,true),set_config('app.role',$3,true)`, [who.inst, who.person ?? '', who.role]);
    const out = await fn(async (s, v) => (await c.query(s, v as any[])).rows);
    await c.query('commit');
    return out;
  } catch (e) { await c.query('rollback').catch(() => {}); throw e; } finally { c.release(); }
}

/** Turns database refusals into plain messages. Anything unknown stays an internal error. */
export function plain(e: any): UserError | null {
  if (e instanceof UserError) return e;
  const names: Record<string, string> = {
    teacher_clash: 'This teacher already has another class at that time.', class_clash: 'This class already has a lesson at that time.',
    room_clash: 'This room is already used at that time.', one_roll_now: 'This roll number is already used in the class.',
    one_waiting: 'A change to this detail is already waiting for the office.', one_link_now: 'This person is already linked to the student.',
    student_institution_id_admission_no_key: 'This admission number is already used.', holiday_institution_id_day_key: 'This date is already a holiday.',
    one_loan: 'This person already has this book.', one_ride_ask: 'A bus request for this student is already waiting.', one_ride: 'This student already has a bus.', item_institution_id_name_size_key: 'This item and size is already in the store.', hold_pkey: 'You already asked for this book.',
    one_fix: 'A correction for this student is already waiting.', one_apaar: 'This APAAR ID is already used for another student.', intake_institution_id_year_name_class_name_key: 'This class is already in the list.',
    one_reference: 'A payment with this reference number is already recorded.', one_concession: 'A concession request is already waiting.', fee_institution_id_year_id_name_key: 'A fee with this name is already in the list.',
    one_cert_request: 'A request for this certificate is already waiting.', one_transfer: 'This student already has a transfer certificate. Withdraw it first.', due_pkey: 'This fee is already added.', safety_team_pkey: 'This person is already in the safety team.',
  };
  if (e?.code === '23505') return new UserError(names[e.constraint] ?? 'This is already in the system.');
  if (e?.code === '23514' || e?.code === '22007' || e?.code === '22008' || e?.code === '22P02' || e?.code === '23502') return new UserError('Something in the form is missing or not valid. Check it and try again.');
  if (e?.code === '23503') return new UserError('This is linked to something that does not exist or is still in use.');
  if (e?.code === '42501') return new Forbidden(/row-level|permission denied/.test(e.message) ? undefined : e.message);
  if (e?.code === 'P0001') return new UserError(e.message);
  return null;
}
