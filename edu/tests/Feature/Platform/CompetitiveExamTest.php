<?php

namespace Tests\Feature\Platform;

use App\Models\CompetitiveExam;
use App\Models\ExamAnswer;
use App\Models\ExamAttempt;
use App\Models\ExamQuestion;
use App\Models\School;
use App\Models\StudentSchoolRelationship;
use App\Models\User;
use App\Services\DataSubjectRequestService;
use App\Services\ExamAccessService;
use App\Services\ExamAttemptService;
use App\Services\ExamMarkingService;
use App\Services\ExamPaperService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Platform\Concerns\SetsUpPlatformData;
use Tests\TestCase;

/**
 * Competitive exams, Std 4 to 12: marking by option, the one timed sitting,
 * and who may set, sit and see a paper.
 */
class CompetitiveExamTest extends TestCase
{
    use RefreshDatabase, SetsUpPlatformData;

    /** @param list<array{bool, float|int}> $options */
    private function question(string $type, array $options, string $text = 'Pick'): array
    {
        return [
            'subject' => 'Mathematics',
            'answer_type' => $type,
            'question_text' => $text,
            'explanation' => 'Worked through.',
            'options' => array_map(fn (array $o, int $i): array => [
                'text' => "Option {$i}", 'is_correct' => $o[0], 'marks' => $o[1],
            ], $options, array_keys($options)),
        ];
    }

    /** A small published paper; publishing through the service needs 200 questions. */
    private function paper(?School $school = null, int $standard = 8, ?array $questions = null, string $status = 'published'): CompetitiveExam
    {
        $exam = CompetitiveExam::create([
            'school_id' => $school?->id, 'title' => 'Test paper', 'standard' => $standard, 'duration_minutes' => 60, 'status' => $status,
        ]);

        app(ExamPaperService::class)->insertQuestions($exam, $questions ?? [
            $this->question('one_correct', [[true, 4], [false, 0], [false, 0], [false, 0]], 'First question'),
            $this->question('multiple_correct', [[true, 1], [true, 1], [true, 1], [true, 1]], 'Second question'),
        ]);

        return $exam;
    }

    private function studentIn(School $school, string $class = 'Class 8'): User
    {
        $student = $this->makeVerifiedStudent($school);
        StudentSchoolRelationship::where('user_id', $student->id)->update(['class_grade' => $class]);

        return $student;
    }

    /** Option ids of question $number at the given places (0 to 3). */
    private function ids(CompetitiveExam $exam, int $number, array $places): array
    {
        $ids = $exam->questions()->with('options')->get()[$number - 1]->options->pluck('id');

        return array_map(fn (int $p): int => $ids[$p], $places);
    }

    private function submitted(User $student, CompetitiveExam $exam, array $answers = []): ExamAttempt
    {
        $service = app(ExamAttemptService::class);
        $attempt = $service->start($student, $exam);

        foreach ($answers as $number => $places) {
            $service->saveAnswer($attempt, $exam->questions()->get()[$number - 1]->id, $this->ids($exam, $number, $places), false);
        }

        return $service->submit($attempt);
    }

    // ---- Marking ---------------------------------------------------------

    public static function markingCases(): array
    {
        $fourCorrect = [[true, 1], [true, 1], [true, 1], [true, 1]];
        $twoAndTwo = [[true, 1], [true, 1], [false, 0], [false, 0]];
        $minus = [[true, 2], [true, 3], [false, -1], [false, -10]];

        return [
            '25% correct is 1 mark' => [$fourCorrect, [0], 1.0, 'partly_correct', 25],
            '50% correct is 2 marks' => [$fourCorrect, [0, 1], 2.0, 'partly_correct', 50],
            '75% correct is 3 marks' => [$fourCorrect, [0, 1, 2], 3.0, 'partly_correct', 75],
            '100% correct is 4 marks' => [$fourCorrect, [0, 1, 2, 3], 4.0, 'correct', 100],
            'two correct and two wrong options pay 2 at most' => [$twoAndTwo, [0, 1], 2.0, 'correct', 100],
            'one of two correct' => [$twoAndTwo, [1], 1.0, 'partly_correct', 50],
            'ticking everything earns the marks but is not a correct answer' => [$twoAndTwo, [0, 1, 2, 3], 2.0, 'partly_correct', 100],
            'only wrong ticks are 0' => [$twoAndTwo, [2, 3], 0.0, 'incorrect', 0],
            'nothing ticked is 0' => [$twoAndTwo, [], 0.0, 'unanswered', 0],
            'the setter decides what each tick is worth' => [$minus, [1], 3.0, 'partly_correct', 60],
            'minus marks come off the question' => [$minus, [0, 1, 2], 4.0, 'partly_correct', 80],
            'a question never goes below 0' => [$minus, [0, 3], 0.0, 'incorrect', 0],
        ];
    }

