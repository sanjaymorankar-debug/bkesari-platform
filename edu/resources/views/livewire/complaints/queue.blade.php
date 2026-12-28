<?php

use App\Models\Complaint;
use App\Models\OfficerJurisdiction;
use App\Services\ComplaintLadder;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/**
 * An authority's complaints: those waiting for it, nearest last date first. The
 * vigilance team sees every complaint in the country, whoever has it.
 */
new #[Layout('layouts.app')] class extends Component
{
    use WithPagination;

    #[Url]
    public string $show = 'open';

    public function mount(): void
    {
        $this->level();
    }

    private function level(): int
    {
        foreach (array_reverse(ComplaintLadder::LEVELS, true) as $level => $l) {
            if (Auth::user()->hasRole($l['role'])) {
                return $level;
            }
        }

        abort(403, 'This page is for the officers who decide complaints.');
    }

    public function updatedShow(): void
    {
        $this->resetPage();
    }

    public function with(): array
    {
        $level = $this->level();
        $area = OfficerJurisdiction::where('user_id', Auth::id());
        $seen = Complaint::query()
            ->when($level === 1, fn ($q) => $q->whereIn('district_id', (clone $area)->where('level', 'district')->select('district_id')))
            ->when($level === 2, fn ($q) => $q->whereIn('state_id', (clone $area)->where('level', 'state')->select('state_id')));
        $open = fn ($q) => $q->whereNotIn('status', ComplaintLadder::DONE);
        $views = [
            'open' => ['With me now', (clone $seen)->where($open)->where('level', $level)],
            'late' => ['Past the last date', (clone $seen)->where($open)->where('status', '!=', 'action_taken')->where('level_due_at', '<', now())],
            'review' => ['To review', (clone $seen)->whereHas('steps', fn ($q) => $q->where('level', '<', ComplaintLadder::TOP)->whereNotNull('acted_at')->whereNull('review'))],
            'all' => ['All', (clone $seen)],
        ];

        if ($level !== ComplaintLadder::TOP) {
            unset($views['review']);
        }

        $chosen = isset($views[$this->show]) ? $this->show : 'open';

        return [
            'level' => $level,
            'chosen' => $chosen,
            'views' => collect($views)->map(fn (array $v): array => ['label' => $v[0], 'count' => $v[1]->count()]),
            'complaints' => $views[$chosen][1]->with(['school:id,name', 'district:id,name', 'state:id,name', 'category:id,name'])
                ->orderByRaw('case when level_due_at is null then 1 else 0 end')->orderBy('level_due_at')->orderBy('id')->paginate(25),
        ];
    }
}; ?>

<div>
    <x-slot name="title">Complaints</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">Complaints: {{ ComplaintLadder::name($level) }}</h2></x-slot>

    <div class="py-8 max-w-6xl mx-auto sm:px-6 lg:px-8 space-y-6">
        <div class="flex flex-wrap gap-3" role="group" aria-label="Show">
            @foreach ($views as $key => $v)
                <button type="button" wire:click="$set('show', '{{ $key }}')" aria-pressed="{{ $chosen === $key ? 'true' : 'false' }}" class="px-4 py-2 text-sm rounded border {{ $chosen === $key ? 'bg-indigo-600 border-indigo-600 text-white' : 'border-gray-300 text-gray-700 hover:bg-gray-50' }}">{{ $v['label'] }} ({{ $v['count'] }})</button>
            @endforeach
        </div>

        <div class="bg-white rounded-lg shadow p-6 overflow-x-auto">
            @if ($complaints->isEmpty())
                <p class="text-sm text-gray-600">No complaints here.</p>
            @else
                <table class="w-full text-sm text-left">
                    <thead class="text-gray-600 border-b"><tr>@foreach (['Complaint', 'School', 'About', 'With', 'Last date', 'Status'] as $h) <th scope="col" class="py-2 pr-4">{{ $h }}</th> @endforeach</tr></thead>
                    <tbody>
                        @foreach ($complaints as $c)
                            @php $late = $c->level_due_at?->isPast() && ! in_array($c->status, [...ComplaintLadder::DONE, 'action_taken'], true); @endphp
                            <tr wire:key="complaint-{{ $c->id }}" class="border-b last:border-0 align-top">
                                <th scope="row" class="py-3 pr-4 font-normal whitespace-nowrap"><a href="{{ route('complaints.show', $c) }}" wire:navigate class="text-indigo-600 hover:underline">{{ $c->complaint_number }}</a><br><span class="text-gray-600">{{ ucfirst($c->severity) }}</span></th>
                                <td class="py-3 pr-4">{{ $c->school->name }}<br><span class="text-gray-600">{{ $c->district->name }}, {{ $c->state->name }}</span></td>
                                <td class="py-3 pr-4">{{ $c->category->name }}</td>
                                <td class="py-3 pr-4">{{ $c->level }}. {{ ComplaintLadder::LEVELS[$c->level]['name'] }}</td>
                                <td class="py-3 pr-4 whitespace-nowrap">{{ $c->level_due_at?->timezone('Asia/Kolkata')->format('j M Y') ?? '—' }}@if ($late) <strong class="block text-red-600">Late</strong>@endif</td>
                                <td class="py-3 pr-4"><x-complaint-status :status="$c->status" /></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <div class="mt-4">{{ $complaints->links() }}</div>
            @endif
        </div>
    </div>
</div>
