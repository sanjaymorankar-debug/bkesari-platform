<?php

namespace Tests\Feature\Platform;

use App\Mail\SignInCodeMail;
use App\Models\AuditLog;
use App\Models\ClassEnrolment;
use App\Models\Invitation;
use App\Models\ParentSchoolRelationship;
use App\Models\SchoolClass;
use App\Models\SchoolNotice;
use App\Models\SchoolSubject;
use App\Models\SchoolYear;
use App\Models\StudentSchoolRelationship;
use App\Models\TimetableLesson;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\ExamAccessService;
use App\Services\SchoolClassService;
use App\Services\SchoolErpAccess;
use App\Services\SchoolExamService;
use App\Services\SchoolNoticeService;
use App\Services\SchoolYearMoveService;
use App\Services\StudentAccountService;
use App\Services\TimetableService;
use App\Support\Aadhaar;
use App\Support\StudentLogins;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Feature\Platform\Concerns\BuildsExamPapers;
use Tests\Feature\Platform\Concerns\BuildsSchoolClasses;
use Tests\Feature\Platform\Concerns\SetsUpPlatformData;
use Tests\TestCase;

/** School ERP release 2: student accounts, import, new year, timetable and notices. */
class SchoolErpOfficeTest extends TestCase
{
    use BuildsExamPapers, BuildsSchoolClasses, RefreshDatabase, SetsUpPlatformData;