    #[DataProvider('markingCases')]
    public function test_ticks_are_marked_option_by_option(array $options, array $ticks, float $marks, string $result, int $percent): void
    {
        $exam = $this->paper(questions: [$this->question('multiple_correct', $options)]);
        $question = $exam->questions()->with('options')->first();

        $marked = app(ExamMarkingService::class)->mark($question, $this->ids($exam, 1, $ticks));

        $this->assertSame($marks, $marked['marks']);
        $this->assertSame($result, $marked['result']);
        $this->assertSame($percent, $marked['percent']);
    }

    public function test_a_submitted_paper_totals_marks_and_counts(): void
    {
        $school = $this->makeSchool();
        $attempt = $this->submitted($this->studentIn($school), $this->paper(), [1 => [0], 2 => [0, 1, 2]]);

        $this->assertSame('7.00', $attempt->marks_awarded);
        $this->assertSame('8.00', $attempt->marks_available);
        $this->assertSame([1, 1, 0, 0], [$attempt->correct_count, $attempt->partly_correct_count, $attempt->incorrect_count, $attempt->unanswered_count]);
        $this->assertSame(87.5, $attempt->percentage());
    }

    public function test_marking_a_full_paper_does_not_write_answers_one_by_one(): void
    {
        $options = [[true, 1], [true, 1], [false, 0], [false, 0]];
        $exam = $this->paper(questions: array_fill(0, 30, $this->question('multiple_correct', $options)));
        $service = app(ExamAttemptService::class);
        $attempt = $service->start($this->studentIn($this->makeSchool()), $exam);

        foreach ($exam->questions()->with('options')->get() as $i => $question) {
            $ticks = [[0, 1], [0], [2]][$i % 3];
            $service->saveAnswer($attempt, $question->id, array_map(fn (int $p): int => $question->options[$p]->id, $ticks), false);
        }

        DB::enableQueryLog();
        $marked = $service->submit($attempt);
        $this->assertLessThan(15, count(DB::getQueryLog()));

        $this->assertSame('30.00', $marked->marks_awarded);
        $this->assertSame(
            ['correct' => [10, 20.0], 'incorrect' => [10, 0.0], 'partly_correct' => [10, 10.0]],
            ExamAnswer::orderBy('result')->get()->groupBy('result')->map(fn ($g): array => [$g->count(), (float) $g->sum('marks_awarded')])->all(),
        );
    }

    // ---- The sitting -----------------------------------------------------

    public function test_a_student_sits_a_paper_on_the_page(): void
    {
        $school = $this->makeSchool();
        $student = $this->studentIn($school);
        $exam = $this->paper();

        $page = Volt::actingAs($student)->test('competitive-exams.take', ['exam' => $exam])
            ->assertSee('Start the exam')
            ->call('begin')
            ->assertSee('First question')
            ->set('chosen', (string) $this->ids($exam, 1, [0])[0])
            ->call('show', 2)
            ->assertSee('Second question')
            ->set('ticked', array_map('strval', $this->ids($exam, 2, [0, 1])))
            ->set('review', true)
            ->call('show', 1)
            ->assertSet('chosen', (string) $this->ids($exam, 1, [0])[0])
            ->call('submit');

        $attempt = ExamAttempt::sole();
        $page->assertRedirect(route('competitive-exams.result', $attempt));
        $this->assertSame('6.00', $attempt->marks_awarded);

        Volt::actingAs($student)->test('competitive-exams.result', ['attempt' => $attempt])
            ->assertSee('6 of 8 marks')->assertSee('Partly correct, 50%');
    }

    public function test_the_exam_page_does_not_give_away_the_answers(): void
    {
        $exam = $this->paper(questions: [
            $this->question('multiple_correct', [[true, 1.25], [true, 1.25], [false, -0.75], [false, 0]]),
        ]);

        $page = Volt::actingAs($this->studentIn($this->makeSchool()))->test('competitive-exams.take', ['exam' => $exam])->call('begin');
        $sent = $page->html().json_encode($page->snapshot);

        foreach (['is_correct', '1.25', '0.75', '2.5', 'Worked through'] as $clue) {
            $this->assertStringNotContainsString($clue, $sent);
        }
    }

