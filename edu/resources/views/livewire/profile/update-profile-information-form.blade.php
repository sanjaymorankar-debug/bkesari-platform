<?php

use App\Models\User;
use App\Rules\NotReservedEmail;
use App\Support\BuiltinAdmins;
use App\Support\IndianMobile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\Rule;
use Livewire\Volt\Component;

new class extends Component
{
    public string $name = '';
    public string $email = '';
    public string $mobile = '';

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $this->name = Auth::user()->name;
        $this->email = Auth::user()->email;
        $this->mobile = (string) Auth::user()->mobile;
    }

    /**
     * Update the profile information for the currently authenticated user.
     */
    public function updateProfileInformation(): void
    {
        $user = Auth::user();

        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            // No account takes a built-in administrator's address, and a
            // built-in administrator keeps its own (D-036): it is how their
            // username finds the same row every time.
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique(User::class)->ignore($user->id),
                // A school-made account changes its address where a code proves it (account.own).
                BuiltinAdmins::isBuiltin($user) || $user->isSchoolMade() ? Rule::in([$user->email]) : new NotReservedEmail],
            'mobile' => ['nullable', 'string', 'max:20', function (string $attribute, mixed $value, Closure $fail) use ($user): void {
                $normalized = IndianMobile::normalize($value);
                if ($normalized === null) {
                    $fail(__('Enter a 10-digit Indian mobile number, like 98765 43210.'));
                } elseif (User::where('mobile', $normalized)->whereKeyNot($user->id)->exists()) {
                    $fail(__('This mobile number is already used by another account.'));
                }
            }],
        ], [
            'email.in' => $user->isSchoolMade() ? 'Use “Make this account my own” to add your own email address.' : __('A built-in administrator account keeps its email address.'),
        ]);

        $validated['mobile'] = filled($validated['mobile'] ?? null) ? IndianMobile::normalize($validated['mobile']) : null;

        $user->fill($validated);

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        $user->save();

        $this->mobile = (string) $user->mobile;
        $this->dispatch('profile-updated', name: $user->name);
    }

    /**
     * Send an email verification notification to the current user.
     */
    public function sendVerification(): void
    {
        $user = Auth::user();

        if ($user->hasVerifiedEmail()) {
            $this->redirectIntended(default: route('dashboard', absolute: false));

            return;
        }

        $user->sendEmailVerificationNotification();

        Session::flash('status', 'verification-link-sent');
    }
}; ?>

<section>
    <header>
        <h2 class="edu-panel__title">
            {{ __('Profile Information') }}
        </h2>

        <p class="edu-panel__intro">
            {{ __("Update your account's profile information, email address and mobile number.") }}
        </p>
    </header>

    <form wire:submit="updateProfileInformation" class="mt-6 space-y-6">
        <div>
            <x-input-label for="name" :value="__('Name')" />
            <x-text-input wire:model="name" id="name" name="name" type="text" class="mt-1 block w-full" required autocomplete="name" />
            <x-input-error class="mt-2" :messages="$errors->get('name')" />
        </div>

        <div>
            <x-input-label for="email" :value="__('Email')" />
            <x-text-input wire:model="email" id="email" name="email" type="email" class="mt-1 block w-full" required autocomplete="username" />
            <x-input-error class="mt-2" :messages="$errors->get('email')" />

            @if (auth()->user() instanceof \Illuminate\Contracts\Auth\MustVerifyEmail && ! auth()->user()->hasVerifiedEmail())
                <div>
                    <p class="text-sm mt-2 text-gray-800">
                        {{ __('Your email address is unverified.') }}

                        <button wire:click.prevent="sendVerification" class="underline text-sm text-gray-600 hover:text-gray-900 rounded-md focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500">
                            {{ __('Click here to re-send the verification email.') }}
                        </button>
                    </p>

                    @if (session('status') === 'verification-link-sent')
                        <p class="mt-2 font-medium text-sm text-green-600">
                            {{ __('A new verification link has been sent to your email address.') }}
                        </p>
                    @endif
                </div>
            @endif
        </div>

        <div>
            <x-input-label for="mobile" :value="__('Mobile number (optional)')" />
            <x-text-input wire:model="mobile" id="mobile" name="mobile" type="tel" inputmode="tel" class="mt-1 block w-full" autocomplete="tel-national" placeholder="98765 43210" aria-describedby="profile-mobile-hint" />
            <p id="profile-mobile-hint" class="k-hint mt-1">{{ __('Sign-in codes go by email for now; a code by text message will come later.') }}</p>
            <x-input-error class="mt-2" :messages="$errors->get('mobile')" />
        </div>

        <div class="flex items-center gap-4">
            <x-primary-button>{{ __('Save') }}</x-primary-button>

            <x-action-message class="me-3" on="profile-updated">
                {{ __('Saved.') }}
            </x-action-message>
        </div>
    </form>
</section>
