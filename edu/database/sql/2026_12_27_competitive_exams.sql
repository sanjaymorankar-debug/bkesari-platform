-- =====================================================================
--  Competitive exams (Std 4 to 12)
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
--  2. `users` and `schools` must already exist: the foreign keys need them.
--  3. It only adds five tables. No existing table or row changes.
--  4. Run once. Re-running stops on the first CREATE, on purpose.
--
--  AFTERWARDS, for the starter papers (as drafts, one per standard):
--         php artisan db:seed --class=CompetitiveExamSeeder --force
-- =====================================================================


-- ---------------------------------------------------------------------
--  PART 1: SCHEMA
-- ---------------------------------------------------------------------

-- A paper. A null school_id means a platform paper, open to every school.
create table "competitive_exams" (
  "id" bigserial not null primary key,
  "school_id" bigint null,
  "title" varchar(150) not null,
  "standard" smallint not null,
  "duration_minutes" smallint not null default '180',
  "instructions" text null,
  "status" varchar(255) check ("status" in ('draft', 'published')) not null default 'draft',
  "published_at" timestamp(0) without time zone null,
  "created_by_user_id" bigint null,
  "created_at" timestamp(0) without time zone null,
  "updated_at" timestamp(0) without time zone null
);

alter table "competitive_exams" add constraint "competitive_exams_school_id_foreign" foreign key ("school_id") references "schools" ("id") on delete cascade;
alter table "competitive_exams" add constraint "competitive_exams_created_by_user_id_foreign" foreign key ("created_by_user_id") references "users" ("id") on delete set null;
create index "competitive_exams_standard_status_idx" on "competitive_exams" ("standard", "status");

-- 200 to a paper; publishing insists on it (CompetitiveExam::QUESTIONS_PER_EXAM).
create table "exam_questions" (
  "id" bigserial not null primary key,
  "competitive_exam_id" bigint not null,
  "position" smallint not null,
  "subject" varchar(60) not null,
  "answer_type" varchar(255) check ("answer_type" in ('one_correct', 'multiple_correct')) not null,
  "question_text" text not null,
  "explanation" text null,
  "created_at" timestamp(0) without time zone null,
  "updated_at" timestamp(0) without time zone null
);

alter table "exam_questions" add constraint "exam_questions_competitive_exam_id_foreign" foreign key ("competitive_exam_id") references "competitive_exams" ("id") on delete cascade;
create index "exam_questions_exam_position_idx" on "exam_questions" ("competitive_exam_id", "position");

-- marks is what ticking this option adds: above 0 on a correct one, 0 or
-- negative on a wrong one. The question setter decides.
create table "exam_question_options" (
  "id" bigserial not null primary key,
  "exam_question_id" bigint not null,
  "position" smallint not null,
  "option_text" text not null,
  "is_correct" boolean not null default '0',
  "marks" decimal(6, 2) not null default '0',
  "created_at" timestamp(0) without time zone null,
  "updated_at" timestamp(0) without time zone null
);

alter table "exam_question_options" add constraint "exam_question_options_exam_question_id_foreign" foreign key ("exam_question_id") references "exam_questions" ("id") on delete cascade;
alter table "exam_question_options" add constraint "exam_question_options_position_unique" unique ("exam_question_id", "position");

-- One sitting per student per paper. The marks are filled in on submission.
create table "exam_attempts" (
  "id" bigserial not null primary key,
  "competitive_exam_id" bigint not null,
  "student_user_id" bigint not null,
  "started_at" timestamp(0) without time zone not null,
  "ends_at" timestamp(0) without time zone not null,
  "submitted_at" timestamp(0) without time zone null,
  "marks_awarded" decimal(8, 2) null,
  "marks_available" decimal(8, 2) null,
  "correct_count" smallint not null default '0',
  "partly_correct_count" smallint not null default '0',
  "incorrect_count" smallint not null default '0',
  "unanswered_count" smallint not null default '0',
  "created_at" timestamp(0) without time zone null,
  "updated_at" timestamp(0) without time zone null
);

alter table "exam_attempts" add constraint "exam_attempts_competitive_exam_id_foreign" foreign key ("competitive_exam_id") references "competitive_exams" ("id") on delete cascade;
alter table "exam_attempts" add constraint "exam_attempts_student_user_id_foreign" foreign key ("student_user_id") references "users" ("id") on delete cascade;
alter table "exam_attempts" add constraint "exam_attempts_one_sitting_unique" unique ("competitive_exam_id", "student_user_id");
create index "exam_attempts_student_idx" on "exam_attempts" ("student_user_id");

-- What the student ticked, one row for each question answered.
create table "exam_answers" (
  "id" bigserial not null primary key,
  "exam_attempt_id" bigint not null,
  "exam_question_id" bigint not null,
  "selected_option_ids" json not null,
  "marked_for_review" boolean not null default '0',
  "result" varchar(255) check ("result" in ('correct', 'partly_correct', 'incorrect', 'unanswered')) null,
  "marks_awarded" decimal(6, 2) null,
  "created_at" timestamp(0) without time zone null,
  "updated_at" timestamp(0) without time zone null
);

alter table "exam_answers" add constraint "exam_answers_exam_attempt_id_foreign" foreign key ("exam_attempt_id") references "exam_attempts" ("id") on delete cascade;
alter table "exam_answers" add constraint "exam_answers_exam_question_id_foreign" foreign key ("exam_question_id") references "exam_questions" ("id") on delete cascade;
alter table "exam_answers" add constraint "exam_answers_once_per_question_unique" unique ("exam_attempt_id", "exam_question_id");

-- ---------------------------------------------------------------------
--  PART 2: MIGRATION BOOKKEEPING
--  Tells Laravel this migration is applied, so `php artisan migrate`
--  skips it instead of failing on "table already exists".
-- ---------------------------------------------------------------------

INSERT INTO migrations (migration, batch)
SELECT v.migration, (SELECT COALESCE(MAX(batch), 0) + 1 FROM migrations)
FROM (VALUES
  ('2026_12_27_100000_create_competitive_exam_tables')
) AS v(migration)
WHERE NOT EXISTS (SELECT 1 FROM migrations m WHERE m.migration = v.migration);