    public function test_the_clock_and_submit_stay_visible_below_the_shell_bar(): void
    {
        // The hub's bar is itself sticky at the top, 64px high and above
        // everything, so a strip stuck at 0 slides underneath it. In px, as
        // the bar is: Kesari's root font size is not 16px.
        $page = Volt::actingAs($this->studentIn($this->makeSchool()))
            ->test('competitive-exams.take', ['exam' => $this->paper()])->call('begin');

        $this->assertMatchesRegularExpression('/<div class="sticky top-\[64px\] [^"]*">.*?role="timer".*?Submit paper/s', $page->html());

        $css = json_decode(file_get_contents(public_path('build/manifest.json')), true)['resources/css/app.css']['file'];
        $this->assertStringContainsString('.top-\[64px\]{top:64px}', file_get_contents(public_path('build/'.$css)));
    }

    public function test_subjects_with_similar_or_non_latin_names_keep_separate_palettes(): void
    {
        $options = [[true, 4], [false, 0], [false, 0], [false, 0]];
        $exam = $this->paper(questions: array_map(
            fn (string $subject): array => ['subject' => $subject] + $this->question('one_correct', $options),
            ['Maths', 'Maths!', '数学', '科学'],
        ));

        $html = Volt::actingAs($this->studentIn($this->makeSchool()))->test('competitive-exams.take', ['exam' => $exam])->call('begin')->html();

        preg_match_all('/wire:key="palette-([^"]*)"/', $html, $keys);
        $this->assertCount(4, $keys[1]);
        $this->assertCount(4, array_unique($keys[1]), 'Livewire mixes up elements that share a key.');
    }

    public function test_a_paper_can_be_sat_once(): void
    {
        $student = $this->studentIn($this->makeSchool());
        $exam = $this->paper();
        $first = $this->submitted($student, $exam, [1 => [0]]);
        $service = app(ExamAttemptService::class);

        $this->assertTrue($first->is($service->start($student, $exam)));
        $this->assertSame('4.00', $service->submit($first)->marks_awarded);

        Volt::actingAs($student)->test('competitive-exams.take', ['exam' => $exam])
            ->assertRedirect(route('competitive-exams.result', $first));

        $this->expectException(ValidationException::class);
        $service->saveAnswer($first, $exam->questions()->first()->id, [], false);
    }

    public function test_answers_stop_at_the_servers_clock_and_the_paper_is_marked(): void
    {
        $student = $this->studentIn($this->makeSchool());
        $exam = $this->paper();
        $service = app(ExamAttemptService::class);
        $attempt = $service->start($student, $exam);
        $question = $exam->questions()->first();
        $service->saveAnswer($attempt, $question->id, $this->ids($exam, 1, [0]), false);

        $this->travel(61)->minutes();

        try {
            $service->saveAnswer($attempt, $question->id, $this->ids($exam, 1, [1]), false);
            $this->fail('An answer was accepted after time.');
        } catch (ValidationException) {
            // Expected.
        }

        $this->assertSame(1, $service->submitExpired());
        $attempt->refresh();
        $this->assertSame('4.00', $attempt->marks_awarded);
        $this->assertTrue($attempt->submitted_at->equalTo($attempt->ends_at));
    }

    public function test_an_answer_must_belong_to_its_question(): void
    {
        $exam = $this->paper();
        $other = $this->paper();
        $service = app(ExamAttemptService::class);
        $attempt = $service->start($this->studentIn($this->makeSchool()), $exam);
        $first = $exam->questions()->first()->id;

        foreach ([$this->ids($other, 1, [0]), $this->ids($exam, 2, [0]), $this->ids($exam, 1, [0, 1])] as $ids) {
            try {
                $service->saveAnswer($attempt, $first, $ids, false);
                $this->fail('A foreign option, or two answers to a one-answer question, was accepted.');
            } catch (ValidationException) {
                $this->assertSame(0, ExamAnswer::count());
            }
        }
    }

    // ---- Who may sit -----------------------------------------------------

    public function test_students_see_published_papers_for_their_own_class_and_school(): void
    {
        $school = $this->makeSchool();
        $mine = [$this->paper()->id, $this->paper($school)->id];
        $this->paper(standard: 9);
        $this->paper(status: 'draft');
        $this->paper($this->makeSchool());

        $access = app(ExamAccessService::class);
        $this->assertEqualsCanonicalizing($mine, $access->papersFor($this->studentIn($school))->pluck('id')->all());

        $unverified = $this->studentIn($school);
        StudentSchoolRelationship::where('user_id', $unverified->id)->update(['status' => 'pending']);
        $this->assertSame([], $access->papersFor($unverified)->pluck('id')->all());
    }

