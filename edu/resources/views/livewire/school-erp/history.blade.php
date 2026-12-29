<?php

use App\Models\ExamAttempt;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\StudentHistoryService;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/** A student's history, class by class: where they were, their attendance and every exam. */
new #[Layout('layouts.app')] class extends Component
{
    use WithPagination;

    #[Locked]
    public User $student;

    /** The calendar year a school year starts in; '' is the newest. */
    #[Url]
    public string $year = '';

    public function mount(User $student): void
    {
        $this->student = $student;
        $this->authorizeViewer();
    }

    private function authorizeViewer(): void
    {
        abort_unless(app(StudentHistoryService::class)->maySee(Auth::user(), $this->student), 404);
    }

    public function updatedYear(): void
    {
        $this->resetPage('papers');
        $this->resetPage('chapters');
    }

    public function show(string $year): void
    {
        $this->year = $year;
        $this->updatedYear();
    }

    /** @param Collection<int, int> $ids newest first */
    private function pageOf(Collection $ids, string $name): LengthAwarePaginator
    {
        $page = $this->getPage($name);

        return new LengthAwarePaginator(
            ExamAttempt::whereKey($ids->forPage($page, 25)->all())->with('exam.topic')->orderByDesc('submitted_at')->orderByDesc('id')->get(),
            $ids->count(), 25, $page, ['pageName' => $name]);
    }

    public function with(StudentHistoryService $history, AttendanceService $attendance): array
    {
        $this->authorizeViewer();
        $years = $history->years(Auth::user(), $this->student);
        $shown = $years->firstWhere('key', (int) $this->year) ?? $years->first();

        return [
            'years' => $years,
            'shown' => $shown,
            // One line per school of the year: a new division keeps its attendance.
            'attendance' => ($shown['places'] ?? collect())->unique(fn ($e) => $e->schoolClass->school_year_id)->mapWithKeys(fn ($e): array => [
                $e->schoolClass->school->name => $attendance->summary($this->student->id, $e->school_id, $e->schoolClass->school_year_id),
            ]),
            'papers' => $shown ? $this->pageOf($shown['full'], 'papers') : null,
            'chapters' => $shown ? $this->pageOf($shown['short'], 'chapters') : null,
        ];
    }
}; ?>

