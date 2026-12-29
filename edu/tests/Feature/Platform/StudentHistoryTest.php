<?php

namespace Tests\Feature\Platform;

use App\Models\ClassEnrolment;
use App\Models\CompetitiveExam;
use App\Models\ExamAttempt;
use App\Models\ExamTopic;
use App\Models\SchoolClass;
use App\Models\SchoolExam;
use App\Models\SchoolReportCard;
use App\Models\StudentSchoolRelationship;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\ClassTopicService;
use App\Services\DataSubjectRequestService;
use App\Services\ExamPaperService;
use App\Services\SchoolClassService;
use App\Services\SchoolExamService;
use App\Services\SchoolYearMoveService;
use App\Services\StudentHistoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Feature\Platform\Concerns\BuildsExamPapers;
use Tests\Feature\Platform\Concerns\BuildsSchoolClasses;
use Tests\Feature\Platform\Concerns\SetsUpPlatformData;
use Tests\TestCase;

/** Earlier years stay open to look at, a student's history follows them, and nobody can delete it. */
class StudentHistoryTest extends TestCase
{
    use BuildsExamPapers, BuildsSchoolClasses, RefreshDatabase, SetsUpPlatformData;

    private SchoolExam $exam;

    private SchoolClass $nine;

    private User $newTeacher;

