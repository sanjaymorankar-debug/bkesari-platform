<?php

use App\Models\ClassEnrolment;
use App\Models\ExamAttempt;
use App\Models\School;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\ExamAccessService;
use App\Services\ExamAnalysisService;
use App\Services\ProgressReportService;
use App\Services\SchoolErpAccess;
use App\Services\SchoolExamService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/** The comprehensive report of one student at one school, in any class they have been in, subject by subject, beside how the class did. */
new #[Layout('layouts.app')] class extends Component
{
    #[Locked]
    public School $school;

    #[Locked]
    public User $student;

    /** '' is the class they are in now, or were in last; else a row of school_classes. */
    #[Url]
    public string $place = '';

    public function mount(School $school, User $student): void
    {
        $this->school = $school;
        $this->student = $student;
        $this->authorizeViewer();
    }

    private function authorizeViewer(): void
    {
        abort_unless(app(SchoolErpAccess::class)->canViewStudent(Auth::user(), $this->student->id, $this->school->id), 404);
    }

    public function with(ProgressReportService $reports, SchoolErpAccess $access): array
    {
        $this->authorizeViewer();
        $places = ClassEnrolment::where('student_user_id', $this->student->id)->where('school_id', $this->school->id)->with('schoolClass.year')
            ->orderByRaw('case when ended_on is null then 0 else 1 end')->orderByDesc('started_on')->orderByDesc('id')->get()->unique('school_class_id')->values();
        $here = $places->firstWhere('school_class_id', (int) $this->place) ?? $places->first();
        $class = $here->schoolClass;
        // India's date of each end of the school year; a paper from before classes were set up has no class.
        $from = $class->year->starts_on->shiftTimezone('Asia/Kolkata')->startOfDay()->utc();
        $to = $class->year->ends_on->shiftTimezone('Asia/Kolkata')->endOfDay()->utc();
        $mine = fn (array $r): ?ExamAttempt => $r['attempts']->firstWhere('student_user_id', $this->student->id);

        $subjects = $reports->subjects($class)->filter(fn (array $s): bool => $s['done']->isNotEmpty())->map(function (array $s) use ($mine): array {
            $sat = $s['done']->map($mine)->filter();

            return [...$s, 'own' => $sat->isEmpty() ? null : ExamAnalysisService::average($sat), 'rows' => $s['done']->map(fn (array $r): array => [...$r, 'own' => $mine($r)])];
        });

        return [
            'class' => $class,
            'here' => $here,
            'places' => $places,
            'subjects' => $subjects,
            'help' => $subjects->flatMap(fn (array $s) => $s['rows'])->filter(fn (array $r): bool => $r['own'] !== null && $r['own']->percentage() < ProgressReportService::REVISIT_BELOW),
            'papers' => app(ExamAccessService::class)->attemptsInSchools([$this->school->id])->where('student_user_id', $this->student->id)->whereNotNull('submitted_at')
                ->whereHas('exam', fn ($q) => $q->where('kind', 'full'))
                ->where(fn ($q) => $q->where('school_class_id', $class->id)->orWhere(fn ($free) => $free->whereNull('school_class_id')->whereBetween('submitted_at', [$from, $to])))
                ->with('exam')->latest('submitted_at')->get(),
            'cards' => app(SchoolExamService::class)->cardsOf($this->student->id, $this->school->id)->where('exam.school_class_id', $class->id),
            'attendance' => app(AttendanceService::class)->summary($this->student->id, $this->school->id, $class->school_year_id),
        ];
    }
}; ?>