<div>
    <x-slot name="title">History of {{ $student->name }}</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">History of {{ $student->name }}</h2></x-slot>

    <div class="py-8 max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-6">
        @if ($shown === null)
            <p class="bg-white rounded-lg shadow p-6 text-sm text-gray-600">Nothing is recorded yet. Every class, report card and paper is added here and stays until the student passes out.</p>
        @else
            <div class="bg-white rounded-lg shadow p-6 overflow-x-auto">
                <h3 class="font-semibold text-gray-900 mb-1">Class by class</h3>
                <p class="text-sm text-gray-600 mb-4">Every year stays here. Nothing is removed when a new class starts.</p>
                <table class="w-full text-sm text-left">
                    <thead class="text-gray-600 border-b"><tr>@foreach (['Year', 'School and class', 'School exams', 'Online papers', 'Chapter papers'] as $h) <th scope="col" class="py-2 pr-4">{{ $h }}</th> @endforeach</tr></thead>
                    <tbody>
                        @foreach ($years as $y)
                            <tr wire:key="year-{{ $y['key'] }}" class="border-b last:border-0 {{ $y['key'] === $shown['key'] ? 'bg-gray-50' : '' }}">
                                <th scope="row" class="py-2 pr-4 font-normal whitespace-nowrap"><button type="button" wire:click="show('{{ $loop->first ? '' : $y['key'] }}')" aria-pressed="{{ $y['key'] === $shown['key'] ? 'true' : 'false' }}" class="text-indigo-600 hover:underline">{{ $y['name'] }}</button></th>
                                <td class="py-2 pr-4">
                                    @forelse ($y['places'] as $e)
                                        <div>Class {{ $e->schoolClass->label() }}, roll number {{ $e->roll_no }}, {{ $e->schoolClass->school->name }}</div>
                                    @empty
                                        <span class="text-gray-600">No class recorded</span>
                                    @endforelse
                                </td>
                                <td class="py-2 pr-4 tabular-nums">{{ $y['cards']->count() }}</td>
                                <td class="py-2 pr-4 tabular-nums">{{ $y['full']->count() }}</td>
                                <td class="py-2 pr-4 tabular-nums">{{ $y['short']->count() }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <div class="bg-white rounded-lg shadow p-6">
                <label for="year" class="block text-sm font-medium text-gray-700 mb-1">School year</label>
                <select wire:model.live="year" id="year" class="w-full rounded border-gray-300 text-sm">
                    @foreach ($years as $y) <option value="{{ $loop->first ? '' : $y['key'] }}" @selected($y['key'] === $shown['key'])>{{ $y['name'] }}</option> @endforeach
                </select>
                @foreach ($shown['places'] as $e)
                    <p wire:key="place-{{ $e->id }}" class="text-sm text-gray-700 mt-4">Class {{ $e->schoolClass->label() }} at {{ $e->schoolClass->school->name }}, from {{ $e->started_on->format('j M Y') }}{{ $e->ended_on ? ' to '.$e->ended_on->format('j M Y') : ' until now' }}.</p>
                @endforeach
                @foreach ($attendance as $school => $a)
                    <p class="text-sm text-gray-700 mt-2">Attendance{{ $attendance->count() > 1 ? ' at '.$school : '' }}: {{ $a['percent'] === null ? 'not taken' : $a['attended'].' of '.$a['total'].' days ('.$a['percent'].'%)' }}.</p>
                @endforeach
            </div>

            <div class="bg-white rounded-lg shadow p-6 overflow-x-auto">
                <h3 class="font-semibold text-gray-900 mb-4">School exams, {{ $shown['name'] }}</h3>
                @if ($shown['cards']->isEmpty())
                    <p class="text-sm text-gray-600">No report card in this year.</p>
                @else
                    <table class="w-full text-sm text-left">
                        <thead class="text-gray-600 border-b"><tr>@foreach (['Exam', 'Class', 'Marks out of 100', 'Published'] as $h) <th scope="col" class="py-2 pr-4">{{ $h }}</th> @endforeach</tr></thead>
                        <tbody>
                            @foreach ($shown['cards'] as $card)
                                <tr wire:key="card-{{ $card->id }}" class="border-b last:border-0">
                                    <th scope="row" class="py-2 pr-4 font-normal"><a href="{{ route('school-erp.report-card', $card) }}" wire:navigate class="text-indigo-600 hover:underline">{{ $card->body['exam'] }}</a>{{ $card->version > 1 ? ' (corrected)' : '' }}</th>
                                    <td class="py-2 pr-4">{{ $card->body['class'] }}</td>
                                    <td class="py-2 pr-4">{{ collect($card->body['lines'])->map(fn ($l) => $l['subject'].' '.$l['total'].' ('.$l['grade'].')')->join(', ') }}</td>
                                    <td class="py-2 pr-4 whitespace-nowrap">{{ $card->exam->published_at?->timezone('Asia/Kolkata')->format('j M Y') }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </div>

            @foreach ([['Online papers', $papers, false], ['Chapter papers', $chapters, true]] as [$heading, $list, $short])
                <div wire:key="{{ $short ? 'chapters' : 'papers' }}" class="bg-white rounded-lg shadow p-6 overflow-x-auto">
                    <h3 class="font-semibold text-gray-900 mb-4">{{ $heading }}, {{ $shown['name'] }}</h3>
                    @if ($list->total() === 0)
                        <p class="text-sm text-gray-600">None answered in this year.</p>
                    @else
                        <table class="w-full text-sm text-left">
                            <thead class="text-gray-600 border-b"><tr>@foreach ([$short ? 'Chapter' : 'Paper', $short ? 'Subject' : 'Class', 'Date', 'Marks', '%'] as $h) <th scope="col" class="py-2 pr-4">{{ $h }}</th> @endforeach</tr></thead>
                            <tbody>
                                @foreach ($list as $a)
                                    <tr wire:key="attempt-{{ $a->id }}" class="border-b last:border-0">
                                        <th scope="row" class="py-2 pr-4 font-normal"><a href="{{ route('competitive-exams.result', $a) }}" wire:navigate class="text-indigo-600 hover:underline">{{ $short ? ($a->exam->topic?->name ?? $a->exam->title) : $a->exam->title }}</a></th>
                                        <td class="py-2 pr-4">{{ $short ? $a->exam->topic?->subject : ($a->class_grade ?? 'Not recorded') }}</td>
                                        <td class="py-2 pr-4 whitespace-nowrap">{{ $a->submitted_at->timezone('Asia/Kolkata')->format('j M Y') }}</td>
                                        <td class="py-2 pr-4 tabular-nums">{{ (float) $a->marks_awarded }} of {{ (float) $a->marks_available }}</td>
                                        <td class="py-2 pr-4 tabular-nums">{{ $a->percentage() }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                        <div class="mt-4">{{ $list->links() }}</div>
                    @endif
                </div>
            @endforeach
        @endif
    </div>
</div>
