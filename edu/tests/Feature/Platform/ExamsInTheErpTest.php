<?php

namespace Tests\Feature\Platform;

use App\Mail\ExamReportCardMail;
use App\Models\ClassTopic;
use App\Models\CompetitiveExam;
use App\Models\ExamAttempt;
use App\Models\ExamClassSetting;
use App\Models\ExamTopic;
use App\Models\SchoolSubject;
use App\Models\User;
use App\Notifications\ExamNews;
use App\Services\ClassTopicService;
use App\Services\ExamAccessService;
use App\Services\ExamAttemptService;
use App\Services\ExamPaperService;
use App\Services\ProgressReportService;
use App\Services\SchoolClassService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Feature\Platform\Concerns\BuildsExamPapers;
use Tests\Feature\Platform\Concerns\BuildsSchoolClasses;
use Tests\Feature\Platform\Concerns\SetsUpPlatformData;
use Tests\TestCase;

/**
 * The exam module on the school's records: topics completed and their short
 * papers, papers set for a class, who sees which report, and the reports the
 * module sends by itself. The class is 8 A; it is Wednesday 16 December 2026,
 * 3:30 pm in India.
 */
class ExamsInTheErpTest extends TestCase
{
    use BuildsExamPapers, BuildsSchoolClasses, RefreshDatabase, SetsUpPlatformData;

