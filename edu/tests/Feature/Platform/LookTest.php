<?php

namespace Tests\Feature\Platform;

use App\Models\ClassEnrolment;
use App\Models\ParentSchoolRelationship;
use App\Models\TeacherSchoolRelationship;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\SchoolClassService;
use App\Services\TimetableService;
use App\Support\Look;
use App\Support\Menu;
use App\Support\SubjectIcon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Feature\Platform\Concerns\BuildsSchoolClasses;
use Tests\Feature\Platform\Concerns\SetsUpPlatformData;
use Tests\TestCase;

/** The five looks: who gets which, what their menu holds, and their home screens. */
class LookTest extends TestCase
{
    use BuildsSchoolClasses, RefreshDatabase, SetsUpPlatformData;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildClass();
    }

    private function bar(string $html): string
    {
        return preg_match('/<nav class="k-bottomnav.*?<\/nav>/s', $html, $m) ? $m[0] : '';
    }

    /** @return list<string> every link in this user's menu */
    private function links(User $user): array
    {
        $this->actingAs($user);
        $menu = Menu::for($user->fresh());

        return collect([$menu['main'], ...array_values($menu['more'])])->flatten(1)->pluck('href')->all();
    }

    public function test_the_class_name_decides_the_look(): void
    {
        $looks = ['Nursery' => 'little', 'Jr KG' => 'little', '1' => 'little', 'Class 3' => 'little', '4' => 'explorer', 'VII' => 'explorer', '8' => 'teen', '12' => 'teen', '' => null, 'Lotus' => null];

        foreach ($looks as $class => $look) {
            $this->assertSame($look, Look::forClass((string) $class), "class {$class}");
        }
    }

    public function test_the_look_follows_a_student_to_the_next_class(): void
    {
        $this->assertSame('teen', Look::forStudent($this->student));

        $three = app(SchoolClassService::class)->addClass($this->admin, $this->class->year, '3', 'A', 40);
        app(SchoolClassService::class)->enrol($this->admin, $three, $this->student->id);
        $this->assertSame('little', Look::forStudent($this->student->fresh()));

        // No class known: by age, and with no age the calmest of the three.
        $new = User::factory()->create()->assignRole('student');
        $this->assertSame('teen', Look::forStudent($new));
        $new->studentProfile()->create(['date_of_birth' => '2016-05-01', 'gender' => 'female']);
        $this->assertSame('explorer', Look::forStudent($new->fresh()));
    }

    public function test_every_home_opens_with_its_look_and_every_menu_link_opens(): void
    {
        app(TimetableService::class)->add($this->admin, $this->class, $this->class->teachings()->sole()->id, 3, 1, 'Lab');
        $guardian = $this->makeGuardianOf($this->school, $this->student);
        $homes = [[$this->student, 'student', 'teen'], [$guardian, 'parent', 'family'], [$this->classTeacher, 'teacher', 'work'], [$this->mathsTeacher, 'teacher', 'work'], [$this->admin, 'school', 'work']];

        foreach ($homes as [$user, $page, $look]) {
            $html = $this->actingAs($user)->get(route("dashboard.{$page}"))->assertOk()->assertSee('data-look="'.$look.'"', false)->getContent();
            $this->assertLessThanOrEqual(4, substr_count(strstr($this->bar($html), '<details', true), '<a '));

            foreach ($this->links($user) as $link) {
                $this->assertSame(200, $this->actingAs($user)->get($link)->getStatusCode(), "{$page}: {$link}");
            }
        }
    }

    public function test_each_age_sees_its_own_home_with_the_days_lessons(): void
    {
        foreach (['2' => 'little', '6' => 'explorer', '10' => 'teen'] as $name => $look) {
            $class = app(SchoolClassService::class)->addClass($this->admin, $this->class->year, (string) $name, 'A', 40);
            app(SchoolClassService::class)->setTeaching($this->admin, $class, $this->maths->id, $this->mathsTeacher->id);
            $teaching = $class->teachings()->sole()->id;

            // Seven on a Wednesday is more stops than one line of the map holds;
            // one teacher cannot be in two classes, so the others get period 8 and none.
            foreach (['little' => [8], 'explorer' => range(1, 7), 'teen' => []][$look] as $period) {
                app(TimetableService::class)->add($this->admin, $class, $teaching, 3, $period, null);
            }

            $student = $this->enrolNew($class);
            $page = $this->actingAs($student)->get(route('dashboard.student'))->assertOk()->assertSee('data-look="'.$look.'"', false);
            $look === 'explorer' && $this->assertSame(7, substr_count($page->getContent(), 'class="map__name"'));
        }

        $this->travelTo('2026-12-20 10:00:00'); // a Sunday
        $this->actingAs($student)->get(route('dashboard.student'))->assertOk()->assertSee('No school today');
    }

    public function test_a_small_childs_home_is_pictures_and_help_is_always_there(): void
    {
        $two = app(SchoolClassService::class)->addClass($this->admin, $this->class->year, '2', 'A', 40);
        $child = $this->enrolNew($two);

        $html = $this->actingAs($child)->get(route('dashboard.student'))->assertSee('I need help')->assertSee(route('help'))->getContent();
        $this->assertSame('', $this->bar($html), 'the pictures are the menu');

        $bar = $this->bar($this->actingAs($child)->get(route('school-erp.timetable', $this->school))->getContent());
        $this->assertSame(2, substr_count($bar, '<a '));
        $this->assertStringContainsString(route('help'), $bar);
    }

    public function test_help_opens_for_an_account_the_school_made_and_offers_only_what_it_can_open(): void
    {
        $own = $this->actingAs($this->student)->get(route('help'))->assertOk()->assertSee('tel:1098', false)->assertSee(route('safeguarding.report', $this->school))->assertSee(route('complaints.create'));

        $this->student->forceFill(['managed_by_school_id' => $this->school->id])->save();
        $this->actingAs($this->student->fresh())->get(route('help'))->assertOk()->assertSee('tel:1098', false)
            ->assertSee(route('safeguarding.report', $this->school))->assertDontSee(route('complaints.create'));

        foreach ($this->links($this->student) as $link) {
            $this->assertSame(200, $this->get($link)->getStatusCode(), $link);
        }
    }

    public function test_someone_with_two_roles_keeps_the_menu_of_the_home_they_opened(): void
    {
        $this->mathsTeacher->assignRole('parent');
        ParentSchoolRelationship::create(['user_id' => $this->mathsTeacher->id, 'school_id' => $this->school->id, 'student_user_id' => $this->student->id, 'status' => 'verified']);

        $this->actingAs($this->mathsTeacher)->get(route('dashboard.teacher'))->assertSee('My children');
        $this->assertStringContainsString(route('school-erp.exams', $this->school), $this->bar($this->get(route('schools.index'))->getContent()));

        $this->get(route('dashboard.parent'))->assertSee('My lessons');
        $this->assertStringNotContainsString(route('school-erp.exams', $this->school), $this->bar($this->get(route('schools.index'))->getContent()));
    }

    public function test_a_parent_sees_what_needs_them_and_each_childs_day(): void
    {
        $guardian = $this->makeGuardianOf($this->school, $this->student);
        app(AttendanceService::class)->save($this->classTeacher, $this->class, '2026-12-16', [$this->student->id => 'late']);

        Volt::actingAs($guardian)->test('dashboards.parent')->assertSee('1 thing needs you')->assertSee('What may the school keep about '.$this->student->name, false)
            ->assertSee('Late today')->assertSee('Class 8 A')->assertSee('#leave', false);
    }

    public function test_the_office_sees_the_day_and_finds_only_its_own_students(): void
    {
        $stranger = $this->makeVerifiedStudent($this->makeSchool());
        $stranger->update(['name' => 'Zoya Elsewhere']);
        $this->student->update(['name' => 'Zoya Here']);

        $page = Volt::actingAs($this->admin)->test('dashboards.school')->assertSee('Not taken')->assertSee('Nothing is waiting for you');
        $page->set('find', 'zoya')->assertSee('Zoya Here')->assertDontSee('Zoya Elsewhere')->set('find', '%%')->assertSee('No student of that name');

        app(AttendanceService::class)->save($this->classTeacher, $this->class, '2026-12-16', [$this->student->id => 'present']);
        Volt::actingAs($this->admin)->test('dashboards.school')->assertSee('1 of 1')->assertDontSee('Not taken');
    }

    public function test_the_class_teacher_is_told_when_attendance_is_not_taken(): void
    {
        Volt::actingAs($this->classTeacher)->test('dashboards.teacher')->assertSee('Class 8 A, not taken yet');
        Volt::actingAs($this->mathsTeacher)->test('dashboards.teacher')->assertDontSee('not taken yet');
        ClassEnrolment::query()->update(['ended_on' => '2026-12-16']);
        Volt::actingAs($this->classTeacher)->test('dashboards.teacher')->assertDontSee('not taken yet');
        TeacherSchoolRelationship::where('user_id', $this->classTeacher->id)->update(['status' => 'pending']);
        Volt::actingAs($this->classTeacher)->test('dashboards.teacher')->assertOk();
    }

    public function test_subjects_get_a_picture_in_three_languages(): void
    {
        foreach (['Mathematics' => 'count', 'गणित' => 'count', 'Social Science' => 'globe', 'विज्ञान' => 'beaker', 'Physical Education' => 'ball', 'Physics' => 'beaker', 'मराठी' => 'abc', 'Robotics' => 'book'] as $subject => $icon) {
            $this->assertSame($icon, SubjectIcon::for($subject), $subject);
        }
    }

    public function test_the_homes_are_in_the_page_language(): void
    {
        $this->actingAs($this->student)->withUnencryptedCookie('k_lang', 'mr')->get(route('dashboard.student'))->assertOk()->assertSee('मदत घ्या')->assertDontSee('Get help');
        $this->actingAs($this->admin)->withUnencryptedCookie('k_lang', 'hi')->get(route('dashboard.school'))->assertOk()->assertSee('आज की उपस्थिति');
    }
}
