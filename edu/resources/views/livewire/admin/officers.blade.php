<?php

use App\Livewire\Concerns\ClearsOldErrors;
use App\Models\AuditLog;
use App\Models\District;
use App\Models\OfficerJurisdiction;
use App\Models\SchoolStaff;
use App\Models\State;
use App\Models\TeacherSchoolRelationship;
use App\Models\User;
use App\Services\ComplaintRouteService;
use App\Services\EmailSignIn;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/** The system admin appoints who holds each of the four authorities a complaint goes through. */
new #[Layout('layouts.app')] class extends Component
{
    use ClearsOldErrors;

    public string $email = '';

    public string $level = '1';

    public string $districtId = '';

    public string $stateId = '';

    public string $flash = '';

    public function appoint(): void
    {
        $v = $this->validate([
            'email' => ['required', 'email'], 'level' => ['required', 'in:1,2,3,4'],
            'districtId' => ['required_if:level,1', 'nullable', 'exists:districts,id'], 'stateId' => ['required_if:level,2', 'nullable', 'exists:states,id'],
        ], ['districtId.required_if' => 'Choose a district.', 'stateId.required_if' => 'Choose a state.']);
        $level = (int) $v['level'];
        $user = User::where('email', EmailSignIn::normalize($v['email']))->first();

        $problem = match (true) {
            $user === null => 'Nobody has an Education account with this email. Ask them to register at bkesari.com and request Education as “Government officer” first.',
            ! $user->hasVerifiedEmail() => 'This person has not confirmed their email yet, so complaints cannot be sent to it.',
            SchoolStaff::where('user_id', $user->id)->exists() || TeacherSchoolRelationship::where('user_id', $user->id)->where('status', 'verified')->exists() => 'This person works at a school, so they cannot judge complaints about schools.',
            array_diff(ComplaintRouteService::levelsOf($user), [$level]) !== [] => 'This person already holds another level. The four levels check each other, so nobody can hold two.',
            default => null,
        };

        if ($problem !== null) {
            throw ValidationException::withMessages(['email' => $problem]);
        }

        $user->assignRole(ComplaintRouteService::ROLES[$level]);

        if ($level <= 2) {
            OfficerJurisdiction::firstOrCreate(['user_id' => $user->id, 'level' => $level === 1 ? 'district' : 'state', 'district_id' => $level === 1 ? $v['districtId'] : null, 'state_id' => $level === 2 ? $v['stateId'] : null]);
        }

        AuditLog::record('officer.appointed', Auth::id(), $user, ['level' => $level, 'district_id' => $level === 1 ? (int) $v['districtId'] : null, 'state_id' => $level === 2 ? (int) $v['stateId'] : null]);
        $this->flash = "{$user->name} is appointed: ".lcfirst(ComplaintRouteService::LEVELS[$level]).'.';
        $this->reset(['email', 'districtId', 'stateId']);
    }

    public function dismiss(int $userId, int $level, ?int $jurisdictionId = null): void
    {
        $user = User::findOrFail($userId);
        abort_unless(isset(ComplaintRouteService::ROLES[$level]), 404);

        if ($jurisdictionId !== null) {
            OfficerJurisdiction::where('user_id', $user->id)->findOrFail($jurisdictionId)->delete();
        }

        if ($level > 2 || ! OfficerJurisdiction::where('user_id', $user->id)->where('level', $level === 1 ? 'district' : 'state')->exists()) {
            $user->removeRole(ComplaintRouteService::ROLES[$level]);
        }

        AuditLog::record('officer.dismissed', Auth::id(), $user, ['level' => $level]);
        $this->flash = "{$user->name} no longer holds this.";
    }

    public function with(): array
    {
        $areas = OfficerJurisdiction::with('user:id,name,email')->get();
        $holders = fn (string $role) => User::whereHas('roles', fn ($q) => $q->where('name', $role))->orderBy('name')->get(['id', 'name', 'email']);

        return [
            'states' => State::orderBy('name')->get(['id', 'name']),
            'districts' => District::with('state:id,name')->orderBy('name')->get(),
            'byDistrict' => $areas->where('level', 'district')->groupBy('district_id'),
            'byState' => $areas->where('level', 'state')->groupBy('state_id'),
            'central' => $holders('national_admin'),
            'vigilance' => $holders('vigilance_officer'),
        ];
    }
}; ?>