    private ExamTopic $topic;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildClass();
        $this->topic = ExamTopic::create(['standard' => 8, 'subject' => 'mathematics', 'name' => 'Fractions']);
    }

    private function shortPaper(?ExamTopic $topic = null, int $questions = 5): CompetitiveExam
    {
        $paper = app(ExamPaperService::class)->startShort($topic ?? $this->topic, $this->paperSetter());
        $paper->update(['question_order' => 'fixed']);
        app(ExamPaperService::class)->insertQuestions($paper, array_fill(0, $questions, $this->question('one_correct', [[true, 1], [false, 0], [false, 0], [false, 0]], 'About fractions')));

        return $paper;
    }

    private function published(): CompetitiveExam
    {
        $paper = $this->shortPaper();
        app(ExamPaperService::class)->publish($paper);

        return $paper;
    }

    private function completeTopic(?User $by = null)
    {
        return Volt::actingAs($by ?? $this->mathsTeacher)->test('school-erp.topics', ['school' => $this->school])->call('complete', $this->topic->id);
    }

    private function sees(User $user, CompetitiveExam $exam): bool
    {
        return app(ExamAccessService::class)->canSit($user, $exam);
    }

    /** @return list<string> */
    private function news(User $user): array
    {
        return $user->notifications()->where('type', ExamNews::class)->oldest()->get()->map(fn ($n): string => $n->data['message'])->all();
    }

    // ---- The daily round -------------------------------------------------

    public function test_completing_a_topic_gives_the_class_its_short_paper_the_same_day(): void
    {
        $paper = $this->published();
        $otherClass = app(SchoolClassService::class)->addClass($this->admin, $this->class->year, '8', 'B', 40);
        $neighbour = $this->enrolNew($otherClass);
        $this->assertFalse($this->sees($this->student, $paper), 'not before the topic is completed');

        $this->completeTopic()->assertHasNoErrors()->assertSee('Class 8 A has a short paper on it, open until 17 Dec, 11:59 pm');

        $this->assertTrue($this->sees($this->student, $paper));
        $this->assertFalse($this->sees($neighbour, $paper), 'another division has not finished the topic');
        $this->assertSame(['New short paper: Fractions. Answer it by 17 Dec, 11:59 pm.'], $this->news($this->student));
        $this->actingAs($this->student)->get(route('competitive-exams.index'))->assertSee('Fractions: short paper')->assertSee('closes 17 Dec, 11:59 pm');
        $this->actingAs($this->student)->get(route('dashboard.student'))->assertSee('A short paper on what you learned');

        $this->travelTo('2026-12-17 18:30:00');
        $this->assertFalse($this->sees($this->student, $paper), 'closed at midnight in India');
    }

    public function test_only_the_teacher_of_the_subject_completes_its_topics(): void
    {
        $this->published();
        // The class teacher, management, and a teacher who teaches this class nothing.
        foreach ([[$this->classTeacher, 403], [$this->admin, 403], [$this->makeVerifiedTeacher($this->school), 404]] as [$user, $status]) {
            Volt::actingAs($user)->test('school-erp.topics', ['school' => $this->school])->assertDontSee('Mark Fractions completed')
                ->call('complete', $this->topic->id)->assertStatus($status);
        }
        Volt::actingAs($this->makeVerifiedTeacher($this->makeSchool()))->test('school-erp.topics', ['school' => $this->school])->assertForbidden();
        Volt::actingAs($this->student)->test('school-erp.topics', ['school' => $this->school])->assertForbidden();
        $this->assertSame(0, ClassTopic::count());

        // A topic of another standard is not on this class's list.
        $other = ExamTopic::create(['standard' => 7, 'subject' => 'Mathematics', 'name' => 'Angles']);
        Volt::actingAs($this->mathsTeacher)->test('school-erp.topics', ['school' => $this->school])->assertDontSee('Angles')->call('complete', $other->id)->assertHasErrors('topic');
        $this->assertSame(0, ClassTopic::count());
    }

    public function test_a_subject_offers_its_own_topics_whatever_the_school_calls_it(): void
    {
        $topics = app(ClassTopicService::class);
        foreach (['Maths', ' MATHEMATICS ', 'गणित'] as $name) {
            $this->maths->update(['name' => $name]);
            $this->assertSame(['Fractions'], $topics->syllabus($this->class, $this->maths)->pluck('name')->all(), $name);
        }

        // The page opens on a subject that has topics, and its box says so.
        $art = SchoolSubject::create(['school_id' => $this->school->id, 'name' => 'Art']);
        app(SchoolClassService::class)->setTeaching($this->admin, $this->class, $art->id, $this->mathsTeacher->id);
        $teaching = $this->class->teachings()->where('school_subject_id', $this->maths->id)->sole();
        Volt::actingAs($this->mathsTeacher)->test('school-erp.topics', ['school' => $this->school])->assertSet('teaching', (string) $teaching->id)->assertSee('Fractions');
        $this->class->teachings()->where('school_subject_id', $art->id)->delete();

        $this->maths->update(['name' => 'Drawing']);
        Volt::actingAs($this->mathsTeacher)->test('school-erp.topics', ['school' => $this->school])->assertDontSee('Fractions')
            ->assertSee('There are no chapters for Drawing in Std 8 yet')->assertSee('has chapters for mathematics')
            ->call('complete', $this->topic->id)->assertHasErrors('topic');
    }

    public function test_a_class_that_finished_first_gets_the_paper_when_it_is_published(): void
    {
        $this->completeTopic()->assertSee('There is no paper on it yet');
        Volt::actingAs($setter = $this->paperSetter())->test('competitive-exams.topics')->set('standard', '8')->assertSee('1 class waiting for a paper')
            ->assertDontSee($this->school->name)->assertDontSee($this->mathsTeacher->name);

        $paper = $this->shortPaper();
        Volt::actingAs($setter)->test('competitive-exams.edit', ['exam' => $paper])->call('publish')->assertHasNoErrors();
        $this->assertTrue($this->sees($this->student, $paper));
        $this->assertCount(1, $this->news($this->student));

        // One that waited too long has moved on.
        ExamClassSetting::query()->delete();
        ClassTopic::query()->update(['completed_on' => '2026-12-01', 'exam_class_setting_id' => null]);
        app(ExamPaperService::class)->publish($this->shortPaper());
        $this->assertSame(0, ExamClassSetting::count());
    }

    public function test_the_teachers_get_the_report_by_itself_and_the_parents_the_report_card_by_email(): void
    {
        // A made-up name can have an apostrophe, which HTML writes another way.
        $this->student->update(['name' => 'Kabir Joshi']);
        Mail::fake();
        $guardian = $this->makeGuardianOf($this->school, $this->student);
        $second = $this->enrolNew();
        $paper = $this->published();
        $this->completeTopic();
        $attempt = $this->submitted($this->student, $paper, [1 => [0], 2 => [1]]);

        $this->artisan('exams:finish');
        $this->assertSame([], $this->news($this->mathsTeacher), 'somebody may still answer');

        $this->travelTo('2026-12-17 18:31:00');
        $this->artisan('exams:finish');
        $this->artisan('exams:finish');
        $told = ['Fractions: short paper, class 8 A: 1 of 2 students answered. The report is ready.'];
        $this->assertSame($told, $this->news($this->mathsTeacher));
        $this->assertSame($told, $this->news($this->classTeacher));
        $this->assertSame([], $this->news($guardian));
        $this->assertSame([], $this->news($this->admin));
        Mail::assertSent(ExamReportCardMail::class, 1);
        Mail::assertSent(ExamReportCardMail::class, fn (ExamReportCardMail $mail): bool => $mail->hasTo($guardian->email));

        $page = Volt::actingAs($this->mathsTeacher)->test('competitive-exams.class', ['exam' => $paper, 'class' => $this->class])
            ->assertSee('1 of 2')->assertSee('20%')->assertSee('Did not sit it')->assertSee('Under 40% of the marks: '.$this->student->name, false)->assertSee('1 of 1 ticked');
        $this->assertSame([$this->student->id, $second->id], $page->viewData('roster')->pluck('student.id')->all(), 'by roll number');
        Volt::actingAs($this->mathsTeacher)->test('school-erp.topics', ['school' => $this->school])->assertSee('1 of 2 answered, class average 20%');

        // The parent still sees it, on the child's record and among the results.
        Volt::actingAs($guardian)->test('school-erp.student', ['school' => $this->school, 'student' => $this->student])->assertSee('Fractions: short paper')->assertSee(route('competitive-exams.result', $attempt));
    }

    public function test_the_report_goes_out_early_once_everyone_has_answered(): void
    {
        $paper = $this->published();
        $this->completeTopic();
        $this->submitted($this->student, $paper);
        $this->artisan('exams:finish');
        $this->assertCount(1, $this->news($this->mathsTeacher));
    }

    public function test_a_topic_marked_by_mistake_can_be_opened_again_until_someone_starts(): void
    {
        $paper = $this->published();
        $this->completeTopic();
        $page = Volt::actingAs($this->mathsTeacher)->test('school-erp.topics', ['school' => $this->school])->call('undo', ClassTopic::sole()->id)->assertSee('is open again');
        $this->assertFalse($this->sees($this->student, $paper));

        $page->call('complete', $this->topic->id);
        app(ExamAttemptService::class)->start($this->student, $paper);
        $page->call('undo', ClassTopic::sole()->id)->assertHasErrors('topic');
        $this->assertSame(1, ExamClassSetting::count());
    }

    // ---- The team's short papers ----------------------------------------

    public function test_a_short_paper_has_5_to_20_questions_all_on_its_topic(): void
    {
        $papers = app(ExamPaperService::class);
        $few = $this->shortPaper(questions: 4);
        try {
            $papers->publish($few);
            $this->fail('Four questions were published.');
        } catch (ValidationException) {
        }

        $source = $this->paper(questions: [$this->question('one_correct', [[true, 1], [false, 0], [false, 0], [false, 0]], 'From the bank', ['subject' => 'mathematics', 'topic' => 'Fractions'])]);
        Volt::actingAs($this->paperSetter())->test('competitive-exams.edit', ['exam' => $few])->call('addFromPapers')->assertSee('Added 1 questions')
            ->set('subject', 'History')->set('topic', 'Kings')->set('questionText', 'Half of 8?')
            ->set('options', [['text' => '4', 'is_correct' => true, 'marks' => '1'], ['text' => '3', 'is_correct' => false, 'marks' => '0'], ['text' => '2', 'is_correct' => false, 'marks' => '0'], ['text' => '1', 'is_correct' => false, 'marks' => '0']])
            ->call('saveQuestion')->assertHasNoErrors()->call('publish')->assertHasNoErrors();
        $this->assertSame([['mathematics', 'Fractions']], $few->questions()->where('position', '>', 4)->get()->map(fn ($q): array => [$q->subject, $q->topic])->unique()->values()->all());
        $this->assertSame(4, $few->questions()->with('options')->get()[4]->options->count());
        $this->assertSame(1, $source->questions()->count());

        // Once a class has it, it stays as it is.
        $this->completeTopic();
        $this->expectException(ValidationException::class);
        $papers->returnToDraft($few);
    }

    public function test_the_team_keeps_the_topic_list(): void
    {
        $page = Volt::actingAs($this->paperSetter())->test('competitive-exams.topics')->set('standard', '8')->assertSee('Fractions')
            ->set('newSubject', 'Science')->set('newTopic', 'Light')->call('add')->assertHasNoErrors()->assertSee('Light');
        $light = ExamTopic::where('name', 'Light')->sole();
        $page->call('write', $light->id)->assertRedirect(route('competitive-exams.edit', $light->papers()->sole()));
        $page->call('remove', $light->id)->assertHasErrors('newTopic');
        $page->call('remove', $this->topic->id)->assertHasNoErrors();
        $this->assertSame(['Light'], ExamTopic::pluck('name')->all());
    }

    // ---- Comprehensive reports ------------------------------------------

    public function test_the_class_report_covers_every_subject_and_student(): void
    {
        $science = SchoolSubject::create(['school_id' => $this->school->id, 'name' => 'Science']);
        app(SchoolClassService::class)->setTeaching($this->admin, $this->class, $science->id, $this->classTeacher->id);
        $second = $this->enrolNew();
        $this->submitted($this->student, $paper = $this->giveFractions(), [1 => [0], 2 => [0], 3 => [0], 4 => [0]]);
        $this->submitted($second, $paper);
        $angles = ExamTopic::create(['standard' => 8, 'subject' => 'mathematics', 'name' => 'Angles']);
        Volt::actingAs($this->mathsTeacher)->test('school-erp.topics', ['school' => $this->school])->call('complete', $angles->id);

        $page = Volt::actingAs($this->mathsTeacher)->test('school-erp.class-progress', ['class' => $this->class])
            ->assertSee('Science')->assertSee('2 of 2')->assertSee('40%');
        $students = $page->viewData('students');
        $maths = $this->class->teachings()->where('school_subject_id', $this->maths->id)->sole()->id;
        $this->assertSame([[$this->student->id, 80, 80], [$second->id, 0, 0]], $students->map(fn (array $s): array => [$s['student']->id, $s['average'], $s['subjects'][$maths]])->all());
        $page->set('teaching', (string) $maths)->assertSee('topic by topic')->assertSee('go over again')->assertSee('No paper yet');

        foreach ([[$this->admin, 200], [$this->classTeacher, 200], [$this->makeVerifiedTeacher($this->school), 404], [$this->student, 404], [$this->makeGuardianOf($this->school, $this->student), 404]] as [$user, $status]) {
            $this->assertSame($status, $this->actingAs($user)->get(route('school-erp.class-progress', $this->class))->status());
        }
    }

    private function giveFractions(): CompetitiveExam
    {
        $paper = $this->published();
        $this->completeTopic();

        return $paper;
    }

    public function test_the_student_report_is_for_the_family_and_the_childs_teachers(): void
    {
        $second = $this->enrolNew();
        $attempt = $this->submitted($this->student, $paper = $this->giveFractions(), [1 => [0], 2 => [0]]);
        $this->submitted($second, $paper, [1 => [0], 2 => [0], 3 => [0], 4 => [0]]);
        $guardian = $this->makeGuardianOf($this->school, $this->student);
        $url = route('school-erp.student-progress', [$this->school, $this->student]);

        foreach ([$this->student, $guardian, $this->mathsTeacher, $this->admin] as $user) {
            $this->actingAs($user)->get($url)->assertOk()->assertSee('Fractions')->assertSee('40%')->assertSee('Class average 60%')
                ->assertSee('Topics to go over again: Fractions')->assertSee(route('competitive-exams.result', $attempt))->assertDontSee($second->name);
        }
        foreach ([$second, $this->makeGuardianOf($this->school, $second), $this->makeDistrictOfficer($this->school)] as $user) {
            $this->actingAs($user)->get($url)->assertNotFound();
        }
    }

    public function test_teachers_and_management_get_a_summary_on_saturday(): void
    {
        $this->submitted($this->student, $this->giveFractions());
        $this->assertSame(1, app(ProgressReportService::class)->sendWeekly());
        foreach ([$this->admin, $this->mathsTeacher, $this->classTeacher] as $staff) {
            $this->assertSame(['Class 8 A this week: 1 topic completed, 1 to go over again. See the class report by subject and student.'], $this->news($staff));
        }
        $this->travel(8)->days();
        $this->assertSame(0, app(ProgressReportService::class)->sendWeekly());
    }

    // ---- Full papers for a class ----------------------------------------

    private function set(CompetitiveExam $exam, string $opens, string $closes, ?User $by = null)
    {
        return Volt::actingAs($by ?? $this->admin)->test('competitive-exams.schedule', ['exam' => $exam])
            ->set('setClass', (string) $this->class->id)->set('opens', $opens)->set('closes', $closes)->call('setForClass');
    }

    public function test_management_sets_a_paper_for_a_class_between_two_times(): void
    {
        $exam = $this->paper();
        $this->assertTrue($this->sees($this->student, $exam), 'a platform paper is there to practise with');

        $this->set($exam, '2026-12-18T10:00', '2026-12-18T10:30')->assertHasErrors('closes');
        $this->set($exam, '2026-12-15T10:00', '2026-12-15T12:00')->assertHasErrors('closes');
        $this->set($exam, '2026-12-18T10:00', '2026-12-18T12:00')->assertHasNoErrors()->assertSee('18 Dec, 10:00 am to 18 Dec, 12:00 pm');
        $this->assertFalse($this->sees($this->student, $exam));
        $this->actingAs($this->student)->get(route('competitive-exams.index'))->assertSee('Coming up')->assertSee('18 Dec, 10:00 am');

        // A late start ends when the paper closes for the class.
        $this->travelTo('2026-12-18 06:00:00');
        $attempt = app(ExamAttemptService::class)->start($this->student, $exam);
        $this->assertSame('2026-12-18 06:30:00', $attempt->ends_at->toDateTimeString());
        $this->assertSame([$this->class->id, '8 A'], [$attempt->school_class_id, $attempt->class_grade]);

        $this->set($exam, '2026-12-18T09:00', '2026-12-18T11:45')->assertHasErrors('closes');
        Volt::actingAs($this->admin)->test('competitive-exams.schedule', ['exam' => $exam])->call('takeAway', ExamClassSetting::sole()->id)->assertHasErrors('setClass');
    }

    public function test_only_management_of_that_school_sets_papers_for_its_classes(): void
    {
        $exam = $this->paper();
        foreach ([$this->mathsTeacher, $this->classTeacher, $this->student, $this->paperSetter()] as $user) {
            Volt::actingAs($user)->test('competitive-exams.schedule', ['exam' => $exam])->assertNotFound();
        }
        $this->set($exam, '2026-12-18T10:00', '2026-12-18T12:00', $this->makeSchoolAdmin($this->makeSchool()))->assertHasErrors('setClass');
        Volt::actingAs($this->admin)->test('competitive-exams.schedule', ['exam' => $this->paper(status: 'draft')])->assertNotFound();
        Volt::actingAs($this->admin)->test('competitive-exams.schedule', ['exam' => $this->published()])->assertNotFound();
        $this->assertSame(0, ExamClassSetting::count());
    }

    public function test_answers_wait_until_the_last_class_of_the_school_has_closed(): void
    {
        $exam = $this->paper();
        $guardian = $this->makeGuardianOf($this->school, $this->student);
        $this->set($exam, '2026-12-16T15:00', '2026-12-16T17:00');
        $attempt = $this->submitted($this->student, $exam, [1 => [0]]);
        $open = fn (User $u): bool => str_contains(Volt::actingAs($u)->test('competitive-exams.result', ['attempt' => $attempt])->assertSee('4 of 8 marks')->html(), 'Worked through.');

        $this->assertFalse($open($this->student));
        $this->assertFalse($open($guardian));
        $this->assertTrue($open($this->mathsTeacher));
        $this->travelTo('2026-12-16 11:31:00');
        $this->assertTrue($open($this->student));
    }

    public function test_everyone_concerned_hears_when_a_full_papers_report_is_ready(): void
    {
        Mail::fake();
        $guardian = $this->makeGuardianOf($this->school, $this->student);
        $exam = $this->paper();
        $this->set($exam, '2026-12-16T15:00', '2026-12-16T17:00');
        $this->submitted($this->student, $exam);
        $this->artisan('exams:finish');

        $this->assertSame(['Your report for Test paper is ready.'], $this->news($this->student));
        $this->assertSame(["{$this->student->name}'s report for Test paper is ready."], $this->news($guardian));
        foreach ([$this->admin, $this->mathsTeacher, $this->classTeacher] as $staff) {
            $this->assertSame(['Test paper, class 8 A: 1 of 1 students answered. The report is ready.'], $this->news($staff));
        }
        Mail::assertSent(ExamReportCardMail::class, 1);
        $this->actingAs($guardian)->get(route('notifications.index'))->assertSee(route('competitive-exams.result', ExamAttempt::sole()), false);
    }

    // ---- Who sees what ---------------------------------------------------

    public function test_a_teacher_sees_every_exam_of_their_own_classes_and_no_others(): void
    {
        $exam = $this->paper();
        $mine = $this->submitted($this->student, $exam);
        $service = app(SchoolClassService::class);
        $other = $service->addClass($this->admin, $this->class->year, '8', 'B', 40);
        $english = SchoolSubject::create(['school_id' => $this->school->id, 'name' => 'English']);
        $service->setTeaching($this->admin, $other, $english->id, ($colleague = $this->makeVerifiedTeacher($this->school))->id);
        $theirs = $this->submitted($this->enrolNew($other), $exam);
        $access = app(ExamAccessService::class);

        foreach ([[$this->mathsTeacher, true, false], [$this->classTeacher, true, false], [$colleague, false, true], [$this->admin, true, true], [$this->makeVerifiedTeacher($this->school), false, false]] as [$who, $a, $b]) {
            $this->assertSame([$a, $b], [$access->canViewAttempt($who, $mine), $access->canViewAttempt($who, $theirs)]);
        }

        $setting = ExamClassSetting::create(['competitive_exam_id' => $exam->id, 'school_class_id' => $this->class->id, 'opens_at' => now()->subHour(), 'closes_at' => now()->addHour()]);
        $page = fn (User $u): int => $this->actingAs($u)->get(route('competitive-exams.class', [$exam, $setting->school_class_id]))->status();
        $this->assertSame([200, 200, 200, 404, 404, 404], array_map($page, [$this->mathsTeacher, $this->classTeacher, $this->admin, $colleague, $this->student, $this->makeSchoolAdmin($this->makeSchool())]));
        $this->actingAs($this->admin)->get(route('competitive-exams.class', [$exam, $other]))->assertNotFound();
    }

    public function test_the_class_page_adds_a_student_who_has_an_account(): void
    {
        $new = $this->makeVerifiedStudent($this->school);
        $html = $this->actingAs($this->admin)->get(route('school-erp.class', $this->class))->assertOk()->assertSee(route('school-erp.topics', ['school' => $this->school, 'class' => $this->class->id]))->getContent();
        $this->assertStringContainsString('wire:submit="enrol"', $html);
        Volt::actingAs($this->admin)->test('school-erp.class', ['class' => $this->class])->set('student', (string) $new->id)->call('enrol')->assertHasNoErrors();
        $this->assertTrue($this->class->enrolments()->where('student_user_id', $new->id)->exists());
    }

    /** A missing quote makes a form do nothing, and no other test clicks one. */
    public function test_every_attribute_in_the_templates_is_closed(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'), \FilesystemIterator::SKIP_DOTS)) as $file) {
            $this->assertDoesNotMatchRegularExpression('/wire:[a-z.:-]+="[^"\n]*\s[a-z:-]+="/', file_get_contents((string) $file), (string) $file);
        }
    }

    public function test_a_short_paper_is_filled_from_the_other_papers_without_repeats(): void
    {
        $this->paper(questions: array_map(fn (int $n): array => $this->question('one_correct', [[true, 1], [false, 0], [false, 0], [false, 0]], "Number {$n}", ['subject' => 'mathematics', 'topic' => 'Fractions']), range(1, 30)));
        $paper = app(ExamPaperService::class)->startShort($this->topic, $this->paperSetter());
        $paper->update(['question_order' => 'fixed']);
        $this->assertSame(10, app(ExamPaperService::class)->fillFromPapers($paper, 10));
        $this->assertSame(10, app(ExamPaperService::class)->fillFromPapers($paper, 50), 'never more than 20');
        $this->assertSame(range(1, 20), $paper->questions()->pluck('position')->all());
        $this->assertSame(20, $paper->questions()->pluck('question_text')->unique()->count());
    }
}
