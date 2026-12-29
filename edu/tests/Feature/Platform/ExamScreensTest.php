<?php

namespace Tests\Feature\Platform;

use App\Mail\ExamReportCardMail;
use App\Models\CompetitiveExam;
use App\Models\ExamAttempt;
use App\Models\ExamReportEmail;
use App\Models\School;
use App\Models\StudentSchoolRelationship;
use App\Models\User;
use App\Services\ExamAccessService;
use App\Services\ExamAnalysisService;
use App\Services\ExamAttemptService;
use App\Services\ExamPaperService;
use App\Services\ExamReportCardService;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Volt\Volt;
use Tests\Feature\Platform\Concerns\BuildsExamPapers;
use Tests\Feature\Platform\Concerns\SetsUpPlatformData;
use Tests\TestCase;

/**
 * The five exam screens: setter, student, parent, teacher and school
 * management, and the report card emailed to guardians.
 */
class ExamScreensTest extends TestCase
{
    use BuildsExamPapers, RefreshDatabase, SetsUpPlatformData;

    /** Two topics of maths and one question with no topic; 4 + 4 + 4 marks. */
    private function topicPaper(?School $school = null): CompetitiveExam
    {
        $one = [[true, 4], [false, 0], [false, 0], [false, 0]];

        return $this->paper($school, questions: [
            $this->question('one_correct', $one, 'About fractions', ['topic' => 'Fractions', 'description' => 'Read it twice.']),
            $this->question('multiple_correct', [[true, 1], [true, 1], [true, 1], [true, 1]], 'About angles', ['topic' => 'Angles']),
            $this->question('one_correct', $one, 'About a poem', ['subject' => 'English']),
        ]);
    }

    private function named(string $name, School $school, string $class = 'Class 8'): User
    {
        $student = $this->studentIn($school, $class);
        $student->update(['name' => $name]);

        return $student;
    }

    // ---- 1. Setter -------------------------------------------------------

    public function test_a_setter_gives_a_question_its_topic_description_and_marks(): void
    {
        $school = $this->makeSchool();
        $exam = $this->paper($school, status: 'draft');
        $question = $exam->questions()->first();

        Volt::actingAs($this->paperSetter())->test('competitive-exams.edit', ['exam' => $exam])
            ->call('editQuestion', $question->id)
            ->set('topic', '  Fractions ')->set('description', 'Two marks for a full answer.')
            ->call('saveQuestion')->assertHasNoErrors()
            ->assertSee('Two marks for a full answer.');

        $this->assertSame('Fractions', $question->refresh()->topic);
        $this->assertSame('Two marks for a full answer.', $question->description);
    }

    public function test_a_copy_keeps_topics_and_descriptions(): void
    {
        $school = $this->makeSchool();
        $copy = app(ExamPaperService::class)->copy($this->topicPaper(), $school->id, $this->makeVerifiedTeacher($school));

        $this->assertSame(['Fractions', 'Angles', null], $copy->questions()->pluck('topic')->all());
        $this->assertSame('Read it twice.', $copy->questions()->first()->description);
    }

    public function test_question_figures_count_blanks_and_every_tick(): void
    {
        $school = $this->makeSchool();
        $exam = $this->topicPaper($school);
        $this->submitted($this->studentIn($school), $exam, [1 => [0], 2 => [0, 1]]);
        $this->submitted($this->studentIn($school), $exam, [1 => [2]]);
        $teacher = $this->makeVerifiedTeacher($school);

        $analysis = app(ExamAnalysisService::class);
        $attempts = app(ExamAccessService::class)->attemptsVisibleToStaff($teacher)->where('competitive_exam_id', $exam->id);
        $ids = $exam->questions()->pluck('id')->all();
        $figures = $analysis->questions($exam, $attempts);

        $this->assertSame(['given' => 2, 'correct' => 1, 'partly_correct' => 0, 'incorrect' => 1, 'unanswered' => 0, 'percent' => 50], $figures[$ids[0]]);
        $this->assertSame(['given' => 2, 'correct' => 0, 'partly_correct' => 1, 'incorrect' => 0, 'unanswered' => 1, 'percent' => 25], $figures[$ids[1]]);
        $this->assertSame(['given' => 2, 'correct' => 0, 'partly_correct' => 0, 'incorrect' => 0, 'unanswered' => 2, 'percent' => 0], $figures[$ids[2]]);

        $ticks = $analysis->ticks($ids, $attempts);
        [$right, $wrong] = $this->ids($exam, 1, [0, 2]);
        $this->assertSame([1, 1], [$ticks[$right], $ticks[$wrong]]);

        Volt::actingAs($teacher)->test('competitive-exams.results', ['exam' => $exam])
            ->call('show', 'questions')->assertSee('1 of 2 ticked')
            ->set('order', 'hardest')->assertSeeInOrder(['About a poem', 'About angles', 'About fractions']);
    }

