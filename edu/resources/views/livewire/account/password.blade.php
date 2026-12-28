<?php

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/** The first sign-in with a password somebody else made: choose your own. */
new #[Layout('layouts.app')] class extends Component
{
    public string $password = '';

    public string $password_confirmation = '';

    public function mount(): void
    {
        if (! Auth::user()->password_change_required) {
            $this->redirect(route('dashboard'), navigate: true);
        }
    }

    public function save(): void
    {
        $user = Auth::user();
        abort_unless($user->password_change_required, 403);
        $v = $this->validate(['password' => ['required', 'string', Password::defaults(), 'confirmed', function (string $a, mixed $value, Closure $fail) use ($user): void {
            ! Hash::check((string) $value, $user->password) || $fail('Choose a password that is different from the one you were given.');
        }]]);
        $user->forceFill(['password' => Hash::make($v['password']), 'password_change_required' => false])->save();
        $this->redirect(route('dashboard'), navigate: true);
    }
}; ?>

<div>
    <x-slot name="title">Choose your password</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">Choose your own password</h2></x-slot>
    <div class="py-8 max-w-3xl mx-auto sm:px-6 lg:px-8">
        <form wire:submit="save" class="bg-white rounded-lg shadow p-6 space-y-4">
            <p class="text-sm text-gray-600">You signed in with a password that was made for you. Choose one that only you know.</p>
            <x-erp-field label="New password" name="password" type="password" autocomplete="new-password" />
            <x-erp-field label="New password again" name="password_confirmation" type="password" autocomplete="new-password" />
            <x-erp-button>Save password</x-erp-button>
        </form>
    </div>
</div>
