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
| Complaints, appeals, safeguarding | Education | Anonymous by design, independent of the school |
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
- **The syllabus has an order.** The team sets the order of the chapters and the lessons each needs (`exam_topics.position`, `days`).
  Once the team confirms the order (`in_order`), a teacher completes them in it only; before that, in any order and without planned
  dates. The first chapters came from the starter papers alphabetically, so the team must arrange and confirm each subject. The planned dates come from the timetable, working days and holidays, from the day the
  teacher got the subject, and the page says how many chapters the class is behind.
- **History stays.** `/students/{id}/history` shows a student's years, classes, attendance, report cards and papers (`StudentHistoryService`). School exams, class reports and progress reports have a year selector. A student's account, or a teacher's who has classes, cannot be deleted (`User::keepsSchoolHistory`). Online exam records can be erased on a family's request only after the student has passed out: no school has them in a class, or, at a school with no classes here, the year they would finish Std 12 is over (`StudentHistoryService::isStudying`). Have this checked against the DPDP Act.
- **Teach again:** a completed chapter can go on the teacher's list, with a note (`class_topics.revisit`). "Taught again" gives the
  class another short paper it has not had; each student's last answered paper counts in the reports.
- **Question bank** (owner's decision, 28 Dec 2026; `QuestionBankService`, `exam/bank`): verified teachers and the team write questions by
  chapter, one at a time or from a CSV template. One, several or no option is right; a question carries 1 mark for each right option or 1 to 5
  in all; it is easy, medium or hard. **The team approves a teacher's question before any student gets it**, so teachers still set no papers.
  A teacher sees only their own questions. A question a student has been given never changes; it can be taken out.
- **A chapter with 5 approved questions needs no written paper:** when a class completes it, a short paper of up to 10 bank questions is made.
- **Difficulty engine** (`DifficultyEngine`), in chapter papers and full papers: everyone starts at medium; two right in a row go a level up, a
  wrong or empty answer goes one down and brings up to two more questions on the same part of the chapter, one level easier. A full paper
  keeps its number of questions in each subject. An answer is final once the student moves on; an empty one can be filled later. Questions
  never reached count as not answered. Students of one paper get different questions, so every report shows the level reached beside the marks.
  The team can set a paper to the same questions for everyone instead, shuffled or in one order.
- **Full papers:** school management sets one for a class between two times. Until then the standard can practise with it.
- **Reports go out by themselves** (`exams:finish`, every five minutes) once nobody in the class can still be writing: short papers to
  the class's teachers, full papers also to management, students and guardians. Guardians get each report card by email.
- **Comprehensive reports:** a class by subject, topic and student (`school-erp.class-progress`), and a student by subject and topic beside
  the class average (`school-erp.student-progress`). Teachers and management get a summary of each class on Saturday at 5 pm.
- **Teachers see every exam of the classes they teach**, and no other class, as for attendance. Results are also on the student's
  school record. Lists are by roll number; nobody is ranked.
- Students see the right answers after the last class of their school has closed.

## Ratings and complaints (owner's decision, 28 Dec 2026)

- **Ratings.** Students and parents rate the teachers of their own class and the school: 12 or 10 points, statements to tick, and free
  text. One person counts once in 30 days. Nothing shows until 5 people have rated. The teacher sees the figures; the school's
  management also reads the texts, without names, dates or classes. Ratings from before this stay private, as promised then.
  An account the school made cannot rate: the school could sign in as the student.
- **Complaints** go through four authorities (`ComplaintRouteService`): district and state education officer, then central education
  officer and central vigilance officer. Officers are emailed; vigilance gets a copy of every step. An authority has 2 to 10 days, by how
  serious it is (2 when a child's safety is at stake); then, or when the action did not solve it, the next one gets it. Only the person
  who complained can say it is solved. They may keep it from the school.
- No authority sees the name. It can be asked for, with a logged reason, only on a child safety complaint.
- The system admin appoints the officers (`/admin/officers`): one level each, and nobody who works at a school. These are the platform's
  own offices. Nothing is filed with a government body unless real officers agree to hold them.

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
