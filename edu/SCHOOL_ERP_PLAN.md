# School ERP: one system inside Education

On 28 December 2026 the owner decided to merge the separate school and college ERP (TypeScript, five releases,
sample data only) into Education as **one Laravel codebase and one database**, taking the better version of each
feature. The original is kept unchanged on the branch `erp/typescript-original` as the reference to port from.

## Rules every module follows

1. **One record for a child.** ERP people are Education accounts the school has verified. No second student list.
2. **Nobody decides about themselves** or their own child (EDU-CR-25), and published marks need two people.
3. **Complaints and safeguarding stay out of the school's hands.** The ERP's help desk may not replace them: there,
   office staff could add themselves to the safety team. Education's rules win.
4. **Officers and system admins see no child's record** here. `SchoolErpAccess` has no branch for them.
5. **No Aadhaar number is stored.** Only that a document was checked, by whom and when.
6. **No ranks.**
7. **A school cannot get into a student's private pages.** The original let the office reset any student's
   password. Here an account the school made opens school pages only, until the student confirms their own email
   (`LimitSchoolMadeAccounts`). Without this a school could sign in as a student and read their complaints.

## Which version wins

| Feature | Taken from | Why |
|---|---|---|
| Sign-in, roles, bkesari account | Education | Already live with the shared account |
| Complaints, appeals, safeguarding | Education, through four government authorities (see below) | Anonymous by design, independent of the school |
| Online exams | Education, on the ERP's classes, teachers, students and guardians (see below) | 200-question papers, short topic papers, server clock, automatic marking |
| School exams, marks rules, report cards | ERP, plus a class teacher's check | Teacher enters, class teacher compares names and marks, another person publishes, corrections keep history |
| Guardian consent, data requests | Education | Per child and purpose, with retention rules |
| Consent on paper | ERP | Education has none |
| Fee list and yearly cost | Education | Public, with change history |
| Fee dues, payments, receipts, refunds | ERP | Education only publishes fees, it does not collect them |
| Health screenings and counselling | Education, plus the ERP's sick bay and family papers | Consent gate and access log are stricter |
| Attendance, timetable, leave, notices, admissions, homework, certificates, library, bus, store, hostel, college | ERP | Education has none |

## The exam module (owner's decision, 28 Dec 2026)

- **A separate team writes every paper** (role `paper_setter`, given by the system admin or approved at the hub). Teachers and
  school management write none, and someone who works at a school cannot, even with the role. The team sees no child's marks and
  no school's name; it sees how many classes wait for a paper on a topic.
- **The team keeps the topics** of each standard and subject (`exam_topics`) and short papers on them (5 to 20 questions).
- **Every day:** the subject's teacher marks a topic completed (`class_topics`). The class gets a short paper on it at once, open to
  the end of the next day. With no paper yet, the class gets one when the team publishes it, for up to 14 days.
- **Full papers:** school management sets one for a class between two times. Until then the standard can practise with it.
- **Reports go out by themselves** (`exams:finish`, every five minutes) once nobody in the class can still be writing: short papers to
  the class's teachers, full papers also to management, students and guardians. Guardians get an email for full papers only.
- **Teachers see every exam of the classes they teach**, and no other class, as for attendance. Results are also on the student's
  school record. Lists are by roll number; nobody is ranked.
- Students see the right answers after the last class of their school has closed.

## Syllabus, reports, ratings and complaints (owner's decisions, 28 Dec 2026)

- **The syllabus** is the team's list of chapters (`exam_topics`) with an order and the lessons each needs (`position`, `days`).
  A teacher marks chapters completed in that order only. The dates of the plan come from the timetable, working days and
  holidays, from the day the teacher got the subject; the page says how many chapters the class is behind.
- **Teach again:** a completed chapter can go on the teacher's list, with a note. "Taught again" gives the class another
  short paper on it, one it has not had; the last paper counts in the reports.
- **Progress reports** (`ProgressReportService`): every student in a subject, every subject of a class, and one student in every
  subject, to print or save. Management sees every class, a teacher the classes they teach, a family its own child. No ranks.
- **Guardians get an email** with the full report card at once, and one email each evening (from 7 pm IST) with the day's short
  papers. Only to an address that is confirmed. The subject line has no child's name.
- **Ratings** (`ratings.index`): students and guardians rate their own teachers and the school: a feeling, the questions, boxes to
  tick and words. Once a month each; a new one replaces that month's. A teacher or school reads answers only when at least
  5 people have rated. Names, phone numbers and emails are taken out of the words. A serious answer shows Childline 1098 and the
  child safety form.
- **Complaints** climb four authorities (`ComplaintLadder`): district officer, state officer (State), central education officer,
  central vigilance team (Centre). See `SECURITY_PRIVACY.md`.

## Releases

| Release | Contents | State |
|---|---|---|
| 1 | Years, classes, enrolment, teachers, working days, holidays, attendance, student leave, school exams with report cards | Built |
| 2 | Student accounts made by the office, import from a file, moving to a new year, timetable, notices | Built |
| 2b | Detail changes with approval, staff leave, consent on paper, coaching classes, parents in the import file | To do |
| 3 | Fee dues, payments, receipts, concessions, refunds, certificates, ID cards | To do |
| 4 | Admissions, homework, progress cards for Classes 1 to 8, Class 10 pass rule, exam registration, aptitude test, UDISE+ list | To do |
| 5 | Sick bay and family health papers, library, books and uniforms, bus | To do |
| 6 | College: courses, credits, SGPA and CGPA, repeat exams, hall tickets, hostel, jobs, AISHE | To do |

## Before real use

- **Officers must be appointed** at `/admin/officers`, each at their level and area. Until one is, a complaint waits (the system
  admin is told) and goes to the first officer appointed. The platform is not connected to any government system; the officers
  are people who agreed to use it.
- The CBSE numbers in `App\Support\MarksRules` came from the ERP and must be checked against the board's documents.
- The retention periods for attendance, leave and marks in `App\Support\DataRetention` need legal review.
- On bkesari.com the hub asks everyone for a bkesari account before `/edu` opens (D-039). A student without an email
  has none, so their user name works only where Education is open without the hub's sign-in. Their guardian and the
  school see the record either way. The owner has to decide how such students get in.
- **Second layer of access checks, not built.** The original also had PostgreSQL check every row (row level security, set
  for each request), so a screen that forgot its check still showed nothing. Here the checks are in `SchoolErpAccess`
  and the services, and the tests try to get past them, but a forgotten check would not be caught by the database.
  Adding it to the ERP tables is possible on Neon's pooler (the setting has to live inside a transaction) and needs a
  database login that does not own the tables. The owner has to decide when.
- A lawyer should confirm that a school may make accounts for children on its own authority (DPDP Act).
- Online payment, SMS and hosting are not part of any release yet.
