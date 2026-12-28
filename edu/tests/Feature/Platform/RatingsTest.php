<?php

namespace Tests\Feature\Platform;

use App\Models\SchoolFeedback;
use App\Models\SchoolRatingComponent;
use App\Models\TeacherFeedback;
use App\Models\TeacherRatingComponent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Feature\Platform\Concerns\BuildsSchoolClasses;
use Tests\Feature\Platform\Concerns\SetsUpPlatformData;
use Tests\TestCase;

/** Students and parents rate teachers and the school: what they are asked, and who reads it. */
class RatingsTest extends TestCase
{
    use BuildsSchoolClasses, RefreshDatabase, SetsUpPlatformData;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildClass();
        TeacherRatingComponent::create(['key' => 'explanation', 'label' => 'Explanation', 'weight' => 10]);
        TeacherRatingComponent::create(['key' => 'fairness', 'label' => 'Fairness', 'weight' => 10]);
        SchoolRatingComponent::create(['key' => 'infrastructure', 'label' => 'Infrastructure', 'weight' => 10]);
    }

    private function rate(User $by, array $set = ['scores.explanation' => 4])
    {
        $page = Volt::actingAs($by)->test('teacher-feedback.create', ['teacher' => $this->mathsTeacher]);
        foreach ($set as $k => $v) {
            $page->set($k, $v);
        }

        return $page->call('submit');
    }

    public function test_a_student_finds_their_own_teachers_and_rates_with_feelings_boxes_and_words(): void
    {
        $stranger = $this->makeVerifiedTeacher($this->school);
        $this->actingAs($this->student)->get(route('ratings.index'))->assertOk()->assertSee($this->mathsTeacher->name)->assertSee('Mathematics')
            ->assertSee($this->classTeacher->name)->assertDontSee($stranger->name)->assertSee($this->school->name);
        $this->actingAs($this->student)->get(route('teacher-feedback.create', $this->mathsTeacher))->assertSee('Explains so that I understand')->assertSee('Worried')->assertSee('I can ask questions without fear');

        $this->student->update(['name' => 'Kabir Joshi']);
        $this->rate($this->student, ['scores.explanation' => 4, 'feeling' => 'happy', 'ticked' => ['can_learn', 'too_fast'], 'overallComment' => 'Good teacher but fast. Kabir'])
            ->assertHasNoErrors()->assertRedirect(route('ratings.index'));

        $row = TeacherFeedback::sole();
        $this->assertSame([['explanation' => 4], 'happy', ['can_learn', 'too_fast'], 'Good teacher but fast. [name removed]', 'student'], [$row->dimension_scores, $row->feeling, $row->ticked, $row->overall_comment, $row->rater_role]);
        $this->assertStringNotContainsString((string) $this->student->email, json_encode($row->getAttributes()));
    }

    public function test_nothing_is_filled_in_beforehand_and_an_empty_or_made_up_answer_is_refused(): void
    {
        $this->rate($this->student, [])->assertHasErrors('scores');
        $this->rate($this->student, ['scores.explanation' => 9])->assertHasErrors('scores.explanation');
        $this->rate($this->student, ['ticked' => ['made_up']])->assertHasErrors();
        $this->rate($this->student, ['scores.made_up' => 5])->assertHasErrors('scores');
        $this->assertSame(0, TeacherFeedback::count());
    }

    public function test_one_person_counts_once_a_month(): void
    {
        $this->rate($this->student, ['scores.explanation' => 1]);
        $this->rate($this->student, ['scores.explanation' => 5]);
        $this->assertSame([['explanation' => 5]], TeacherFeedback::pluck('dimension_scores')->all());
        $this->travelTo('2027-01-05 10:00:00');
        $this->rate($this->student, ['scores.explanation' => 3]);
        $this->assertSame(2, TeacherFeedback::count());
    }

    public function test_a_parent_rates_their_childs_teachers_and_the_school(): void
    {
        $guardian = $this->makeGuardianOf($this->school, $this->student);
        $this->actingAs($guardian)->get(route('ratings.index'))->assertSee($this->student->name)->assertSee($this->mathsTeacher->name);
        $this->rate($guardian, ['scores.fairness' => 2])->assertHasNoErrors();
        Volt::actingAs($guardian)->test('feedback.create', ['school' => $this->school])->assertSee('Toilets are not clean')->set('scores.infrastructure', 2)->set('ticked', ['toilets'])->set('feeling', 'okay')->call('submit')->assertHasNoErrors();

        $this->assertSame(['parent', 'parent'], [TeacherFeedback::sole()->rater_role, SchoolFeedback::sole()->rater_role]);
        $this->assertSame(['toilets'], SchoolFeedback::sole()->ticked);
    }

    public function test_the_teacher_reads_it_only_when_five_people_have_answered_and_never_who(): void
    {
        $raters = [$this->student, ...array_map(fn () => $this->enrolNew(), range(1, 4))];
        foreach (array_slice($raters, 0, 4) as $s) {
            $this->rate($s, ['scores.explanation' => 2, 'feeling' => 'worried', 'overallComment' => 'Please go slower.']);
        }
        $page = fn (User $u) => $this->actingAs($u)->get(route('ratings.received'));
        $page($this->mathsTeacher)->assertOk()->assertSee('at least 5 people')->assertDontSee('Please go slower.');

        $this->rate($raters[4], ['scores.explanation' => 4, 'ticked' => ['too_fast']]);
        $page($this->mathsTeacher)->assertSee('5 people')->assertSee('2.4')->assertSee('Worried: 4')->assertSee('The teacher goes too fast')->assertSee('Please go slower.')->assertDontSee('ANON-');
        $page($this->classTeacher)->assertDontSee('Please go slower.');
        // School management reads what is said of the school, not of a teacher.
        $page($this->admin)->assertOk()->assertSee($this->school->name)->assertDontSee('Please go slower.');
        $page($this->student)->assertForbidden();
    }

    public function test_a_frightened_student_is_shown_where_help_is(): void
    {
        $this->rate($this->student, ['feeling' => 'scared']);
        $this->actingAs($this->student)->get(route('ratings.index'))->assertSee('1098')->assertSee(route('safeguarding.report', $this->school));
        $this->rate($this->student, ['feeling' => 'happy']);
        $this->actingAs($this->student)->get(route('ratings.index'))->assertDontSee('Tell the child safety team');
    }

    public function test_every_student_rates_with_a_school_made_sign_in_too_and_cannot_read_it_back(): void
    {
        $this->student->forceFill(['managed_by_school_id' => $this->school->id])->save();
        $this->actingAs($this->student)->get(route('ratings.index'))->assertOk()->assertDontSee(route('complaints.create'));
        $this->rate($this->student->fresh(), ['scores.explanation' => 2, 'overallComment' => 'Shouts a lot.'])->assertHasNoErrors();
        $this->actingAs($this->student)->get(route('teacher-feedback.create', $this->mathsTeacher))->assertOk()->assertDontSee('Shouts a lot.');
    }
}