<div>
    <x-slot name="title">Progress of {{ $student->name }}</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">Progress report: {{ $student->name }}</h2></x-slot>

    <div class="py-8 max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-6">
        <a href="{{ route('school-erp.student', [$school, $student]) }}" wire:navigate class="text-sm text-indigo-600 hover:underline">School record</a> ·
        <a href="{{ route('school-erp.history', $student) }}" wire:navigate class="text-sm text-indigo-600 hover:underline">History, class by class</a>

        <div class="bg-white rounded-lg shadow p-6">
            @if ($places->count() > 1)
                <label for="place" class="block text-sm font-medium text-gray-700 mb-1">School year and class</label>
                <select wire:model.live="place" id="place" class="w-full rounded border-gray-300 text-sm mb-4">
                    @foreach ($places as $p) <option value="{{ $loop->first ? '' : $p->school_class_id }}">{{ $p->schoolClass->year->name }}, class {{ $p->schoolClass->label() }}</option> @endforeach
                </select>
            @endif
            <p class="text-sm text-gray-600">{{ $school->name }}. Class {{ $class->label() }}, {{ $class->year->name }}{{ $here->ended_on ? ', until '.$here->ended_on->format('j M Y') : '' }}.</p>
            <dl class="grid sm:grid-cols-3 gap-4 mt-4">
                @foreach ($subjects as $s)
                    <div class="bg-gray-50 rounded p-4"><dt class="text-sm text-gray-600">{{ $s['teaching']->subject->name }}</dt><dd class="text-2xl font-semibold text-gray-900">{{ $s['own'] === null ? '—' : $s['own'].'%' }}</dd><dd class="text-xs text-gray-600">Class average {{ $s['average'] === null ? '—' : $s['average'].'%' }}</dd></div>
                @endforeach
                <div class="bg-gray-50 rounded p-4"><dt class="text-sm text-gray-600">Attendance</dt><dd class="text-2xl font-semibold text-gray-900">{{ $attendance['percent'] === null ? '—' : $attendance['percent'].'%' }}</dd></div>
            </dl>
            @if ($help->isNotEmpty()) <p class="text-sm text-gray-700 mt-4">Topics to go over again: {{ $help->map(fn ($r) => $r['done']->topic->name)->join(', ') }}.</p> @endif
        </div>

        @forelse ($subjects as $s)
            <div wire:key="subject-{{ $s['teaching']->id }}" class="bg-white rounded-lg shadow p-6 overflow-x-auto">
                <h3 class="font-semibold text-gray-900">{{ $s['teaching']->subject->name }}</h3>
                <p class="text-sm text-gray-600 mb-4">{{ $s['teaching']->teacher->name }}</p>
                <table class="w-full text-sm text-left">
                    <thead class="text-gray-600 border-b"><tr>@foreach (['Topic', 'Completed in class', 'Marks', '%', 'Class average'] as $h) <th scope="col" class="py-2 pr-4">{{ $h }}</th> @endforeach</tr></thead>
                    <tbody>
                        @foreach ($s['rows'] as $r)
                            <tr wire:key="topic-{{ $r['done']->id }}" class="border-b last:border-0">
                                <th scope="row" class="py-2 pr-4 font-normal">@if ($r['own']) <a href="{{ route('competitive-exams.result', $r['own']) }}" wire:navigate class="text-indigo-600 hover:underline">{{ $r['done']->topic->name }}</a> @else {{ $r['done']->topic->name }} @endif</th>
                                <td class="py-2 pr-4">{{ $r['done']->completed_on->format('j M') }}</td>
                                <td class="py-2 pr-4 tabular-nums">{{ $r['own'] ? (float) $r['own']->marks_awarded.' of '.(float) $r['own']->marks_available : ($r['done']->setting?->isClosed() ? 'Did not answer' : ($r['done']->setting ? 'Open now' : 'No paper yet')) }}</td>
                                <td class="py-2 pr-4 tabular-nums">{{ $r['own'] ? $r['own']->percentage() : '—' }}</td>
                                <td class="py-2 pr-4 tabular-nums">{{ $r['average'] === null ? '—' : $r['average'].'%' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @empty
            <p class="bg-white rounded-lg shadow p-6 text-sm text-gray-600">No topic has been completed in this class yet. Each topic adds a line here.</p>
        @endforelse

        @if ($papers->isNotEmpty() || $cards->isNotEmpty())
            <div class="bg-white rounded-lg shadow p-6">
                <h3 class="font-semibold text-gray-900 mb-4">Exams</h3>
                @foreach ($cards as $card) <p wire:key="card-{{ $card->id }}" class="text-sm py-1"><a href="{{ route('school-erp.report-card', $card) }}" wire:navigate class="text-indigo-600 hover:underline">{{ $card->exam->name }}, report card</a></p> @endforeach
                @foreach ($papers as $a) <p wire:key="paper-{{ $a->id }}" class="text-sm py-1"><a href="{{ route('competitive-exams.result', $a) }}" wire:navigate class="text-indigo-600 hover:underline">{{ $a->exam->title }}</a> {{ $a->percentage() }}%, {{ $a->submitted_at->timezone('Asia/Kolkata')->format('j M Y') }}</p> @endforeach
            </div>
        @endif
    </div>
</div>
