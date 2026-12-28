<?php

namespace Tests\Feature\Platform;

use App\Mail\DailyPapersMail;
use App\Mail\ExamReportCardMail;
use App\Models\ClassTeaching;
use App\Models\ClassTopic;
use App\Models\CompetitiveExam;
use App\Models\ExamClassSetting;
use App\Models\ExamTopic;
use App\Models\SchoolHoliday;
use App\Models\SchoolSubject;
use App\Models\User;
use App\Services\ClassTopicService;
use App\Services\ExamPaperService;
use App\Services\ProgressReportService;
use App\Services\SchoolClassService;
use App\Services\TimetableService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Volt\Volt;
use Tests\Feature\Platform\Concerns\BuildsExamPapers;
use Tests\Feature\Platform\Concerns\BuildsSchoolClasses;
use Tests\Feature\Platform\Concerns\SetsUpPlatformData;
use Tests\TestCase;

/** The syllabus in order, its plan, teaching a chapter again, and the reports by student, class and subject. */
class SyllabusAndReportsTest extends TestCase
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
            $this->chapters[$name] = ExamTopic::create(['standard' => 8, 'subject' => 'Mathematics', 'name' => $name]);
        }
        $this->teaching = $this->class->teachings()->sole();
    }

    private function paperOn(string $chapter): CompetitiveExam
    {
        $paper = app(ExamPaperService::class)->startShort($this->chapters[$chapter], $this->paperSetter());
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

        $this->answer($this->student, $second, 5);
        $line = app(ProgressReportService::class)->students($this->teaching)->sole();
        $this->assertSame([1, 1, 100, []], [$line['given'], $line['answered'], $line['average'], $line['again']->all()], 'the last paper counts');

        $this->page()->call('planAgain', $done->id, true);
        $this->page()->call('taughtAgain', $done->id)->assertSee('There is no other paper on it yet');
        $this->assertSame(2, ExamClassSetting::count());
    }

    public function test_the_reports_show_every_student_every_subject_and_the_class(): void
    {
        $second = $this->enrolNew();
        $english = SchoolSubject::create(['school_id' => $this->school->id, 'name' => 'English']);
        app(SchoolClassService::class)->setTeaching($this->admin, $this->class, $english->id, $this->classTeacher->id);
        [$a, $b] = [$this->paperOn('Fractions'), $this->paperOn('Angles')];
        foreach (['Fractions', 'Angles'] as $c) {
            $this->page()->call('complete', $this->chapters[$c]->id);
        }
        $this->answer($this->student, $a, 5);
        $this->answer($this->student, $b, 1);
        $this->answer($second, $a, 3);
        // A full paper: Mathematics 4 of 8.
        $this->submitted($this->student, $this->paper(), [1 => [0]]);

        $reports = app(ProgressReportService::class);
        [$one, $two] = $reports->students($this->teaching)->all();
        $this->assertSame([2, 60, ['Angles'], 50], [$one['answered'], $one['average'], $one['again']->all(), $one['fullPapers']]);
        $this->assertSame([1, 2, 60, null], [$two['answered'], $two['given'], $two['average'], $two['fullPapers']]);
        $maths = $reports->subjects($this->class)->firstWhere('teaching.id', $this->teaching->id);
        $this->assertSame([2, 3, 75, 60, 0], [$maths['done'], $maths['total'], $maths['answered'], $maths['average'], $maths['help']]);

        $progress = route('school-erp.progress', ['school' => $this->school, 'class' => $this->class->id]);
        foreach ([$this->admin, $this->mathsTeacher, $this->classTeacher] as $staff) {
            $this->actingAs($staff)->get($progress)->assertOk()->assertSee('Mathematics')->assertSee('English')->assertSee('60%');
            $this->actingAs($staff)->get($progress.'&teaching='.$this->teaching->id)->assertSee($this->student->name)->assertSee($second->name)->assertSee('Angles');
        }

        $guardian = $this->makeGuardianOf($this->school, $this->student);
        $mine = route('school-erp.student-progress', [$this->school, $this->student]);
        foreach ([$this->student, $guardian, $this->admin, $this->mathsTeacher] as $viewer) {
            $this->actingAs($viewer)->get($mine)->assertOk()->assertSee('Mathematics, chapter by chapter')->assertSee('20%');
        }
        foreach ([$second, $this->makeVerifiedTeacher($this->school), $this->makeSchoolAdmin($this->makeSchool()), $this->makeDistrictOfficer($this->school)] as $stranger) {
            $this->actingAs($stranger)->get($mine)->assertNotFound();
        }
        foreach ([$this->student, $guardian, $this->makeSchoolAdmin($this->makeSchool())] as $nobody) {
            $this->actingAs($nobody)->get($progress)->assertForbidden();
        }
    }

    public function test_parents_get_the_days_papers_in_one_email_in_the_evening(): void
    {
        Mail::fake();
        // A made-up name can have an apostrophe, which HTML writes another way.
        $this->student->update(['name' => 'Kabir Joshi']);
        $guardian = $this->makeGuardianOf($this->school, $this->student);
        $unconfirmed = $this->makeGuardianOf($this->school, $this->student);
        $unconfirmed->forceFill(['email_verified_at' => null])->save();
        [$a, $b] = [$this->paperOn('Fractions'), $this->paperOn('Angles')];
        $this->page()->call('complete', $this->chapters['Fractions']->id);
        $this->page()->call('complete', $this->chapters['Angles']->id);
        $this->answer($this->student, $a, 5);
        $this->answer($this->student, $b, 2);

        $this->artisan('exams:finish');
        Mail::assertNothingSent(); // half past three in the afternoon

        $this->travelTo('2026-12-16 13:35:00');
        $this->artisan('exams:finish');
        $this->artisan('exams:finish');
        Mail::assertSent(DailyPapersMail::class, 1);
        Mail::assertSent(DailyPapersMail::class, function (DailyPapersMail $m) use ($guardian): bool {
            $body = $m->render();

            return $m->hasTo($guardian->email) && ! str_contains($m->envelope()->subject, $this->student->name)
                && str_contains($body, 'Fractions') && str_contains($body, '5 of 5') && str_contains($body, '2 of 5') && str_contains($body, $this->student->name);
        });
        Mail::assertNotSent(ExamReportCardMail::class);
    }
}
