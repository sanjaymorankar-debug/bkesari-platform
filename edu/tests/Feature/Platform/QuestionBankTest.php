<?php

namespace Tests\Feature\Platform;

use App\Models\ClassTopic;
use App\Models\CompetitiveExam;
use App\Models\ExamAttempt;
use App\Models\ExamAttemptQuestion;
use App\Models\ExamQuestion;
use App\Models\ExamTopic;
use App\Models\User;
use App\Notifications\ExamNews;
use App\Services\DifficultyEngine;
use App\Services\ExamAnalysisService;
use App\Services\ExamAttemptService;
use App\Services\ExamMarkingService;
use App\Services\QuestionBankService;
use App\Services\SchoolClassService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\Feature\Platform\Concerns\BuildsExamPapers;
use Tests\Feature\Platform\Concerns\BuildsSchoolClasses;
use Tests\Feature\Platform\Concerns\SetsUpPlatformData;
use Tests\TestCase;

/** The question bank, its template, its marks, and the engine that chooses each student's questions. */
class QuestionBankTest extends TestCase
{
    use BuildsExamPapers, BuildsSchoolClasses, RefreshDatabase, SetsUpPlatformData;

    private ExamTopic $chapter;

    private User $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildClass();
        $this->chapter = ExamTopic::create(['standard' => 8, 'subject' => 'mathematics', 'name' => 'Fractions']);
        $this->team = $this->paperSetter();
    }

    private function bank(): QuestionBankService
    {
        return app(QuestionBankService::class);
    }

    /** @param list<int> $right places of the right options */
    private function data(string $text, array $right = [0], array $more = []): array
    {
        return [
            'exam_topic_id' => $this->chapter->id, 'level' => 2, 'question' => $text, 'none_correct' => $right === [], 'marks' => '1', 'wrong_cancels' => true,
            'options' => array_map(fn (int $i): array => ['text' => "Choice {$i}", 'is_correct' => in_array($i, $right, true)], range(0, 3)), ...$more,
        ];
    }

    private function add(string $text, array $right = [0], array $more = [], ?User $by = null): ExamQuestion
    {
        return $this->bank()->save($by ?? $this->team, null, $this->data($text, $right, $more));
    }

    /** $each questions at every level, on two parts of the chapter. */
    private function fill(int $each = 6): void
    {
        foreach (array_keys(ExamQuestion::LEVELS) as $level) {
            foreach (range(1, $each) as $n) {
                $this->add("Level {$level} question {$n}", [0], ['level' => $level, 'point' => $n % 2 ? 'Adding' : 'Dividing']);
            }
        }
    }

    private function begin(?User $student = null): ExamAttempt
    {
        Volt::actingAs($this->mathsTeacher)->test('school-erp.topics', ['school' => $this->school])->call('complete', $this->chapter->id)->assertHasNoErrors();

        return app(ExamAttemptService::class)->start($student ?? $this->student, CompetitiveExam::where('kind', 'topic')->sole());
    }

    /** Answers the newest question and moves on. Null leaves it empty. */
    private function answer(ExamAttempt $attempt, ?bool $right): ExamAttemptQuestion
    {
        $given = $attempt->given()->reorder()->latest('position')->with('question.options')->first();

        if ($right !== null) {
            $option = $given->question->options->firstWhere('is_correct', $right);
            app(ExamAttemptService::class)->saveAnswer($attempt, $given->exam_question_id, [$option->id], false);
        }

        app(ExamAttemptService::class)->moveOn($attempt, $given->position);

        return $given;
    }

    private function levels(ExamAttempt $attempt): array
    {
        return $attempt->given()->with('question')->get()->map(fn (ExamAttemptQuestion $g): int => $g->question->difficulty)->all();
    }

    // ---- Marks -----------------------------------------------------------

    public static function marking(): array
    {
        return [
            'one mark for each right option' => [[0, 1, 2], ['marks' => 'each'], [0, 1, 2], 3.0, 3.0, 'correct'],
            'some of them' => [[0, 1, 2], ['marks' => 'each'], [0, 1], 2.0, 3.0, 'partly_correct'],
            'a wrong tick cancels a right one' => [[0, 1], ['marks' => 'each'], [0, 1, 2], 1.0, 2.0, 'partly_correct'],
            'ticking everything does not pay' => [[0, 1], ['marks' => 'each'], [0, 1, 2, 3], 0.0, 2.0, 'incorrect'],
            'unless the setter says so' => [[0, 1], ['marks' => 'each', 'wrong_cancels' => false], [0, 1, 2], 2.0, 2.0, 'partly_correct'],
            'five marks for one right option' => [[2], ['marks' => '5'], [2], 5.0, 5.0, 'correct'],
            'a wrong answer to it' => [[2], ['marks' => '5'], [1], 0.0, 5.0, 'incorrect'],
            'four marks shared by two' => [[0, 3], ['marks' => '4'], [3], 2.0, 4.0, 'partly_correct'],
            'one mark over three adds up' => [[0, 1, 2], ['marks' => '1'], [0, 1, 2], 1.0, 1.0, 'correct'],
            'no option is right' => [[], ['marks' => '4'], ['none'], 4.0, 4.0, 'correct'],
            'an option where none is right' => [[], ['marks' => '4'], [1], 0.0, 4.0, 'incorrect'],
            'none where one is right' => [[0], ['marks' => '2'], ['none'], 0.0, 2.0, 'incorrect'],
            'nothing ticked' => [[], ['marks' => '2'], [], 0.0, 2.0, 'unanswered'],
        ];
    }

    #[DataProvider('marking')]
    public function test_marks_follow_what_the_setter_chose(array $right, array $more, array $ticks, float $marks, float $full, string $result): void
    {
        $question = $this->add('Pick', $right, $more);
        $marked = app(ExamMarkingService::class)->mark($question, array_map(fn ($t): int => $t === 'none' ? ExamQuestion::NONE : $question->options[$t]->id, $ticks));

        $this->assertEqualsWithDelta($marks, $marked['marks'], 0.001);
        $this->assertEqualsWithDelta($full, $marked['full_marks'], 0.001);
        $this->assertSame($result, $marked['result']);
    }

    // ---- The template ----------------------------------------------------

    public function test_a_teacher_writes_questions_that_wait_for_the_team(): void
    {
        $page = Volt::actingAs($this->mathsTeacher)->test('competitive-exams.bank')->set('standard', '8')->set('topicId', (string) $this->chapter->id)
            ->set('question', 'Which are halves?')->set('answer', 'several')->assertSet('marks', 'each');

        foreach (['1/2', '2/4', '1/3', '3/4'] as $i => $text) {
            $page->set("options.{$i}.text", $text)->set("options.{$i}.is_correct", $i < 2);
        }

        $page->set('level', '3')->call('save')->assertHasNoErrors()->assertSee('once the paper-setting team has approved it')->assertSet('question', '');
        $question = ExamQuestion::sole();
        $this->assertSame(['waiting', 3, 'multiple_correct', '2.00', 'mathematics', 'Fractions', null],
            [$question->bank_status, $question->difficulty, $question->answer_type, $question->marks, $question->subject, $question->topic, $question->competitive_exam_id]);

        // Nobody is asked it yet; another teacher does not see it.
        $this->assertNull($this->bank()->paperFor($this->chapter));
        Volt::actingAs($this->classTeacher)->test('competitive-exams.bank')->set('standard', '8')->assertDontSee('Which are halves?');

        Volt::actingAs($this->mathsTeacher)->test('competitive-exams.bank')->set('standard', '8')->call('approve', $question->id)->assertForbidden();
        Volt::actingAs($this->team)->test('competitive-exams.bank')->set('standard', '8')->assertSee('Which are halves?')
            ->call('askReturn', $question->id)->call('sendBack')->assertHasErrors('note')
            ->set('note', 'Say halves of what.')->call('sendBack')->assertHasNoErrors();
        $this->assertStringContainsString('Say halves of what.', $this->mathsTeacher->notifications()->where('type', ExamNews::class)->latest()->first()->data['message']);

        Volt::actingAs($this->mathsTeacher)->test('competitive-exams.bank')->set('standard', '8')->assertSee('Say halves of what.')
            ->call('edit', $question->id)->assertSet('answer', 'several')->assertSet('marks', 'each')->set('question', 'Which equal one half?')->call('save')->assertHasNoErrors();
        $this->assertSame('waiting', $question->refresh()->bank_status);
        Volt::actingAs($this->team)->test('competitive-exams.bank')->set('standard', '8')->call('approve', $question->id);
        $this->assertSame('approved', $question->refresh()->bank_status);

        $this->expectException(ValidationException::class);
        $this->bank()->save($this->mathsTeacher, $question->id, $this->data('Changed after approval'));
    }

    public function test_who_may_open_the_bank(): void
    {
        Role::findOrCreate('teacher');
        $unverified = User::factory()->create()->assignRole('teacher');

        foreach ([$this->student, $this->admin, $unverified] as $user) {
            $this->actingAs($user)->get(route('competitive-exams.bank'))->assertForbidden();
        }

        foreach ([$this->mathsTeacher, $this->team] as $user) {
            $this->actingAs($user)->get(route('competitive-exams.bank'))->assertOk();
        }
    }

    public static function mistakes(): array
    {
        return [
            'nothing ticked' => [['none_correct' => false], 'options'],
            'none and one' => [['none_correct' => true, 'options' => [['text' => 'a', 'is_correct' => true], ['text' => 'b', 'is_correct' => false]]], 'options'],
            'one option' => [['options' => [['text' => 'a', 'is_correct' => true]]], 'options'],
            'the same option twice' => [['options' => [['text' => 'a', 'is_correct' => true], ['text' => 'A ', 'is_correct' => false]]], 'options'],
            'none written as an option' => [['options' => [['text' => 'a', 'is_correct' => true], ['text' => 'None of these', 'is_correct' => false]]], 'options'],
            'seven marks' => [['marks' => '7'], 'marks'],
            'no such level' => [['level' => 4], 'level'],
        ];
    }

    #[DataProvider('mistakes')]
    public function test_a_question_that_cannot_be_marked_is_refused(array $more, string $field): void
    {
        try {
            $this->add('Pick', [], $more);
            $this->fail('It was saved.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
    }

    public function test_the_template_file_is_read_back_and_checked_row_by_row(): void
    {
        $template = $this->bank()->template('Fractions');
        $page = Volt::actingAs($this->mathsTeacher)->test('competitive-exams.bank')->set('standard', '8');
        $page->set('upload', UploadedFile::fake()->createWithContent('q.csv', $template))->call('check')->assertHasErrors('file');

        $rows = "fractions,Hard,What is 1/2 + 1/4?,3/4,1/4,2/6,,,,A,4,,Adding,,Make the bottoms equal.\r\n"
            ."Fractions,easy,Which are more than 1?,3/2,1/2,5/4,,,,\"A,C\",each,cancels,,,\r\n"
            ."Fractions,medium,Which equals 1/7?,2/7,1/8,,,,,none,2,,,,\r\n";
        $page->set('upload', UploadedFile::fake()->createWithContent('q.csv', $template.$rows))->call('check')->assertHasNoErrors()->assertSet('ready', 3)->call('import')->assertHasNoErrors();

        $this->assertSame([[3, '4.00', false], [1, '2.00', false], [2, '2.00', true]], ExamQuestion::orderBy('id')->get()->map(fn (ExamQuestion $q): array => [$q->difficulty, $q->marks, $q->none_correct])->all());
        $this->assertSame(['waiting'], ExamQuestion::distinct()->pluck('bank_status')->all());

        $bad = "Algebra,easy,X?,1,2,,,,,A,1,,,,\r\nFractions,tough,Y?,1,2,,,,,A,1,,,,\r\nFractions,easy,Z?,1,2,,,,,D,1,,,,\r\nFractions,easy,What is 1/2 + 1/4?,1,2,,,,,A,1,,,,\r\nFractions,easy,Good?,1,2,,,,,A,1,,,,\r\n";
        $page->set('upload', UploadedFile::fake()->createWithContent('q.csv', $template.$bad))->call('check')
            ->assertSet('ready', 0)->assertCount('problems', 4)->assertSee('not in the syllabus')->assertSee('already in the bank');
        $this->assertSame(3, ExamQuestion::count());
    }

    // ---- The engine ------------------------------------------------------

    public static function results(): array
    {
        return [
            'nothing yet' => [[], 2],
            'one right' => [['correct'], 2],
            'two right' => [['correct', 'correct'], 3],
            'never above hard' => [['correct', 'correct', 'correct', 'correct'], 3],
            'one wrong' => [['incorrect'], 1],
            'left empty' => [['unanswered'], 1],
            'never below easy' => [['incorrect', 'incorrect'], 1],
            'partly right stays and starts the count again' => [['correct', 'partly_correct', 'correct'], 2],
            'down and back up' => [['incorrect', 'correct', 'correct'], 2],
        ];
    }

    #[DataProvider('results')]
    public function test_the_level_follows_the_answers(array $results, int $level): void
    {
        $this->assertSame($level, DifficultyEngine::level($results));
    }

    public function test_right_answers_bring_harder_questions(): void
    {
        $this->fill();
        $attempt = $this->begin();
        $this->assertSame(10, $attempt->refresh()->question_total);

        foreach (range(1, 9) as $_) {
            $this->answer($attempt, true);
        }

        // Two medium ones, then hard ones until the six there are run out.
        $this->assertSame([2, 2, 3, 3, 3, 3, 3, 3], array_slice($this->levels($attempt), 0, 8));
        $this->answer($attempt, true);
        $this->assertSame(10, $attempt->given()->count());
        $this->assertSame(10, $attempt->given()->distinct()->count('exam_question_id'));

        $marked = app(ExamAttemptService::class)->submit($attempt);
        $this->assertSame([3, 10, '10.00'], [$marked->level_reached, $marked->correct_count, $marked->marks_awarded]);
    }

    public function test_a_missed_question_brings_easier_ones_on_the_same_part(): void
    {
        $this->fill();
        $attempt = $this->begin();
        $missed = $this->answer($attempt, false);
        $this->answer($attempt, null);
        $this->answer($attempt, false);
        $given = $attempt->given()->with('question')->get();

        $this->assertSame(['level', 'again', 'again', 'level'], $given->pluck('reason')->all());
        $this->assertSame([2, 1, 1, 1], $this->levels($attempt));
        $this->assertSame([$missed->question->point], $given->take(3)->map(fn ($g) => $g->question->point)->unique()->values()->all());
    }

    public function test_an_answer_stays_once_the_student_moves_on_but_an_empty_one_can_be_filled(): void
    {
        $this->fill();
        $attempt = $this->begin();
        $first = $this->answer($attempt, true);
        $empty = $this->answer($attempt, null);
        $service = app(ExamAttemptService::class);

        $service->saveAnswer($attempt, $empty->exam_question_id, [$empty->question->options[0]->id], false);
        $service->moveOn($attempt, $empty->position);
        // Going back gives no extra question.
        $this->assertSame(3, $attempt->given()->count());
        $this->assertSame('correct', $empty->refresh()->result);

        $this->expectException(ValidationException::class);
        $service->saveAnswer($attempt, $first->exam_question_id, [$first->question->options[1]->id], false);
    }

    public function test_questions_never_reached_count_as_not_answered(): void
    {
        $this->fill();
        $attempt = $this->begin();
        $this->answer($attempt, true);
        $this->answer($attempt, true);
        $marked = app(ExamAttemptService::class)->submit($attempt);

        $this->assertSame([2, 0, 8], [$marked->correct_count, $marked->incorrect_count, $marked->unanswered_count]);
        $this->assertSame(['2.00', '10.00', 3], [$marked->marks_awarded, $marked->marks_available, $marked->level_reached]);
        $this->assertSame(10, app(ExamAnalysisService::class)->paper($marked)['rows']->count());
        $this->actingAs($this->student)->get(route('competitive-exams.result', $marked))->assertOk()->assertSee('Level reached')->assertSee('Hard');
    }

    public function test_the_student_page_moves_on_and_says_nothing_about_levels(): void
    {
        $this->fill();
        $this->add('Nothing fits', [], ['level' => 2, 'marks' => '2']);
        $exam = $this->begin()->exam;
        $page = Volt::actingAs($this->student)->test('competitive-exams.take', ['exam' => $exam])
            ->assertSee('Question 1 of 10')->assertSee('None of these is correct')->assertDontSee('Medium')->assertDontSee('Adding')->assertDontSee('Dividing');
        $given = ExamAttemptQuestion::sole();
        $page->set('chosen', (string) $given->question->options[0]->id)->call('next')->assertSee('Question 2 of 10')
            ->call('show', 1)->assertSee('Question 2 of 10');
        $page->set('chosen', (string) ExamQuestion::NONE)->call('next')->assertHasNoErrors()->assertSee('Question 3 of 10');
        $this->assertSame([ExamQuestion::NONE], ExamAttempt::sole()->answers()->latest('id')->first()->selected_option_ids);
    }

    public function test_a_chapter_with_five_approved_questions_gives_its_class_a_paper(): void
    {
        Volt::actingAs($this->mathsTeacher)->test('school-erp.topics', ['school' => $this->school])->call('complete', $this->chapter->id);
        $this->assertNull(ClassTopic::sole()->exam_class_setting_id);
        $questions = array_map(fn (int $n): ExamQuestion => $this->add("Question {$n}", [0], [], $this->mathsTeacher), range(1, 5));

        foreach ($questions as $i => $question) {
            $this->assertSame(0, CompetitiveExam::count(), "after {$i} approvals");
            $this->bank()->approve($this->team, $question);
        }

        $paper = CompetitiveExam::sole();
        $this->assertSame([5, 'published'], [$paper->length(), $paper->status]);
        $this->assertSame($paper->id, ClassTopic::sole()->setting->competitive_exam_id);
        $this->actingAs($this->student)->get(route('competitive-exams.index'))->assertSee('5 questions');
        $this->actingAs($this->team)->get(route('competitive-exams.edit', $paper))->assertOk()->assertSee('in the bank');
    }

    public function test_the_team_approves_the_waiting_questions_it_has_in_front_of_it(): void
    {
        Volt::actingAs($this->mathsTeacher)->test('school-erp.topics', ['school' => $this->school])->call('complete', $this->chapter->id);
        $ids = array_map(fn (int $n): int => $this->add("Question {$n}", [0], [], $this->mathsTeacher)->id, range(1, 6));
        $other = ExamTopic::create(['standard' => 8, 'subject' => 'mathematics', 'name' => 'Decimals']);
        $elsewhere = $this->add('Of another chapter', [0], ['exam_topic_id' => $other->id], $this->mathsTeacher)->id;
        $returned = ExamQuestion::findOrFail($ids[5]);
        $this->bank()->sendBack($this->team, $returned, 'Not clear.');

        $page = Volt::actingAs($this->team)->test('competitive-exams.bank')->set('standard', '8')
            ->assertSee('Fractions (5 waiting)')->assertDontSee('shown here')->set('chapter', (string) $this->chapter->id)->assertSee('Approve 5 shown here');

        // One written after the page was drawn is not approved unread.
        $later = $this->add('Written meanwhile', [0], [], $this->mathsTeacher)->id;
        $page->call('approveShown', [...array_slice($ids, 0, 6), $elsewhere])->assertHasNoErrors()->assertSee('5 questions approved.')->assertSee('Approve 1 shown here');

        $status = ExamQuestion::pluck('bank_status', 'id');
        $this->assertSame(['approved', 'approved', 'approved', 'approved', 'approved', 'returned', 'waiting', 'waiting'],
            array_map(fn (int $id): string => $status[$id], [...$ids, $elsewhere, $later]));
        // Five approved questions give the class that finished the chapter its paper.
        $this->assertSame(CompetitiveExam::sole()->id, ClassTopic::sole()->setting->competitive_exam_id);
    }

    public function test_only_the_team_approves_a_chapter(): void
    {
        $question = $this->add('Mine', [0], [], $this->mathsTeacher);

        Volt::actingAs($this->mathsTeacher)->test('competitive-exams.bank')->set('standard', '8')->set('chapter', (string) $this->chapter->id)
            ->assertDontSee('shown here')->call('approveShown', [$question->id])->assertForbidden();
        $this->assertSame('waiting', $question->refresh()->bank_status);
    }

    public function test_a_question_already_given_cannot_change_and_can_be_taken_out(): void
    {
        $this->fill(2);
        $attempt = $this->begin();
        $given = $attempt->given()->sole()->question;

        $this->bank()->retire($this->team, $given);
        $this->answer($attempt, true);
        $this->assertSame(1, $attempt->given()->where('exam_question_id', $given->id)->count());

        $this->expectException(ValidationException::class);
        $this->bank()->save($this->team, $given->id, $this->data('Changed'));
    }

    public function test_a_full_paper_keeps_its_subjects_and_gives_each_its_own_level(): void
    {
        $many = fn (string $subject, int $level, int $n): array => array_map(fn (int $i): array => $this->question('one_correct', [[true, 1], [false, 0], [false, 0], [false, 0]], "{$subject} {$level} {$i}",
            ['subject' => $subject, 'topic' => $subject.' basics', 'difficulty' => $level]), range(1, $n));
        $exam = $this->paper(questions: [...$many('Mathematics', 1, 2), ...$many('Mathematics', 2, 2), ...$many('Science', 2, 2), ...$many('Science', 3, 2)]);
        $exam->update(['question_order' => 'adaptive']);
        ExamTopic::create(['standard' => 7, 'subject' => 'Science', 'name' => 'Other standard']);

        $attempt = app(ExamAttemptService::class)->start($this->studentIn($this->school), $exam);
        foreach ([false, false, false, false, true, true, true, true] as $right) {
            $this->answer($attempt, $right);
        }

        $subjects = $attempt->given()->with('question')->get()->map(fn ($g): string => $g->question->subject)->all();
        $this->assertSame([...array_fill(0, 4, 'Mathematics'), ...array_fill(0, 4, 'Science')], $subjects);
        $this->assertSame([2, 1, 1, 2, 2, 2, 3, 3], $this->levels($attempt));
        $this->assertSame(2, app(ExamAttemptService::class)->submit($attempt)->level_reached);
    }

    public function test_a_shuffled_paper_has_the_same_questions_in_another_order(): void
    {
        $exam = $this->paper(questions: array_map(fn (int $n): array => $this->question('one_correct', [[true, 1], [false, 0], [false, 0], [false, 0]], "Question {$n}"), range(1, 30)));
        $exam->update(['question_order' => 'shuffled']);
        $orders = array_map(fn (): array => app(ExamAttemptService::class)->start($this->studentIn($this->school), $exam)->given()->pluck('exam_question_id')->all(), range(1, 2));

        $this->assertNotSame($orders[0], $orders[1]);
        $this->assertEqualsCanonicalizing($orders[0], $orders[1]);
        $this->assertEqualsCanonicalizing($exam->questions()->pluck('id')->all(), $orders[0]);
    }

    public function test_options_that_name_each_other_keep_their_places(): void
    {
        foreach (range(1, 5) as $n) {
            $this->add("Pick {$n}", [2], ['options' => [['text' => 'Red', 'is_correct' => false], ['text' => 'Blue', 'is_correct' => false], ['text' => 'Both A and B', 'is_correct' => true]]]);
        }

        $given = $this->begin()->given()->sole();
        $this->assertSame(['Red', 'Blue', 'Both A and B'], $given->asSeen()->options->pluck('option_text')->all());
    }

    public function test_the_reports_use_the_questions_each_student_was_given(): void
    {
        $this->fill();
        $attempts = [$this->begin(), app(ExamAttemptService::class)->start($this->enrolAnother(), CompetitiveExam::sole())];

        foreach ($attempts as $i => $attempt) {
            foreach (range(1, 10) as $_) {
                $this->answer($attempt, $i === 0);
            }
            app(ExamAttemptService::class)->submit($attempt);
        }

        $sat = ExamAttempt::query()->whereNotNull('submitted_at');
        $analysis = app(ExamAnalysisService::class);
        $stats = $analysis->questions(CompetitiveExam::sole(), $sat);
        $this->assertSame(20, $stats->sum('given'));
        $this->assertSame([10, 10], [$stats->sum('correct'), $stats->sum('incorrect')]);
        $this->assertSame([50], $analysis->topicsAcross($sat)->pluck('percent')->all());

        $this->travelTo(now()->addDays(3));
        $class = Volt::actingAs($this->mathsTeacher)->test('competitive-exams.class', ['exam' => CompetitiveExam::sole(), 'class' => $this->class]);
        $class->assertSee('Hard')->assertSee('Easy')->assertSee('50%');
    }

    private function enrolAnother(): User
    {
        $student = $this->studentIn($this->school);
        app(SchoolClassService::class)->enrol($this->admin, $this->class, $student->id, 9);

        return $student;
    }
}