    /** A year in class 8 with a school exam, a full paper and a chapter paper; then everyone moves to class 9. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->buildClass(); // Wednesday 16 December 2026
        app(AttendanceService::class)->save($this->admin, $this->class, '2026-12-16', [$this->student->id => 'present']);

        $exams = app(SchoolExamService::class);
        $this->exam = $exams->add($this->admin, $this->class, 'Half yearly');
        $paper = $exams->addPaper($this->admin, $this->exam, $this->maths->id, 'cbse-11-12-80', '2026-12-10')->refresh();
        $exams->saveMarks($this->mathsTeacher, $paper, [$this->student->id => ['th' => '61', 'pr' => '18']]);
        $exams->send($this->mathsTeacher, $paper);
        $exams->check($this->classTeacher, $this->exam->refresh());
        $exams->publish($this->admin, $this->exam);

        $this->submitted($this->student, $this->paper(), [1 => [0], 2 => [0, 1]]);
        $this->submitted($this->student, $this->chapter('Fractions'), [1 => [0]]);

        $classes = app(SchoolClassService::class);
        $year = $classes->addYear($this->admin, $this->school, '2027-28', '2027-04-01', '2028-03-31');
        $this->nine = $classes->addClass($this->admin, $year, '9', 'A', 40);
        $this->newTeacher = $this->makeVerifiedTeacher($this->school);
        $classes->setTeaching($this->admin, $this->nine, $this->maths->id, $this->newTeacher->id);
        $this->travelTo('2027-04-05 10:00:00');
        $moves = app(SchoolYearMoveService::class);
        $moves->plan($this->admin, $this->class, [$this->student->id => $this->nine->id]);
        $moves->start($this->admin, $this->school, $year->id, false);
        $this->class->unsetRelation('year');
    }

    private function chapter(string $name): CompetitiveExam
    {
        $topic = ExamTopic::create(['standard' => 8, 'subject' => 'Mathematics', 'name' => $name]);
        $paper = app(ExamPaperService::class)->startShort($topic, $this->paperSetter());
        $paper->update(['question_order' => 'fixed']);
        app(ExamPaperService::class)->insertQuestions($paper, array_fill(0, 5, $this->question('one_correct', [[true, 1], [false, 0], [false, 0], [false, 0]], $name)));
        app(ExamPaperService::class)->publish($paper);
        app(ClassTopicService::class)->complete($this->mathsTeacher, $this->class, $this->maths, $topic->id);

        return $paper;
    }

    private function history(User $viewer, array $more = [])
    {
        return Volt::actingAs($viewer)->test('school-erp.history', ['student' => $this->student, ...$more]);
    }

    public function test_a_student_and_their_parent_see_every_year(): void
    {
        foreach ([$this->student, $this->makeGuardianOf($this->school, $this->student)] as $viewer) {
            $page = $this->history($viewer)->assertSeeInOrder(['2027-28', 'Class 9 A', '2026-27', 'Class 8 A'])
                ->assertSee('No report card in this year')->assertDontSee('Half yearly');
            $page->call('show', '2026')->assertSee('Half yearly')->assertSee('Mathematics 79 (B1)')->assertSee('Test paper')->assertSee('Fractions')
                ->assertSee('1 of 1 days (100%)')->assertSee('from 16 Dec 2026 to 5 Apr 2027');

            foreach (ExamAttempt::pluck('id') as $id) {
                $page->assertSee(route('competitive-exams.result', $id));
                $this->actingAs($viewer)->get(route('competitive-exams.result', $id))->assertOk();
            }

            $this->actingAs($viewer)->get(route('school-erp.report-card', SchoolReportCard::sole()))->assertOk();
        }
    }

    public function test_the_history_stays_after_the_student_leaves_school(): void
    {
        ClassEnrolment::whereNull('ended_on')->update(['ended_on' => '2028-03-31']);
        $this->history($this->student)->assertSee('to 31 Mar 2028')->assertSeeInOrder(['2027-28', '2026-27']);
        $this->history($this->admin)->call('show', '2026')->assertSee('Half yearly');
        Volt::actingAs($this->student)->test('school-erp.student-progress', ['school' => $this->school, 'student' => $this->student])
            ->assertOk()->assertSee('Class 9 A, 2027-28, until 31 Mar 2028');
    }

    public function test_nobody_else_opens_a_history(): void
    {
        $other = $this->makeSchool();

        foreach ([$this->enrolNew($this->nine), $this->makeVerifiedParent($this->school), $this->mathsTeacher, $this->makeSchoolAdmin($other), $this->makeVerifiedTeacher($other), $this->makeDistrictOfficer($this->school), $this->paperSetter()] as $viewer) {
            $this->actingAs($viewer)->get(route('school-erp.history', $this->student))->assertNotFound();
        }

        $this->history($this->newTeacher)->assertSee('Class 9 A');
        // Where the admin's own student account would be: nobody without a student's role has a history of their own.
        $this->actingAs($this->admin)->get(route('school-erp.history', $this->admin))->assertNotFound();
    }

    public function test_a_new_school_sees_its_own_part_only(): void
    {
        $service = app(SchoolClassService::class);
        $next = $this->makeSchool()->refresh();
        $admin = $this->makeSchoolAdmin($next);
        $class = $service->addClass($admin, $service->addYear($admin, $next, '2027-28', '2027-06-01', '2028-04-30'), '9', 'C', 40);
        ClassEnrolment::whereNull('ended_on')->update(['ended_on' => '2027-06-10']);
        ClassEnrolment::create(['school_id' => $next->id, 'school_class_id' => $class->id, 'student_user_id' => $this->student->id, 'roll_no' => 1, 'started_on' => '2027-06-12']);

        $this->history($admin)->assertSee('Class 9 C')->assertDontSee('Class 9 A')->assertDontSee('Class 8 A')->set('year', '2026')->assertDontSee('Half yearly');
        $years = app(StudentHistoryService::class)->years($this->student, $this->student);
        $this->assertSame([[2027, 2], [2026, 1]], $years->map(fn (array $y): array => [$y['key'], $y['places']->count()])->all());
    }

    public function test_a_paper_written_outside_a_class_falls_in_indias_school_year(): void
    {
        $full = ExamAttempt::whereHas('exam', fn ($q) => $q->where('kind', 'full'))->sole();
        $years = fn (): array => app(StudentHistoryService::class)->years($this->student, $this->student)->filter(fn (array $y): bool => $y['full']->isNotEmpty())->pluck('key')->all();

        $full->update(['school_class_id' => null, 'submitted_at' => '2027-03-31 18:29:00']);
        $this->assertSame([2026], $years());
        $full->update(['submitted_at' => '2027-03-31 18:31:00']);
        $this->assertSame([2027], $years());
    }

    public function test_staff_choose_an_earlier_year_of_school_exams(): void
    {
        $old = (string) $this->class->school_year_id;
        Volt::actingAs($this->admin)->test('school-erp.exams', ['school' => $this->school])->assertSee('Exams in 2027-28')->assertDontSee('Half yearly')->assertSee('Add an exam')
            ->set('year', $old)->assertSee('Exams in 2026-27')->assertSee('Half yearly')->assertDontSee('Add an exam');
        // A teacher has the years they taught in, and no others.
        Volt::actingAs($this->mathsTeacher)->test('school-erp.exams', ['school' => $this->school])->set('year', $old)->assertSee('Half yearly');
        Volt::actingAs($this->newTeacher)->test('school-erp.exams', ['school' => $this->school])->set('year', $old)->assertDontSee('Half yearly')->assertSee('Exams in 2027-28');

        $card = route('school-erp.report-card', SchoolReportCard::sole());
        $name = $this->student->name;
        Volt::actingAs($this->admin)->test('school-erp.exam', ['exam' => $this->exam])->assertSee($name)->assertSee('79 B1')->assertSee('1 of 1')->assertSee($card);
        Volt::actingAs($this->mathsTeacher)->test('school-erp.exam', ['exam' => $this->exam])->assertSee($name)->assertSee('79 B1')->assertDontSee($card);
        Volt::actingAs($this->mathsTeacher)->test('school-erp.paper', ['paper' => $this->exam->papers()->sole()])->assertSee($name)->assertSee('61');
        Volt::actingAs($this->newTeacher)->test('school-erp.exam', ['exam' => $this->exam])->assertNotFound();
    }

    public function test_an_earlier_class_report_keeps_its_students(): void
    {
        $progress = route('school-erp.student-progress', ['school' => $this->school->id, 'student' => $this->student->id, 'place' => $this->class->id]);
        $report = fn (User $user, SchoolClass $class) => Volt::actingAs($user)->test('school-erp.class-progress', ['class' => $class]);

        $report($this->admin, $this->class)->assertSee('earlier year')->assertSee($this->student->name)->assertSee('20%')->assertSeeHtml(e($progress))->assertDontSee('until 5 Apr 2027')
            ->set('yearId', (string) $this->nine->school_year_id)->assertRedirect(route('school-erp.class-progress', $this->nine));
        $report($this->admin, $this->nine)->assertDontSee('earlier year')->set('yearId', (string) $this->class->school_year_id)->assertRedirect(route('school-erp.class-progress', $this->class));
        $report($this->mathsTeacher, $this->class)->assertSee($this->student->name)->assertDontSeeHtml(e($progress));
        $report($this->newTeacher, $this->nine)->set('yearId', (string) $this->class->school_year_id)->assertNotFound();
        $report($this->newTeacher, $this->class)->assertNotFound();
    }

    public function test_a_progress_report_opens_for_each_class_the_student_was_in(): void
    {
        $page = Volt::actingAs($this->student)->test('school-erp.student-progress', ['school' => $this->school, 'student' => $this->student])
            ->assertSee('Class 9 A, 2027-28')->assertDontSee('Fractions')->assertDontSee('Half yearly')->assertDontSee('Test paper');
        $page->set('place', (string) $this->class->id)->assertSee('Class 8 A, 2026-27')->assertSee('Fractions')->assertSee('Half yearly')->assertSee('Test paper')->assertSee('100%');
        $page->set('place', '999999')->assertSee('Class 9 A, 2027-28');
    }

    public function test_a_students_account_cannot_be_deleted(): void
    {
        // From the first day, with nothing recorded yet.
        $new = $this->makeVerifiedStudent($this->makeSchool());

        foreach ([$new, $this->student, $this->mathsTeacher] as $user) {
            Volt::actingAs($user)->test('profile.delete-user-form')->assertSee('Your account is kept')->assertDontSee('Are you sure')
                ->set('password', 'password')->call('deleteUser')->assertForbidden();
            $this->assertNotNull($user->fresh());
        }

        // Losing the role does not open it.
        $this->student->syncRoles([]);
        $this->expectException(\DomainException::class);
        $this->student->fresh()->delete();
    }

    public function test_online_exams_can_be_erased_only_after_the_student_has_passed_out(): void
    {
        $guardian = $this->makeGuardianOf($this->school, $this->student);
        $officer = User::factory()->create()->assignRole('data_protection_officer');
        $service = app(DataSubjectRequestService::class);
        Volt::actingAs($guardian)->test('privacy.requests')->assertSee('kept until they have passed out')->assertSee('cannot be deleted while the student is studying');

        $waiting = $service->submit($guardian, $this->student->id, 'erasure', ['competitive_exams', 'school_exams', 'student_leave']);
        $this->assertSame(['student_leave'], $waiting->erasureScope()['erasable']);
        Volt::actingAs($officer)->test('privacy.queue')->assertSee('Will delete: 1 category')->call('startAction', $waiting->id)->call('fulfil')
            ->assertHasNoErrors()->assertSee('kept until they have passed out');
        $this->assertSame([2, 'partially_completed'], [ExamAttempt::count(), $waiting->refresh()->status]);
        Volt::actingAs($guardian)->test('privacy.requests')->assertSee('You can ask again after that');

        // The school ends the last class. Report cards stay even then.
        ClassEnrolment::whereNull('ended_on')->update(['ended_on' => '2028-03-31']);
        $after = $service->fulfilErasure($officer, $service->submit($guardian, $this->student->id, 'erasure', ['competitive_exams', 'school_exams']));
        $this->assertSame(['erased', 'kept'], [$after->outcome_by_category['competitive_exams']['result'], $after->outcome_by_category['school_exams']['result']]);
        $this->assertSame([0, 1], [ExamAttempt::count(), SchoolReportCard::count()]);
    }

    public function test_a_student_who_changed_school_is_still_studying(): void
    {
        ClassEnrolment::whereNull('ended_on')->update(['ended_on' => '2027-06-10']);
        $history = app(StudentHistoryService::class);
        $this->assertFalse($history->isStudying($this->student->id));
        // Verified at a new school that has no classes here yet.
        StudentSchoolRelationship::create(['user_id' => $this->student->id, 'school_id' => $this->makeSchool()->id, 'class_grade' => '9', 'status' => 'verified', 'verified_at' => now()]);
        $this->assertTrue($history->isStudying($this->student->id));
    }

    public function test_a_parent_can_still_close_their_own_account(): void
    {
        $guardian = $this->makeGuardianOf($this->school, $this->student);
        Volt::actingAs($guardian)->test('profile.delete-user-form')->assertSee('Are you sure')->set('password', 'password')->call('deleteUser')->assertHasNoErrors();
        $this->assertNull($guardian->fresh());
        $this->assertSame([2, 1], [ExamAttempt::count(), SchoolReportCard::count()]);
    }
}
