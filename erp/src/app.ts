// Loads every screen, then exposes the server.
import './auth.ts'; import './modules/students.ts'; import './modules/daily.ts'; import './modules/office.ts'; import './modules/year.ts'; import './modules/fees.ts'; import './modules/papers.ts'; import './modules/help.ts';
import './modules/admissions.ts'; import './modules/learning.ts'; import './modules/exams.ts'; import './modules/outside.ts'; import './modules/udise.ts';
import './modules/health.ts'; import './modules/campus.ts'; import './modules/college.ts'; import './modules/hostel.ts';
export { createApp, routes } from './http.ts';
