<?php

namespace Tests\Feature\Platform;

use App\Models\ParentSchoolRelationship;
use App\Models\SchoolFeedback;
use App\Models\SchoolRatingComponent;
use App\Models\SchoolStaff;
use App\Models\TeacherFeedback;
use App\Models\TeacherRatingComponent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Feature\Platform\Concerns\BuildsSchoolClasses;
use Tests\Feature\Platform\Concerns\SetsUpPlatformData;
use Tests\TestCase;

/** What students and parents say about teachers and the school, and who reads it. */
class RatingsTest extends TestCase
{
    use BuildsSchoolClasses, RefreshDatabase, SetsUpPlatformData;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildClass();
        TeacherRatingComponent::firstOrCreate(['key' => 'explanation'], ['label' => 'Explanation', 'weight' => 10]);
        SchoolRatingComponent::firstOrCreate(['key' => 'transparency'], ['label' => 'Transparency', 'weight' => 10]);
    }

    private function rate(User $by, array $set, ?User $teacher = null)
    {
        $page = Volt::actingAs($by)->test('teacher-feedback.create', ['teacher' => $teacher ?? $this->mathsTeacher]);

        foreach ($set as $key => $value) {
            $page->set($key, $value);
        }

        return $page->call('submit');
    }

    public function test_a_student_finds_and_rates_the_teachers_of_their_class(): void
    {
        $stranger = $this->makeVerifiedTeacher($this->school);
        Volt::actingAs($this->student)->test('feedback.index')->assertSee($this->mathsTeacher->name)->assertSee('Mathematics')->assertSee($this->classTeacher->name)
            ->assertDontSee($stranger->name)->assertSee(route('feedback.create', $this->school));

        $this->actingAs($this->student)->get(route('teacher-feedback.create', $this->mathsTeacher))->assertOk()->assertSee('Explanation')->assertSee('I am afraid to ask questions')->assertSee('1098');
        $this->rate($this->student, [])->assertHasErrors('scores');
        $this->rate($this->student, ['scores.explanation' => '9'])->assertHasErrors('scores.explanation');
        $this->rate($this->student, ['scores.explanation' => '4', 'ticked' => ['i_understand', 'made_up'], 'overallComment' => 'Explains with drawings.'])->assertHasNoErrors()->assertRedirect(route('feedback.index', ['thanks' => 1]));

        $row = TeacherFeedback::sole();
        $this->assertSame([['explanation' => 4], ['i_understand'], 'Explains with drawings.', 'student', true], [$row->dimension_scores, $row->ticked, $row->overall_comment, $row->rater_role, $row->school_may_read]);
    }

    public function test_one_person_has_one_voice_and_can_change_it_for_30_days(): void
    {
        $this->rate($this->student, ['scores.explanation' => '1']);
        $this->rate($this->student, ['scores.explanation' => '5']);
        $this->assertSame([['explanation' => 5]], TeacherFeedback::get()->pluck('dimension_scores')->all());
        $this->travel(31)->days();
        $this->rate($this->student, ['scores.explanation' => '2']);
        $this->assertSame(2, TeacherFeedback::count());
    }

    public function test_a_parent_rates_the_teachers_of_their_child_and_the_school(): void
    {
        $guardian = $this->makeGuardianOf($this->school, $this->student);
        Volt::actingAs($guardian)->test('feedback.index')->assertSee($this->student->name)->assertSee($this->mathsTeacher->name);
        $this->rate($guardian, ['ticked' => ['child_afraid']])->assertHasNoErrors();
        Volt::actingAs($guardian)->test('feedback.create', ['school' => $this->school])->set('scores.transparency', '2')->set('ticked', ['hidden_costs'])->set('overallComment', 'Bus fee went up in June.')->call('submit')->assertHasNoErrors();
        $this->assertSame([['hidden_costs'], 'parent'], [SchoolFeedback::sole()->ticked, SchoolFeedback::sole()->rater_role]);
        $this->assertSame('parent', TeacherFeedback::sole()->rater_role);
    }

    public function test_a_comment_that_names_its_writer_is_stopped(): void
    {
        $this->student->update(['name' => 'Rohan Deshpande']);
        $this->rate($this->student, ['overallComment' => 'I am Rohan and sums are hard.'])->assertHasErrors('overallComment');
        $this->assertSame(0, TeacherFeedback::count());
    }

    public function test_nothing_shows_until_five_people_have_rated_and_then_only_what_several_said(): void
    {
        $people = collect([$this->student])->concat(collect(range(1, 4))->map(fn (): User => $this->enrolNew()));
        $management = fn () => Volt::actingAs($this->admin)->test('feedback.school', ['school' => $this->school]);
        $own = fn () => Volt::actingAs($this->mathsTeacher)->test('feedback.mine');

        foreach ($people->take(4) as $i => $p) {
            $this->rate($p, ['scores.explanation' => '2', 'ticked' => $i < 3 ? ['shouts'] : ['i_enjoy'], 'overallComment' => "Remark {$i}"]);
        }
        $management()->assertSee('Not enough ratings yet')->assertDontSee('Remark')->assertDontSee('2 of 5');
        $own()->assertSee('Not enough ratings yet');

        $this->rate($people[4], ['scores.explanation' => '4', 'overallComment' => 'Remark 4']);
        $management()->assertSee('5 people have rated')->assertSee('2.4 of 5')->assertSee('The teacher shouts or insults students')->assertDontSee('I enjoy learning this subject')->assertSee('Remark 0')->assertSee('Remark 4');
        // A teacher may know the handwriting: they see the figures, not the words.
        $own()->assertSee('2.4 of 5')->assertDontSee('Remark');
        foreach ($people as $p) {
            $management()->assertDontSee($p->name);
        }
    }

    public function test_ratings_given_before_on_another_promise_stay_out_of_the_schools_sight(): void
    {
        foreach (range(1, 6) as $i) {
            TeacherFeedback::create(['teacher_user_id' => $this->mathsTeacher->id, 'school_id' => $this->school->id, 'anonymous_ref' => "old-{$i}", 'rater_role' => 'parent', 'dimension_scores' => ['explanation' => 1], 'overall_comment' => 'Told in confidence', 'submitted_at' => now()]);
        }
        Volt::actingAs($this->admin)->test('feedback.school', ['school' => $this->school])->assertSee('Nobody has rated yet')->assertDontSee('Told in confidence');
    }

    public function test_only_that_schools_management_reads_it_and_nobody_reads_about_themselves(): void
    {
        foreach ([$this->mathsTeacher, $this->student, $this->makeDistrictOfficer($this->school)] as $user) {
            $this->actingAs($user)->get(route('feedback.school', $this->school))->assertForbidden();
        }
        $this->actingAs($this->makeSchoolAdmin($this->makeSchool()))->get(route('feedback.school', $this->school))->assertNotFound();

        // The head also teaches.
        $this->mathsTeacher->assignRole('school_admin');
        SchoolStaff::create(['user_id' => $this->mathsTeacher->id, 'school_id' => $this->school->id, 'designation' => 'Principal']);
        collect(range(1, 5))->each(fn (int $i) => $this->rate($this->enrolNew(), ['overallComment' => "Quiet word {$i}"]));
        Volt::actingAs($this->mathsTeacher)->test('feedback.school', ['school' => $this->school])->assertDontSee('Quiet word');
        Volt::actingAs($this->admin)->test('feedback.school', ['school' => $this->school])->assertSee('Quiet word');
    }

    public function test_a_school_made_account_cannot_rate_because_the_school_could_sign_in_as_the_student(): void
    {
        $this->student->forceFill(['managed_by_school_id' => $this->school->id])->save();
        $this->actingAs($this->student->fresh())->get(route('feedback.index'))->assertRedirect(route('account.own'));
        $this->assertSame(0, ParentSchoolRelationship::where('user_id', $this->student->id)->count());
    }
}