<div>
    <x-slot name="title">Complaint officers</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">Complaint officers</h2></x-slot>
    <div class="py-8 max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-6">
        @if ($flash) <div role="status" aria-live="polite" class="bg-green-50 border border-green-200 text-green-800 rounded-lg p-4 text-sm">{{ $flash }}</div> @endif
        <p class="text-sm text-gray-600">A complaint starts with the district education officer and moves up when it is not solved in time. A level with nobody in it is skipped. The vigilance officer gets a copy of every step.</p>

        <form wire:submit="appoint" class="bg-white rounded-lg shadow p-6 space-y-4">
            <h3 class="font-semibold text-gray-900">Appoint someone</h3>
            <div class="grid sm:grid-cols-2 gap-4">
                <x-erp-field label="Their official email" name="email" type="email" />
                <div><label for="level" class="block text-sm font-medium text-gray-700 mb-1">Level</label><select wire:model.live="level" id="level" class="w-full rounded border-gray-300 text-sm">@foreach (ComplaintRouteService::LEVELS as $n => $name) <option value="{{ $n }}">{{ $n }}. {{ $name }}</option> @endforeach</select></div>
                @if ($level === '1') <x-erp-field label="District" name="districtId" type="select"><option value="">Choose</option>@foreach ($districts as $d) <option value="{{ $d->id }}">{{ $d->name }}, {{ $d->state->name }}</option> @endforeach</x-erp-field> @endif
                @if ($level === '2') <x-erp-field label="State" name="stateId" type="select"><option value="">Choose</option>@foreach ($states as $s) <option value="{{ $s->id }}">{{ $s->name }}</option> @endforeach</x-erp-field> @endif
            </div>
            <x-erp-button>Appoint</x-erp-button>
        </form>

        @foreach ([[1, $districts, $byDistrict], [2, $states, $byState]] as [$n, $places, $held])
            <div class="bg-white rounded-lg shadow p-6">
                <h3 class="font-semibold text-gray-900 mb-3">{{ $n }}. {{ ComplaintRouteService::LEVELS[$n] }}</h3>
                @foreach ($places as $p)
                    <div wire:key="place-{{ $n }}-{{ $p->id }}" class="flex flex-wrap justify-between gap-3 py-2 border-b last:border-0 text-sm">
                        <span class="text-gray-900">{{ $p->name }}</span>
                        <span class="text-gray-700">@forelse ($held->get($p->id, collect()) as $j) <span class="block">{{ $j->user->name }}, {{ $j->user->email }} <button type="button" wire:click="dismiss({{ $j->user_id }}, {{ $n }}, {{ $j->id }})" wire:confirm="Take this away from {{ $j->user->name }}?" aria-label="Remove {{ $j->user->name }} from {{ $p->name }}" class="text-red-600 hover:underline">Remove</button></span> @empty <strong class="text-red-600">Nobody</strong> @endforelse</span>
                    </div>
                @endforeach
            </div>
        @endforeach
        @foreach ([[3, $central], [4, $vigilance]] as [$n, $people])
            <div class="bg-white rounded-lg shadow p-6 text-sm">
                <h3 class="font-semibold text-gray-900 mb-3">{{ $n }}. {{ ComplaintRouteService::LEVELS[$n] }}</h3>
                @forelse ($people as $u) <p wire:key="holder-{{ $n }}-{{ $u->id }}" class="py-1 text-gray-700">{{ $u->name }}, {{ $u->email }} <button type="button" wire:click="dismiss({{ $u->id }}, {{ $n }})" wire:confirm="Take this away from {{ $u->name }}?" aria-label="Remove {{ $u->name }}" class="text-red-600 hover:underline">Remove</button></p> @empty <p><strong class="text-red-600">Nobody</strong></p> @endforelse
            </div>
        @endforeach
    </div>
</div>
