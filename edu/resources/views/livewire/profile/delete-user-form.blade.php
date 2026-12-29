<?php

use App\Livewire\Actions\Logout;
use Illuminate\Support\Facades\Auth;
use Livewire\Volt\Component;

new class extends Component
{
    public string $password = '';

    /**
     * Delete the currently authenticated user.
     */
    public function deleteUser(Logout $logout): void
    {
        abort_if(Auth::user()->keepsSchoolHistory(), 403, 'This account carries school history and cannot be deleted.');

        $this->validate([
            'password' => ['required', 'string', 'current_password'],
        ]);

        tap(Auth::user(), $logout(...))->delete();

        $this->redirect(route('home'), navigate: true);
    }
}; ?>

<section class="space-y-6">
    @if (Auth::user()->keepsSchoolHistory())
        <header>
            <h2 class="edu-panel__title">{{ __('Your account is kept') }}</h2>
            @if (Auth::user()->hasRole('student'))
                <p class="edu-panel__intro">{{ __('Your school history stays with you from class to class until you pass out, so this account and its records cannot be deleted. If something in them is wrong, ask your school to correct it.') }}</p>
                <p class="mt-4"><a href="{{ route('school-erp.history', Auth::id()) }}" wire:navigate class="k-btn k-btn--secondary">{{ __('My history') }}</a></p>
            @else
                <p class="edu-panel__intro">{{ __('Students’ school records depend on this account, so it cannot be deleted.') }}</p>
            @endif
        </header>
    @else
    <header>
        <h2 class="edu-panel__title">
            {{ __('Delete Account') }}
        </h2>

        <p class="edu-panel__intro">
            {{ __('Once your account is deleted, all of its resources and data will be permanently deleted. Before deleting your account, please download any data or information that you wish to retain.') }}
        </p>
    </header>

    <x-danger-button
        x-data=""
        x-on:click.prevent="$dispatch('open-modal', 'confirm-user-deletion')"
    >{{ __('Delete Account') }}</x-danger-button>

    <x-modal name="confirm-user-deletion" :show="$errors->isNotEmpty()" focusable>
        <form wire:submit="deleteUser" class="p-6">

            <h2 class="text-lg font-medium text-gray-900">
                {{ __('Are you sure you want to delete your account?') }}
            </h2>

            <p class="mt-1 text-sm text-gray-600">
                {{ __('Once your account is deleted, all of its resources and data will be permanently deleted. Please enter your password to confirm you would like to permanently delete your account.') }}
            </p>

            <div class="mt-6">
                <x-input-label for="password" value="{{ __('Password') }}" class="sr-only" />

                <x-text-input
                    wire:model="password"
                    id="password"
                    name="password"
                    type="password"
                    class="mt-1 block w-3/4"
                    placeholder="{{ __('Password') }}"
                />

                <x-input-error :messages="$errors->get('password')" class="mt-2" />
            </div>

            <div class="mt-6 flex justify-end">
                <x-secondary-button x-on:click="$dispatch('close')">
                    {{ __('Cancel') }}
                </x-secondary-button>

                <x-danger-button class="ms-3">
                    {{ __('Delete Account') }}
                </x-danger-button>
            </div>
        </form>
    </x-modal>
    @endif
</section>
