<?php

use App\Models\AuditLog;
use App\Models\District;
use App\Models\OfficerJurisdiction;
use App\Models\State;
use App\Models\User;
use App\Services\ComplaintLadder;
use App\Services\EmailSignIn;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/** Who decides complaints at each of the four levels, and where nobody does yet. */
new #[Layout('layouts.app')] class extends Component
{
    public string $email = '';

    public string $level = '1';

    public string $district = '';

    public string $state = '';

    public string $flash = '';

    public function appoint(ComplaintLadder $ladder): void
    {
        $v = $this->validate([
            'email' => ['required', 'email'], 'level' => ['required', 'integer', 'between:1,4'],
            'district' => ['required_if:level,1', 'nullable', 'exists:districts,id'], 'state' => ['required_if:level,2', 'nullable', 'exists:states,id'],
        ], ['district.required_if' => 'Choose the district.', 'state.required_if' => 'Choose the state.']);
        $user = User::where('email', EmailSignIn::normalize($v['email']))->first();

        if ($user === null || ! $user->hasVerifiedEmail()) {
            $this->addError('email', 'Nobody with this confirmed email has opened Education yet. Ask them to sign in at bkesari.com and ask for access to Education, then appoint them here.');

            return;
        }

        $level = (int) $v['level'];
        $user->hasRole(ComplaintLadder::LEVELS[$level]['role']) || $user->assignRole(ComplaintLadder::LEVELS[$level]['role']);

        if ($level <= 2) {
            OfficerJurisdiction::firstOrCreate($level === 1 ? ['user_id' => $user->id, 'level' => 'district', 'district_id' => (int) $v['district']] : ['user_id' => $user->id, 'level' => 'state', 'state_id' => (int) $v['state']]);
        }

        AuditLog::record('officer.appointed', Auth::id(), $user, ['level' => $level, 'district_id' => $level === 1 ? (int) $v['district'] : null, 'state_id' => $level === 2 ? (int) $v['state'] : null]);
        $picked = $ladder->pickUpWaiting();
        $this->reset(['email', 'district', 'state']);
        $this->flash = "{$user->name} is appointed as ".ComplaintLadder::name($level).'.'.($picked ? " {$picked} waiting complaints went to officers." : '');
    }

    public function end(int $userId, int $level, ?int $areaId = null): void
    {
        abort_unless(isset(ComplaintLadder::LEVELS[$level]), 404);
        $user = User::findOrFail($userId);

        if ($level <= 2) {
            $column = $level === 1 ? 'district' : 'state';
            OfficerJurisdiction::where('user_id', $user->id)->where('level', $column)->where($column.'_id', $areaId)->delete();
        }

        // The role goes with the last area.
        if ($level > 2 || ! OfficerJurisdiction::where('user_id', $user->id)->where('level', $level === 1 ? 'district' : 'state')->exists()) {
            $user->removeRole(ComplaintLadder::LEVELS[$level]['role']);
        }

        AuditLog::record('officer.ended', Auth::id(), $user, ['level' => $level, 'area_id' => $areaId]);
        $this->flash = "{$user->name} no longer decides complaints as ".ComplaintLadder::name($level).'.';
    }

    public function with(): array
    {
        $areas = OfficerJurisdiction::with(['user:id,name,email', 'district:id,name', 'state:id,name'])->get();
        $people = fn (int $level) => User::role(ComplaintLadder::LEVELS[$level]['role'])->orderBy('name')->get(['id', 'name', 'email'])
            ->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'area' => null, 'area_id' => null]);
        $byArea = fn (string $level) => $areas->where('level', $level)->filter(fn ($a): bool => $a->user !== null)
            ->map(fn ($a): array => ['id' => $a->user->id, 'name' => $a->user->name, 'email' => $a->user->email, 'area' => $a->{$level}?->name, 'area_id' => $a->{$level.'_id'}])->sortBy('area')->values();

        return [
            'officers' => [1 => $byArea('district'), 2 => $byArea('state'), 3 => $people(3), 4 => $people(4)],
            'districts' => District::with('state:id,name')->orderBy('name')->get(),
            'states' => State::orderBy('name')->get(['id', 'name']),
            'without' => [
                1 => District::whereNotIn('id', $areas->where('level', 'district')->pluck('district_id'))->orderBy('name')->pluck('name'),
                2 => State::whereNotIn('id', $areas->where('level', 'state')->pluck('state_id'))->orderBy('name')->pluck('name'),
            ],
        ];
    }
}; ?>

<div>
    <x-slot name="title">Complaint officers</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">Complaint officers</h2></x-slot>

    <div class="py-8 max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-6">
        @if ($flash) <div role="status" aria-live="polite" class="bg-green-50 border border-green-200 text-green-800 rounded-lg p-4 text-sm">{{ $flash }}</div> @endif

        @foreach (ComplaintLadder::LEVELS as $n => $l)
            <section class="bg-white rounded-lg shadow p-6" aria-labelledby="level-{{ $n }}">
                <h3 id="level-{{ $n }}" class="font-semibold text-gray-900 mb-3">{{ $n }}. {{ $l['name'] }} ({{ $l['of'] }})</h3>
                @forelse ($officers[$n] as $o)
                    <div wire:key="officer-{{ $n }}-{{ $o['id'] }}-{{ $o['area_id'] }}" class="flex flex-wrap items-center justify-between gap-3 py-2 border-b last:border-0 text-sm">
                        <span>{{ $o['name'] }}, {{ $o['email'] }}@if ($o['area']): <strong>{{ $o['area'] }}</strong>@endif</span>
                        <button type="button" wire:click="end({{ $o['id'] }}, {{ $n }}{{ $o['area_id'] ? ', '.$o['area_id'] : '' }})" wire:confirm="End this appointment of {{ $o['name'] }}?" aria-label="End the appointment of {{ $o['name'] }}" class="text-red-600 hover:underline">End</button>
                    </div>
                @empty
                    <p class="text-sm text-amber-900">Nobody. Complaints pass over this level.</p>
                @endforelse
                @if (($without[$n] ?? collect())->isNotEmpty() && $officers[$n]->isNotEmpty()) <p class="text-sm text-amber-900 mt-3">Nobody for: {{ $without[$n]->join(', ') }}.</p> @endif
            </section>
        @endforeach

        <form wire:submit="appoint" class="bg-white rounded-lg shadow p-6 space-y-4">
            <h3 class="font-semibold text-gray-900">Appoint an officer</h3>
            <div class="grid sm:grid-cols-2 gap-4">
                <x-erp-field label="Their email" name="email" type="email" />
                <div>
                    <label for="level" class="block text-sm font-medium text-gray-700 mb-1">Level</label>
                    <select wire:model.live="level" id="level" class="w-full rounded border-gray-300 text-sm">@foreach (ComplaintLadder::LEVELS as $n => $l) <option value="{{ $n }}">{{ $n }}. {{ $l['name'] }}</option> @endforeach</select>
                </div>
                @if ($level === '1')
                    <x-erp-field label="District" name="district" type="select"><option value="">Choose</option>@foreach ($districts as $d) <option value="{{ $d->id }}">{{ $d->name }}, {{ $d->state->name }}</option> @endforeach</x-erp-field>
                @elseif ($level === '2')
                    <x-erp-field label="State" name="state" type="select"><option value="">Choose</option>@foreach ($states as $s) <option value="{{ $s->id }}">{{ $s->name }}</option> @endforeach</x-erp-field>
                @endif
            </div>
            <x-erp-button>Appoint</x-erp-button>
        </form>
    </div>
</div>
