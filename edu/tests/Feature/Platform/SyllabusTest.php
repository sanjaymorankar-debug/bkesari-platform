<?php

namespace Tests\Feature\Platform;

use App\Models\ClassTeaching;
use App\Models\ClassTopic;
use App\Models\CompetitiveExam;
use App\Models\ExamClassSetting;
use App\Models\ExamTopic;
use App\Models\SchoolHoliday;
use App\Models\User;
use App\Services\ClassTopicService;
use App\Services\ExamPaperService;
use App\Services\ProgressReportService;
use App\Services\TimetableService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Feature\Platform\Concerns\BuildsExamPapers;
use Tests\Feature\Platform\Concerns\BuildsSchoolClasses;
use Tests\Feature\Platform\Concerns\SetsUpPlatformData;
use Tests\TestCase;

/** The syllabus in its order, its planned dates, and teaching a chapter again. */
class SyllabusTest extends TestCase
{
    use BuildsExamPapers, BuildsSchoolClasses, RefreshDatabase, SetsUpPlatformData;

    /** @var array<string, ExamTopic> */
    private array $chapters = [];

    private ClassTeaching $teaching;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildClass(); // Wednesday 16 December 2026
        foreach (['Fractions', 'Angles', 'Algebra'] as $name) {
            $this->chapters[$name] = ExamTopic::create(['standard' => 8, 'subject' => 'Mathematics', 'name' => $name, 'in_order' => true]);
        }
        $this->teaching = $this->class->teachings()->sole();
    }

    private function paperOn(string $chapter): CompetitiveExam
    {
        $paper = app(ExamPaperService::class)->startShort($this->chapters[$chapter], $this->paperSetter());
        $paper->update(['question_order' => 'fixed']);
        app(ExamPaperService::class)->insertQuestions($paper, array_fill(0, 5, $this->question('one_correct', [[true, 1], [false, 0], [false, 0], [false, 0]], $chapter)));
        app(ExamPaperService::class)->publish($paper);

        return $paper;
    }

    private function page(?User $user = null)
    {
        return Volt::actingAs($user ?? $this->mathsTeacher)->test('school-erp.topics', ['school' => $this->school]);
    }

    /** Right answers to the first $n questions. */
    private function answer(User $student, CompetitiveExam $paper, int $n)
    {
        return $this->submitted($student, $paper, collect(range(1, 5))->mapWithKeys(fn (int $i): array => [$i => [$i <= $n ? 0 : 1]])->all());
    }

    public function test_a_teacher_follows_the_syllabus_in_its_order(): void
    {
        $this->page()->assertSee('Teach now')->assertSeeInOrder(['Fractions', 'Angles', 'Algebra'])
            ->call('complete', $this->chapters['Algebra']->id)->assertHasErrors(['topic' => 'The syllabus has Fractions first. Complete that chapter before Algebra.'])
            ->call('complete', $this->chapters['Fractions']->id)->assertHasNoErrors()
            ->call('complete', $this->chapters['Angles']->id)->assertHasNoErrors();
        $this->assertSame('Algebra', app(ClassTopicService::class)->next($this->class, $this->maths)->name);

        // The team moves a chapter, and the order teachers follow moves with it.
        Volt::actingAs($this->paperSetter())->test('competitive-exams.topics')->set('standard', '8')->call('move', $this->chapters['Algebra']->id, -1)->call('setDays', $this->chapters['Algebra']->id, '3');
        $this->assertSame(['Fractions', 'Algebra', 'Angles'], app(ClassTopicService::class)->syllabus($this->class, $this->maths)->pluck('name')->all());
        $this->assertSame(3, $this->chapters['Algebra']->refresh()->days);
    }

    public function test_an_order_nobody_confirmed_binds_no_teacher(): void
    {
        ExamTopic::query()->update(['in_order' => false]);
        $service = app(ClassTopicService::class);
        $this->assertSame([[], null], [$service->plan($this->teaching), $service->next($this->class, $this->maths)]);
        $this->page()->assertSee('has not confirmed the teaching order')->assertDontSee('Teach now')->assertDontSee('planned before')->assertDontSee('Ahead of the plan')
            ->call('complete', $this->chapters['Algebra']->id)->assertHasNoErrors()->assertSee('1 of 3 chapters completed.');
        $this->page($this->admin)->assertDontSee('Mark Fractions completed');

        // Moving a chapter does not confirm a half-made order; the button does, for this subject alone.
        ExamTopic::create(['standard' => 8, 'subject' => 'English', 'name' => 'Grammar']);
        $team = Volt::actingAs($this->paperSetter())->test('competitive-exams.topics')->set('standard', '8')->set('subject', 'Mathematics')->assertSee('This order is not confirmed')
            ->call('move', $this->chapters['Angles']->id, -1);
        $this->assertNull($service->next($this->class, $this->maths));
        $team->call('confirmOrder')->assertSee('teachers now follow this order');
        $this->assertSame('Angles', $service->next($this->class, $this->maths)->name);
        $this->assertFalse(ExamTopic::where('subject', 'English')->sole()->in_order);
        $this->assertTrue(ExamTopic::create(['standard' => 8, 'subject' => 'Mathematics', 'name' => 'Graphs'])->in_order);
        Volt::actingAs($this->mathsTeacher)->test('competitive-exams.topics')->assertForbidden();
    }

    public function test_the_plan_uses_teaching_days_and_says_who_is_behind(): void
    {
        $service = app(ClassTopicService::class);
        $this->chapters['Angles']->update(['days' => 3]);
        SchoolHoliday::create(['school_id' => $this->school->id, 'day' => '2026-12-18', 'name' => 'Founder’s day']);
        $dates = fn (): array => collect($service->plan($this->teaching->fresh()))->map(fn (array $p): string => substr($p['from'], 5).'/'.substr($p['to'], 5))->values()->all();
        $this->assertSame(['12-16/12-16', '12-17/12-21', '12-22/12-22'], $dates(), 'Friday is a holiday, Sunday is off');

        // Once the timetable has the subject on Mondays only, so has the plan.
        app(TimetableService::class)->add($this->admin, $this->class, $this->teaching->id, 1, 1, null);
        $this->assertSame(['12-21/12-21', '12-28/01-11', '01-18/01-18'], $dates());

        $this->travelTo('2027-01-13 10:00:00');
        $this->assertSame(['done' => 0, 'total' => 3, 'expected' => 2], $service->progress($this->teaching->fresh()));
        $this->page()->assertSee('2 behind the plan.');
        $this->page()->call('complete', $this->chapters['Fractions']->id)->assertSee('1 behind the plan.');
        $this->page($this->admin)->assertSee('Being taught now')->assertDontSee('This chapter is completed');
    }

    public function test_a_chapter_can_be_taught_again_with_another_paper(): void
    {
        [$first, $second] = [$this->paperOn('Fractions'), $this->paperOn('Fractions')];
        $this->page()->call('complete', $this->chapters['Fractions']->id);
        $this->answer($this->student, $first, 1);
        $done = ClassTopic::sole();

        $this->page()->assertSee('Teach again')->call('planAgain', $done->id, true)->assertSee('To teach again');
        $this->page($this->classTeacher)->call('taughtAgain', $done->id)->assertStatus(403);
        $this->page()->call('taughtAgain', $done->id)->assertSee('the class has a new paper on it');
        $this->assertSame([$first->id, $second->id], ExamClassSetting::orderBy('id')->pluck('competitive_exam_id')->all());

        // Until the new paper is answered the first result still counts, and the chapter cannot be undone.
        $maths = fn (): array => app(ProgressReportService::class)->subjects($this->class)->firstWhere('teaching.id', $this->teaching->id);
        $this->assertSame([20, 1], [$maths()['average'], $maths()['revisit']->count()]);
        $this->page()->assertDontSee('Undo Fractions')->call('undo', $done->id)->assertHasErrors('topic');
        $this->assertSame([1, 2], [ClassTopic::count(), ExamClassSetting::count()]);

        // One student answers the new paper, another only had the first: each one's last counts once.
        $other = $this->enrolNew();
        $this->answer($other, $second, 3);
        $this->assertSame([40, 2], [$maths()['average'], $maths()['done'][0]['attempts']->count()]);
        $this->answer($this->student, $second, 5);
        $this->assertSame([80, 0], [$maths()['average'], $maths()['revisit']->count()], 'the last paper counts');

        $this->page()->call('planAgain', $done->id, true);
        $this->page()->call('taughtAgain', $done->id)->assertSee('There is no other paper on it yet');
        $this->assertSame(2, ExamClassSetting::count());
    }
}
