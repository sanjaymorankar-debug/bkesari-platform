<?php

namespace Tests\Feature\Auth;

use App\Mail\SignInCodeMail;
use App\Models\Invitation;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\StudentAccountService;
use App\Support\HubNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Hashing\BcryptHasher;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Livewire\Volt\Volt;
use Tests\Feature\Platform\Concerns\BuildsSchoolClasses;
use Tests\Feature\Platform\Concerns\SetsUpPlatformData;
use Tests\TestCase;

/**
 * School sign-ins and invitations through the bkesari hub (D-053): the signed
 * questions the hub asks, the account its headers lead to, and what Education
 * tells it back. Signatures are built here from the contract, not with the
 * code under test.
 */
class SchoolHubSignInTest extends TestCase
{
    use BuildsSchoolClasses, RefreshDatabase, SetsUpPlatformData;

    private const SECRET = 'test-only-hub-proxy-secret-0123456789abcdef';

    private User $child;

    private string $password;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildClass();
        config(['services.hub.proxy_secret' => self::SECRET]);
        $this->school->forceFill(['recognition_status' => 'verified'])->save();

        $accounts = app(StudentAccountService::class);
        $this->child = $accounts->create($this->admin, $this->class, ['admission_no' => 'A-77', 'full_name' => 'Meera Pawar', 'date_of_birth' => '2013-02-01', 'gender' => 'female']);
        $this->password = $accounts->giveSignIn($this->admin, $this->child)['password'];
        $this->child->refresh();
    }

    private function login(): string
    {
        return 'a-77.s'.$this->school->id;
    }

    private static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** @param array<string, string> $payload */
    private function hubCall(string $path, array $payload, ?string $secret = self::SECRET, int $skew = 0, ?string $signedBody = null): TestResponse
    {
        $body = json_encode($payload);
        $ts = (string) (now()->getTimestamp() + $skew);
        $sig = self::b64(hash_hmac('sha256', "bkesari-call-v1\n{$path}\n{$ts}\n".hash('sha256', $signedBody ?? $body), $secret, true));

        return $this->call('POST', $path, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_BKESARI_CALL_TS' => $ts, 'HTTP_X_BKESARI_CALL_SIG' => $sig], $body);
    }

    /** @return array<string, string> */
    private function identity(string $id, string $email, string $role = 'student'): array
    {
        $name = self::b64('Meera Pawar');
        $ts = (string) now()->getTimestamp();

        return ['X-Bkesari-User' => $id, 'X-Bkesari-Email' => $email, 'X-Bkesari-Role' => $role, 'X-Bkesari-Name' => $name, 'X-Bkesari-Project' => 'edu', 'X-Bkesari-Ts' => $ts,
            'X-Bkesari-Sig' => self::b64(hash_hmac('sha256', implode("\n", ['bkesari-id-v1', 'edu', $id, $email, $role, $name, $ts]), self::SECRET, true))];
    }

    public function test_only_a_call_the_hub_signed_is_answered(): void
    {
        $ask = ['login' => $this->login(), 'password' => $this->password];

        $this->hubCall('/hub/school-sign-in', $ask)->assertOk()->assertExactJson(['ok' => true, 'name' => 'Meera Pawar']);
        $this->hubCall('/hub/school-sign-in', $ask, 'another-secret')->assertNotFound();
        $this->hubCall('/hub/school-sign-in', $ask, skew: -61)->assertNotFound();
        $this->hubCall('/hub/school-sign-in', $ask, signedBody: '{"login":"other"}')->assertNotFound();
        $this->postJson('/hub/school-sign-in', $ask)->assertNotFound();
        $this->get('/hub/school-sign-in')->assertStatus(405);

        config(['services.hub.proxy_secret' => '']);
        $this->hubCall('/hub/school-sign-in', $ask, '')->assertNotFound();
    }

    public function test_the_password_is_right_only_for_a_sign_in_a_verified_school_made(): void
    {
        $wrong = ['ok' => false, 'reason' => 'credentials'];
        $this->hubCall('/hub/school-sign-in', ['login' => $this->login(), 'password' => 'nope'])->assertExactJson($wrong);
        $this->hubCall('/hub/school-sign-in', ['login' => 'zz-1.s1', 'password' => $this->password])->assertExactJson($wrong);
        // Anyone else's account is never checked here, whatever is typed.
        $this->student->forceFill(['password' => Hash::make('Own-pass-1')])->save();
        $this->hubCall('/hub/school-sign-in', ['login' => $this->student->email, 'password' => 'Own-pass-1'])->assertExactJson($wrong);

        $this->school->forceFill(['recognition_status' => 'pending'])->save();
        $this->hubCall('/hub/school-sign-in', ['login' => $this->login(), 'password' => $this->password])->assertExactJson(['ok' => false, 'reason' => 'school']);
        $this->hubCall('/hub/school-sign-in', ['login' => $this->login(), 'password' => 'nope'])->assertExactJson($wrong);
        $this->assertGuest();
    }

    /**
     * Every refusal does the work of one password check, at the same cost, so
     * its time says nothing about which names exist. Counted, not timed.
     */
    public function test_every_refusal_does_the_work_of_one_password_check(): void
    {
        config(['hashing.driver' => 'counted', 'hashing.bcrypt.rounds' => 5]);
        $counted = new class(['rounds' => 5]) extends BcryptHasher
        {
            public array $work = [];

            public function make(#[\SensitiveParameter] $value, array $options = [])
            {
                $this->work[] = 'make';

                return parent::make($value, $options);
            }

            public function check(#[\SensitiveParameter] $value, $hashedValue, array $options = [])
            {
                $this->work[] = 'check at '.password_get_info($hashedValue)['options']['cost'];

                return parent::check($value, $hashedValue, $options);
            }
        };
        Hash::extend('counted', fn () => $counted);
        $this->child->forceFill(['password' => Hash::make('School-pass-1')])->save();
        $this->student->forceFill(['password' => Hash::make('Own-pass-1')])->save();

        $ask = function (string $login, string $password, string $reason) use ($counted): void {
            $counted->work = [];
            $this->hubCall('/hub/school-sign-in', ['login' => $login, 'password' => $password])->assertExactJson(['ok' => false, 'reason' => $reason]);
            $this->assertSame(['check at 5'], $counted->work, "{$login}, {$reason}");
        };
        $form = function (string $email) use ($counted): void {
            $counted->work = [];
            Volt::test('pages.auth.login')->call('useMethod', 'password')->set('form.email', $email)->set('form.password', 'nope')->call('login')->assertHasErrors('form.email');
            $this->assertSame(['check at 5'], $counted->work, "the form, {$email}");
        };

        $ask($this->login(), 'nope', 'credentials');
        $ask('zz-1.s1', 'nope', 'credentials');
        $ask('someone@example.com', 'nope', 'credentials');
        $ask($this->student->email, 'Own-pass-1', 'credentials');
        array_map($form, [$this->login(), 'zz-1.s1', $this->student->email, 'someone@example.com']);

        $this->school->forceFill(['recognition_status' => 'pending'])->save();
        $ask($this->login(), 'School-pass-1', 'school');

        // Once the student has made the account their own, the school's name leads nowhere.
        $was = $this->login();
        $this->child->forceFill(['email' => 'meera@example.com', 'managed_by_school_id' => null])->save();
        $ask($was, 'School-pass-1', 'credentials');
    }

    public function test_the_hubs_headers_open_that_students_account_and_never_make_one(): void
    {
        $users = User::count();
        $this->withHeaders($this->identity('501', $this->child->email))->get(route('dashboard'))->assertRedirect(route('account.password'));
        $this->assertAuthenticatedAs($this->child);
        $this->assertSame('501', $this->child->fresh()->hub_user_id);
        $this->assertTrue($this->child->fresh()->isSchoolMade(), 'still what the school may reset');
        $this->assertSame($users, User::count());

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->withHeaders($this->identity('502', 'gone.s9@students.bkesari.com'))->get(route('dashboard'))->assertRedirect(route('login'));
        $this->withHeaders($this->identity('503', $this->child->email, 'admin'))->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertSame($users, User::count());
        $this->assertFalse($this->child->fresh()->hasRole('system_admin'));
    }

    public function test_the_hub_hears_when_a_school_resets_the_password_and_when_the_student_changes_it(): void
    {
        $this->child->forceFill(['hub_user_id' => '501'])->save();
        $this->admin->forceFill(['hub_user_id' => '9', 'email_verified_at' => now()])->save();
        $manager = $this->identity('9', $this->admin->email, 'school_admin');

        $this->withHeaders($manager)->get(route('dashboard.school'))->assertOk()->assertHeaderMissing('X-Bkesari-School-End');

        // The page's own button, as the browser sends it.
        $page = $this->withHeaders($manager)->get(route('school-erp.student', [$this->school, $this->child]))->assertOk();
        $snapshots = [];
        preg_match_all('/wire:snapshot="([^"]+)"/s', $page->getContent(), $all);
        foreach ($all[1] as $raw) {
            $json = html_entity_decode($raw, ENT_QUOTES);
            if (str_contains($json, 'school-erp.student')) {
                $snapshots[] = $json;
            }
        }
        $this->assertNotSame([], $snapshots);
        $old = $this->child->fresh()->password;
        $answer = $this->withHeaders([...$manager, 'X-Livewire' => 'true'])->postJson(app('livewire')->getUpdateUri(), [
            '_token' => csrf_token(), 'components' => [['snapshot' => $snapshots[0], 'updates' => (object) [], 'calls' => [['path' => '', 'method' => 'giveSignIn', 'params' => []]]]],
        ]);
        $answer->assertOk();
        $this->assertNotSame($old, $this->child->fresh()->password);
        $answer->assertHeader('X-Bkesari-School-End', '501');

        // The student's own change is reported the same way, whatever page makes it.
        $response = new Response;
        $this->app->forgetScopedInstances();
        $this->child->fresh()->forceFill(['password' => Hash::make('Chosen-by-me-1')])->save();
        app(HubNotice::class)->writeTo($response);
        $this->assertSame('501', $response->headers->get('X-Bkesari-School-End'));
    }

    public function test_an_email_of_their_own_becomes_the_bkesari_id_and_the_same_account_opens_with_it(): void
    {
        $this->child->forceFill(['hub_user_id' => '501', 'password_change_required' => false])->save();
        $old = $this->child->email;
        $headers = $this->identity('501', $old);
        $this->withHeaders($headers)->get(route('account.own'))->assertOk()->assertSee('sign in at bkesari.com');

        Mail::fake();
        config(['mail.default' => 'smtp']);
        $code = Volt::actingAs($this->child->fresh())->test('account.own')->set('email', 'Meera.Own@example.com')->call('sendCode')->assertHasNoErrors();
        $shown = '';
        Mail::assertSent(SignInCodeMail::class, function (SignInCodeMail $mail) use (&$shown): bool {
            $shown = $mail->code;

            return true;
        });
        $code->set('code', $shown)->set('password', 'New-pass-9x')->set('password_confirmation', 'New-pass-9x')->call('confirm')->assertHasNoErrors();

        $child = $this->child->fresh();
        $this->assertSame('meera.own@example.com', $child->email);
        $this->assertNull($child->hub_user_id);
        $this->assertFalse($child->isSchoolMade());

        // The old name opens nothing, not even a new account.
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $users = User::count();
        $this->withHeaders($this->identity('501', $old))->get(route('dashboard'))->assertRedirect(route('login'));
        $this->hubCall('/hub/school-sign-in', ['login' => $this->login(), 'password' => 'New-pass-9x'])->assertJson(['ok' => false]);
        $this->assertSame($users, User::count());

        // The hub now says the new address, and it is the same child.
        $this->withHeaders($this->identity('501', 'meera.own@example.com'))->get(route('dashboard.student'))->assertOk();
        $this->assertAuthenticatedAs($child);
        $this->assertSame('501', $child->fresh()->hub_user_id);
        $this->assertTrue(StudentProfile::where('user_id', $child->id)->exists());
    }

    public function test_an_invitation_is_vouched_for_only_to_the_invited_address_by_a_verified_school(): void
    {
        $invitation = Invitation::create(['school_id' => $this->school->id, 'invited_by_user_id' => $this->admin->id, 'email' => 'Aai@Example.com', 'role' => 'parent', 'token' => Invitation::generateToken(), 'status' => 'pending']);
        $ask = fn (string $email, ?string $token = null) => $this->hubCall('/hub/invitation', ['token' => $token ?? $invitation->token, 'email' => $email]);

        $ask('aai@example.com')->assertExactJson(['ok' => true, 'role' => 'parent', 'school' => $this->school->name]);
        $ask('other@example.com')->assertExactJson(['ok' => false, 'reason' => 'email']);
        $ask('aai@example.com', str_repeat('x', 48))->assertExactJson(['ok' => false, 'reason' => 'unknown']);

        $this->school->forceFill(['recognition_status' => 'pending'])->save();
        $ask('aai@example.com')->assertExactJson(['ok' => false, 'reason' => 'school']);
        $this->school->forceFill(['recognition_status' => 'verified'])->save();

        foreach (['revoked', 'accepted'] as $status) {
            $invitation->update(['status' => $status]);
            $ask('aai@example.com')->assertExactJson(['ok' => false, 'reason' => 'unknown']);
        }
        $this->postJson('/hub/invitation', ['token' => $invitation->token, 'email' => 'aai@example.com'])->assertNotFound();
    }

    public function test_the_exam_module_opens_with_the_same_sign_in(): void
    {
        $this->child->forceFill(['password_change_required' => false])->save();
        $this->get(route('competitive-exams.index'))->assertRedirect(route('login'));
        $this->withHeaders($this->identity('501', $this->child->email))->get(route('competitive-exams.index'))->assertOk();
        $this->assertAuthenticatedAs($this->child);
        $this->get(route('dashboard.student'))->assertOk()->assertSee(route('competitive-exams.index'));
    }
}