    // ---- 2. Student ------------------------------------------------------

    public function test_a_student_reads_the_description_but_not_the_topic(): void
    {
        Volt::actingAs($this->studentIn($this->makeSchool()))->test('competitive-exams.take', ['exam' => $this->topicPaper()])
            ->call('begin')->assertSee('Read it twice.')->assertDontSee('Fractions');
    }

    public function test_a_question_sent_to_a_browser_carries_no_answer(): void
    {
        $exam = $this->topicPaper();
        $sent = $exam->questions()->with('options')->get()->toJson();

        $this->assertStringContainsString('About fractions', $sent);
        foreach (['Worked through.', 'explanation', 'Fractions', 'is_correct', '"marks"'] as $secret) {
            $this->assertStringNotContainsString($secret, $sent);
        }

        Volt::actingAs($this->studentIn($this->makeSchool()))->test('competitive-exams.take', ['exam' => $exam])
            ->call('begin')->call('with')->assertForbidden();
    }

    public function test_the_class_is_kept_from_the_day_of_the_exam(): void
    {
        $school = $this->makeSchool();
        $student = $this->studentIn($school, 'VIII B');
        $attempt = $this->submitted($student, $this->topicPaper());
        StudentSchoolRelationship::where('user_id', $student->id)->update(['class_grade' => 'IX A']);

        $this->assertSame('VIII B', $attempt->refresh()->class_grade);
    }

    // ---- 3. Parent -------------------------------------------------------

    public function test_submitting_emails_the_report_card_to_verified_guardians_once(): void
    {
        Mail::fake();
        $school = $this->makeSchool();
        $student = $this->studentIn($school);
        $guardian = $this->makeGuardianOf($school, $student);
        $this->makeVerifiedParent($school);
        $exam = $this->topicPaper();

        Volt::actingAs($student)->test('competitive-exams.take', ['exam' => $exam])->call('begin')->call('submit')->assertRedirect();
        $attempt = ExamAttempt::sole();
        app(ExamReportCardService::class)->sendFor($attempt);
        $this->artisan('exams:finish')->assertSuccessful();

        Mail::assertSentCount(1);
        Mail::assertSent(ExamReportCardMail::class, fn ($mail): bool => $mail->hasTo($guardian->email));
        $this->assertNotNull(ExamReportEmail::sole()->sent_at);
    }

    public function test_an_unconfirmed_address_gets_no_marks(): void
    {
        Mail::fake();
        $school = $this->makeSchool();
        $student = $this->studentIn($school);
        $guardian = $this->makeGuardianOf($school, $student);
        $guardian->forceFill(['email_verified_at' => null])->save();
        $attempt = $this->submitted($student, $this->topicPaper());

        app(ExamReportCardService::class)->sendFor($attempt);
        $this->artisan('exams:finish')->assertSuccessful();
        Volt::actingAs($guardian)->test('competitive-exams.result', ['attempt' => $attempt])
            ->assertSee('Confirm your email')->call('emailReport')->assertSee('could not be sent');

        Mail::assertNothingSent();
    }

    public function test_the_sweep_marks_an_abandoned_paper_and_emails_it(): void
    {
        Mail::fake();
        $school = $this->makeSchool();
        $student = $this->studentIn($school);
        $this->makeGuardianOf($school, $student);
        $attempt = app(ExamAttemptService::class)->start($student, $this->topicPaper());

        $this->artisan('exams:finish')->assertSuccessful();
        Mail::assertNothingSent();

        $this->travel(2)->hours();
        $this->artisan('exams:finish')->assertSuccessful();

        $this->assertTrue($attempt->refresh()->isSubmitted());
        Mail::assertSent(ExamReportCardMail::class, 1);
    }

    public function test_the_sweep_is_scheduled_without_starting_a_process(): void
    {
        $sweep = collect(app(Schedule::class)->events())->firstWhere('description', 'exams:finish');

        // The live host's PHP has no proc_open, which a scheduled command needs.
        $this->assertInstanceOf(CallbackEvent::class, $sweep);
        $this->assertSame('*/5 * * * *', $sweep->expression);
    }

    public function test_a_failed_email_is_tried_again_later_and_not_for_ever(): void
    {
        $school = $this->makeSchool();
        $student = $this->studentIn($school);
        $this->makeGuardianOf($school, $student);
        $attempt = $this->submitted($student, $this->topicPaper());
        $service = app(ExamReportCardService::class);
        Mail::shouldReceive('to->send')->times(ExamReportCardService::MAX_TRIES)->andThrow(new \RuntimeException('down'));

        $this->assertSame(0, $service->sendFor($attempt));
        $this->assertSame(0, $service->sendDue(), 'not again within minutes');

        for ($i = 0; $i < 8; $i++) {
            $this->travel(5)->minutes();
            $service->sendDue();
        }

        $this->assertNull(ExamReportEmail::sole()->sent_at);
        $this->assertSame(ExamReportCardService::MAX_TRIES, ExamReportEmail::sole()->tries);
    }