    public function test_a_paper_for_another_class_cannot_be_opened(): void
    {
        Volt::actingAs($this->studentIn($this->makeSchool(), 'Class 7'))
            ->test('competitive-exams.take', ['exam' => $this->paper()])->assertForbidden();
    }

    public static function classNames(): array
    {
        return [['8', 8], ['Class 8', 8], ['8th B', 8], ['Std VIII', 8], ['XII Science', 12], ['Class 10-A', 10], ['Nursery', null], ['', null], [null, null]];
    }

    #[DataProvider('classNames')]
    public function test_class_names_are_read_as_standards(?string $class, ?int $standard): void
    {
        $this->assertSame($standard, ExamAccessService::standardFrom($class));
    }

    public function test_results_stay_listed_after_moving_up_a_class(): void
    {
        $student = $this->studentIn($this->makeSchool());
        $attempt = $this->submitted($student, $this->paper());
        StudentSchoolRelationship::where('user_id', $student->id)->update(['class_grade' => 'Class 9']);

        Volt::actingAs($student)->test('competitive-exams.index')
            ->assertSee('Earlier papers')->assertSee(route('competitive-exams.result', $attempt));
    }

    // ---- Who may see marks -----------------------------------------------

    public function test_marks_are_seen_by_the_child_their_guardian_and_their_schools_setters(): void
    {
        $school = $this->makeSchool();
        $student = $this->studentIn($school);
        $attempt = $this->submitted($student, $this->paper());

        foreach ([$student, $this->makeGuardianOf($school, $student), $this->makeVerifiedTeacher($school), $this->makeSchoolAdmin($school)] as $viewer) {
            Volt::actingAs($viewer)->test('competitive-exams.result', ['attempt' => $attempt])->assertOk();
        }
    }

    public function test_marks_are_hidden_from_everyone_else(): void
    {
        $school = $this->makeSchool();
        $elsewhere = $this->makeSchool();
        $student = $this->studentIn($school);
        $exam = $this->paper();
        $attempt = $this->submitted($student, $exam);

        $viewers = [
            $this->studentIn($school), $this->makeVerifiedParent($school), $this->makeVerifiedTeacher($elsewhere),
            $this->makeSchoolAdmin($elsewhere), $this->makeDistrictOfficer($school), $this->makeStateOfficer($school),
        ];
        foreach (['national_admin', 'system_admin', 'researcher'] as $role) {
            $viewers[] = User::factory()->create()->assignRole($role);
        }

        foreach ($viewers as $viewer) {
            Volt::actingAs($viewer)->test('competitive-exams.result', ['attempt' => $attempt])->assertForbidden();
        }

        foreach (array_slice($viewers, 4) as $viewer) {
            Volt::actingAs($viewer)->test('competitive-exams.results', ['exam' => $exam])->assertForbidden();
        }
    }

    public function test_a_results_list_shows_only_the_setters_own_students(): void
    {
        [$school, $elsewhere] = [$this->makeSchool(), $this->makeSchool()];
        [$own, $other] = [$this->studentIn($school), $this->studentIn($elsewhere)];
        $exam = $this->paper();
        $this->submitted($own, $exam);
        $this->submitted($other, $exam);

        Volt::actingAs($this->makeVerifiedTeacher($school))->test('competitive-exams.results', ['exam' => $exam])
            ->assertSee($own->name)->assertDontSee($other->name);
    }

    public function test_setters_find_results_of_platform_papers_their_students_took(): void
    {
        $school = $this->makeSchool();
        $exam = $this->paper();
        $this->submitted($this->studentIn($school), $exam);
        $link = route('competitive-exams.results', $exam);

        Volt::actingAs($this->makeVerifiedTeacher($school))->test('competitive-exams.index')->assertSee($link);
        Volt::actingAs($this->makeVerifiedTeacher($this->makeSchool()))->test('competitive-exams.index')->assertDontSee($link);
    }

    // ---- Writing papers --------------------------------------------------

