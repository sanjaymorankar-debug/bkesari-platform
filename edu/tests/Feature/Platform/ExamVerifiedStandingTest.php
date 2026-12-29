<?php

namespace Tests\Feature\Platform;

use App\Mail\ExamReportCardMail;
use App\Models\Invitation;
use App\Models\ParentSchoolRelationship;
use App\Models\User;
use App\Services\ExamAccessService;
use App\Services\ExamReportCardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Volt\Volt;
use Tests\Feature\Platform\Concerns\BuildsExamPapers;
use Tests\Feature\Platform\Concerns\SetsUpPlatformData;
use Tests\TestCase;

/**
 * A child's marks go to whoever holds `verified` standing (EDU-CR-23), and
 * nobody grants that standing to themselves (EDU-CR-25). Each rule has its own
 * tests; these check that the second really does guard the first.
 */
class ExamVerifiedStandingTest extends TestCase
{
    use BuildsExamPapers, RefreshDatabase, SetsUpPlatformData;

    public function test_a_self_approved_guardian_link_gets_no_report_card(): void
    {
        Mail::fake();
        $school = $this->makeSchool();
        $attempt = $this->submitted($this->studentIn($school), $this->paper());
        $admin = $this->makeSchoolAdmin($school);
        $admin->assignRole('parent');
        $link = ParentSchoolRelationship::create([
            'user_id' => $admin->id, 'school_id' => $school->id,
            'student_user_id' => $attempt->student_user_id, 'status' => 'pending',
        ]);
        $reports = app(ExamReportCardService::class);

        Volt::actingAs($admin)->test('dashboards.school')->call('approveParent', $link->id);
        $this->assertSame(0, $reports->sendFor($attempt));
        Mail::assertNothingSent();

        // A colleague's approval is what opens it.
        Volt::actingAs($this->makeSchoolAdmin($school))->test('dashboards.school')->call('approveParent', $link->id);
        $this->assertSame(1, $reports->sendFor($attempt));
        Mail::assertSent(ExamReportCardMail::class, fn ($mail): bool => $mail->hasTo($admin->email));
    }

    public function test_a_revoked_teacher_invitation_opens_no_papers_or_marks(): void
    {
        $school = $this->makeSchool();
        $attempt = $this->submitted($this->studentIn($school), $this->paper($school));
        $teacher = User::factory()->create(['email' => 'revoked-teacher@example.com']);
        $invitation = Invitation::create([
            'school_id' => $school->id, 'invited_by_user_id' => $this->makeSchoolAdmin($school)->id,
            'email' => $teacher->email, 'role' => 'teacher', 'token' => Invitation::generateToken(), 'status' => 'pending',
        ]);

        $page = Volt::actingAs($teacher)->test('invitations.show', ['token' => $invitation->token]);
        $invitation->update(['status' => 'revoked']);
        $page->call('accept');

        $access = app(ExamAccessService::class);
        $this->assertFalse($access->staffSchoolIds($teacher->fresh()) !== []);
        $this->assertFalse($access->canViewAttempt($teacher->fresh(), $attempt));
    }
}