    private const HEAD = "admission_no,full_name,date_of_birth,gender,class,division,roll_no,email\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildClass();
    }

    private function schoolMade(string $admissionNo = '1001', ?string $email = null): User
    {
        return app(StudentAccountService::class)->create($this->admin, $this->class, [
            'admission_no' => $admissionNo, 'full_name' => "Asha Pawar {$admissionNo}", 'date_of_birth' => '2013-05-10', 'gender' => 'female', 'email' => $email,
        ]);
    }

    /** Signed in for real, so the middleware and session behave as in a browser. */
    private function signInWith(string $login, string $password)
    {
        return Volt::test('pages.auth.login')->call('useMethod', 'password')->set('form.email', $login)->set('form.password', $password)->call('login');
    }

    // ---------- accounts ----------

    public function test_the_school_adds_a_student_who_signs_in_with_a_user_name(): void
    {
        $page = Volt::actingAs($this->admin)->test('school-erp.class', ['class' => $this->class])
            ->set('newName', 'Asha Pawar')->set('newAdmissionNo', 'A/1001')->set('newBorn', '2013-05-10')->set('newGender', 'female')
            ->call('addStudent')->assertHasNoErrors()->assertSee('Sign-ins to hand over now');

        $student = User::where('name', 'Asha Pawar')->sole();
        $login = 'a-1001.s'.$this->school->id;
        $page->assertSee($login);
        preg_match('/font-mono">([a-z0-9]{4}(?:-[a-z0-9]{4}){3})</', $page->html(), $m);
        $this->assertStringNotContainsString($m[1], json_encode($page->snapshot), 'the password is not kept in the page state');
        $this->assertStringNotContainsString($m[1], AuditLog::all()->toJson());

        $this->assertSame([$this->school->id, true], [$student->managed_by_school_id, $student->password_change_required]);
        $link = StudentSchoolRelationship::where('user_id', $student->id)->sole();
        $this->assertSame(['verified', 'A/1001', $this->admin->id], [$link->status, $link->admission_no, $link->decided_by_user_id]);
        $this->assertSame($this->class->id, app(SchoolErpAccess::class)->currentClass($student->id, $this->school->id)->id);

        Auth::logout();
        $this->signInWith(strtoupper($login), 'wrong')->assertHasErrors('form.email');
        $this->signInWith(strtoupper($login), $m[1])->assertHasNoErrors();
        $this->assertAuthenticatedAs($student);

        $this->get(route('dashboard.student'))->assertRedirect(route('account.password'));
        Volt::test('account.password')->set('password', $m[1])->set('password_confirmation', $m[1])->call('save')->assertHasErrors('password')
            ->set('password', 'my-own-secret-9')->set('password_confirmation', 'my-own-secret-9')->call('save')->assertHasNoErrors();
        $this->assertFalse($student->refresh()->password_change_required);
        $this->flushSession();
        $this->actingAs($student)->get(route('dashboard.student'))->assertOk()->assertSee('Make this account your own');
    }

    public function test_a_school_made_sign_in_never_opens_anything_private(): void
    {
        $student = $this->schoolMade();
        $student->forceFill(['password_change_required' => false])->save();
        $this->actingAs($student);

        $private = [route('complaints.create'), route('retaliation.create'), route('feedback.create', $this->school), route('facilities.rate', $this->school), route('courses.rate', $this->school),
            route('teacher-feedback.create', $this->mathsTeacher), route('growth.show', $student), route('career.show', $student), route('life-skills.show', $student), route('health.show', $student),
            route('privacy.requests'), route('onboarding')];

        foreach ($private as $url) {
            $this->get($url)->assertRedirect(route('account.own'));
        }

        foreach ([route('school-erp.student', [$this->school, $student]), route('competitive-exams.index'), route('school-erp.notices', $this->school), route('school-erp.timetable', $this->school), route('safeguarding.report', $this->school), route('profile')] as $url) {
            $this->get($url)->assertOk();
        }
    }

    public function test_request_headers_do_not_lift_the_limit_on_a_school_made_sign_in(): void
    {
        $student = $this->schoolMade();
        $headers = ['Accept' => 'application/json', 'X-Livewire' => 'true', 'X-Requested-With' => 'XMLHttpRequest'];

        $this->actingAs($student)->get(route('school-erp.student', [$this->school, $student]), $headers)->assertRedirect(route('account.password'));

        $student->forceFill(['password_change_required' => false])->save();
        foreach ([route('health.show', $student), route('growth.show', $student), route('complaints.create')] as $url) {
            $this->get($url, $headers)->assertRedirect(route('account.own'));
        }
        $this->get(route('school-erp.student', [$this->school, $student]), $headers)->assertOk();
    }

    public function test_a_page_saved_by_another_account_does_not_lift_the_limit(): void
    {
        $student = $this->schoolMade();
        $student->forceFill(['password_change_required' => false])->save();
        $parent = $this->makeGuardianOf($this->school, $this->student);
        $saved = function (User $who, string $url, string $component): string {
            preg_match_all('/wire:snapshot="([^"]+)"/', $this->flushSession()->actingAs($who)->get($url)->assertOk()->getContent(), $m);

            return collect($m[1])->map(fn (string $s): string => html_entity_decode($s, ENT_QUOTES))
                ->sole(fn (string $s): bool => json_decode($s, true)['memo']['name'] === $component);
        };
        $update = fn (User $who, string $snapshot) => $this->flushSession()->actingAs($who)
            ->postJson(app('livewire')->getUpdateUri(), ['components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => []]]], ['X-Livewire' => 'true']);

        foreach (['privacy.requests', 'complaints.create'] as $page) {
            $snapshot = $saved($parent, route($page), $page);
            $update($parent, $snapshot)->assertOk();
            $update($student, $snapshot)->assertRedirect(route('account.own'));
        }

        $own = $saved($student, route('school-erp.student', [$this->school, $student]), 'school-erp.student');
        $update($student, $own)->assertOk();
        $student->forceFill(['password_change_required' => true])->save();
        $update($student, $own)->assertRedirect(route('account.password'));
    }

    public function test_the_menu_knows_someone_who_still_has_to_choose_a_password(): void
    {
        $student = $this->schoolMade();

        $this->actingAs($student)->getJson(route('shell.me'))->assertOk()
            ->assertJsonPath('user.name', $student->name)->assertJsonPath('signOut.url', route('logout'));
    }

    /** LimitSchoolMadeAccounts lets an unnamed address through, so there must be none. */
    public function test_every_page_behind_sign_in_has_a_name(): void
    {
        $unnamed = collect(app('router')->getRoutes())->filter(fn ($r): bool => in_array('auth', $r->gatherMiddleware(), true) && $r->getName() === null)->map->uri();

        $this->assertSame([], $unnamed->values()->all());
    }

    public function test_confirming_their_own_email_makes_the_account_the_students_alone(): void
    {
        config(['mail.default' => 'smtp']);
        Mail::fake();
        $student = $this->schoolMade();
        $student->forceFill(['password_change_required' => false])->save();
        $taken = User::factory()->create(['email' => 'taken@example.com']);
        $accounts = app(StudentAccountService::class);

        $page = Volt::actingAs($student)->test('account.own')
            ->set('email', $taken->email)->call('sendCode')->assertHasErrors('email')
            ->set('email', '2002.s9@'.StudentLogins::EMAIL_DOMAIN)->call('sendCode')->assertHasErrors('email')
            ->set('email', 'Asha@example.com')->call('sendCode')->assertHasNoErrors();
        $this->assertTrue($student->refresh()->isSchoolMade(), 'nothing changes before the code comes back');

        $code = '';
        Mail::assertSent(SignInCodeMail::class, function (SignInCodeMail $mail) use (&$code): bool {
            $code = $mail->code;

            return $mail->hasTo('asha@example.com');
        });

        $page->set('password', 'my-own-secret-9')->set('password_confirmation', 'my-own-secret-9')
            ->set('code', $code === '000000' ? '000001' : '000000')->call('confirm')->assertHasErrors('code')
            ->set('code', $code)->call('confirm')->assertHasNoErrors();

        $student->refresh();
        $this->assertSame(['asha@example.com', false], [$student->email, $student->isSchoolMade()]);
        $this->assertFalse($accounts->canGiveSignIn($this->admin, $student));
        Volt::actingAs($this->admin)->test('school-erp.student', ['school' => $this->school, 'student' => $student])->assertSee('belongs to the student')->call('giveSignIn')->assertForbidden();
        $this->actingAs($student)->get(route('complaints.create'))->assertOk();
    }

    public function test_only_the_school_that_made_a_sign_in_can_reset_it(): void
    {
        $accounts = app(StudentAccountService::class);
        $student = $this->schoolMade();
        $ownAccount = $this->student;

        $this->assertTrue($accounts->canGiveSignIn($this->admin, $student));
        $this->assertFalse($accounts->canGiveSignIn($this->admin, $ownAccount), 'an account the student made is never the school’s to reset');

        foreach ([$this->classTeacher, $this->makeSchoolAdmin($this->makeSchool()), $this->makeDistrictOfficer($this->school)] as $user) {
            $this->assertFalse($accounts->canGiveSignIn($user, $student));
        }

        $was = $student->password;
        $slip = $accounts->giveSignIn($this->admin, $student);
        $this->assertNotSame($was, $student->refresh()->password);
        $this->assertTrue(Hash::check($slip['password'], $student->password));
    }

    public function test_the_class_gets_slips_only_for_those_without_a_password_of_their_own(): void
    {
        $a = $this->schoolMade('1');
        $b = $this->schoolMade('2');
        $b->forceFill(['password_change_required' => false])->save();
        $was = $b->password;

        $slips = app(StudentAccountService::class)->giveClassSignIns($this->admin, $this->class);

        $this->assertSame([StudentLogins::shown($a->email)], array_column($slips, 'login'));
        $this->assertSame($was, $b->refresh()->password);
    }

    public function test_the_user_name_domain_takes_no_sign_ups_codes_or_resets(): void
    {
        $email = $this->schoolMade()->email;

        Volt::test('pages.auth.forgot-password')->set('email', $email)->call('sendPasswordResetLink')->assertHasErrors('email');
        Volt::test('pages.auth.login')->set('codeEmail', $email)->call('sendEmailCode')->assertHasErrors('codeEmail');
        Volt::test('pages.auth.register')->set('name', 'X')->set('email', '99.s1@'.StudentLogins::EMAIL_DOMAIN)->set('password', 'password-1')->set('password_confirmation', 'password-1')->call('register')->assertHasErrors('email');
    }

    public function test_a_guardian_is_invited_for_a_child_and_a_second_child_adds_to_the_first(): void
    {
        $second = $this->enrolNew();
        $parent = User::factory()->create(['email' => 'mum@example.com']);

        Volt::actingAs($this->admin)->test('school-erp.student', ['school' => $this->school, 'student' => $this->student])
            ->set('guardianEmail', $this->admin->email)->call('inviteGuardian')->assertHasErrors('guardianEmail');

        foreach ([$this->student, $second] as $child) {
            Volt::actingAs($this->admin)->test('school-erp.student', ['school' => $this->school, 'student' => $child])
                ->set('guardianEmail', 'mum@example.com')->call('inviteGuardian')->assertHasNoErrors()->assertSee('/invitations/');
            Volt::actingAs($parent)->test('invitations.show', ['token' => Invitation::latest('id')->first()->token])->call('accept')->assertHasNoErrors();
        }

        $this->assertEqualsCanonicalizing([$this->student->id, $second->id], ParentSchoolRelationship::where('user_id', $parent->id)->pluck('student_user_id')->all());
        $this->assertTrue(app(SchoolErpAccess::class)->canViewStudent($parent, $second->id, $this->school->id));
    }

    // ---------- import ----------

    public function test_an_import_lists_every_problem_and_saves_nothing(): void
    {
        $this->schoolMade('77');
        $this->class->update(['seats' => 4]);
        User::factory()->create(['email' => 'used@example.com']);
        $rows = self::HEAD
            ."77,Om Shinde,2013-01-01,male,8,A,,\n"
            ."78,Ravi Rao,31/02/2013,male,8,A,,\n"
            ."79,Mina Das,2013-01-01,girl,9,C,,\n"
            ."80,Isha Jain,2013-01-01,female,8,A,1,used@example.com\n"
            ."81,Neel Shah,2013-01-01,male,8,A,,\n"
            ."81,Neel Shah,2013-01-01,male,8,A,,\n"
            ."82,2341 2341 2346,2013-01-01,male,8,A,,\n";
        $count = User::count();

        $page = Volt::actingAs($this->admin)->test('school-erp.import', ['school' => $this->school])->set('text', $rows)->call('check');

        foreach (['Admission number 77 is already used', 'real past date', 'Gender must be', 'is not set up', 'Roll number 1 is already used', 'already has this email', 'in this file twice', 'no free seat', 'Aadhaar'] as $problem) {
            $page->assertSee($problem);
        }

        $page->assertDontSee('2341 2341 2346</td>', false)->call('import')->assertStatus(422);
        $this->assertSame($count, User::count());
    }

    public function test_an_import_adds_all_rows_with_fixed_roll_numbers_kept(): void
    {
        $rows = "\xEF\xBB\xBF".self::HEAD."201,\"Pawar, Asha\",09/04/2013,Female,8,a,,\n202,Om Shinde,2013-02-03,male,8,,2,om@example.com\n";

        Volt::actingAs($this->admin)->test('school-erp.import', ['school' => $this->school])->set('text', $rows)
            ->call('check')->assertHasNoErrors()->assertSee('2 students ready to add')->call('import')->assertSee('2 students added');

        $asha = User::where('name', 'Pawar, Asha')->sole();
        $this->assertSame('201.s'.$this->school->id.'@'.StudentLogins::EMAIL_DOMAIN, $asha->email);
        $this->assertSame('2013-04-09', $asha->studentProfile->date_of_birth->toDateString());
        $rolls = ClassEnrolment::where('school_class_id', $this->class->id)->with('student')->get()->pluck('roll_no', 'student.name');
        $this->assertSame([2, 3], [$rolls['Om Shinde'], $rolls['Pawar, Asha']]);
        $this->assertTrue(User::where('email', 'om@example.com')->sole()->hasRole('student'));
    }

    public function test_the_same_child_is_not_added_twice_without_a_question(): void
    {
        $page = Volt::actingAs($this->admin)->test('school-erp.class', ['class' => $this->class]);
        $fill = fn (string $name, string $number, string $born) => $page->set('newName', $name)->set('newAdmissionNo', $number)->set('newBorn', $born)->set('newGender', 'female')->call('addStudent');

        $fill('Asha Pawar', '1', '2013-05-10')->assertHasNoErrors();
        $fill('Asha Pawar', '2', '2014-05-10')->assertHasNoErrors();
        $fill('  asha   PAWAR ', '3', '2013-05-10')->assertHasErrors('sameChild')->assertSee('with admission number 1');
        $this->assertSame(0, StudentSchoolRelationship::where('admission_no', '3')->count());
        $page->set('notTheSameChild', true)->call('addStudent')->assertHasNoErrors()->assertSet('notTheSameChild', false);
        $this->assertSame(1, StudentSchoolRelationship::where('admission_no', '3')->count());

        $rows = self::HEAD."10,Asha Pawar,10/05/2013,female,8,A,,\n11,Om Rao,2013-01-01,male,8,A,,\n12,om rao,2013-01-01,male,8,A,,\n";
        $import = Volt::actingAs($this->admin)->test('school-erp.import', ['school' => $this->school])->set('text', $rows)->call('check')
            ->assertSee('is already at this school')->assertSee('are in row 3 too');
        $import->set('notTheSameChild', true)->call('check')->assertSee('3 students ready')->call('import')->assertSee('3 students added');
    }

    public function test_a_phone_number_is_not_taken_for_an_aadhaar_number(): void
    {
        $this->assertTrue(Aadhaar::appearsIn('My number is 2341-2341-2346.'));

        foreach (range(0, 9) as $last) {
            $this->assertFalse(Aadhaar::appearsIn("Call +91 90000 0000{$last} or +91900000000{$last}"));
        }
    }

    public function test_import_and_new_year_are_for_the_schools_management_only(): void
    {
        foreach ([$this->classTeacher, $this->makeSchoolAdmin($this->makeSchool()), $this->student] as $user) {
            Volt::actingAs($user)->test('school-erp.import', ['school' => $this->school])->assertForbidden();
            Volt::actingAs($user)->test('school-erp.new-year', ['school' => $this->school])->assertForbidden();
        }
    }

    // ---------- new year ----------

    public function test_the_next_class_is_suggested_only_when_it_is_clear(): void
    {
        $make = fn (string $name, string $division): SchoolClass => (new SchoolClass)->forceFill(['id' => crc32($name.$division) % 1000, 'name' => $name, 'division' => $division]);
        $next = collect([$ten = $make('10', 'A'), $make('11', 'A'), $elevenB = $make('11', 'B')]);
        $of = fn (string $name, string $division): ?int => SchoolYearMoveService::suggest($make($name, $division), $next);

        $this->assertSame([$ten->id, $elevenB->id, null, null, null], [$of('9', 'B'), $of('10', 'B'), $of('10', 'C'), $of('12', 'A'), $of('Nursery', 'A')]);
    }

    public function test_the_whole_school_moves_once_and_only_when_everything_is_ready(): void
    {
        $classes = app(SchoolClassService::class);
        $years = app(SchoolYearMoveService::class);
        $nine = $classes->addClass($this->admin, $this->class->year, '9', 'A', 40);
        $repeats = $this->enrolNew();
        $leaves = $this->enrolNew();
        $senior = $this->enrolNew($nine);
        $draft = app(SchoolExamService::class)->add($this->admin, $this->class, 'Term 2');
        app(SchoolExamService::class)->addPaper($this->admin, $draft, $this->maths->id, 'test-100', null);
        app(TimetableService::class)->add($this->admin, $this->class, $this->class->teachings()->sole()->id, 1, 1, null);
        app(AttendanceService::class)->save($this->admin, $this->class, '2026-12-16', [$this->student->id => 'present', $repeats->id => 'present', $leaves->id => 'present']);

        $page = Volt::actingAs($this->admin)->test('school-erp.new-year', ['school' => $this->school])->assertSee('Add the year after 2026-27')
            ->call('addYear')->assertHasNoErrors()->call('copy')->assertSee('not planned')->assertSee('results of Term 2 are not published');
        $next = SchoolYear::where('name', '2027-28')->sole();
        $nineNext = $next->classes()->where('name', '9')->sole();
        $eightNext = $next->classes()->where('name', '8')->sole();
        $this->assertSame([$this->classTeacher->id, $this->mathsTeacher->id], [$eightNext->class_teacher_user_id, $eightNext->teachings()->sole()->teacher_user_id]);

        $page->call('open', $this->class->id)->assertSet('everyone', (string) $nineNext->id)->call('setEveryone')
            ->set("moves.{$repeats->id}", (string) $eightNext->id)->set("moves.{$leaves->id}", 'leave')->call('savePlan')->assertHasNoErrors()
            ->call('open', $nine->id)->set("moves.{$senior->id}", (string) $nine->id)->call('savePlan')->assertHasErrors('plan')
            ->set("moves.{$senior->id}", 'leave')->call('savePlan')->assertHasNoErrors();

        $page->set('sure', true)->call('start')->assertHasErrors('start');
        $this->assertTrue($this->class->year->refresh()->is_current, 'nothing moves while a problem is left');
        $draft->papers()->delete();
        $page->set('sure', false)->call('start')->assertHasErrors('start')->set('sure', true)->call('start')->assertHasNoErrors()->assertSee('2 students moved to new classes, and 2 left');

        $access = app(SchoolErpAccess::class);
        $this->assertSame([$nineNext->id, $eightNext->id, null], array_map(fn (User $u) => $access->currentClass($u->id, $this->school->id)?->id, [$this->student, $repeats, $leaves]));
        $this->assertSame(2, ClassEnrolment::where('student_user_id', $this->student->id)->count());
        $this->assertSame('9', StudentSchoolRelationship::where('user_id', $this->student->id)->value('class_grade'));
        $this->assertTrue(app(ExamAccessService::class)->canSit($this->student, $this->paper($this->school, 9)));
        $this->assertSame(1, TimetableLesson::where('school_class_id', $eightNext->id)->count());
        $this->assertSame(0, app(AttendanceService::class)->summary($this->student->id, $this->school->id)['total'], 'attendance counts from the new year');

        $this->expectException(ValidationException::class);
        $years->start($this->admin, $this->school, $next->id, true);
    }

    public function test_too_many_students_for_a_class_stop_the_move(): void
    {
        $years = app(SchoolYearMoveService::class);
        $second = $this->enrolNew();
        app(SchoolClassService::class)->addYear($this->admin, $this->school, '2027-28', '2027-04-01', '2028-03-31');
        $years->copyClasses($this->admin, $this->school);
        $to = $years->next($this->school)->classes()->sole();
        $to->update(['seats' => 1]);
        $years->plan($this->admin, $this->class, [$this->student->id => $to->id, $second->id => $to->id]);

        $this->assertSame(['8 A in the new year: 2 students planned, but only 1 seats.'], $years->problems($this->school));
    }

    // ---------- timetable ----------

    public function test_the_timetable_refuses_every_clash(): void
    {
        $classes = app(SchoolClassService::class);
        $other = $classes->addClass($this->admin, $this->class->year, '9', 'A', 40);
        $science = SchoolSubject::create(['school_id' => $this->school->id, 'name' => 'Science']);
        $classes->setTeaching($this->admin, $other, $this->maths->id, $this->mathsTeacher->id);
        $classes->setTeaching($this->admin, $other, $science->id, $this->classTeacher->id);
        [$mathsNine, $scienceNine] = [$other->teachings()->where('school_subject_id', $this->maths->id)->sole(), $other->teachings()->where('school_subject_id', $science->id)->sole()];
        $mathsEight = $this->class->teachings()->sole();

        $add = fn (SchoolClass $class, int $teaching, string $day, string $period, string $room = '') => Volt::actingAs($this->admin)->test('school-erp.timetable', ['school' => $this->school])
            ->set('class', (string) $class->id)->set('weekday', $day)->set('period', $period)->set('teaching', (string) $teaching)->set('room', $room)->call('add');

        $add($this->class, $mathsEight->id, '1', '1', 'Lab')->assertHasNoErrors()->assertSee('Mathematics');
        $add($this->class, $mathsEight->id, '1', '1')->assertSee('This class already has a lesson');
        $add($other, $mathsNine->id, '1', '1')->assertSee('This teacher already has another class');
        $add($other, $scienceNine->id, '1', '1', 'lab')->assertSee('This room is already used');
        $add($other, $scienceNine->id, '7', '1')->assertSee('Choose a working day');
        $add($other, $scienceNine->id, '1', '1', 'Room 2')->assertHasNoErrors();

        // Handing a subject to a teacher who is busy then is refused as well.
        $this->expectException(ValidationException::class);
        $classes->setTeaching($this->admin, $other, $science->id, $this->mathsTeacher->id);
    }

    public function test_teachers_and_families_read_only_their_own_timetable(): void
    {
        app(TimetableService::class)->add($this->admin, $this->class, $this->class->teachings()->sole()->id, 1, 1, 'Lab');
        $other = app(SchoolClassService::class)->addClass($this->admin, $this->class->year, '9', 'Z', 40);

        Volt::actingAs($this->mathsTeacher)->test('school-erp.timetable', ['school' => $this->school])->assertSee('Class 8 A')->assertDontSee('Add a lesson');
        $this->actingAs($this->makeGuardianOf($this->school, $this->student))->get(route('school-erp.timetable', ['school' => $this->school, 'class' => $other->id]))->assertOk()->assertSee('Mathematics')->assertDontSee('9 Z');
        Volt::actingAs($this->makeVerifiedParent($this->school))->test('school-erp.timetable', ['school' => $this->school])->assertForbidden();
        Volt::actingAs($this->student)->test('school-erp.timetable', ['school' => $this->school])->assertOk()->call('remove', TimetableLesson::sole()->id)->assertForbidden();
    }

    // ---------- notices ----------

    public function test_notices_reach_only_the_people_they_are_for(): void
    {
        $service = app(SchoolNoticeService::class);
        $other = app(SchoolClassService::class)->addClass($this->admin, $this->class->year, '9', 'A', 40);
        $guardian = $this->makeGuardianOf($this->school, $this->student);
        $outsider = $this->makeVerifiedParent($this->makeSchool());

        foreach ([['For all', 'all', null, '2026-12-16'], ['For staff', 'staff', null, '2026-12-16'], ['For families', 'families', null, '2026-12-16'],
            ['For eight', 'class', $this->class, '2026-12-16'], ['For nine', 'class', $other, '2026-12-16'], ['For next week', 'all', null, '2026-12-23']] as [$title, $audience, $class, $from]) {
            $service->write($this->admin, $this->school->id, $title, 'Text', $audience, $class, $from);
        }

        $sees = fn (User $u): array => $service->visibleTo($u, $this->school->id)->orderBy('id')->pluck('title')->all();
        $this->assertSame(['For all', 'For families', 'For eight'], $sees($this->student));
        $this->assertSame(['For all', 'For families', 'For eight'], $sees($guardian));
        $this->assertSame(['For all', 'For staff', 'For eight'], $sees($this->mathsTeacher));
        $this->assertSame([], $sees($outsider));
        $this->assertCount(6, $sees($this->admin));
        Volt::actingAs($outsider)->test('school-erp.notices', ['school' => $this->school])->assertForbidden();

        Volt::actingAs($guardian)->test('dashboards.parent')->assertSee('For families')->assertDontSee('For staff');
        $notice = $service->visibleTo($guardian, $this->school->id)->where('title', 'For families')->sole();
        $this->actingAs($guardian)->get(route('school-erp.notices', ['school' => $this->school, 'notice' => $notice->id]))->assertOk()->assertSee('Text');
        Volt::actingAs($guardian)->test('dashboards.parent')->assertDontSee('For families');
        $this->actingAs($this->admin)->get(route('school-erp.notices', ['school' => $this->school, 'notice' => $notice->id]))->assertOk()->assertSee('Opened by 1');
    }

    public function test_a_teacher_writes_only_to_a_class_they_teach_and_can_withdraw_it(): void
    {
        $other = app(SchoolClassService::class)->addClass($this->admin, $this->class->year, '9', 'A', 40);
        $write = fn (string $class, string $audience = 'all') => Volt::actingAs($this->mathsTeacher)->test('school-erp.notices', ['school' => $this->school])
            ->set('noticeTitle', 'Bring a ruler')->set('noticeBody', 'For Friday.')->set('audience', $audience)->set('noticeClass', $class)->call('write');

        $write('')->assertHasErrors('noticeClass');
        $this->assertSame(0, SchoolNotice::count(), 'choosing everyone in the browser does not work either');
        $write((string) $this->class->id)->assertHasNoErrors();
        $notice = SchoolNotice::sole();
        $this->assertSame('class', $notice->audience);

        Volt::actingAs($this->student)->test('school-erp.notices', ['school' => $this->school])->assertSee('Bring a ruler')->call('withdraw', $notice->id)->assertForbidden();
        Volt::actingAs($this->mathsTeacher)->test('school-erp.notices', ['school' => $this->school])->call('withdraw', $notice->id);
        Volt::actingAs($this->student)->test('school-erp.notices', ['school' => $this->school])->assertDontSee('Bring a ruler');

        $this->expectException(ModelNotFoundException::class);
        $write((string) $other->id);
    }

    public function test_an_aadhaar_number_is_refused_in_a_notice(): void
    {
        Volt::actingAs($this->admin)->test('school-erp.notices', ['school' => $this->school])->set('noticeTitle', 'Bring card')->set('noticeBody', 'Mine is 2341 2341 2346')->set('audience', 'all')->call('write')->assertHasErrors('noticeBody');
    }
}
