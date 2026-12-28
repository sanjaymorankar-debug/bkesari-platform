<?php

use App\Models\Complaint;
use App\Models\OfficerJurisdiction;
use App\Services\ComplaintRouteService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/** An officer's complaints: the ones they must act on, and every other one they may follow. */
new #[Layout('layouts.app')] class extends Component
{
    use WithPagination;

    #[Url]
    public string $show = 'mine';

    public function updatedShow(): void
    {
        $this->resetPage();
    }

    /** Everything this officer may read: their district, their state, or the country. */
    private function visible(): Builder
    {
        $user = Auth::user();
        $areas = fn (string $level, string $column) => OfficerJurisdiction::where('user_id', $user->id)->where('level', $level)->select($column);

        return Complaint::query()->when(! $user->hasAnyRole(['national_admin', 'vigilance_officer']), fn (Builder $q) => $q->where(fn (Builder $w) => $w->whereRaw('1 = 0')
            ->when($user->hasRole('district_officer'), fn (Builder $x) => $x->orWhereIn('district_id', $areas('district', 'district_id')))
            ->when($user->hasRole('state_officer'), fn (Builder $x) => $x->orWhereIn('state_id', $areas('state', 'state_id')))));
    }

    public function with(): array
    {
        $levels = ComplaintRouteService::levelsOf(Auth::user());
        $open = fn (): Builder => $this->visible()->whereNotIn('status', ComplaintRouteService::FINISHED);
        $lists = [
            'mine' => ['To act on', fn (): Builder => $open()->whereIn('level', $levels)->whereNotNull('level_due_at')],
            'acted' => ['Action taken, to review', fn (): Builder => $open()->whereNull('level_due_at')],
            'open' => ['All open', $open],
            'done' => ['Solved', fn (): Builder => $this->visible()->whereIn('status', ComplaintRouteService::FINISHED)],
        ];
        $chosen = isset($lists[$this->show]) ? $this->show : 'mine';

        return [
            'chosen' => $chosen,
            'lists' => array_map(fn (array $l): array => [$l[0], $l[1]()->count()], $lists),
            'complaints' => $lists[$chosen][1]()->with(['school:id,name', 'category:id,name', 'district:id,name'])->orderByRaw('level_due_at is null')->orderBy('level_due_at')->orderByDesc('id')->paginate(25),
            'titles' => array_map(fn (int $l): string => ComplaintRouteService::LEVELS[$l], $levels),
        ];
    }
}; ?>

<div>
    <x-slot name="title">Complaints</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">Complaints: {{ implode(', ', $titles) }}</h2></x-slot>
    <div class="py-8 max-w-6xl mx-auto sm:px-6 lg:px-8 space-y-6">
        <div class="flex flex-wrap gap-3" role="group" aria-label="Which complaints">
            @foreach ($lists as $key => [$label, $n])
                <button type="button" wire:click="$set('show', '{{ $key }}')" aria-pressed="{{ $chosen === $key ? 'true' : 'false' }}" class="px-4 py-2 text-sm rounded border {{ $chosen === $key ? 'bg-indigo-600 border-indigo-600 text-white' : 'bg-white border-gray-300 text-gray-700' }}">{{ $label }} ({{ $n }})</button>
            @endforeach
        </div>
        <div class="bg-white rounded-lg shadow p-6 overflow-x-auto">
            <table class="w-full text-sm text-left">
                <thead class="text-gray-600 border-b"><tr>@foreach (['Complaint', 'School', 'About', 'How serious', 'With', 'Act by'] as $h) <th scope="col" class="py-2 pr-4">{{ $h }}</th> @endforeach</tr></thead>
                <tbody>
                    @forelse ($complaints as $c)
                        <tr wire:key="complaint-{{ $c->id }}" class="border-b last:border-0">
                            <th scope="row" class="py-2 pr-4 font-normal whitespace-nowrap"><a href="{{ route('complaints.show', $c) }}" wire:navigate class="text-indigo-600 hover:underline">{{ $c->complaint_number }}</a></th>
                            <td class="py-2 pr-4">{{ $c->school->name }}, {{ $c->district->name }}</td>
                            <td class="py-2 pr-4">{{ $c->category->name }}@if ($c->is_child_safety_flag) <strong class="text-red-600">child safety</strong> @endif</td>
                            <td class="py-2 pr-4">{{ ucfirst($c->severity) }}</td>
                            <td class="py-2 pr-4">{{ ComplaintRouteService::LEVELS[$c->level] }}</td>
                            <td class="py-2 pr-4 whitespace-nowrap">{{ $c->level_due_at ? $c->level_due_at->copy()->timezone('Asia/Kolkata')->format('j M, g:i a') : ucfirst(str_replace('_', ' ', $c->status)) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="py-4 text-gray-600">None here.</td></tr>
                    @endforelse
                </tbody>
            </table>
            <div class="mt-4">{{ $complaints->links() }}</div>
        </div>
    </div>
</div>
