<?php

namespace Tests\Feature\Platform;

use App\Mail\SchoolReportCardMail;
use App\Models\ParentSchoolRelationship;
use App\Models\SchoolExam;
use App\Models\SchoolExamPaper;
use App\Models\SchoolReportCard;
use App\Models\SchoolReportEmail;
use App\Models\User;
use App\Services\SchoolExamService;
use App\Services\SchoolReportCardEmailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Volt\Volt;
use RuntimeException;
use Tests\Feature\Platform\Concerns\BuildsSchoolClasses;
use Tests\Feature\Platform\Concerns\SetsUpPlatformData;
use Tests\TestCase;

/** School report cards emailed to verified parents. */
class SchoolReportEmailTest extends TestCase
{
    use BuildsSchoolClasses, RefreshDatabase, SetsUpPlatformData;

    private SchoolExam $exam;

    private SchoolExamPaper $paper;

    private User $guardian;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildClass();
        $service = app(SchoolExamService::class);
        $this->exam = $service->add($this->admin, $this->class, 'Term 1');
        $this->paper = $service->addPaper($this->admin, $this->exam, $this->maths->id, 'cbse-11-12-80', '2026-12-10')->refresh();
        $this->exam->refresh();
        $this->guardian = $this->makeGuardianOf($this->school, $this->student);
    }

    private function publish(): SchoolReportCard
    {
        $service = app(SchoolExamService::class);
        $service->saveMarks($this->mathsTeacher, $this->paper, [$this->student->id => ['th' => '61', 'pr' => '18']]);
        $service->send($this->mathsTeacher, $this->paper);
        $service->check($this->classTeacher, $this->exam);
        $service->publish($this->admin, $this->exam);

        return SchoolReportCard::where('student_user_id', $this->student->id)->latest('version')->first();
    }

    private function sweep(): int
    {
        return app(SchoolReportCardEmailService::class)->sendDue();
    }

    public function test_publishing_sends_nothing_until_the_sweep_which_sends_once(): void
    {
        Mail::fake();
        $card = $this->publish();
        Mail::assertNothingSent();

        $this->artisan('exams:finish')->assertSuccessful();
        $this->artisan('exams:finish')->assertSuccessful();

        Mail::assertSent(SchoolReportCardMail::class, 1);
        Mail::assertSent(SchoolReportCardMail::class, fn (SchoolReportCardMail $mail): bool => $mail->hasTo($this->guardian->email) && $mail->card->is($card));
        $this->assertNotNull(SchoolReportEmail::sole()->sent_at);
    }

    public function test_the_email_carries_the_marks_and_keeps_them_off_the_subject(): void
    {
        $mail = new SchoolReportCardMail($this->publish());

        $mail->assertHasSubject('School report card: Term 1');
        $mail->assertSeeInHtml('79 of 100');
        $mail->assertSeeInHtml($this->student->name);
        $mail->assertSeeInText('79 of 100, grade B1');
    }

    public function test_only_a_guardian_verified_at_that_school_with_a_confirmed_address_gets_it(): void
    {
        Mail::fake();
        $unconfirmed = $this->makeGuardianOf($this->school, $this->student);
        $unconfirmed->forceFill(['email_verified_at' => null])->save();
        $waiting = $this->makeGuardianOf($this->school, $this->student);
        ParentSchoolRelationship::where('user_id', $waiting->id)->update(['status' => 'pending']);
        $elsewhere = $this->makeGuardianOf($this->makeSchool(), $this->student);
        $this->publish();

        $this->assertSame(1, $this->sweep());
        Mail::assertSent(SchoolReportCardMail::class, fn (SchoolReportCardMail $mail): bool => $mail->hasTo($this->guardian->email));
        $this->assertSame(['students' => 1, 'reachable' => 1, 'emailed' => 1],
            app(SchoolReportCardEmailService::class)->reach($this->exam, [$this->student->id]));
    }

    public function test_a_parent_verified_after_publishing_gets_it_for_thirty_days(): void
    {
        Mail::fake();
        $this->publish();
        $this->sweep();

        $late = $this->makeGuardianOf($this->school, $this->student);
        $this->assertSame(1, $this->sweep());
        Mail::assertSent(SchoolReportCardMail::class, fn (SchoolReportCardMail $mail): bool => $mail->hasTo($late->email));

        $this->travel(31)->days();
        $this->makeGuardianOf($this->school, $this->student);
        $this->assertSame(0, $this->sweep());
    }

    public function test_a_corrected_card_is_sent_again_and_the_old_one_is_not(): void
    {
        Mail::fake();
        $this->publish();
        $service = app(SchoolExamService::class);
        $correction = $service->askCorrection($this->mathsTeacher, $this->paper->refresh(), $this->student->id, ['th' => '71', 'pr' => '18'], 'Added up wrongly');
        $service->decideCorrection($this->admin, $correction, true);

        $this->assertSame(1, $this->sweep());
        Mail::assertSent(SchoolReportCardMail::class, fn (SchoolReportCardMail $mail): bool => $mail->card->version === 2);
        Mail::assertSent(SchoolReportCardMail::class, 1);
    }

    public function test_a_failure_waits_longer_each_time_and_then_stops(): void
    {
        $this->publish();
        Mail::shouldReceive('to')->times(5)->andThrow(new RuntimeException('mail is down'));

        foreach ([0, 6, 61, 361, 1441, 1441] as $minutes) {
            $this->travel($minutes)->minutes();
            $this->assertSame(0, $this->sweep());
            $this->assertSame(0, $this->sweep(), 'nothing is tried again at once');
        }

        $this->assertSame([5, null], [SchoolReportEmail::sole()->tries, SchoolReportEmail::sole()->sent_at]);
    }

    public function test_the_parent_can_ask_for_it_again_and_nobody_else(): void
    {
        Mail::fake();
        $card = $this->publish();

        Volt::actingAs($this->guardian)->test('school-erp.report-card', ['card' => $card])
            ->assertSee('Email this to me')->call('emailCard')->assertSee('Report card sent to '.$this->guardian->email);
        Volt::actingAs($this->admin)->test('school-erp.report-card', ['card' => $card])
            ->assertDontSee('Email this to me')->call('emailCard')->assertForbidden();

        Mail::assertSent(SchoolReportCardMail::class, 1);
        $this->assertSame(0, $this->sweep());
    }

    public function test_the_school_sees_how_many_parents_will_get_it(): void
    {
        $this->enrolNew();

        Volt::actingAs($this->admin)->test('school-erp.exam', ['exam' => $this->exam])
            ->assertSee('1 of 2 students have a parent verified at this school');
    }
}
