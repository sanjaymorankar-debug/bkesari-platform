<?php

use App\Livewire\Concerns\ClearsOldErrors;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\SchoolYearMove;
use App\Services\SchoolClassService;
use App\Services\SchoolErpAccess;
use App\Services\SchoolYearMoveService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/** Three steps to the next school year. Nothing changes for anyone until the last one. */
new #[Layout('layouts.app')] class extends Component
{
    use ClearsOldErrors;

    #[Locked]
    public School $school;

    #[Url]
    public string $plan = '';

    public string $yearName = '';

    public string $yearStarts = '';

    public string $yearEnds = '';

    public string $everyone = '';

    /** @var array<int|string, string> student id => class id, 'leave' or '' */
    public array $moves = [];

    public bool $keepTimetable = true;

    public bool $sure = false;

    public string $flash = '';

    public function mount(School $school): void
    {
        $this->school = $school;
        $this->authorizeManager();

        if ($current = app(SchoolYearMoveService::class)->current($school)) {
            $start = $current->ends_on->copy()->addDay();
            $this->yearStarts = $start->toDateString();
            $this->yearEnds = $start->copy()->addYear()->subDay()->toDateString();
            $this->yearName = $start->year.'-'.substr((string) ($start->year + 1), 2);
        }

        $this->fillPlan();
    }

    private function authorizeManager(): void
    {
        abort_unless(app(SchoolErpAccess::class)->manages(Auth::user(), $this->school->id), 403, 'Only this school’s management can plan the new year.');
    }

    private function planned(): ?SchoolClass
    {
        return app(SchoolYearMoveService::class)->current($this->school)?->classes()->find((int) $this->plan);
    }

    private function fillPlan(): void
    {
        $class = $this->planned();
        $this->moves = [];
        $this->everyone = '';

        if ($class === null) {
            return;
        }

        $saved = SchoolYearMove::where('school_id', $this->school->id)->get()->keyBy('student_user_id');

        foreach ($class->enrolments()->whereNull('ended_on')->pluck('student_user_id') as $id) {
            $this->moves[$id] = $saved->has($id) ? (string) ($saved[$id]->to_class_id ?? 'leave') : '';
        }

        $next = app(SchoolYearMoveService::class)->next($this->school);
        $this->everyone = (string) ($next ? SchoolYearMoveService::suggest($class, $next->classes()->get()) : '');
    }

    public function open(int $classId): void
    {
        $this->plan = $classId === 0 ? '' : (string) $classId;
        $this->flash = '';
        $this->fillPlan();
    }

    public function addYear(SchoolClassService $classes): void
    {
        $v = $this->validate(['yearName' => ['required', 'string', 'max:20'], 'yearStarts' => ['required', 'date_format:Y-m-d'], 'yearEnds' => ['required', 'date_format:Y-m-d']]);

        if ($v['yearStarts'] <= (string) app(SchoolYearMoveService::class)->current($this->school)?->starts_on->toDateString()) {
            $this->addError('yearStarts', 'The next year must start after this one.');

            return;
        }

        $classes->addYear(Auth::user(), $this->school, trim($v['yearName']), $v['yearStarts'], $v['yearEnds']);
        $this->flash = 'Next year added.';
    }

    public function copy(SchoolYearMoveService $years): void
    {
        $years->copyClasses(Auth::user(), $this->school);
        $this->flash = 'Classes copied. Now plan where each student goes.';
    }

    /** Fills the list; nothing is saved until Save plan. */
    public function setEveryone(): void
    {
        $this->moves = array_map(fn (): string => $this->everyone, $this->moves);
    }

    public function savePlan(SchoolYearMoveService $years): void
    {
        $class = $this->planned();
        abort_if($class === null, 404);
        $years->plan(Auth::user(), $class, $this->moves);
        $this->open(0);
        $this->flash = "Plan saved for {$class->label()}.";
    }

    public function start(SchoolYearMoveService $years): void
    {
        if (! $this->sure) {
            $this->addError('start', 'Tick the box to say you have checked the plan.');

            return;
        }

        $next = $years->next($this->school);
        $done = $years->start(Auth::user(), $this->school, (int) $next?->id, $this->keepTimetable);
        $this->sure = false;
        $this->flash = "{$next->name} has started. {$done['moved']} students moved to new classes, and {$done['left']} left.";
    }

    public function with(SchoolYearMoveService $years): array
    {
        $this->authorizeManager();
        $current = $years->current($this->school);
        $next = $years->next($this->school);
        $sort = fn ($a, $b): int => strnatcasecmp($a->label(), $b->label());
        $moves = SchoolYearMove::where('school_id', $this->school->id)->get()->keyBy('student_user_id');
        $old = $current ? $current->classes()->with(['enrolments' => fn ($q) => $q->whereNull('ended_on')->with('student:id,name')->orderBy('roll_no')])->get()->sort($sort)->values() : collect();
        $new = $next ? $next->classes()->get()->sort($sort)->values() : collect();

        return [
            'current' => $current, 'next' => $next, 'old' => $old, 'new' => $new, 'moves_saved' => $moves,
            'counts' => $moves->whereNotNull('to_class_id')->countBy('to_class_id'),
            'planning' => $new->isNotEmpty() ? $old->firstWhere('id', (int) $this->plan) : null,
            'problems' => $next && $new->isNotEmpty() ? $years->problems($this->school) : [],
            'early' => $next && SchoolErpAccess::today() < $next->starts_on->toDateString(),
        ];
    }
}; ?>

