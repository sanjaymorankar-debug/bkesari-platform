-- =====================================================================
--  Exam topics, question descriptions and report card emails
--
--  FOR: running by hand against the PostgreSQL database, as an
--       alternative to `php artisan migrate`. With psql:
--         psql "$EDU_DATABASE_URL" -v ON_ERROR_STOP=1 -1 -f <this file>
--       (-1 runs the file as ONE transaction, so a failure part-way
--       leaves nothing behind.)
--
--  Part 1 was generated from the Laravel migration by Laravel's own
--  PostgreSQL grammar (`php artisan migrate --pretend`).
--
--  BEFORE YOU RUN THIS
--  1. TAKE A BACKUP: pg_dump -Fc -f before.dump "$EDU_DATABASE_URL"
--  2. 2026_12_27_competitive_exams.sql must already have been run.
--  3. It adds three empty columns and one table. No existing row changes:
--     questions already there have no topic until a setter gives them one,
--     and count under their subject in the analysis.
--  4. Run once. Re-running stops on the first ALTER, on purpose.
-- =====================================================================


-- ---------------------------------------------------------------------
--  PART 1: SCHEMA
-- ---------------------------------------------------------------------

-- What the analysis groups by, and how the question is to be answered.
alter table "exam_questions" add column "topic" varchar(80) null;
alter table "exam_questions" add column "description" text null;

-- The student's class on the day of the exam.
alter table "exam_attempts" add column "class_grade" varchar(20) null;

-- One row for each report card to each guardian, so none is sent twice.
create table "exam_report_emails" (
  "id" bigserial not null primary key,
  "exam_attempt_id" bigint not null,
  "guardian_user_id" bigint not null,
  "tries" smallint not null default '0',
  "sent_at" timestamp(0) without time zone null,
  "created_at" timestamp(0) without time zone null,
  "updated_at" timestamp(0) without time zone null
);

alter table "exam_report_emails" add constraint "exam_report_emails_exam_attempt_id_foreign" foreign key ("exam_attempt_id") references "exam_attempts" ("id") on delete cascade;
alter table "exam_report_emails" add constraint "exam_report_emails_guardian_user_id_foreign" foreign key ("guardian_user_id") references "users" ("id") on delete cascade;
alter table "exam_report_emails" add constraint "exam_report_emails_once_unique" unique ("exam_attempt_id", "guardian_user_id");

-- ---------------------------------------------------------------------
--  PART 2: MIGRATION BOOKKEEPING
--  Tells Laravel this migration is applied, so `php artisan migrate`
--  skips it instead of failing on "column already exists".
-- ---------------------------------------------------------------------

INSERT INTO migrations (migration, batch)
SELECT v.migration, (SELECT COALESCE(MAX(batch), 0) + 1 FROM migrations)
FROM (VALUES
  ('2026_12_28_100000_add_exam_topics_and_report_emails')
) AS v(migration)
WHERE NOT EXISTS (SELECT 1 FROM migrations m WHERE m.migration = v.migration);
