# School and college ERP, releases 1 to 5

Practice copy. It runs only on this computer, with invented people. **Do not enter real student details.**

## Start

    npm install
    npm start

Then open http://localhost:4310. The sign-in page lists practice people. Codes appear on screen because no SMS sender is registered yet.
`npm run reset` puts the sample data back. It needs Node 24 and PostgreSQL 16 or later (Postgres.app works; set `PG_BIN` for another place).

## Test

    npm test
    npm run check

Tests use their own databases (`erp_test_a` to `erp_test_g`), never the practice one.

## How data stays separate

1. The program sets the institution, person and role for each request (`asPerson` in `src/db.ts`).
2. PostgreSQL checks every row against them (`db/schema.sql`, "row rules").
3. Sign-in tables use a different database user that cannot read student data.
4. Health records are in their own schema (`health`) with a third database user. The normal connection cannot open them. Every opening by staff is logged, and the family can see the log.

`test/separation.test.ts` finds every table by itself, so a new table without rules fails the test.

## Where things are

| Folder | Contents |
|---|---|
| `db/schema.sql` | First version of the tables, row rules, activity log |
| `db/upgrades/` | Later database changes, applied once each at start, in order. Data is kept. Never edit one that has been used: add a new file. |
| `src/auth.ts` | Sign-in, codes, passwords |
| `src/modules/students.ts` | Student record, approvals, consent, coaching |
| `src/modules/daily.ts` | Attendance, timetable, leave, notices, holidays, home |
| `src/modules/year.ts` | Moving classes to a new year |
| `src/modules/office.ts` | Setup, classes, staff, import, activity log, support, institutions |
| `src/modules/fees.ts`, `src/pay.ts` | Fees, receipts, concessions, refunds; practice payment company |
| `src/modules/papers.ts` | Certificates and ID cards |
| `src/modules/help.ts` | Help desk and safety reports |
| `src/modules/admissions.ts` | Applications, documents, offers, admission. Public page: `/apply` |
| `src/modules/learning.ts` | Homework, sports and activities |
| `src/modules/exams.ts`, `src/marks.ts` | Exams, marks, corrections, report cards, dated rules |
| `src/modules/outside.ts` | Exam list by class, aptitude test, career meetings |
| `src/modules/udise.ts` | UDISE+ comparison, APAAR IDs |
| `src/modules/health.ts` | Health records, sick bay, counselling |
| `src/modules/campus.ts` | Books and uniforms, library, bus |
| `src/modules/college.ts` | Courses, credits, exam cell, results, AISHE summary |
| `src/modules/hostel.ts` | Hostel, jobs and internships |
| `src/topup.ts` | Sample data for releases 2 to 5, added once |

## Marks and grade rules

Rules are rows in the `template` table with a version, a start date and a source. A rule works only after a named person has checked it and switched it on. A change is a new version, so old results keep theirs. ICSE and ISC, Maharashtra, law, B.Ed. and B.Pharm. are drafts: their numbers are **not** checked, and the program refuses to switch them on until a new version is made from the official document.

Published results are never edited. A correction adds a new version and needs a second person.

## Not ready for real students

The payment company, SMS sending, hosting, encrypted connections, backups, a second sign-in step for staff, a legal review and an outside security check (needed before any real health record) are still to do. Results must first match a real school's and a real college's own results. `createApp(..., { dev: false })` turns the practice helpers off, and sign-in by mobile then stops until an SMS sender is added.
