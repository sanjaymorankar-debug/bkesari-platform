<?php

use App\Models\User;
use App\Rules\NotReservedEmail;
use App\Services\EmailSignIn;
use App\Services\StudentAccountService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/** A student with a school-made sign-in makes the account theirs alone. */
new #[Layout('layouts.app')] class extends Component
{
    public string $email = '';

    #[Locked]
    public string $sentTo = '';

    #[Locked]
    public ?string $shownCode = null;

    public string $code = '';

    public string $password = '';

    public string $password_confirmation = '';

    public function mount(): void
    {
        if (! Auth::user()->isSchoolMade()) {
            $this->redirect(route('dashboard'), navigate: true);
        }
    }

    public function sendCode(StudentAccountService $accounts): void
    {
        abort_unless(Auth::user()->isSchoolMade(), 403);
        $this->validate(['email' => ['required', 'string', 'email', 'max:255', new NotReservedEmail]]);
        $email = EmailSignIn::normalize($this->email);

        // The school may have typed the student's real address when it made the account.
        if (User::where('email', $email)->whereKeyNot(Auth::id())->exists()) {
            $this->addError('email', 'This email address cannot be used here. Try another one.');

            return;
        }

        $result = $accounts->sendOwnEmailCode(Auth::user(), $email, (string) request()->ip());

        if ($result['status'] !== 'sent') {
            $this->addError('email', $result['status'] === 'throttled' ? 'Too many codes asked for. Try again later.' : 'We could not send an email just now. Try again later.');

            return;
        }

        $this->sentTo = $email;
        $this->shownCode = $result['code'] ?? null;
    }

    public function confirm(StudentAccountService $accounts): void
    {
        $user = Auth::user();
        abort_unless($user->isSchoolMade() && $this->sentTo !== '', 403);
        $v = $this->validate(['code' => ['required', 'string', 'max:10'], 'password' => ['required', 'string', Password::defaults(), 'confirmed']]);

        if (! $accounts->confirmOwnEmail($user, $this->sentTo, $v['code'], $v['password'])) {
            $this->addError('code', 'This code is not right or has expired. Ask for a new one if you need it.');

            return;
        }

        $this->redirect(route('dashboard'), navigate: true);
    }
}; ?>

<div>
    <x-slot name="title">Make this account your own</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">Make this account your own</h2></x-slot>
    <div class="py-8 max-w-3xl mx-auto sm:px-6 lg:px-8 space-y-6">
        <div class="bg-white rounded-lg shadow p-6 space-y-3 text-sm text-gray-700">
            <p>Your school made this sign-in, and it can reset the password. So this account opens your school pages, but not private things such as complaints, ratings, and your growth and health records.</p>
            <p>Add an email address that only you read. After that nobody at the school can get into this account, and everything opens.</p>
            <p>From then on you sign in at bkesari.com with your email: ask for a code, or use Google. “Forgot password?” there sets a password for it.</p>
            <p>If you or someone else is not safe, you do not have to wait. Call Childline on 1098 at any hour, free, or the police on 112. You can also open your school’s page and choose to report a serious concern.</p>
        </div>
        @if ($sentTo === '')
            <form wire:submit="sendCode" class="bg-white rounded-lg shadow p-6 space-y-4">
                <x-erp-field label="Your own email address" name="email" type="email" autocomplete="email" />
                <x-erp-button>Send me a code</x-erp-button>
            </form>
        @else
            <form wire:submit="confirm" class="bg-white rounded-lg shadow p-6 space-y-4">
                <p class="text-sm text-gray-600">We sent a 6-digit code to {{ $sentTo }}. It works for 10 minutes.@if ($shownCode) On this test copy the code is <strong>{{ $shownCode }}</strong>.@endif</p>
                <x-erp-field label="Code" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" />
                <x-erp-field label="New password" name="password" type="password" autocomplete="new-password" />
                <x-erp-field label="New password again" name="password_confirmation" type="password" autocomplete="new-password" />
                <x-erp-button>Make this account my own</x-erp-button>
            </form>
        @endif
    </div>
</div>
