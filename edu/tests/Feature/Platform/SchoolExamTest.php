<?php

namespace Tests\Feature\Platform;

use App\Models\AuditLog;
use App\Models\SchoolExam;
use App\Models\SchoolExamPaper;
use App\Models\SchoolMarkCorrection;
use App\Models\SchoolReportCard;
use App\Models\TeacherSchoolRelationship;
use App\Models\User;
use App\Services\SchoolClassService;
use App\Services\SchoolExamService;
use App\Support\MarksRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Feature\Platform\Concerns\BuildsSchoolClasses;
use Tests\Feature\Platform\Concerns\SetsUpPlatformData;
use Tests\TestCase;

/** A school's own exams: marks, publishing, report cards and corrections. */
class SchoolExamTest extends TestCase
{
    use BuildsSchoolClasses, RefreshDatabase, SetsUpPlatformData;

    private SchoolExam $exam;

    private SchoolExamPaper $paper;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildClass();
        $service = app(SchoolExamService::class);
        $this->exam = $service->add($this->admin, $this->class, 'Term 1');
        $this->paper = $service->addPaper($this->admin, $this->exam, $this->maths->id, 'cbse-11-12-80', '2026-12-10')->refresh();
        $this->exam->refresh();
    }

    private function publishWith(string $theory = '61', string $internal = '18'): SchoolReportCard
    {
        $service = app(SchoolExamService::class);
        $service->saveMarks($this->mathsTeacher, $this->paper, [$this->student->id => ['th' => $theory, 'pr' => $internal]]);
        $service->send($this->mathsTeacher, $this->paper);
        $service->check($this->classTeacher, $this->exam);
        $service->publish($this->admin, $this->exam);

        return SchoolReportCard::where('student_user_id', $this->student->id)->latest('version')->first();
    }

    public function test_the_marks_rules_add_up(): void
    {
        $rule = MarksRules::all()['cbse-9-10'];
        // Best two of three tests: (18 + 15) of 40, for 5 marks.
        $r = MarksRules::calculate($rule, ['t1' => '18', 't2' => '9', 't3' => '15', 'ma' => '4', 'pf' => '5', 'se' => '4.5', 'ex' => '62']);
        $this->assertSame(4.13, $r['groups'][0]['marks']);
        $this->assertSame([80, 'B1', true], [$r['total'], $r['grade'], $r['passed']]);

        $this->assertNull(MarksRules::calculate($rule, ['t1' => '18']), 'nothing is guessed while a part is missing');
        $this->assertSame(['AB', '7.5', null, null, null], array_map(fn ($v) => MarksRules::clean($v, 20), ['ab', ' 7.5 ', '21', '-1', '1e1']));

        foreach (MarksRules::all() as $key => $rule) {
            $this->assertSame(100, array_sum(array_column($rule['groups'], 'out')), "{$key} adds up to 100");
            $full = array_map('strval', array_column($rule['parts'], 'max', 'key'));
            $this->assertSame([100, 'A1'], array_values(array_intersect_key(MarksRules::calculate($rule, $full), ['total' => 1, 'grade' => 1])));
            $this->assertSame([0, 'E'], array_values(array_intersect_key(MarksRules::calculate($rule, array_fill_keys(array_keys($full), 'AB')), ['total' => 1, 'grade' => 1])));
        }
    }

    public function test_only_the_class_teachers_page_holds_the_remarks(): void
    {
        $id = $this->student->id;
        Volt::actingAs($this->classTeacher)->test('school-erp.exam', ['exam' => $this->exam])
            ->set("remarks.{$id}", 'Careful with units.')->call('saveRemarks')->assertHasNoErrors();

        Volt::actingAs($this->classTeacher)->test('school-erp.exam', ['exam' => $this->exam])->assertSet("remarks.{$id}", 'Careful with units.');
        foreach ([$this->mathsTeacher, $this->admin] as $user) {
            Volt::actingAs($user)->test('school-erp.exam', ['exam' => $this->exam])->assertOk()->assertSet('remarks', []);
        }
    }

    public function test_from_marks_to_the_familys_report_card(): void
    {
        $guardian = $this->makeGuardianOf($this->school, $this->student);
        $id = $this->student->id;

        Volt::actingAs($this->mathsTeacher)->test('school-erp.paper', ['paper' => $this->paper])
            ->set("scores.{$id}.th", '81')->call('save')->assertHasErrors('marks')
            ->set("scores.{$id}.th", '61')->call('save')->assertHasNoErrors()->call('send')->assertHasErrors('marks')
            ->set("scores.{$id}.pr", '18')->call('send')->assertHasNoErrors()->assertSee('Sent');

        Volt::actingAs($this->classTeacher)->test('school-erp.exam', ['exam' => $this->exam])
            ->assertSee('79 B1')->set("remarks.{$id}", 'Careful with units.')->call('saveRemarks')->assertHasNoErrors()->call('check')->assertHasNoErrors();
        Volt::actingAs($guardian)->test('school-erp.student', ['school' => $this->school, 'student' => $this->student])->assertSee('No school results are published yet');

        Volt::actingAs($this->admin)->test('school-erp.exam', ['exam' => $this->exam])->call('publish')->assertHasNoErrors()->assertSee('Published');

        $card = SchoolReportCard::sole();
        Volt::actingAs($guardian)->test('school-erp.student', ['school' => $this->school, 'student' => $this->student])->assertSee(route('school-erp.report-card', $card));
        Volt::actingAs($guardian)->test('school-erp.report-card', ['card' => $card])->assertSee('79 of 100')->assertSee('B1')->assertSee('Careful with units.');
        $this->assertTrue(AuditLog::where('action', 'school_exam.published')->where('user_id', $this->admin->id)->exists());
    }

    public function test_whoever_entered_marks_cannot_publish_them(): void
    {
        // The principal also teaches maths.
        $this->admin->assignRole('teacher');
        TeacherSchoolRelationship::create(['user_id' => $this->admin->id, 'school_id' => $this->school->id, 'status' => 'verified']);
        app(SchoolClassService::class)->setTeaching($this->admin, $this->class, $this->maths->id, $this->admin->id);
        $service = app(SchoolExamService::class);
        $service->saveMarks($this->admin, $this->paper, [$this->student->id => ['th' => '61', 'pr' => '18']]);
        $service->send($this->admin, $this->paper);
        $service->check($this->classTeacher, $this->exam);

        Volt::actingAs($this->admin)->test('school-erp.exam', ['exam' => $this->exam])->call('publish')->assertHasErrors('publish');
        $this->assertSame(0, SchoolReportCard::count());

        $service->publish($this->makeSchoolAdmin($this->school), $this->exam);
        $this->assertSame(1, SchoolReportCard::count());
    }

    public function test_nothing_is_published_half_marked(): void
    {
        $service = app(SchoolExamService::class);

        Volt::actingAs($this->admin)->test('school-erp.exam', ['exam' => $this->exam])->call('publish')->assertHasErrors('publish');
        $service->saveMarks($this->mathsTeacher, $this->paper, [$this->student->id => ['th' => '61', 'pr' => '18']]);
        $service->send($this->mathsTeacher, $this->paper);
        $this->enrolNew();

        Volt::actingAs($this->admin)->test('school-erp.exam', ['exam' => $this->exam])->call('publish')->assertHasErrors('publish');
        $this->assertSame(0, SchoolReportCard::count());
    }

    public function test_the_class_teacher_compares_names_and_marks_before_publishing(): void
    {
        $service = app(SchoolExamService::class);
        $page = fn (User $user) => Volt::actingAs($user)->test('school-erp.exam', ['exam' => $this->exam->fresh()]);
        $service->saveMarks($this->mathsTeacher, $this->paper, [$this->student->id => ['th' => '61', 'pr' => '18']]);
        $page($this->classTeacher)->call('check')->assertHasErrors('publish');
        $service->send($this->mathsTeacher, $this->paper);

        $page($this->admin)->assertSee('the class teacher has checked the results')->call('publish')->assertHasErrors('publish')->call('check')->assertForbidden();
        $page($this->mathsTeacher)->call('check')->assertForbidden();
        $page($this->classTeacher)->assertSee('Compare each name with its marks')->call('check')->assertHasNoErrors();
        $this->assertSame($this->classTeacher->id, $this->exam->refresh()->checked_by_user_id);

        // Marks that go back have to be checked again.
        $service->returnToTeacher($this->admin, $this->paper);
        $service->send($this->mathsTeacher, $this->paper);
        $page($this->admin)->call('publish')->assertHasErrors('publish');
        $page($this->classTeacher)->call('check');
        $page($this->admin)->call('publish')->assertHasNoErrors();
        $this->assertSame(1, SchoolReportCard::count());
    }

    public function test_sent_and_published_marks_are_locked(): void
    {
        $this->publishWith();
        $service = app(SchoolExamService::class);

        foreach ([fn () => $service->saveMarks($this->mathsTeacher, $this->paper, [$this->student->id => ['th' => '80', 'pr' => '20']]),
            fn () => $service->returnToTeacher($this->mathsTeacher, $this->paper), fn () => $service->publish($this->admin, $this->exam),
            fn () => $service->saveRemarks($this->classTeacher, $this->exam, [])] as $act) {
            try {
                $act();
                $this->fail('Published results changed.');
            } catch (ValidationException) {
                $this->assertSame(['th' => '61', 'pr' => '18'], $this->paper->marks()->sole()->scores);
            }
        }
    }

    public function test_a_correction_needs_a_second_person_and_keeps_the_old_card(): void
    {
        $first = $this->publishWith('30', '18');

        Volt::actingAs($this->mathsTeacher)->test('school-erp.paper', ['paper' => $this->paper])
            ->set('fixStudent', (string) $this->student->id)->set('reason', 'Page missed')->call('askCorrection')->assertHasErrors('correction')
            ->set('fix.th', '70')->call('askCorrection')->assertHasNoErrors();

        $correction = SchoolMarkCorrection::sole();
        Volt::actingAs($this->mathsTeacher)->test('school-erp.exams', ['school' => $this->school])->assertDontSee('Page missed')->call('decide', $correction->id, true)->assertForbidden();
        Volt::actingAs($this->admin)->test('school-erp.exams', ['school' => $this->school])->assertSee('Page missed')->call('decide', $correction->id, true)->assertHasNoErrors();

        $cards = SchoolReportCard::orderBy('version')->get();
        $this->assertSame([48, 88], $cards->map(fn ($c) => $c->body['lines'][0]['total'])->all());
        $this->assertStringContainsString('Mathematics corrected', $cards[1]->body['corrected']);
        Volt::actingAs($this->student)->test('school-erp.report-card', ['card' => $first])->assertSee('earlier version');
    }

    public function test_marks_and_report_cards_stay_with_the_right_people(): void
    {
        $card = $this->publishWith();
        $classmate = $this->enrolNew();
        $strangers = [$classmate, $this->makeVerifiedParent($this->school), $this->makeGuardianOf($this->school, $classmate), $this->makeVerifiedTeacher($this->school),
            $this->makeSchoolAdmin($this->makeSchool()), $this->makeDistrictOfficer($this->school)];

        foreach ($strangers as $user) {
            Volt::actingAs($user)->test('school-erp.report-card', ['card' => $card])->assertNotFound();
            Volt::actingAs($user)->test('school-erp.exam', ['exam' => $this->exam])->assertNotFound();
        }

        foreach ([$this->classTeacher, $this->admin, $this->student] as $user) {
            Volt::actingAs($user)->test('school-erp.paper', ['paper' => $this->paper])->assertNotFound();
        }
    }
}
