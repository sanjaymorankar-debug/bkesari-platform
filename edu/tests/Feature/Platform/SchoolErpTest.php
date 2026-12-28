<?php

namespace Tests\Feature\Platform;

use App\Models\AttendanceMark;
use App\Models\AuditLog;
use App\Models\ClassEnrolment;
use App\Models\ParentSchoolRelationship;
use App\Models\School;
use App\Models\SchoolHoliday;
use App\Models\StudentLeaveRequest;
use App\Models\StudentSchoolRelationship;
use App\Models\User;
use App\Notifications\StudentLeaveDecided;
use App\Services\AttendanceService;
use App\Services\DevelopmentAccessService;
use App\Services\ExamAccessService;
use App\Services\SchoolClassService;
use App\Services\SchoolErpAccess;
use App\Services\StudentLeaveService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Platform\Concerns\BuildsExamPapers;
use Tests\Feature\Platform\Concerns\BuildsSchoolClasses;
use Tests\Feature\Platform\Concerns\SetsUpPlatformData;
use Tests\TestCase;

/** School ERP release 1: classes, attendance and leave (SCHOOL_ERP_PLAN.md). */
class SchoolErpTest extends TestCase
{
    use BuildsExamPapers, BuildsSchoolClasses, RefreshDatabase, SetsUpPlatformData;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildClass();
    }

    /** @param class-string<\Throwable> $type */
    private function refused(callable $act, string $type = HttpException::class, string $message = ''): void
    {
        try {
            $act();
        } catch (\Throwable $e) {
            $this->assertInstanceOf($type, $e, $e->getMessage());
            $message === '' || $this->assertStringContainsString($message, $e->getMessage());

            return;
        }

        $this->fail('This should have been refused.');
    }

    // ---------- classes ----------

    public function test_the_management_sets_up_a_school_from_the_screen(): void
    {
        $school = $this->makeSchool();
        $admin = $this->makeSchoolAdmin($school);

        Volt::actingAs($admin)->test('school-erp.classes', ['school' => $school])
            ->assertSee('Start with the school year')->call('addYear')->assertHasNoErrors()
            ->set('className', '5')->set('division', 'b')->set('seats', '30')->call('addClass')->assertHasNoErrors()->assertSee('Class 5 B added')
            ->set('className', '5')->call('addClass')->assertHasErrors('className')
            ->set('subjectName', 'Hindi')->call('addSubject')->assertHasNoErrors()
            ->set('subjectName', 'Hindi')->call('addSubject')->assertHasErrors('subjectName')
            ->set('workingDays', ['1', '2'])->set('minAttendance', '80')->call('saveDays')->assertHasNoErrors()
            ->set('holidayDay', '2027-01-26')->set('holidayName', 'Republic Day')->call('addHoliday')->assertHasNoErrors()->assertSee('Republic Day');

        $this->assertSame([1, 2], $school->refresh()->workingDays());
        $this->assertSame(80, $school->min_attendance);
    }

    public function test_only_that_schools_management_can_set_up_classes(): void
    {
        $other = $this->makeSchoolAdmin($this->makeSchool());
        $officer = $this->makeDistrictOfficer($this->school);
        $system = User::factory()->create()->assignRole('system_admin');

        foreach ([$other, $officer, $system, $this->classTeacher, $this->student] as $user) {
            Volt::actingAs($user)->test('school-erp.classes', ['school' => $this->school])->assertForbidden();
            $this->refused(fn () => app(SchoolClassService::class)->enrol($user, $this->class, $this->student->id));
        }

        Volt::actingAs($this->classTeacher)->test('school-erp.class', ['class' => $this->class])->assertOk()->assertDontSee('Add a student');
        Volt::actingAs($this->makeVerifiedTeacher($this->school))->test('school-erp.class', ['class' => $this->class])->assertForbidden();
    }

    public function test_only_an_approved_student_joins_and_seats_and_roll_numbers_hold(): void
    {
        $service = app(SchoolClassService::class);
        $stranger = $this->makeVerifiedStudent($this->makeSchool());
        $this->refused(fn () => $service->enrol($this->admin, $this->class, $stranger->id), ValidationException::class, 'approved');

        $second = $this->makeVerifiedStudent($this->school);
        $this->refused(fn () => $service->enrol($this->admin, $this->class, $second->id, 1), ValidationException::class, 'roll number');
        $this->class->update(['seats' => 1]);
        $this->refused(fn () => $service->enrol($this->admin, $this->class, $second->id), ValidationException::class, 'full');
        $this->class->update(['seats' => 2]);
        $this->assertSame(2, $service->enrol($this->admin, $this->class, $second->id)->roll_no);
    }

    public function test_moving_a_student_keeps_history_and_opens_the_right_online_exams(): void
    {
        $exams = app(ExamAccessService::class);
        $eight = $this->paper($this->school, 8);
        $nine = $this->paper($this->school, 9);
        $this->assertTrue($exams->canSit($this->student, $eight));

        $new = app(SchoolClassService::class)->addClass($this->admin, $this->class->year, '9', 'A', 40);
        app(SchoolClassService::class)->enrol($this->admin, $new, $this->student->id);

        $this->assertFalse($exams->canSit($this->student, $eight));
        $this->assertTrue($exams->canSit($this->student, $nine));
        $this->assertSame(2, ClassEnrolment::where('student_user_id', $this->student->id)->count());
        $this->assertSame($new->id, app(SchoolErpAccess::class)->currentClass($this->student->id, $this->school->id)->id);
        $this->assertSame('9', StudentSchoolRelationship::where('user_id', $this->student->id)->value('class_grade'));
    }

    public function test_a_teacher_from_another_school_cannot_be_given_a_class(): void
    {
        $outsider = $this->makeVerifiedTeacher($this->makeSchool());

        Volt::actingAs($this->admin)->test('school-erp.class', ['class' => $this->class])
            ->set('classTeacher', (string) $outsider->id)->call('saveClassTeacher')->assertHasErrors('classTeacher')
            ->set('subject', (string) $this->maths->id)->set('teacher', (string) $outsider->id)->call('saveTeaching')->assertHasErrors('teacher');
    }

    public function test_growth_records_follow_the_class_once_there_is_one(): void
    {
        $access = app(DevelopmentAccessService::class);
        $noClass = $this->makeVerifiedStudent($this->school);
        $elsewhere = $this->makeVerifiedTeacher($this->school);

        $this->assertEqualsCanonicalizing([$this->student->id, $noClass->id], $access->accessibleStudentIds($this->mathsTeacher));
        $this->assertEqualsCanonicalizing([$this->student->id, $noClass->id], $access->accessibleStudentIds($this->classTeacher));
        $this->assertSame([$noClass->id], $access->accessibleStudentIds($elsewhere));
        $this->assertContains($this->student->id, $access->accessibleStudentIds($this->admin));
    }

    // ---------- attendance ----------

    public function test_a_teacher_marks_today_and_the_family_sees_it(): void
    {
        $guardian = $this->makeGuardianOf($this->school, $this->student);

        Volt::actingAs($this->mathsTeacher)->test('school-erp.attendance', ['school' => $this->school])
            ->assertSee('Not taken yet')->call('save')->assertHasErrors('marks')
            ->call('everyonePresent')->call('save')->assertHasNoErrors()->assertSee('Attendance saved');

        Volt::actingAs($guardian)->test('school-erp.student', ['school' => $this->school, 'student' => $this->student])
            ->assertSee('100%')->assertSee('Attended 1 of 1 days');
    }

    public function test_an_earlier_day_needs_the_management_and_a_reason_that_is_logged(): void
    {
        $service = app(AttendanceService::class);
        ClassEnrolment::query()->update(['started_on' => '2026-06-01']);
        $yesterday = '2026-12-15';
        $this->refused(fn () => $service->save($this->classTeacher, $this->class, $yesterday, [$this->student->id => 'present']));
        $this->refused(fn () => $service->save($this->admin, $this->class, $yesterday, [$this->student->id => 'present']), ValidationException::class, 'reason');

        $service->save($this->admin, $this->class, $yesterday, [$this->student->id => 'absent'], 'Teacher was away');
        $service->save($this->admin, $this->class, $yesterday, [$this->student->id => 'present'], 'Came late, was missed');

        $log = AuditLog::where('action', 'attendance.corrected')->sole();
        $this->assertSame('Came late, was missed', $log->metadata['reason']);
        $this->assertSame([['student_user_id' => $this->student->id, 'from' => 'absent', 'to' => 'present']], $log->metadata['changes']);
        $this->assertSame(1, AttendanceMark::count());
    }

    public function test_no_attendance_on_a_closed_or_future_day(): void
    {
        SchoolHoliday::create(['school_id' => $this->school->id, 'day' => '2026-12-14', 'name' => 'Founders Day']);
        ClassEnrolment::query()->update(['started_on' => '2026-06-01']);

        foreach (['2026-12-14' => 'Founders Day', '2026-12-13' => 'Sunday', '2026-12-17' => 'future'] as $day => $why) {
            $this->refused(fn () => app(AttendanceService::class)->save($this->admin, $this->class, $day, [$this->student->id => 'present'], 'Trying'), ValidationException::class, $why);
        }
    }

    public function test_attendance_is_refused_to_everyone_else(): void
    {
        $outsiders = [$this->makeVerifiedTeacher($this->school), $this->makeSchoolAdmin($this->makeSchool()), $this->makeDistrictOfficer($this->school),
            $this->makeStateOfficer($this->school), User::factory()->create()->assignRole('system_admin'), $this->makeVerifiedParent($this->school), $this->enrolNew()];

        foreach ($outsiders as $user) {
            $this->refused(fn () => app(AttendanceService::class)->save($user, $this->class, '2026-12-16', [$this->student->id => 'present']));
            Volt::actingAs($user)->test('school-erp.student', ['school' => $this->school, 'student' => $this->student])->assertForbidden();
        }

        foreach ([$this->student, $this->mathsTeacher, $this->admin] as $user) {
            Volt::actingAs($user)->test('school-erp.student', ['school' => $this->school, 'student' => $this->student])->assertOk();
        }
    }

    public function test_a_class_or_day_changed_in_the_address_never_opens_another_class(): void
    {
        $other = app(SchoolClassService::class)->addClass($this->admin, $this->class->year, '10', 'Z', 40);
        $this->enrolNew($other);

        Volt::actingAs($this->mathsTeacher)->withQueryParams(['class' => (string) $other->id, 'day' => '2026-02-31'])
            ->test('school-erp.attendance', ['school' => $this->school])->assertSee('8 A')->assertDontSee('10 Z')
            ->assertSet('class', (string) $this->class->id)->assertSet('day', '2026-12-16');
    }

    // ---------- leave ----------

    public function test_a_guardian_asks_the_class_teacher_approves_and_absent_becomes_leave(): void
    {
        Notification::fake();
        $guardian = $this->makeGuardianOf($this->school, $this->student);
        app(AttendanceService::class)->save($this->classTeacher, $this->class, '2026-12-16', [$this->student->id => 'absent']);

        Volt::actingAs($guardian)->test('school-erp.student', ['school' => $this->school, 'student' => $this->student])
            ->set('leaveFrom', '2026-12-16')->set('leaveTo', '2026-12-17')->set('leaveReason', 'Fever')->call('askLeave')->assertHasNoErrors()
            ->set('leaveFrom', '2026-12-17')->set('leaveTo', '2026-12-18')->set('leaveReason', 'Again')->call('askLeave')->assertHasErrors('leaveFrom');

        $leave = StudentLeaveRequest::sole();
        $this->refused(fn () => app(StudentLeaveService::class)->decide($this->mathsTeacher, $leave, true));
        Volt::actingAs($this->mathsTeacher)->test('school-erp.leave', ['school' => $this->school])->assertDontSee('Fever');
        Volt::actingAs($this->mathsTeacher)->test('school-erp.student', ['school' => $this->school, 'student' => $this->student])->assertDontSee('Fever');

        Volt::actingAs($this->classTeacher)->test('school-erp.leave', ['school' => $this->school])->assertSee('Fever')->call('decide', $leave->id, true)->assertSee('Leave approved');

        $this->assertSame('leave', AttendanceMark::sole()->mark);
        $this->refused(fn () => app(StudentLeaveService::class)->decide($this->admin, $leave, false), ValidationException::class, 'already decided');
        Notification::assertSentTo($guardian, StudentLeaveDecided::class);
        Volt::actingAs($guardian)->test('school-erp.student', ['school' => $this->school, 'student' => $this->student])->assertSee('Approved');
    }

    public function test_nobody_decides_leave_for_their_own_child(): void
    {
        $this->admin->assignRole('parent');
        ParentSchoolRelationship::create(['user_id' => $this->admin->id, 'school_id' => $this->school->id, 'student_user_id' => $this->student->id, 'status' => 'verified']);
        $leave = app(StudentLeaveService::class)->ask($this->admin, $this->student->id, $this->school->id, '2026-12-18', '2026-12-18', 'Family trip');

        Volt::actingAs($this->admin)->test('school-erp.leave', ['school' => $this->school])->assertSee('another member of staff')->call('decide', $leave->id, true)->assertForbidden();
        $this->assertSame('waiting', $leave->refresh()->status);

        app(StudentLeaveService::class)->decide($this->makeSchoolAdmin($this->school), $leave, true);
        $this->assertSame('approved', $leave->refresh()->status);
    }

    public function test_only_the_guardian_can_ask_for_leave(): void
    {
        foreach ([$this->student, $this->classTeacher, $this->makeVerifiedParent($this->school)] as $user) {
            $this->refused(fn () => app(StudentLeaveService::class)->ask($user, $this->student->id, $this->school->id, '2026-12-18', '2026-12-18', 'Trip'));
        }
    }

    public function test_every_dashboard_links_to_the_school_erp(): void
    {
        $guardian = $this->makeGuardianOf($this->school, $this->student);

        foreach ([[$this->admin, 'school', route('school-erp.classes', $this->school)], [$this->mathsTeacher, 'teacher', route('school-erp.attendance', $this->school)],
            [$guardian, 'parent', route('school-erp.student', [$this->school, $this->student])], [$this->student, 'student', route('school-erp.student', [$this->school, $this->student])]] as [$user, $page, $link]) {
            Volt::actingAs($user)->test("dashboards.{$page}")->assertOk()->assertSee($link);
        }
    }
}
