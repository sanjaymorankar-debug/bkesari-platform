<?php

use App\Models\SchoolClass;
use App\Services\ExamClassService;
use App\Services\ProgressReportService;
use App\Services\SchoolErpAccess;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/** The comprehensive report of one class: every subject, or one subject topic by topic, and every student. */
new #[Layout('layouts.app')] class extends Component
{
    #[Locked]
    public SchoolClass $class;

    /** '' is every subject; else a row of class_teachings. */
    #[Url]
    public string $teaching = '';

    /** The selectors of year and class: a class is always of one year. */
    public string $yearId = '';

    public string $classId = '';

    public function mount(SchoolClass $class): void
    {
        $this->class = $class;
        $this->yearId = (string) $class->school_year_id;
        $this->classId = (string) $class->id;
        $this->authorizeViewer();
    }

    private function authorizeViewer(): void
    {
        abort_unless(app(ExamClassService::class)->maySee(Auth::user(), $this->class), 404);
    }

    /** The same class in the chosen year, or the first one there. */
    public function updatedYearId(): void
    {
        $classes = $this->classesOf((int) $this->yearId);
        $this->open(($classes->first(fn (SchoolClass $c): bool => $c->label() === $this->class->label()) ?? $classes->first())?->id);
    }

    public function updatedClassId(): void
    {
        $this->open((int) $this->classId);
    }

    private function open(?int $id): void
    {
        abort_if($id === null, 404);
        $this->redirectRoute('school-erp.class-progress', $id, navigate: true);
    }

    private function classesOf(int $yearId)
    {
        return app(SchoolErpAccess::class)->classesFor(Auth::user(), $this->class->school_id, $yearId)->get()
            ->sort(fn (SchoolClass $a, SchoolClass $b): int => strnatcasecmp($a->label(), $b->label()))->values();
    }

    public function with(ProgressReportService $reports, SchoolErpAccess $access): array
    {
        $this->authorizeViewer();
        $current = $this->class->year->is_current;
        $subjects = $reports->subjects($this->class);
        $one = $subjects->first(fn (array $s): bool => $s['teaching']->id === (int) $this->teaching);

        return [
            'subjects' => $subjects,
            'current' => $current,
            'years' => $access->yearsFor(Auth::user(), $this->class->school_id)->push($this->class->year)->unique('id')->sortByDesc('starts_on')->values(),
            'classes' => $this->classesOf($this->class->school_year_id),
            'open' => $access->studentsOpenTo(Auth::user(), $this->class),
            // An earlier class's papers list children by name with links, so they open for the management.
            'papersOpen' => $current || $access->manages(Auth::user(), $this->class->school_id),
            'one' => $one,
            'students' => $reports->students($this->class, $one ? collect([$one]) : $subjects),
            'low' => ProgressReportService::REVISIT_BELOW,
        ];
    }
}; ?>