    public function test_only_a_papers_own_setters_can_edit_it(): void
    {
        $school = $this->makeSchool();
        $exam = $this->paper($school, status: 'draft');
        $platform = $this->paper(status: 'draft');
        $teacher = $this->makeVerifiedTeacher($school);
        $admin = User::factory()->create()->assignRole('system_admin');

        Volt::actingAs($teacher)->test('competitive-exams.edit', ['exam' => $exam])->assertOk();
        Volt::actingAs($admin)->test('competitive-exams.edit', ['exam' => $platform])->assertOk();
        Volt::actingAs($teacher)->test('competitive-exams.edit', ['exam' => $platform])->assertForbidden();

        foreach ([$this->studentIn($school), $this->makeVerifiedTeacher($this->makeSchool()), $this->makeDistrictOfficer($school)] as $user) {
            Volt::actingAs($user)->test('competitive-exams.edit', ['exam' => $exam])->assertForbidden();
        }
    }

    public function test_a_setter_writes_a_question_with_its_own_marks(): void
    {
        $school = $this->makeSchool();
        $exam = $this->paper($school, status: 'draft');

        Volt::actingAs($this->makeVerifiedTeacher($school))->test('competitive-exams.edit', ['exam' => $exam])
            ->set('answerType', 'multiple_correct')
            ->set('questionText', 'Which are even?')
            ->set('options', [
                ['text' => '2', 'is_correct' => true, 'marks' => '2.5'], ['text' => '3', 'is_correct' => false, 'marks' => '-1'],
                ['text' => '4', 'is_correct' => true, 'marks' => '1'], ['text' => '5', 'is_correct' => false, 'marks' => '0'],
            ])
            ->call('saveQuestion')->assertHasNoErrors()->assertSee('Question added.');

        $question = ExamQuestion::with('options')->where('question_text', 'Which are even?')->sole();
        $this->assertSame(3, $question->position);
        $this->assertSame(3.5, $question->fullMarks());
    }

    public function test_marks_finer_than_two_decimals_are_refused_rather_than_rounded(): void
    {
        $school = $this->makeSchool();
        $exam = $this->paper($school, questions: [], status: 'draft');
        $options = fn (string $right, string $wrong): array => [
            ['text' => 'a', 'is_correct' => true, 'marks' => $right], ['text' => 'b', 'is_correct' => false, 'marks' => $wrong],
            ['text' => 'c', 'is_correct' => false, 'marks' => '0'], ['text' => 'd', 'is_correct' => false, 'marks' => '0'],
        ];

        $page = Volt::actingAs($this->makeVerifiedTeacher($school))->test('competitive-exams.edit', ['exam' => $exam])
            // The browser must accept what the server does: a third of a mark off is common.
            ->assertSeeHtml('step="0.01"')
            ->set('questionText', 'Pick')->set('options', $options('0.004', '0'))
            ->call('saveQuestion')->assertHasErrors('options.0.marks');
        $this->assertSame(0, $exam->questions()->count());

        $page->set('options', $options('1', '-0.33'))->call('saveQuestion')->assertHasNoErrors();
        $this->assertSame('-0.33', $exam->questions()->first()->options[1]->marks);
    }

    public function test_the_setter_is_warned_only_when_ticking_everything_pays_in_full(): void
    {
        $school = $this->makeSchool();
        $teacher = $this->makeVerifiedTeacher($school);
        $warned = fn (array $options): bool => str_contains(
            Volt::actingAs($teacher)->test('competitive-exams.edit', [
                'exam' => $this->paper($school, status: 'draft', questions: [$this->question('multiple_correct', $options)]),
            ])->html(),
            'gets full marks there',
        );

        $this->assertTrue($warned([[true, 1], [true, 1], [false, 0], [false, 0]]));
        $this->assertFalse($warned([[true, 1], [true, 1], [false, -1], [false, 0]]));
        $this->assertFalse($warned([[true, 1], [true, 1], [true, 1], [true, 1]]));
    }

    public static function badOptions(): array
    {
        return [
            'one-answer question with two answers' => ['one_correct', [[true, 1], [true, 1], [false, 0], [false, 0]]],
            'several-answer question with one' => ['multiple_correct', [[true, 1], [false, 0], [false, 0], [false, 0]]],
            'correct option worth nothing' => ['one_correct', [[true, 0], [false, 0], [false, 0], [false, 0]]],
            'wrong option that pays' => ['one_correct', [[true, 1], [false, 1], [false, 0], [false, 0]]],
            'three options' => ['one_correct', [[true, 1], [false, 0], [false, 0]]],
        ];
    }