    public function test_the_report_card_reads_well_in_both_formats(): void
    {
        $student = $this->named("Asha D'Souza", $this->makeSchool());
        $mail = new ExamReportCardMail($this->submitted($student, $this->topicPaper(), [1 => [0], 2 => [0, 1]]));

        $mail->assertHasSubject('Exam report card: Test paper');
        $mail->assertSeeInHtml('6 of 12 marks');
        $mail->assertSeeInHtml('Fractions');
        $mail->assertSeeInText("Asha D'Souza");
        $mail->assertSeeInText('Angles: 2 of 4 (50%)');
    }

    public function test_only_a_guardian_can_have_it_emailed_and_not_without_end(): void
    {
        Mail::fake();
        $school = $this->makeSchool();
        $student = $this->studentIn($school);
        $guardian = $this->makeGuardianOf($school, $student);
        $attempt = $this->submitted($student, $this->topicPaper());

        Volt::actingAs($this->makeVerifiedTeacher($school))->test('competitive-exams.result', ['attempt' => $attempt])
            ->call('emailReport')->assertForbidden();

        $page = Volt::actingAs($guardian)->test('competitive-exams.result', ['attempt' => $attempt]);
        for ($i = 0; $i < 7; $i++) {
            $page->call('emailReport');
        }

        $page->assertSee('Try again in an hour');
        Mail::assertSentCount(5);
    }

    public function test_the_sweep_leaves_a_report_the_guardian_is_being_sent(): void
    {
        $school = $this->makeSchool();
        $student = $this->studentIn($school);
        $guardian = $this->makeGuardianOf($school, $student);
        $attempt = $this->submitted($student, $this->topicPaper());
        $service = app(ExamReportCardService::class);
        // The sweep runs while the guardian's own request is still sending.
        Mail::shouldReceive('to->send')->once()->andReturnUsing(function () use ($service): void {
            $this->assertSame(0, $service->sendDue());
        });

        $this->assertTrue($service->resend($attempt, $guardian));
        $this->assertSame(0, $service->sendDue());
    }

    public function test_a_parent_sees_report_cards_of_their_own_child_only(): void
    {
        $school = $this->makeSchool();
        $child = $this->named('Own Child', $school);
        $other = $this->named('Other Child', $school);
        $exam = $this->topicPaper();
        $this->submitted($child, $exam);
        $this->submitted($other, $exam);

        $this->actingAs($this->makeGuardianOf($school, $child))->get(route('competitive-exams.index'))
            ->assertOk()->assertSee('Own Child')->assertSee('See report card')->assertDontSee('Other Child');
    }

    // ---- 4. Teacher ------------------------------------------------------

    public function test_a_teacher_sees_topics_by_class_and_by_student(): void
    {
        $school = $this->makeSchool();
        $exam = $this->topicPaper();
        $asha = $this->submitted($this->named('Asha', $school, 'VIII A'), $exam, [1 => [0], 2 => [0, 1]]);
        $this->submitted($this->named('Bilal', $school, 'VIII B'), $exam);
        $elsewhere = $this->makeSchool();
        $this->submitted($this->named('Stranger', $elsewhere, 'VIII C'), $exam, [1 => [0]]);

        $page = Volt::actingAs($this->makeVerifiedTeacher($school))->test('competitive-exams.analysis')
            ->assertSee('Asha')->assertSee('Bilal')->assertDontSee('Stranger')->assertDontSee('VIII C')
            ->assertViewHas('average', 25);

        $fractions = $page->viewData('topicRows')['Mathematics'][0];
        $this->assertSame(['Fractions', 50, ['VIII A' => 100, 'VIII B' => 0]], [$fractions['topic'], $fractions['all'], $fractions['classes']->all()]);

        $page->set('subject', 'Mathematics')->assertViewHas('columns', fn ($c): bool => $c->all() === ['Fractions', 'Angles']);
        $this->assertSame([100, 50], array_values($page->viewData('students')->first()['scores']->all()));

        $page->set('class', 'VIII A')->assertSee('Asha')->assertDontSee('Bilal')->assertViewHas('average', 50);
        $this->assertSame($asha->id, $page->viewData('students')->first()['attempt']->id);
    }

    // ---- 5. School management --------------------------------------------

