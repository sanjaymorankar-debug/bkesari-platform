<?php

use App\Livewire\Concerns\ClearsOldErrors;
use App\Models\School;
use App\Models\StudentLeaveRequest;
use App\Services\SchoolErpAccess;
use App\Services\StudentLeaveService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/** Leave for the class teacher and the school's management to decide. */
new #[Layout('layouts.app')] class extends Component
{
    use ClearsOldErrors, WithPagination;

    #[Locked]
    public School $school;

    /** @var array<int|string, string> */
    public array $notes = [];

    public string $flash = '';

    public function mount(School $school): void
    {
        $this->school = $school;
        $access = app(SchoolErpAccess::class);
        abort_unless($access->manages(Auth::user(), $school->id) || $access->isTeacherAt(Auth::user(), $school->id), 403, 'Leave requests are for this school’s staff.');
    }

    public function decide(int $id, bool $approve, StudentLeaveService $service): void
    {
        $leave = $service->visibleTo(Auth::user(), $this->school->id)->findOrFail($id);
        $service->decide(Auth::user(), $leave, $approve, mb_substr(trim((string) ($this->notes[$id] ?? '')), 0, 300));
        $this->flash = $approve ? 'Leave approved.' : 'Leave refused.';
    }

    public function with(StudentLeaveService $service): array
    {
        $all = fn () => $service->visibleTo(Auth::user(), $this->school->id)->with(['student:id,name', 'decidedBy:id,name']);
        $waiting = $all()->where('status', 'waiting')->orderBy('from_day')->get();

        return [
            'waiting' => $waiting,
            'mine' => $waiting->filter(fn (StudentLeaveRequest $l): bool => $service->canDecide(Auth::user(), $l))->modelKeys(),
            'decided' => $all()->whereIn('status', ['approved', 'refused'])->orderByDesc('decided_at')->paginate(25),
        ];
    }
}; ?>

<div>
    <x-slot name="title">Student leave</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">Student leave — {{ $school->name }}</h2></x-slot>

    <div class="py-8 max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-6">
        @if ($flash)
            <div role="status" aria-live="polite" class="bg-green-50 border border-green-200 text-green-800 rounded-lg p-4 text-sm">{{ $flash }}</div>
        @endif
        <x-input-error :messages="$errors->get('leave')" />

        <div class="bg-white rounded-lg shadow p-6 space-y-4">
            <h3 class="font-semibold text-gray-900">Waiting ({{ $waiting->count() }})</h3>
            @forelse ($waiting as $leave)
                <div wire:key="leave-{{ $leave->id }}" class="py-4 border-b last:border-0 text-sm space-y-2">
                    <p class="font-medium text-gray-900">{{ $leave->student->name }}, {{ $leave->from_day->format('j M Y') }}@if (! $leave->to_day->equalTo($leave->from_day)) to {{ $leave->to_day->format('j M Y') }}@endif</p>
                    <p class="text-gray-700">{{ $leave->reason }}</p>
                    @if (in_array($leave->id, $mine, true))
                        <div class="flex flex-wrap items-center gap-3">
                            <input type="text" wire:model="notes.{{ $leave->id }}" maxlength="300" aria-label="Note for {{ $leave->student->name }}’s family" placeholder="Note for the family (optional)" class="rounded border-gray-300 text-sm">
                            <button type="button" wire:click="decide({{ $leave->id }}, true)" aria-label="Approve leave for {{ $leave->student->name }}" class="px-4 py-2 text-sm rounded bg-indigo-600 text-white hover:bg-indigo-700">Approve</button>
                            <button type="button" wire:click="decide({{ $leave->id }}, false)" aria-label="Refuse leave for {{ $leave->student->name }}" class="px-4 py-2 text-sm rounded border border-gray-300 text-gray-700">Refuse</button>
                        </div>
                    @else
                        <p class="text-xs text-gray-600">Your own child’s leave: another member of staff has to decide it.</p>
                    @endif
                </div>
            @empty
                <p class="text-sm text-gray-600">No leave is waiting.</p>
            @endforelse
        </div>

        <div class="bg-white rounded-lg shadow p-6 overflow-x-auto">
            <h3 class="font-semibold text-gray-900 mb-4">Decided</h3>
            <table class="w-full text-sm text-left">
                <thead class="text-gray-600 border-b"><tr>@foreach (['Student', 'Days', 'Result', 'Decided by'] as $h) <th scope="col" class="py-2 pr-4">{{ $h }}</th> @endforeach</tr></thead>
                <tbody>
                    @forelse ($decided as $leave)
                        <tr wire:key="decided-{{ $leave->id }}" class="border-b last:border-0">
                            <th scope="row" class="py-2 pr-4 font-normal">{{ $leave->student->name }}</th>
                            <td class="py-2 pr-4">{{ $leave->from_day->format('j M') }} to {{ $leave->to_day->format('j M Y') }}</td>
                            <td class="py-2 pr-4">{{ ucfirst($leave->status) }}</td>
                            <td class="py-2 pr-4">{{ $leave->decidedBy?->name ?? 'A former member of staff' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="py-4 text-gray-600">Nothing decided yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
            <div class="mt-4">{{ $decided->links() }}</div>
        </div>
    </div>
</div>
