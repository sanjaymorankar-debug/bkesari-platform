<?php

namespace Tests\Feature\Platform;

use App\Mail\ComplaintOfficerMail;
use App\Models\Appeal;
use App\Models\Complaint;
use App\Models\ComplaintCategory;
use App\Models\ComplaintMail;
use App\Models\ParentSchoolRelationship;
use App\Models\School;
use App\Models\TeacherSchoolRelationship;
use App\Models\User;
use App\Notifications\ComplaintStatusChanged;
use App\Services\ComplaintRouteService;
use App\Services\SchoolImprovementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Volt\Volt;
use Tests\Feature\Platform\Concerns\SetsUpPlatformData;
use Tests\TestCase;

/** A complaint's way through four authorities (ComplaintRouteService). */
class ComplaintRouteTest extends TestCase
{
    use RefreshDatabase, SetsUpPlatformData;

    private School $school;

    private User $parent;

    private User $district;

    private User $state;

    private User $central;

    private User $vigilance;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-16 10:00:00');
        $this->school = $this->makeSchool()->refresh();
        $this->parent = $this->makeVerifiedParent($this->school);
        $this->parent->update(['name' => 'Sunita Kulkarni', 'email' => 'sunita.k@example.com']);
        $this->district = $this->makeDistrictOfficer($this->school);
        $this->state = $this->makeStateOfficer($this->school);
        $this->central = User::factory()->create()->assignRole('national_admin');
        $this->vigilance = User::factory()->create()->assignRole('vigilance_officer');
    }

    private function complain(array $with = [], ?User $by = null, ?ComplaintCategory $category = null)
    {
        $page = Volt::actingAs($by ?? $this->parent)->test('complaints.create')->set('schoolId', (string) $this->school->id)
            ->set('complaintCategoryId', (string) ($category ?? $this->makeCategory())->id)->set('subject', 'No receipt')
            ->set('description', 'The term fee was paid three weeks ago and nobody gives a receipt.');

        foreach ($with as $key => $value) {
            $page->set($key, $value);
        }

        return $page->call('submit');
    }

    private function made(array $with = []): Complaint
    {
        $this->complain($with)->assertHasNoErrors();

        return Complaint::latest('id')->firstOrFail();
    }

    private function act(User $officer, Complaint $c, string $kind = 'action')
    {
        return Volt::actingAs($officer)->test('complaints.show', ['complaint' => $c->fresh()])->set('officerNote', 'We visited the school and checked the books.')->call('officerAct', $kind);
    }

    private function answer(Complaint $c, string $answer): void
    {
        Volt::actingAs($this->parent)->test('complaints.show', ['complaint' => $c->fresh()])->set('confirmChoice', $answer)->call('confirmResolution')->assertHasNoErrors();
    }

    /** @return list<string> who has an email waiting or sent, in order */
    private function mailed(string $starts = ''): array
    {
        return ComplaintMail::where('subject', 'like', $starts.'%')->orderBy('id')->with('officer')->get()->map(fn (ComplaintMail $m): string => $m->officer->email)->all();
    }

    public function test_a_new_complaint_goes_to_the_district_officer_with_a_copy_to_vigilance(): void
    {
        Mail::fake();
        $c = $this->made();

        $this->assertSame([1, '2026-12-23 10:00:00', false], [$c->level, $c->level_due_at->toDateTimeString(), $c->hidden_from_school]);
        $this->assertSame([$this->district->email], $this->mailed('New complaint'));
        // The app's clock, not the database's, which may be in another time zone.
        $this->assertSame(['2026-12-16 10:00:00', '2026-12-16 10:00:00'], [$c->steps()->first()->created_at->toDateTimeString(), $c->statusHistory()->first()->created_at->toDateTimeString()]);
        $this->assertSame([$this->vigilance->email], $this->mailed('Copy of a new complaint'));
        Mail::assertNothingSent();

        $this->assertSame(2, app(ComplaintRouteService::class)->sweep()['sent']);
        app(ComplaintRouteService::class)->sweep();
        Mail::assertSentCount(2);
        Mail::assertSent(ComplaintOfficerMail::class, function (ComplaintOfficerMail $mail) use ($c): bool {
            $text = $mail->render();
            $this->assertStringContainsString($c->complaint_number, $text);
            $this->assertStringContainsString('nobody gives a receipt', $text);
            foreach ([$this->parent->name, 'Sunita', 'Kulkarni', $this->parent->email, $c->anonymous_ref] as $secret) {
                $this->assertStringNotContainsString($secret, $text.$mail->envelope()->subject);
            }

            return true;
        });
    }

    public function test_an_authority_that_does_not_act_loses_it_to_the_next_until_the_fourth(): void
    {
        $c = $this->made();
        $route = app(ComplaintRouteService::class);

        foreach ([[2, $this->state, '2026-12-23 10:01:00'], [3, $this->central, '2026-12-30 10:02:00'], [4, $this->vigilance, '2027-01-06 10:03:00']] as [$level, $officer, $when]) {
            $this->travelTo($when);
            $this->assertSame(1, $route->sweep()['moved']);
            $this->assertSame(0, $route->sweep()['moved'], 'once');
            $this->assertSame([$level, 'escalated'], [$c->refresh()->level, $c->status]);
            $this->assertSame([$officer->email], array_slice($this->mailed('Complaint moved up to you'), -1));
        }

        // The last one keeps it and is reminded, for ever.
        $this->travelTo('2027-01-13 10:04:00');
        $route->sweep();
        $this->assertSame(4, $c->refresh()->level);
        $this->assertSame('2027-01-20 10:04:00', $c->level_due_at->toDateTimeString());
        $this->assertSame([$this->vigilance->email], $this->mailed('Still not solved'));

        $page = Volt::actingAs($this->parent)->test('complaints.show', ['complaint' => $c])->assertSee('did not act in time');
        foreach (ComplaintRouteService::LEVELS as $name) {
            $page->assertSee($name);
        }
    }

    public function test_an_action_stops_the_clock_and_only_the_person_who_complained_ends_it(): void
    {
        $c = $this->made();
        $this->act($this->district, $c, 'investigating')->assertHasNoErrors();
        $this->assertNotNull($c->refresh()->level_due_at, 'looking into it stops nothing');

        $this->act($this->district, $c)->assertHasNoErrors();
        $this->assertSame([null, 'action_taken'], [$c->refresh()->level_due_at, $c->status]);
        $this->assertSame([$this->vigilance->email], $this->mailed('District education officer took action'));
        $this->assertStringContainsString('say whether it is solved', $this->parent->notifications()->where('type', ComplaintStatusChanged::class)->latest('id')->get()->pluck('data.message')->join(' '));

        $this->travel(60)->days();
        app(ComplaintRouteService::class)->sweep();
        $this->assertSame(1, $c->refresh()->level);

        $this->answer($c, 'no');
        $this->assertSame([2, 'escalated'], [$c->refresh()->level, $c->status]);

        $this->act($this->state, $c);
        $this->answer($c, 'yes');
        $this->assertSame([2, 'resolved', null], [$c->refresh()->level, $c->status, $c->level_due_at]);
        $this->assertNotNull($c->resolved_at);
        $this->act($this->state, $c)->assertForbidden();
    }

    public function test_a_no_to_the_schools_answer_keeps_it_with_the_officer_who_has_not_acted(): void
    {
        $c = $this->made();
        Volt::actingAs($this->makeSchoolAdmin($this->school))->test('complaints.show', ['complaint' => $c])->set('responseMessage', 'The receipt is ready now.')->call('markResolutionProposed');
        $this->assertNotNull($c->refresh()->level_due_at, 'the school cannot stop the clock');
        $this->answer($c, 'no');
        $this->assertSame([1, 'escalated'], [$c->refresh()->level, $c->status]);
        $this->assertSame([$this->district->email], $this->mailed('Not solved by the school'));
    }

    public function test_vigilance_can_move_it_up_when_the_action_is_not_enough(): void
    {
        $c = $this->made();
        $this->act($this->district, $c);
        $review = fn (User $u, bool $enough) => Volt::actingAs($u)->test('complaints.show', ['complaint' => $c->fresh()])->set('reviewNote', 'The books were not checked at all.')->call('vigilanceReview', $enough);

        $review($this->district, false)->assertForbidden();
        $review($this->vigilance, true)->assertHasNoErrors();
        $this->assertSame(1, $c->refresh()->level);
        $review($this->vigilance, false)->assertHasNoErrors();
        $this->assertSame(2, $c->refresh()->level);

        // What vigilance thinks of an officer stays among the authorities.
        Volt::actingAs($this->parent)->test('complaints.show', ['complaint' => $c])->assertDontSee('not checked at all')->assertSee('checked the books');
        Volt::actingAs($this->state)->test('complaints.show', ['complaint' => $c])->assertSee('not checked at all');
    }

    public function test_only_the_authority_that_has_it_or_one_above_can_act(): void
    {
        $c = $this->made();
        $otherDistrict = $this->makeDistrictOfficer($this->makeSchool());
        $this->act($this->makeSchoolAdmin($this->school), $c)->assertForbidden();
        Volt::actingAs($otherDistrict)->test('complaints.show', ['complaint' => $c])->assertStatus($otherDistrict->can('view', $c) ? 200 : 403);

        $this->act($this->central, $c)->assertHasNoErrors();
        $this->assertSame(3, $c->refresh()->level, 'whoever acts from above takes it over');
        $this->act($this->district, $c)->assertForbidden();
        $this->act($this->state, $c)->assertForbidden();
    }

    public function test_nobody_from_the_school_or_who_complained_is_the_officer(): void
    {
        $this->makeSchoolAdmin($this->school);
        // The district officer also teaches at this very school.
        TeacherSchoolRelationship::create(['user_id' => $this->district->id, 'school_id' => $this->school->id, 'status' => 'verified']);
        // The state officer is the parent who complains.
        $this->state->assignRole('parent');
        ParentSchoolRelationship::create(['user_id' => $this->state->id, 'school_id' => $this->school->id, 'status' => 'verified']);
        $this->complain(by: $this->state)->assertHasNoErrors();
        $c = Complaint::sole();

        $this->assertSame(3, $c->level, 'neither can sit on it');
        $this->assertNotContains($this->state->email, $this->mailed());
        $this->assertNotContains($this->district->email, $this->mailed());
        $this->assertSame([], $c->steps()->whereNotNull('officer_user_id')->pluck('id')->all());
    }

    public function test_a_complaint_can_be_kept_from_the_school(): void
    {
        $admin = $this->makeSchoolAdmin($this->school);
        $c = $this->made(['hideFromSchool' => true]);
        $open = $this->made();

        $this->assertFalse($admin->can('view', $c));
        $this->assertFalse($admin->can('respond', $c));
        $this->assertTrue($admin->can('view', $open));
        $this->assertTrue($this->district->can('view', $c));
        Volt::actingAs($admin)->test('dashboards.school')->assertViewHas('complaints', fn ($list): bool => $list->pluck('id')->all() === [$open->id]);
        $this->act($this->district, $c);
        $this->answer($c, 'no');
        $this->assertSame(0, $admin->notifications()->count());
        // Nor in the public figures, where the school would see one more than it knows of.
        $this->assertSame([1.0], array_column(app(SchoolImprovementService::class)->trends($this->school->id)['complaint_volume']['points'], 'value'));
        // The school sees where an open one stands, not what an authority wrote.
        $this->act($this->district, $open);
        Volt::actingAs($admin)->test('complaints.show', ['complaint' => $open->fresh()])->assertSee('Has acted')->assertDontSee('We visited the school');
    }

    public function test_no_officer_sees_the_reference_that_links_a_persons_complaints(): void
    {
        $c = $this->made();
        foreach ([$this->district, $this->state, $this->central, $this->vigilance] as $officer) {
            Volt::actingAs($officer)->test('complaints.show', ['complaint' => $c])->assertSee('Submitted by a verified parent')->assertDontSee($c->anonymous_ref);
        }
        Volt::actingAs($this->parent)->test('complaints.show', ['complaint' => $c])->assertSee($c->anonymous_ref);

        $appeal = Appeal::create(['complaint_id' => $c->id, 'district_id' => $c->district_id, 'state_id' => $c->state_id, 'anonymous_ref' => $c->anonymous_ref, 'reason' => 'Not solved.', 'status' => 'submitted']);
        Volt::actingAs($this->state)->test('appeals.show', ['appeal' => $appeal])->assertOk()->assertDontSee($c->anonymous_ref);
    }

    public function test_a_text_that_shows_who_wrote_it_is_stopped_first(): void
    {
        $child = $this->makeVerifiedStudent($this->school);
        $child->update(['name' => 'Aarohi Kulkarni']);
        $this->parent->update(['mobile' => '9876543210']);
        ParentSchoolRelationship::where('user_id', $this->parent->id)->update(['student_user_id' => $child->id]);

        foreach (['My daughter Aarohi was sent home without a reason.', 'Please call me on 98765 43210 about this fee receipt.', 'Write to SUNITA.K@example.com with the answer please.'] as $text) {
            $this->complain(['description' => $text])->assertHasErrors('description');
        }
        $this->assertSame(0, Complaint::count());
        $this->complain(['description' => 'My daughter Aarohi was sent home without a reason.', 'sendAsItIs' => true])->assertHasNoErrors();
        $this->assertSame(1, Complaint::count());
    }

    public function test_the_name_can_be_asked_for_only_when_a_child_may_be_in_danger(): void
    {
        $c = $this->made();
        $ask = fn (Complaint $x) => Volt::actingAs($this->district)->test('complaints.show', ['complaint' => $x])->set('identityReason', 'We need to reach the family today.')->call('revealIdentity');
        $ask($c)->assertForbidden();
        $c->forceFill(['is_child_safety_flag' => true])->save();
        $ask($c->fresh())->assertSee('Sunita Kulkarni');
        Volt::actingAs($this->vigilance)->test('complaints.show', ['complaint' => $c])->assertDontSee('Reveal Submitter Identity');
    }

    public function test_the_desk_lists_what_each_officer_may_read(): void
    {
        $c = $this->made();
        $other = $this->makeSchool();
        $stranger = $this->makeDistrictOfficer($other);
        $sees = fn (User $u, string $show): bool => Volt::actingAs($u)->test('complaints.desk')->set('show', $show)->viewData('complaints')->contains('id', $c->id);

        $this->assertTrue($sees($this->district, 'mine'));
        $this->assertFalse($sees($this->state, 'mine'));
        $this->assertTrue($sees($this->state, 'open'));
        $this->assertTrue($sees($this->vigilance, 'open'));
        $this->assertSame($other->district_id === $this->school->district_id, $sees($stranger, 'open'));
        $this->actingAs($this->parent)->get(route('complaints.desk'))->assertForbidden();
        $this->actingAs($this->vigilance)->get(route('dashboard'))->assertRedirect(route('complaints.desk'));
        $this->actingAs($this->vigilance)->get(route('complaints.desk'))->assertOk()->assertSee('Complaints');
    }

    public function test_the_admin_appoints_officers_who_hold_one_level_and_work_at_no_school(): void
    {
        $admin = User::factory()->create()->assignRole('system_admin');
        $new = User::factory()->create(['email' => 'deo@example.gov.in']);
        $page = fn () => Volt::actingAs($admin)->test('admin.officers');

        $page()->set('email', 'nobody@example.com')->set('level', '4')->call('appoint')->assertHasErrors('email');
        $page()->set('email', $this->makeVerifiedTeacher($this->school)->email)->set('level', '4')->call('appoint')->assertHasErrors('email');
        $page()->set('email', $this->district->email)->set('level', '4')->call('appoint')->assertHasErrors('email');
        $page()->set('email', 'DEO@example.gov.in')->set('level', '1')->call('appoint')->assertHasErrors('districtId');
        $page()->set('email', 'DEO@example.gov.in')->set('level', '1')->set('districtId', (string) $this->school->district_id)->call('appoint')->assertHasNoErrors()->assertSee('deo@example.gov.in');

        $c = $this->made();
        $this->assertTrue(app(ComplaintRouteService::class)->mayAct($new->fresh(), $c));
        $page()->call('dismiss', $new->id, 1, $new->officerJurisdictions()->sole()->id);
        $this->assertFalse($new->fresh()->hasRole('district_officer'));
        Volt::actingAs($this->district)->test('admin.officers')->call('appoint');
        $this->actingAs($this->district)->get(route('admin.officers'))->assertForbidden();
    }

    public function test_child_safety_has_two_days_and_a_failed_email_is_tried_again(): void
    {
        $c = $this->made(['severity' => 'low']);
        $this->assertSame(10.0, round(now()->diffInDays($c->level_due_at)));
        $c->forceFill(['is_child_safety_flag' => true])->save();
        app(ComplaintRouteService::class)->open($c);
        $this->assertSame(2.0, round(now()->diffInDays($c->refresh()->level_due_at)));

        Mail::shouldReceive('to')->andThrow(new \RuntimeException('no mail'));
        for ($i = 0; $i < 7; $i++) {
            app(ComplaintRouteService::class)->sweep();
        }
        $this->assertSame([5], ComplaintMail::pluck('tries')->unique()->values()->all());
    }
}