    #[DataProvider('badOptions')]
    public function test_options_that_cannot_be_marked_are_refused(string $type, array $options): void
    {
        $question = $this->question($type, $options);
        $options = $question['options'];
        unset($question['options']);

        $this->expectException(ValidationException::class);
        app(ExamPaperService::class)->saveQuestion($this->paper(status: 'draft'), null, $question, $options);
    }

    public function test_a_paper_is_published_only_with_exactly_200_questions(): void
    {
        $papers = app(ExamPaperService::class);
        $question = $this->question('one_correct', [[true, 4], [false, 0], [false, 0], [false, 0]]);
        $exam = $this->paper(status: 'draft', questions: array_fill(0, 199, $question));

        try {
            $papers->publish($exam);
            $this->fail('199 questions were published.');
        } catch (ValidationException) {
            $this->assertFalse($exam->refresh()->isPublished());
        }

        $options = $question['options'];
        unset($question['options']);
        $papers->saveQuestion($exam, null, $question, $options);
        $papers->publish($exam);
        $this->assertTrue($exam->refresh()->isPublished());

        $papers->returnToDraft($exam);
        $this->expectException(ValidationException::class);
        $papers->saveQuestion($exam, null, $question, $options);
    }

    public function test_a_paper_cannot_change_under_a_student(): void
    {
        $papers = app(ExamPaperService::class);
        $exam = $this->paper();
        app(ExamAttemptService::class)->start($this->studentIn($this->makeSchool()), $exam);

        foreach ([
            fn () => $papers->returnToDraft($exam),
            fn () => $papers->deleteDraft($exam),
            fn () => $papers->deleteQuestion($exam, $exam->questions()->first()->id),
        ] as $change) {
            try {
                $change();
                $this->fail('A paper in use was changed.');
            } catch (ValidationException) {
                $this->assertSame(2, $exam->questions()->count());
            }
        }
    }

    public function test_a_setter_copies_a_platform_paper_but_not_another_schools(): void
    {
        $school = $this->makeSchool();
        $teacher = $this->makeVerifiedTeacher($school);
        $platform = $this->paper();
        $foreign = $this->paper($this->makeSchool());

        Volt::actingAs($teacher)->test('competitive-exams.index')->set('copyId', (string) $platform->id)->call('copy')->assertRedirect();

        $copy = CompetitiveExam::where('school_id', $school->id)->sole();
        $this->assertFalse($copy->isPublished());
        $this->assertSame([4.0, 4.0], $copy->questions()->with('options')->get()->map->fullMarks()->all());

        Volt::actingAs($teacher)->test('competitive-exams.index')->set('copyId', (string) $foreign->id)->call('copy')->assertForbidden();
        Volt::actingAs($teacher)->test('competitive-exams.index')->set('schoolId', '')->set('title', 'Mine')->call('create')->assertForbidden();
    }

    // ---- Data rights -----------------------------------------------------

    public function test_erasure_removes_a_childs_answers_and_marks_only(): void
    {
        $school = $this->makeSchool();
        $exam = $this->paper();
        [$student, $classmate] = [$this->studentIn($school), $this->studentIn($school)];
        $this->submitted($student, $exam, [1 => [0]]);
        $kept = $this->submitted($classmate, $exam, [1 => [0]]);

        $service = app(DataSubjectRequestService::class);
        $request = $service->submit($student, $student->id, 'erasure', ['competitive_exams']);
        $service->fulfilErasure(User::factory()->create()->assignRole('data_protection_officer'), $request);

        $this->assertSame(['result' => 'erased', 'records' => 1], $request->fresh()->outcome_by_category['competitive_exams']);

        $this->assertSame([$kept->id], ExamAttempt::pluck('id')->all());
        $this->assertSame([$kept->id], ExamAnswer::pluck('exam_attempt_id')->unique()->values()->all());
        $this->assertSame(2, $exam->questions()->count());
    }

    public function test_the_dashboards_link_to_the_exams_in_the_page_language(): void
    {
        $school = $this->makeSchool();
        $link = 'href="'.route('competitive-exams.index').'"';

        foreach ([
            'student' => $this->makeVerifiedStudent($school),
            'parent' => $this->makeVerifiedParent($school),
            'teacher' => $this->makeVerifiedTeacher($school),
        ] as $role => $user) {
            $this->actingAs($user)->withUnencryptedCookie('k_lang', 'mr')->get(route("dashboard.{$role}"))
                ->assertOk()->assertSee($link, false)->assertSee('स्पर्धा परीक्षा');
        }
    }
}
