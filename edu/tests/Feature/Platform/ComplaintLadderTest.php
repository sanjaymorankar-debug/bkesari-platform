<?php

namespace Tests\Feature\Platform;

use App\Mail\ComplaintReachedMail;
use App\Models\AnonymousIdentity;
use App\Models\Complaint;
use App\Models\IdentityAccessLog;
use App\Models\OfficerJurisdiction;
use App\Models\ParentSchoolRelationship;
use App\Models\School;
use App\Models\SchoolStaff;
use App\Models\User;
use App\Services\ComplaintLadder;
use App\Support\PersonalDetails;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Volt\Volt;
use Spatie\Permission\Models\Role;
use Tests\Feature\Platform\Concerns\AssertsAnonymityInvariants;
use Tests\Feature\Platform\Concerns\SetsUpPlatformData;
use Tests\TestCase;

/** A complaint's way up through four authorities, two of the state and two of the centre. */
class ComplaintLadderTest extends TestCase
{
    use AssertsAnonymityInvariants, RefreshDatabase, SetsUpPlatformData;

    private School $school;

    private User $parent;

    /** @var array<int, User> level => officer */
    private array $officers = [];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->travelTo('2026-12-16 10:00:00');
        $this->school = $this->makeSchool();
        $this->parent = $this->makeVerifiedParent($this->school);
        $this->parent->update(['name' => 'Sunita Deshmukh']);
        Role::findOrCreate('central_vigilance');
    }

    private function appoint(int ...$levels): void
    {
        foreach ($levels as $level) {
            $this->officers[$level] = match ($level) {
                1 => $this->makeDistrictOfficer($this->school), 2 => $this->makeStateOfficer($this->school),
                3 => User::factory()->create()->assignRole('national_admin'), 4 => User::factory()->create()->assignRole('central_vigilance'),
            };
        }
    }

    private function complain(string $severity = 'medium', string $text = 'The drinking water tank has not been cleaned since the rains.', bool $tellSchool = false): Complaint
    {
        Volt::actingAs($this->parent)->test('complaints.create')->set('schoolId', (string) $this->school->id)->set('complaintCategoryId', (string) $this->makeCategory()->id)
            ->set('subject', 'Water tank')->set('description', $text)->set('severity', $severity)->set('tellSchool', $tellSchool)->call('submit')->assertHasNoErrors()->assertRedirect();

        return Complaint::latest('id')->firstOrFail();
    }

    private function show(User $user, Complaint $complaint)
    {
        return Volt::actingAs($user)->test('complaints.show', ['complaint' => $complaint->fresh()]);
    }

    /** @return list<string> */
    private function mailTo(User $user): array
    {
        return Mail::sent(ComplaintReachedMail::class, fn ($m): bool => $m->hasTo($user->email))->map(fn ($m): string => $m->envelope()->subject)->values()->all();
    }

    public function test_it_goes_straight_to_the_district_officer_with_a_copy_to_vigilance_and_not_to_the_school(): void
    {
        $this->appoint(1, 2, 3, 4);
        $principal = $this->makeSchoolAdmin($this->school);
        $complaint = $this->complain();

        $this->assertSame([1, '2026-12-31', 'submitted'], [$complaint->level, $complaint->level_due_at->toDateString(), $complaint->status]);
        $this->assertSame(["Action needed: complaint {$complaint->complaint_number}"], $this->mailTo($this->officers[1]));
        $this->assertSame(["Copy for review: complaint {$complaint->complaint_number}"], $this->mailTo($this->officers[4]));
        $this->assertSame([[], []], [$this->mailTo($this->officers[2]), $this->mailTo($this->officers[3])]);

        $this->actingAs($principal)->get(route('complaints.show', $complaint))->assertForbidden();
        $this->actingAs($principal)->get(route('dashboard.school'))->assertDontSee($complaint->complaint_number);
        $this->assertSame(0, $principal->notifications()->count());
        foreach ($this->officers as $officer) {
            $this->actingAs($officer)->get(route('complaints.show', $complaint))->assertOk()->assertSee('anonymous verified parent');
        }
    }

    public function test_nobody_on_the_way_can_tell_who_complained(): void
    {
        $this->appoint(1, 4);
        $child = $this->makeVerifiedStudent($this->school);
        $child->update(['name' => 'Rohan Deshmukh']);
        ParentSchoolRelationship::where('user_id', $this->parent->id)->sole()->update(['student_user_id' => $child->id]);
        $complaint = $this->complain(text: "My son Rohan drank it and was ill. Call me on 98765 43210 or sunita.d@example.com. Sunita Deshmukh\nThe tank is dirty.");
        $ref = AnonymousIdentity::where('user_id', $this->parent->id)->value('anonymous_ref');

        foreach ([1, 4] as $level) {
            $html = $this->show($this->officers[$level], $complaint)->assertDontSee('Reveal Submitter Identity')->html();
            foreach (['Sunita', 'Deshmukh', 'Rohan', '98765', 'sunita.d', $ref, $this->parent->email] as $clue) {
                $this->assertStringNotContainsStringIgnoringCase($clue, $html, "level {$level}: {$clue}");
            }
            $this->assertStringContainsString('The tank is dirty.', $html);
        }

        foreach (Mail::sent(ComplaintReachedMail::class) as $mail) {
            $body = $mail->render();
            $this->assertStringContainsString('Anonymous verified parent', $body);
            foreach (['Sunita', 'Rohan', $ref, 'drank it', 'tank is dirty'] as $private) {
                $this->assertStringNotContainsString($private, $body, 'an email carries the case, not the person nor their words');
            }
        }

        $this->show($this->officers[1], $complaint)->set('identityReason', 'I would like to know who it is.')->call('revealIdentity')->assertForbidden();
        $this->assertSame(0, IdentityAccessLog::count());
        $this->assertNoRowNamesASubmitterBesideTheirOwnAnonymousRecord();
    }

    public function test_the_family_can_be_reached_only_for_a_childs_safety_and_vigilance_hears_of_it(): void
    {
        $this->appoint(1, 4);
        $complaint = $this->complain();
        $complaint->update(['is_child_safety_flag' => true]);

        $this->show($this->officers[1], $complaint)->set('identityReason', 'The police need the family today.')->call('revealIdentity')->assertSet('revealedName', 'Sunita Deshmukh');
        $this->assertStringContainsString('The police need the family today.', $this->officers[4]->notifications()->get()->pluck('data.message')->implode('|'));
        $this->show($this->officers[4], $complaint)->set('identityReason', 'We would like to know too.')->call('revealIdentity')->assertForbidden();
    }

    public function test_it_climbs_to_each_authority_when_the_last_date_passes(): void
    {
        $this->appoint(1, 2, 3, 4);
        $complaint = $this->complain('high');

        foreach ([['2026-12-23 09:59:00', 1], ['2026-12-23 10:01:00', 2], ['2026-12-30 10:02:00', 3], ['2027-01-06 10:03:00', 4], ['2027-01-13 10:04:00', 4]] as [$at, $level]) {
            $this->travelTo($at);
            $this->artisan('complaints:escalate')->assertSuccessful();
            $this->artisan('complaints:escalate')->assertSuccessful();
            $this->assertSame($level, $complaint->refresh()->level, $at);
        }

        $this->assertSame(['time', 'time', 'time', 'time', null], $complaint->steps->pluck('left_because')->all());
        $this->assertCount(1, $this->mailTo($this->officers[2]));
        $this->assertSame('escalated', $complaint->status);
        $this->show($this->parent, $complaint)->assertSee('the last date passed')->assertSee('Did not write what was done.');
    }

    public function test_an_officers_answer_goes_to_the_submitter_who_decides_whether_it_is_solved(): void
    {
        $this->appoint(1, 2, 4);
        $complaint = $this->complain();

        $this->show($this->officers[1], $complaint)->set('officerAction', 'Visited the school today.')->call('act', false)->assertHasNoErrors();
        $this->assertSame('investigating', $complaint->refresh()->status);
        $this->show($this->officers[1], $complaint)->set('officerAction', 'The tank is cleaned and tested.')->call('act', true)->assertHasNoErrors();
        $this->assertSame('action_taken', $complaint->refresh()->status);

        // Waiting for the parent is not the officer being late.
        $this->travelTo('2027-02-01 10:00:00');
        $this->artisan('complaints:escalate');
        $this->assertSame(1, $complaint->refresh()->level);

        $this->show($this->parent, $complaint)->assertSee('The tank is cleaned and tested.')->set('confirmChoice', 'no')->call('confirmResolution');
        $this->assertSame([2, 'escalated'], [$complaint->refresh()->level, $complaint->status]);
        $this->show($this->officers[1], $complaint)->set('officerAction', 'One more thing from the district.')->call('act', true)->assertForbidden();

        $this->show($this->officers[2], $complaint)->set('officerAction', 'A new tank is fitted now.')->call('act', true);
        $this->show($this->parent, $complaint)->set('confirmChoice', 'yes')->call('confirmResolution');
        $this->assertSame('resolved', $complaint->refresh()->status);
        $this->assertNoRowNamesASubmitterBesideTheirOwnAnonymousRecord();
    }

    public function test_vigilance_reviews_every_officer_and_can_send_it_up(): void
    {
        $this->appoint(1, 2, 4);
        $complaint = $this->complain();
        $this->show($this->officers[1], $complaint)->set('officerAction', 'I called the school and it is fine.')->call('act', true);
        $step = $complaint->steps()->sole();
        $this->assertStringContainsString('Please review it', $this->officers[4]->notifications()->get()->pluck('data.message')->implode('|'));

        $this->show($this->officers[1], $complaint)->call('review', $step->id, true)->assertForbidden();
        $this->show($this->officers[4], $complaint)->call('review', $step->id, false)->assertHasErrors('reviewNote');
        $this->show($this->officers[4], $complaint)->set('reviewNote', 'A phone call is not an inspection.')->call('review', $step->id, false)->assertHasNoErrors();

        $this->assertSame([2, 'escalated', 'not_enough', 'vigilance'], [$complaint->refresh()->level, $complaint->status, $step->refresh()->review, $step->left_because]);
        $this->show($this->parent, $complaint)->assertSee('A phone call is not an inspection.')->assertSee('the vigilance team was not satisfied');
    }

    public function test_a_level_with_nobody_is_passed_over_and_recorded(): void
    {
        $this->appoint(3, 4);
        $complaint = $this->complain();

        $this->assertSame(3, $complaint->level);
        $this->assertSame(['nobody', 'nobody', null], $complaint->steps->pluck('left_because')->all());
        $this->assertCount(1, $this->mailTo($this->officers[3]));
        $this->show($this->parent, $complaint)->assertSee('Nobody was appointed');
    }

    public function test_with_no_officers_at_all_it_waits_and_goes_to_the_first_one_appointed(): void
    {
        $admin = User::factory()->create()->assignRole('system_admin');
        $complaint = $this->complain();
        $this->assertSame([1, 0], [$complaint->level, $complaint->steps->sole()->officers]);
        $this->assertStringContainsString('has nobody to go to', $admin->notifications()->first()->data['message']);

        $this->travelTo('2027-03-01 10:00:00');
        $this->artisan('complaints:escalate');
        $this->assertSame(1, $complaint->refresh()->level);

        $person = User::factory()->create();
        Volt::actingAs($admin)->test('admin.officers')->set('email', $person->email)->set('level', '1')->call('appoint')->assertHasErrors('district')
            ->set('district', (string) $this->school->district_id)->call('appoint')->assertHasNoErrors()->assertSee('1 waiting complaints went to officers');
        $this->assertTrue(app(ComplaintLadder::class)->canAct($person->fresh(), $complaint->refresh()));
        $this->assertCount(1, $this->mailTo($person));
        $this->assertSame('2027-03-16', $complaint->level_due_at->toDateString());
    }

    public function test_nobody_decides_their_own_complaint_or_one_about_their_own_school(): void
    {
        $this->appoint(1);
        $ladder = app(ComplaintLadder::class);
        SchoolStaff::create(['user_id' => $this->officers[1]->id, 'school_id' => $this->school->id, 'designation' => 'Clerk']);
        $complaint = $this->complain();
        $this->assertFalse($ladder->canAct($this->officers[1], $complaint));

        $this->parent->assignRole('central_vigilance');
        $this->assertFalse($ladder->canReview($this->parent->fresh(), $complaint));
        $this->assertNoRowNamesASubmitterBesideTheirOwnAnonymousRecord();
    }

    public function test_an_officer_can_ask_the_school_which_then_sees_the_complaint_but_not_the_person(): void
    {
        $this->appoint(1);
        $principal = $this->makeSchoolAdmin($this->school);
        $complaint = $this->complain();
        $this->show($this->officers[1], $complaint)->call('askSchool')->assertHasNoErrors();

        $this->show($principal, $complaint)->assertSee('Water tank')->assertDontSee('Sunita')->set('responseMessage', 'The tank is cleaned every month.')->call('respond')->assertHasNoErrors();
        $this->assertStringContainsString('Please answer', $principal->notifications()->first()->data['message']);

        $told = $this->complain(tellSchool: true);
        $this->actingAs($principal)->get(route('complaints.show', $told))->assertOk();
    }

    public function test_each_authority_has_its_own_list(): void
    {
        $this->appoint(1, 2, 3, 4);
        $complaint = $this->complain();
        $elsewhere = $this->makeSchool();
        $other = $this->makeDistrictOfficer($elsewhere);

        $this->actingAs($this->officers[1])->get(route('complaints.queue'))->assertOk()->assertSee($complaint->complaint_number);
        $this->actingAs($other)->get(route('complaints.queue'))->assertOk()->assertDontSee($complaint->complaint_number);
        $this->actingAs($this->officers[2])->get(route('complaints.queue'))->assertDontSee($complaint->complaint_number);
        $this->actingAs($this->officers[4])->get(route('complaints.queue', ['show' => 'all']))->assertSee($complaint->complaint_number);
        $this->actingAs($this->officers[4])->get(route('dashboard'))->assertRedirect(route('complaints.queue'));

        foreach ([$this->parent, $this->makeSchoolAdmin($this->school), $this->makeVerifiedTeacher($this->school)] as $nobody) {
            $this->actingAs($nobody)->get(route('complaints.queue'))->assertForbidden();
            $this->actingAs($nobody)->get(route('admin.officers'))->assertForbidden();
        }
    }

    public function test_ending_an_appointment_ends_the_access(): void
    {
        $this->appoint(1);
        $complaint = $this->complain();
        $admin = User::factory()->create()->assignRole('system_admin');
        Volt::actingAs($admin)->test('admin.officers')->call('end', $this->officers[1]->id, 1, $this->school->district_id)->assertHasNoErrors();

        $this->assertSame(0, OfficerJurisdiction::where('user_id', $this->officers[1]->id)->count());
        $this->actingAs($this->officers[1]->fresh())->get(route('complaints.show', $complaint))->assertForbidden();
    }

    public function test_names_are_taken_out_whole_and_ordinary_words_stay(): void
    {
        $this->parent->update(['name' => 'Om Asha Patil']);
        $clean = fn (string $t): string => PersonalDetails::removeFrom($t, $this->parent->fresh());

        $this->assertSame('I am [name removed].', $clean('I am Om Asha Patil.'));
        $this->assertSame('Ashamed of the toilets, room 12, year 2026', $clean('Ashamed of the toilets, room 12, year 2026'));
        $this->assertSame('[name removed] here, +91', $clean('asha here, +91'));
        $this->assertSame('Call [phone number removed] now', $clean('Call +91 98765-43210 now'));
    }
}
