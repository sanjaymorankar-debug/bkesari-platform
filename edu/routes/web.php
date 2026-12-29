<?php

use App\Http\Controllers\ComplaintEvidenceController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\HubCallController;
use App\Http\Controllers\ShellController;
use App\Http\Middleware\VerifyHubCall;
use Illuminate\Support\Facades\Route;
use Livewire\Volt\Volt;

// Every id in an address is a number the database can hold. Anything else is
// not found, where PostgreSQL would raise an error on comparing it.
Route::patterns(array_fill_keys([
    'appeal', 'attempt', 'card', 'class', 'complaint', 'evidence', 'exam', 'paper',
    'report', 'retaliationReport', 'school', 'student', 'teacher',
], '[0-9]{1,18}'));

Volt::route('/', 'schools.index')->name('home');
Volt::route('schools', 'schools.index')->name('schools.index');
Volt::route('schools/register', 'schools.register')->name('schools.register');
Volt::route('schools/{school}', 'schools.show')->name('schools.show');

// Spec section 31 - public on purpose: improvement should be as visible as
// criticism, and a trend view only the school could see would defeat that.
Volt::route('schools/{school}/improvement', 'improvement.show')->name('improvement.show');

// Spec section 3 - public, and deliberately reachable without an account.
Volt::route('how-india-compares', 'benchmarks.index')->name('benchmarks.index');

// Who is signed in to Education, for the bkesari shell's account menu. Open
// to guests on purpose: a guest gets a 401 that says where to sign in.
Route::get('shell/me', [ShellController::class, 'me'])->name('shell.me');

// Accessible to guests and authenticated users alike — an invitation link
// is often the recipient's very first visit to the site.
Volt::route('invitations/{token}', 'invitations.show')->name('invitations.show');

// Asked by the bkesari hub alone, server to server, signed (D-053).
Route::middleware(VerifyHubCall::class)->withoutMiddleware('web')->group(function () {
    Route::post('hub/school-sign-in', [HubCallController::class, 'schoolSignIn'])->name('hub.school-sign-in');
    Route::post('hub/invitation', [HubCallController::class, 'invitation'])->name('hub.invitation');
});

Route::get('dashboard', DashboardController::class)
    ->middleware(['auth', 'verified'])
    ->name('dashboard');