    public function test_school_management_sees_every_result_of_its_own_school(): void
    {
        $school = $this->makeSchool();
        $elsewhere = $this->makeSchool();
        $platform = $this->topicPaper();
        $own = $this->topicPaper($school);
        $this->submitted($asha = $this->named('Asha', $school, 'VIII A'), $platform, [1 => [0], 2 => [0, 1, 2, 3], 3 => [0]]);
        $this->submitted($asha, $own);
        $this->submitted($this->named('Bilal', $school, 'VIII B'), $platform);
        $this->submitted($this->named('Stranger', $elsewhere, 'VIII C'), $platform, [1 => [0]]);

        $page = Volt::actingAs($this->makeSchoolAdmin($school))->test('competitive-exams.school')
            ->assertSee('Asha')->assertSee('Bilal')->assertDontSee('Stranger')
            ->assertViewHas('total', ['students' => 2, 'sat' => 3, 'percent' => 33]);
        $this->assertSame([33, 33, 33], $page->viewData('topics')->flatten(1)->pluck('percent')->all());

        $page->set('paper', (string) $platform->id)->assertViewHas('total', ['students' => 2, 'sat' => 2, 'percent' => 50])
            ->set('class', 'VIII B')->assertViewHas('total', ['students' => 1, 'sat' => 1, 'percent' => 0])
            ->set('class', '')->set('search', 'ash')->assertViewHas('results', fn ($r): bool => $r->total() === 1)
            ->set('search', '%')->assertViewHas('results', fn ($r): bool => $r->total() === 0)
            ->set('search', '')->set('school', (string) $elsewhere->id)
            ->assertViewHas('schoolId', $school->id)->assertDontSee('Stranger');
    }

    public function test_classes_written_8_and_08_can_both_be_chosen(): void
    {
        $school = $this->makeSchool();
        $exam = $this->topicPaper();
        $this->submitted($this->studentIn($school, '8'), $exam);
        $this->submitted($this->studentIn($school, '08'), $exam);

        Volt::actingAs($this->makeSchoolAdmin($school))->test('competitive-exams.school')
            ->assertViewHas('classes', fn ($c): bool => $c->count() === 2);
    }

    public function test_who_may_open_the_analysis_screens(): void
    {
        $school = $this->makeSchool();
        $student = $this->studentIn($school);
        $people = [
            'teacher' => [$this->makeVerifiedTeacher($school), 200, 403],
            'school admin' => [$this->makeSchoolAdmin($school), 200, 200],
            'student' => [$student, 403, 403],
            'guardian' => [$this->makeGuardianOf($school, $student), 403, 403],
            'district officer' => [$this->makeDistrictOfficer($school), 403, 403],
        ];

        foreach ($people as $who => [$user, $analysis, $management]) {
            $this->assertSame($analysis, $this->actingAs($user)->get(route('competitive-exams.analysis'))->status(), $who);
            $this->assertSame($management, $this->actingAs($user)->get(route('competitive-exams.school'))->status(), $who);
        }
    }

    public function test_the_exam_module_lives_under_exam(): void
    {
        $paths = fn (string $name, array $with = []): string => route('competitive-exams.'.$name, $with, false);

        $this->assertSame('/exam', $paths('index'));
        $this->assertSame('/exam/analysis', $paths('analysis'));
        $this->assertSame('/exam/school', $paths('school'));
        $this->assertSame('/exam/7/edit', $paths('edit', ['exam' => 7]));
        $this->assertSame('/exam/7/take', $paths('take', ['exam' => 7]));
        $this->assertSame('/exam/7/results', $paths('results', ['exam' => 7]));
        $this->assertSame('/exam/attempts/7', $paths('result', ['attempt' => 7]));

        $school = $this->makeSchool();
        $student = $this->studentIn($school);
        $exam = $this->topicPaper();
        $attempt = $this->submitted($student, $exam);

        $this->actingAs($student)->get('/exam')->assertOk();
        $this->actingAs($student)->get('/exams')->assertRedirect(route('competitive-exams.index'));
        $this->actingAs($student)->get('/exam/attempts/'.$attempt->id)->assertOk();
        $admin = $this->makeSchoolAdmin($school);
        $this->actingAs($admin)->get('/exam/analysis')->assertOk();
        $this->actingAs($admin)->get('/exam/school')->assertOk();
        $this->actingAs($admin)->get('/exam/'.$exam->id.'/results')->assertOk();
    }

    /** PostgreSQL refuses to compare these with a number, which was an error page. */
    public function test_an_exam_address_without_a_usable_number_is_not_found(): void
    {
        $this->actingAs($this->makeSchoolAdmin($this->makeSchool()));

        foreach (['abc', '1x', '-1', '99999999999999999999'] as $id) {
            foreach (["/exam/{$id}/edit", "/exam/{$id}/take", "/exam/{$id}/results", "/exam/attempts/{$id}"] as $path) {
                $this->assertSame(404, $this->get($path)->status(), $path);
            }
        }

        $this->get('/exam/attempts/edit')->assertNotFound();
        $this->get('/exam/999999999999999999/results')->assertNotFound();
    }
}
