<?php

use App\Models\School;
use App\Models\SchoolClass;
use App\Services\ProgressReportService;
use App\Services\SchoolErpAccess;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/** For teachers and school management: a class subject by subject, and every student in each subject. */
new #[Layout('layouts.app')] class extends Component
{
    #[Locked]
    public School $school;

    #[Url]
    public string $class = '';

    /** '' is every subject. */
    #[Url]
    public string $teaching = '';

    public function mount(School $school): void
    {
        $this->school = $school;
        $access = app(SchoolErpAccess::class);
        abort_unless($access->manages(Auth::user(), $school->id) || $access->isTeacherAt(Auth::user(), $school->id), 403, 'This page is for the school’s teachers and management.');
        $this->class = (string) ($this->chosen()?->id ?? '');
    }

    private function classes()
    {
        return app(SchoolErpAccess::class)->classesFor(Auth::user(), $this->school->id)->get()->sort(fn ($a, $b): int => strnatcasecmp($a->label(), $b->label()))->values();
    }

    private function chosen(): ?SchoolClass
    {
        return $this->classes()->firstWhere('id', (int) $this->class) ?? $this->classes()->first();
    }

    public function updatedClass(): void
    {
        $this->teaching = '';
    }

    public function with(ProgressReportService $reports): array
    {
        $class = $this->chosen();
        $teachings = $class ? $reports->teachings($class) : collect();
        $one = $teachings->firstWhere('id', (int) $this->teaching);

        return [
            'classes' => $this->classes(), 'chosen' => $class, 'teachings' => $teachings, 'one' => $one,
            'subjects' => $class && ! $one ? $reports->subjects($class) : collect(),
            'students' => $one ? $reports->students($one) : collect(),
        ];
    }
}; ?>

<div>
    <x-slot name="title">Progress reports</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">Progress reports</h2></x-slot>

    <div class="py-8 max-w-6xl mx-auto sm:px-6 lg:px-8 space-y-6">
        @if (! $chosen)
            <p class="bg-white rounded-lg shadow p-6 text-sm text-gray-600">No class to show yet.</p>
        @else
            <div class="bg-white rounded-lg shadow p-6 grid sm:grid-cols-3 gap-4 items-end" data-noprint>
                <div><label for="class" class="block text-sm font-medium text-gray-700 mb-1">Class</label>
                    <select wire:model.live="class" id="class" class="w-full rounded border-gray-300 text-sm">@foreach ($classes as $c) <option value="{{ $c->id }}">{{ $c->label() }}</option> @endforeach</select></div>
                <div><label for="teaching" class="block text-sm font-medium text-gray-700 mb-1">Subject</label>
                    <select wire:model.live="teaching" id="teaching" class="w-full rounded border-gray-300 text-sm"><option value="">All subjects</option>@foreach ($teachings as $t) <option value="{{ $t->id }}">{{ $t->subject->name }}</option> @endforeach</select></div>
                <x-erp-button type="button" quiet x-data x-on:click="window.print()">Print or save</x-erp-button>
            </div>

            <div class="bg-white rounded-lg shadow p-6 overflow-x-auto">
                <h3 class="font-semibold text-gray-900 mb-1">Class {{ $chosen->label() }}{{ $one ? ', '.$one->subject->name.' ('.$one->teacher->name.')' : ', every subject' }}</h3>
                <p class="text-sm text-gray-600 mb-4">{{ $school->name }}, {{ now('Asia/Kolkata')->format('j M Y') }}. Marks are the share earned in the chapter papers. “May need help” means under {{ ProgressReportService::HELP_BELOW }}%.</p>
                @if ($one)
                    <table class="w-full text-sm text-left">
                        <thead class="text-gray-600 border-b"><tr>@foreach (['Roll no.', 'Student', 'Papers answered', 'Chapter papers', 'Full papers', 'Chapters to go over again'] as $h) <th scope="col" class="py-2 pr-4">{{ $h }}</th> @endforeach</tr></thead>
                        <tbody>
                            @foreach ($students as $r)
                                <tr wire:key="student-{{ $r['student']->id }}" class="border-b last:border-0 align-top">
                                    <td class="py-2 pr-4">{{ $r['roll'] }}</td>
                                    <th scope="row" class="py-2 pr-4 font-normal"><a href="{{ route('school-erp.student-progress', [$school, $r['student']]) }}" wire:navigate class="text-indigo-600 hover:underline">{{ $r['student']->name }}</a></th>
                                    <td class="py-2 pr-4 tabular-nums">{{ $r['answered'] }} of {{ $r['given'] }}</td>
                                    <td class="py-2 pr-4 tabular-nums">{{ $r['average'] === null ? '—' : $r['average'].'%' }}</td>
                                    <td class="py-2 pr-4 tabular-nums">{{ $r['fullPapers'] === null ? '—' : $r['fullPapers'].'%' }}</td>
                                    <td class="py-2 pr-4">{{ $r['again']->join(', ') ?: '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @else
                    <table class="w-full text-sm text-left">
                        <thead class="text-gray-600 border-b"><tr>@foreach (['Subject', 'Teacher', 'Chapters done', 'Planned by today', 'Papers answered', 'Class average', 'May need help'] as $h) <th scope="col" class="py-2 pr-4">{{ $h }}</th> @endforeach</tr></thead>
                        <tbody>
                            @forelse ($subjects as $s)
                                <tr wire:key="subject-{{ $s['teaching']->id }}" class="border-b last:border-0">
                                    <th scope="row" class="py-2 pr-4 font-normal"><button type="button" wire:click="$set('teaching', '{{ $s['teaching']->id }}')" class="text-indigo-600 hover:underline">{{ $s['teaching']->subject->name }}</button></th>
                                    <td class="py-2 pr-4">{{ $s['teaching']->teacher->name }}</td>
                                    <td class="py-2 pr-4 tabular-nums">{{ $s['done'] }} of {{ $s['total'] }}</td>
                                    <td class="py-2 pr-4 tabular-nums">{{ $s['expected'] }}@if ($s['expected'] > $s['done']) <strong class="text-amber-900">({{ $s['expected'] - $s['done'] }} behind)</strong>@endif</td>
                                    <td class="py-2 pr-4 tabular-nums">{{ $s['answered'] === null ? '—' : $s['answered'].'%' }}</td>
                                    <td class="py-2 pr-4 tabular-nums">{{ $s['average'] === null ? '—' : $s['average'].'%' }}</td>
                                    <td class="py-2 pr-4 tabular-nums">{{ $s['average'] === null ? '—' : $s['help'].' of '.$s['students'] }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="7" class="py-4 text-gray-600">No subject teacher is chosen for this class yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                @endif
            </div>
        @endif
    </div>
</div>