<div>
    <x-slot name="title">Report of class {{ $class->label() }}</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">Class report: {{ $class->label() }}, {{ $class->year->name }}</h2></x-slot>

    <div class="py-8 max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
        @if ($current) <a href="{{ route('school-erp.topics', ['school' => $class->school_id, 'class' => $class->id]) }}" wire:navigate class="text-sm text-indigo-600 hover:underline">Topics completed</a>
        @elseif ($class->year->starts_on->isPast()) <p class="text-sm text-gray-600">This class is from an earlier year. Its report is kept as it was.</p> @endif

        <div class="bg-white rounded-lg shadow p-6">
            <div class="grid sm:grid-cols-2 gap-4 mb-4">
                <div>
                    <label for="yearId" class="block text-sm font-medium text-gray-700 mb-1">School year</label>
                    <select wire:model.live="yearId" id="yearId" class="w-full rounded border-gray-300 text-sm">
                        @foreach ($years as $y) <option value="{{ $y->id }}">{{ $y->name }}</option> @endforeach
                    </select>
                </div>
                <div>
                    <label for="classId" class="block text-sm font-medium text-gray-700 mb-1">Class</label>
                    <select wire:model.live="classId" id="classId" class="w-full rounded border-gray-300 text-sm">
                        @foreach ($classes as $c) <option value="{{ $c->id }}">{{ $c->label() }}</option> @endforeach
                    </select>
                </div>
            </div>
            <label for="teaching" class="block text-sm font-medium text-gray-700 mb-1">Subject</label>
            <select wire:model.live="teaching" id="teaching" class="w-full rounded border-gray-300 text-sm">
                <option value="">All subjects</option>
                @foreach ($subjects as $s) <option value="{{ $s['teaching']->id }}">{{ $s['teaching']->subject->name }}, {{ $s['teaching']->teacher->name }}</option> @endforeach
            </select>
            <p class="text-sm text-gray-600 mt-4">From the short papers on completed topics. A percentage is of the marks in the papers a student answered.</p>
        </div>

        @if ($one === null)
            <div class="bg-white rounded-lg shadow p-6 overflow-x-auto">
                <h3 class="font-semibold text-gray-900 mb-4">Every subject</h3>
                <table class="w-full text-sm text-left">
                    <thead class="text-gray-600 border-b"><tr>@foreach (['Subject', 'Teacher', 'Topics completed', 'Last one', 'Class average', 'Go over again'] as $h) <th scope="col" class="py-2 pr-4">{{ $h }}</th> @endforeach</tr></thead>
                    <tbody>
                        @forelse ($subjects as $s)
                            <tr wire:key="subject-{{ $s['teaching']->id }}" class="border-b last:border-0">
                                <th scope="row" class="py-2 pr-4 font-normal"><button type="button" wire:click="$set('teaching', '{{ $s['teaching']->id }}')" class="text-indigo-600 hover:underline">{{ $s['teaching']->subject->name }}</button></th>
                                <td class="py-2 pr-4">{{ $s['teaching']->teacher->name }}</td>
                                <td class="py-2 pr-4">{{ $s['done']->count() }}{{ $s['topics'] ? ' of '.$s['topics'] : '' }}</td>
                                <td class="py-2 pr-4">{{ $s['done']->isEmpty() ? '—' : $s['done']->last()['done']->completed_on->format('j M') }}</td>
                                <td class="py-2 pr-4 tabular-nums">{{ $s['average'] === null ? '—' : $s['average'].'%' }}</td>
                                <td class="py-2 pr-4">{{ $s['revisit']->map(fn ($r) => $r['done']->topic->name)->join(', ') ?: '—' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="py-4 text-gray-600">No subject teacher is chosen for this class yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @else
            <div class="bg-white rounded-lg shadow p-6 overflow-x-auto">
                <h3 class="font-semibold text-gray-900 mb-4">{{ $one['teaching']->subject->name }}, topic by topic</h3>
                <table class="w-full text-sm text-left">
                    <thead class="text-gray-600 border-b"><tr>@foreach (['Topic', 'Completed', 'Answered', 'Class average', ''] as $h) <th scope="col" class="py-2 pr-4">{{ $h }}</th> @endforeach</tr></thead>
                    <tbody>
                        @forelse ($one['done'] as $r)
                            <tr wire:key="topic-{{ $r['done']->id }}" class="border-b last:border-0">
                                <th scope="row" class="py-2 pr-4 font-normal">{{ $r['done']->topic->name }}</th>
                                <td class="py-2 pr-4">{{ $r['done']->completed_on->format('j M') }}</td>
                                <td class="py-2 pr-4">{{ $r['done']->setting ? $r['attempts']->count().' of '.$students->count() : 'No paper yet' }}</td>
                                <td class="py-2 pr-4 tabular-nums">{{ $r['average'] === null ? '—' : $r['average'].'%' }}{{ $r['average'] !== null && $r['average'] < $low ? ', go over again' : '' }}</td>
                                <td class="py-2 pr-4">@if ($r['done']->setting && $papersOpen) <a href="{{ route('competitive-exams.class', [$r['done']->setting->competitive_exam_id, $class->id]) }}" wire:navigate aria-label="Report on {{ $r['done']->topic->name }}" class="text-indigo-600 hover:underline">Report</a> @endif</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="py-4 text-gray-600">No topic completed yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @endif

        <div class="bg-white rounded-lg shadow p-6 overflow-x-auto">
            <h3 class="font-semibold text-gray-900 mb-4">Every student</h3>
            <table class="w-full text-sm text-left">
                <thead class="text-gray-600 border-b">
                    <tr>
                        <th scope="col" class="py-2 pr-4">Roll no.</th><th scope="col" class="py-2 pr-4">Name</th><th scope="col" class="py-2 pr-4">Papers answered</th><th scope="col" class="py-2 pr-4">Average</th>
                        @if ($one)
                            @foreach ($one['done'] as $r) <th scope="col" class="py-2 pr-4">{{ $r['done']->topic->name }}</th> @endforeach
                        @else
                            @foreach ($subjects as $s) <th scope="col" class="py-2 pr-4">{{ $s['teaching']->subject->name }}</th> @endforeach
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @forelse ($students as $st)
                        <tr wire:key="student-{{ $st['student']->id }}" class="border-b last:border-0">
                            <td class="py-2 pr-4">{{ $st['roll'] }}</td>
                            <th scope="row" class="py-2 pr-4 font-normal whitespace-nowrap">@if (in_array($st['student']->id, $open, true)) <a href="{{ route('school-erp.student-progress', $current ? [$class->school_id, $st['student']] : ['school' => $class->school_id, 'student' => $st['student'], 'place' => $class->id]) }}" wire:navigate class="text-indigo-600 hover:underline">{{ $st['student']->name }}</a> @else {{ $st['student']->name }} @endif @if ($st['until']) <span class="text-xs text-gray-600">until {{ $st['until'] }}</span> @endif</th>
                            <td class="py-2 pr-4">{{ $st['sat'] }} of {{ $st['given'] }}</td>
                            <td class="py-2 pr-4 tabular-nums font-medium">{{ $st['average'] === null ? '—' : $st['average'].'%' }}</td>
                            @if ($one)
                                @foreach ($one['done'] as $r)
                                    @php $a = $r['attempts']->firstWhere('student_user_id', $st['student']->id); @endphp
                                    <td class="py-2 pr-4 tabular-nums">{{ $a ? round($a->percentage()).'%' : '—' }}</td>
                                @endforeach
                            @else
                                @foreach ($subjects as $s) <td class="py-2 pr-4 tabular-nums">{{ $st['subjects'][$s['teaching']->id] === null ? '—' : $st['subjects'][$s['teaching']->id].'%' }}</td> @endforeach
                            @endif
                        </tr>
                    @empty
                        <tr><td colspan="4" class="py-4 text-gray-600">No student is in this class yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