<div>
    <x-slot name="title">New school year</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">New school year — {{ $school->name }}</h2></x-slot>
    <div class="py-8 max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-6">
        <a href="{{ route('school-erp.classes', $school) }}" wire:navigate class="text-sm text-indigo-600 hover:underline">All classes</a>
        <x-erp-done :message="$flash" />
        <x-input-error :messages="$errors->get('plan')" />

        @if (! $current)
            <div class="bg-white rounded-lg shadow p-6 text-sm text-gray-600">Set up this year’s classes first.</div>
        @elseif (! $next)
            <form wire:submit="addYear" class="bg-white rounded-lg shadow p-6 space-y-4">
                <h3 class="font-semibold text-gray-900">Add the year after {{ $current->name }}</h3>
                <div class="grid sm:grid-cols-3 gap-4">
                    <x-erp-field label="Year" name="yearName" maxlength="20" />
                    <x-erp-field label="First day" name="yearStarts" type="date" />
                    <x-erp-field label="Last day" name="yearEnds" type="date" />
                </div>
                <x-erp-button>Add year</x-erp-button>
            </form>
        @elseif ($planning)
            <form wire:submit="savePlan" class="bg-white rounded-lg shadow p-6 space-y-4">
                <h3 class="font-semibold text-gray-900">Where class {{ $planning->label() }} goes in {{ $next->name }}</h3>
                <div class="grid sm:grid-cols-3 gap-4 items-end">
                    <x-erp-field label="Everyone goes to" name="everyone" type="select">
                        <option value="">Choose</option>
                        @foreach ($new as $c) <option value="{{ $c->id }}">{{ $c->label() }}</option> @endforeach
                        <option value="leave">Leaving, no class</option>
                    </x-erp-field>
                    <x-erp-button type="button" quiet wire:click="setEveryone">Fill in for all</x-erp-button>
                </div>
                <p class="text-sm text-gray-600">Then change only the students who repeat, change division or leave.</p>
                <div class="grid sm:grid-cols-2 gap-4">
                    @foreach ($planning->enrolments as $e)
                        <x-erp-field wire:key="move-{{ $e->id }}" :label="$e->roll_no.'. '.$e->student->name" :name="'moves.'.$e->student_user_id" type="select">
                            <option value="">Not decided</option>
                            @foreach ($new as $c) <option value="{{ $c->id }}">{{ $c->label() }}</option> @endforeach
                            <option value="leave">Leaving, no class</option>
                        </x-erp-field>
                    @endforeach
                </div>
                <x-erp-button>Save plan</x-erp-button>
                <x-erp-button type="button" quiet wire:click="open(0)">Back without saving</x-erp-button>
            </form>
        @else
            <p class="text-sm text-gray-600">Moving from {{ $current->name }} to {{ $next->name }}. Nothing changes for teachers and families until step 3.</p>
            <div class="bg-white rounded-lg shadow p-6 space-y-4 overflow-x-auto">
                <h3 class="font-semibold text-gray-900">1. Classes in {{ $next->name }}</h3>
                @if ($new->isEmpty())
                    <p class="text-sm text-gray-600">Copy this year’s classes with their seats and teachers. You can change them afterwards.</p>
                @else
                    <table class="w-full text-sm text-left">
                        <thead class="text-gray-600 border-b"><tr>@foreach (['Class', 'Seats', 'Students planned'] as $h) <th scope="col" class="py-2 pr-4">{{ $h }}</th> @endforeach</tr></thead>
                        <tbody>@foreach ($new as $c) <tr wire:key="new-{{ $c->id }}" class="border-b last:border-0"><th scope="row" class="py-2 pr-4 font-normal"><a href="{{ route('school-erp.class', $c) }}" wire:navigate class="text-indigo-600 hover:underline">{{ $c->label() }}</a></th><td class="py-2 pr-4">{{ $c->seats }}</td><td class="py-2 pr-4">{{ $counts[$c->id] ?? 0 }}</td></tr> @endforeach</tbody>
                    </table>
                @endif
                <x-erp-button type="button" quiet wire:click="copy">{{ $new->isEmpty() ? 'Copy the classes' : 'Copy any missing classes' }}</x-erp-button>
            </div>
            @if ($new->isNotEmpty())
                <div class="bg-white rounded-lg shadow p-6 overflow-x-auto">
                    <h3 class="font-semibold text-gray-900 mb-4">2. Where each student goes</h3>
                    <table class="w-full text-sm text-left">
                        <thead class="text-gray-600 border-b"><tr>@foreach (['Class now', 'Students', 'Planned', 'Plan'] as $h) <th scope="col" class="py-2 pr-4">{{ $h }}</th> @endforeach</tr></thead>
                        <tbody>
                            @foreach ($old as $c)
                                <tr wire:key="old-{{ $c->id }}" class="border-b last:border-0"><th scope="row" class="py-2 pr-4 font-normal">{{ $c->label() }}</th><td class="py-2 pr-4">{{ $c->enrolments->count() }}</td><td class="py-2 pr-4">{{ $c->enrolments->filter(fn ($e) => $moves_saved->has($e->student_user_id))->count() }}</td>
                                    <td class="py-2 pr-4">@if ($c->enrolments->isNotEmpty())<button type="button" wire:click="open({{ $c->id }})" aria-label="Plan class {{ $c->label() }}" class="text-xs text-indigo-600 hover:underline">Plan</button>@endif</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="bg-white rounded-lg shadow p-6 space-y-4">
                    <h3 class="font-semibold text-gray-900">3. Start {{ $next->name }}</h3>
                    <x-input-error :messages="$errors->get('start')" />
                    @if ($problems !== [])
                        <p class="text-sm text-gray-700">Put these right first:</p>
                        <ul class="text-sm text-gray-700 space-y-1">@foreach ($problems as $p) <li>{{ $p }}</li> @endforeach</ul>
                    @else
                        @if ($early) <p class="text-sm text-gray-700">{{ $next->name }} begins on {{ $next->starts_on->format('j M Y') }}. If you start it now, attendance and timetables move to the new classes today.</p> @endif
                        <p class="text-sm text-gray-700">All students move at once, and their old class stays in their history. New roll numbers follow the order of names. <strong>This cannot be undone.</strong></p>
                        <label class="flex items-center gap-2 text-sm text-gray-700"><input type="checkbox" wire:model="keepTimetable" class="rounded border-gray-300"> Keep this year’s timetable as a starting point</label>
                        <label class="flex items-center gap-2 text-sm text-gray-700"><input type="checkbox" wire:model="sure" class="rounded border-gray-300"> I have checked the plan</label>
                        <x-erp-button type="button" wire:click="start" wire:loading.attr="disabled" wire:target="start">Start {{ $next->name }}</x-erp-button>
                    @endif
                </div>
            @endif
        @endif
    </div>
</div>
