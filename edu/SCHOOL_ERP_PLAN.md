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

## Which version wins

| Feature | Taken from | Why |
|---|---|---|
| Sign-in, roles, bkesari account | Education | Already live with the shared account |
| Complaints, appeals, safeguarding | Education | Anonymous by design, independent of the school |
| Online competitive exams | Education | 200-question papers, server clock, automatic marking |
| School exams, marks rules, report cards | ERP | Teacher enters, another person publishes, corrections keep history |
| Guardian consent, data requests | Education | Per child and purpose, with retention rules |
| Consent on paper | ERP | Education has none |
| Fee list and yearly cost | Education | Public, with change history |
| Fee dues, payments, receipts, refunds | ERP | Education only publishes fees, it does not collect them |
| Health screenings and counselling | Education, plus the ERP's sick bay and family papers | Consent gate and access log are stricter |
| Attendance, timetable, leave, notices, admissions, homework, certificates, library, bus, store, hostel, college | ERP | Education has none |

## Releases

| Release | Contents | State |
|---|---|---|
| 1 | Years, classes, enrolment, teachers, working days, holidays, attendance, student leave, school exams with report cards | Built |
| 2 | Student accounts made by the office, import from a file, moving to a new year, detail changes, timetable, notices, staff leave, paper consent, coaching classes | To do |
| 3 | Fee dues, payments, receipts, concessions, refunds, certificates, ID cards | To do |
| 4 | Admissions, homework, progress cards for Classes 1 to 8, Class 10 pass rule, exam registration, aptitude test, UDISE+ list | To do |
| 5 | Sick bay and family health papers, library, books and uniforms, bus | To do |
| 6 | College: courses, credits, SGPA and CGPA, repeat exams, hall tickets, hostel, jobs, AISHE | To do |

## Before real use

- The CBSE numbers in `App\Support\MarksRules` came from the ERP and must be checked against the board's documents.
- The retention periods for attendance, leave and marks in `App\Support\DataRetention` need legal review.
- Online payment, SMS and hosting are not part of any release yet.