Route::middleware(['auth', 'verified'])->group(function () {
    Volt::route('dashboard/parent', 'dashboards.parent')->name('dashboard.parent')->middleware('role:parent');
    Volt::route('dashboard/student', 'dashboards.student')->name('dashboard.student')->middleware('role:student');
    Volt::route('dashboard/teacher', 'dashboards.teacher')->name('dashboard.teacher')->middleware('role:teacher');
    Volt::route('dashboard/school', 'dashboards.school')->name('dashboard.school')->middleware('role:school_admin');
    Volt::route('dashboard/district', 'dashboards.district')->name('dashboard.district')->middleware('role:district_officer');
    Volt::route('dashboard/state', 'dashboards.state')->name('dashboard.state')->middleware('role:state_officer');
    Volt::route('dashboard/national', 'dashboards.national')->name('dashboard.national')->middleware('role:national_admin');
    Volt::route('dashboard/researcher', 'dashboards.researcher')->name('dashboard.researcher')->middleware('role:researcher');
    Volt::route('dashboard/admin', 'dashboards.admin')->name('dashboard.admin')->middleware('role:system_admin');
    Volt::route('dashboard/placeholder', 'dashboards.placeholder')->name('dashboard.placeholder');

    Volt::route('onboarding', 'onboarding.index')->name('onboarding')->middleware('role:parent|student|teacher');

    // What parents and students think of teachers and schools, and who reads it.
    Volt::route('ratings', 'feedback.index')->name('feedback.index')->middleware('role:parent|student');
    Volt::route('ratings/mine', 'feedback.mine')->name('feedback.mine')->middleware('role:teacher');
    Volt::route('schools/{school}/ratings', 'feedback.school')->name('feedback.school')->middleware('role:school_admin');

    // The four levels of authority a complaint goes through.
    Volt::route('complaints/desk', 'complaints.desk')->name('complaints.desk')->middleware('role:district_officer|state_officer|national_admin|vigilance_officer');
    Volt::route('complaints/create', 'complaints.create')->name('complaints.create')->middleware('role:parent|student');
    Volt::route('complaints/{complaint}', 'complaints.show')->name('complaints.show');
    Volt::route('feedback/create/{school}', 'feedback.create')->name('feedback.create')->middleware('role:parent|student');

    Volt::route('teachers/{teacher}/feedback', 'teacher-feedback.create')->name('teacher-feedback.create')->middleware('role:parent|student');

    Volt::route('retaliation/report', 'retaliation.create')->name('retaliation.create')->middleware('role:parent|student');
    Volt::route('retaliation/{retaliationReport}', 'retaliation.show')->name('retaliation.show');

    Volt::route('appeals/create/{complaint}', 'appeals.create')->name('appeals.create')->middleware('role:parent|student');
    Volt::route('appeals/{appeal}', 'appeals.show')->name('appeals.show');

    Volt::route('schools/{school}/academic-records', 'academic-records.index')->name('academic-records.index')->middleware('role:school_admin');
    Volt::route('schools/{school}/fees', 'fees.manage')->name('fees.manage')->middleware('role:school_admin|system_admin');
    Volt::route('schools/{school}/facilities', 'facilities.manage')->name('facilities.manage')->middleware('role:school_admin|system_admin');
    Volt::route('schools/{school}/exams', 'exams.manage')->name('exams.manage')->middleware('role:school_admin|system_admin');
    Volt::route('schools/{school}/courses', 'courses.manage')->name('courses.manage')->middleware('role:school_admin|system_admin');
    Volt::route('schools/{school}/facilities/rate', 'facilities.rate')->name('facilities.rate')->middleware('role:parent|student');
    Volt::route('schools/{school}/courses/rate', 'courses.rate')->name('courses.rate')->middleware('role:parent|student');

    // School ERP (SCHOOL_ERP_PLAN.md). No role middleware: SchoolErpAccess
    // decides per school, class and child inside each component.
    Volt::route('schools/{school}/import-students', 'school-erp.import')->name('school-erp.import');
    Volt::route('schools/{school}/new-year', 'school-erp.new-year')->name('school-erp.new-year');
    Volt::route('schools/{school}/timetable', 'school-erp.timetable')->name('school-erp.timetable');
    Volt::route('schools/{school}/notices', 'school-erp.notices')->name('school-erp.notices');
    Volt::route('schools/{school}/classes', 'school-erp.classes')->name('school-erp.classes');
    Volt::route('school-classes/{class}', 'school-erp.class')->name('school-erp.class');
    Volt::route('school-classes/{class}/progress', 'school-erp.class-progress')->name('school-erp.class-progress');
    Volt::route('schools/{school}/students/{student}/progress', 'school-erp.student-progress')->name('school-erp.student-progress');
    Volt::route('students/{student}/history', 'school-erp.history')->name('school-erp.history');
    Volt::route('schools/{school}/attendance', 'school-erp.attendance')->name('school-erp.attendance');
    Volt::route('schools/{school}/leave', 'school-erp.leave')->name('school-erp.leave');
    Volt::route('schools/{school}/students/{student}', 'school-erp.student')->name('school-erp.student');
    Volt::route('schools/{school}/topics', 'school-erp.topics')->name('school-erp.topics');
    Volt::route('schools/{school}/school-exams', 'school-erp.exams')->name('school-erp.exams');
    Volt::route('school-exams/{exam}', 'school-erp.exam')->name('school-erp.exam');
    Volt::route('school-exam-papers/{paper}', 'school-erp.paper')->name('school-erp.paper');
    Volt::route('report-cards/{card}', 'school-erp.report-card')->name('school-erp.report-card');

    // Competitive exams (Std 4 to 12). No role middleware: who may set, sit or
    // see a paper depends on the school and the child, and ExamAccessService
    // decides that inside each component.
    Volt::route('exam', 'competitive-exams.index')->name('competitive-exams.index');
    Route::get('exams', fn () => redirect()->route('competitive-exams.index'))->name('competitive-exams.address');
    Volt::route('exam/analysis', 'competitive-exams.analysis')->name('competitive-exams.analysis');
    Volt::route('exam/school', 'competitive-exams.school')->name('competitive-exams.school');
    Volt::route('exam/topics', 'competitive-exams.topics')->name('competitive-exams.topics');
    Volt::route('exam/bank', 'competitive-exams.bank')->name('competitive-exams.bank');
    Volt::route('exam/{exam}/schedule', 'competitive-exams.schedule')->name('competitive-exams.schedule');
    Volt::route('exam/{exam}/edit', 'competitive-exams.edit')->name('competitive-exams.edit');
    Volt::route('exam/{exam}/take', 'competitive-exams.take')->name('competitive-exams.take');
    Volt::route('exam/{exam}/results', 'competitive-exams.results')->name('competitive-exams.results');
    Volt::route('exam/{exam}/class/{class}', 'competitive-exams.class')->name('competitive-exams.class');
    Volt::route('exam/attempts/{attempt}', 'competitive-exams.result')->name('competitive-exams.result');

    // Spec section 25. Anyone signed in may report a safeguarding concern —
    // the duty under POCSO section 19 falls on any person, so the reporting
    // route is deliberately not restricted by role. Handling them is.
    Volt::route('schools/{school}/safeguarding/report', 'safeguarding.report')->name('safeguarding.report');
    Volt::route('safeguarding', 'safeguarding.queue')->name('safeguarding.queue')->middleware('can:handle-safeguarding-cases');
    Volt::route('safeguarding/{report}', 'safeguarding.show')->name('safeguarding.show')->middleware('can:handle-safeguarding-cases');

    // Student growth, career and life readiness (spec sections 15-17).
    // These routes carry no role middleware on purpose: who may open a given
    // child's record is decided per child by DevelopmentAccessService inside
    // each component (guardian, own school staff, or the child themself), and
    // a role check here would only give a misleading impression that holding
    // a role is what grants access.
    Volt::route('consent', 'consent.manage')->name('consent.manage')->middleware('role:parent');
    Volt::route('growth/{student}', 'growth.show')->name('growth.show');
    Volt::route('growth/{student}/observe', 'growth.observe')->name('growth.observe');
    Volt::route('growth/{student}/plan/{school}', 'growth.plan')->name('growth.plan');
    Volt::route('career/{student}', 'career.show')->name('career.show');
    Volt::route('life-skills/{student}', 'life-skills.show')->name('life-skills.show');

    // Health and wellbeing (spec sections 18-21). Like the growth routes,
    // these carry no role middleware: who may open a given child's record is
    // decided per child by HealthAccessService (guardian, the child, or
    // authorised staff at their school with consent in force), and a role
    // check here would suggest holding a role is what grants access.
    Volt::route('health/{student}', 'health.show')->name('health.show');
    Volt::route('health/{student}/record', 'health.record')->name('health.record');
    Volt::route('wellbeing/{student}/concern', 'wellbeing.concern')->name('wellbeing.concern');
    Volt::route('counselling', 'counselling.portal')->name('counselling.portal')->middleware('role:counsellor');

    // Spec sections 5 and 8 - without this queue nothing on the platform ever
    // gets verified, and an unverified state starts to read as a judgement.
    Volt::route('verification', 'verification.queue')->name('verification.queue')
        ->middleware('role:district_officer|state_officer|national_admin|system_admin');

    // Spec sections 21 and 40 - DPDP data-subject rights. The request form is
    // open to any signed-in user; who they may ask about is decided per
    // subject inside the service, not by a role.
    Volt::route('privacy/requests', 'privacy.requests')->name('privacy.requests');
    Volt::route('privacy/queue', 'privacy.queue')->name('privacy.queue')
        ->middleware('role:data_protection_officer|system_admin');

    Volt::route('notifications', 'notifications.index')->name('notifications.index');

    Route::get('complaints/{complaint}/evidence/{evidence}', ComplaintEvidenceController::class)
        ->name('complaints.evidence.download');

    Route::view('profile', 'profile')->name('profile');
    // Where "I need help" goes, for every age and every kind of account.
    Volt::route('help', 'help')->name('help')->middleware('role:student');
    Volt::route('account/password', 'account.password')->name('account.password');
    Volt::route('account/own', 'account.own')->name('account.own');

    Volt::route('settings/two-factor', 'settings.two-factor')->name('settings.two-factor')
        ->middleware('role:school_admin|district_officer|state_officer|national_admin|system_admin');

    Route::middleware('role:system_admin')->prefix('admin')->name('admin.')->group(function () {
        Volt::route('rating-weights', 'admin.rating-weights')->name('rating-weights');
        Volt::route('categories', 'admin.categories')->name('categories');
        Volt::route('audit-log', 'admin.audit-log')->name('audit-log');
        Volt::route('fraud-flags', 'admin.fraud-flags')->name('fraud-flags');
        Volt::route('roles', 'admin.roles')->name('roles');
        Volt::route('officers', 'admin.officers')->name('officers');
        Volt::route('moderation', 'admin.moderation')->name('moderation');
    });
});

require __DIR__.'/auth.php';
