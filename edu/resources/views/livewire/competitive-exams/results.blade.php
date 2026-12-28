<?php

use App\Models\CompetitiveExam;
use App\Models\ExamAnswer;
use App\Models\ExamQuestion;
use App\Services\ExamAccessService;
use App\Services\ExamAnalysisService;
use App\Services\ExamAttemptService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/**
 * What the setter sees once a paper has been sat: each student, and each
 * question. Students are listed by name, not by marks: this is for helping
 * them, not for ranking them.
 */
new #[Layout('layouts.app')] class extends Component
{
    use WithPagination;

    #[Locked]
    public CompetitiveExam $exam;

    #[Url]
    public string $view = 'students';

    #[Url]
    public string $order = 'paper';

    public function mount(CompetitiveExam $exam, ExamAttemptService $attempts): void
    {
        $this->exam = $exam;
        $this->authorizeSetter();
        $attempts->submitExpired();
    }

    private function authorizeSetter(): void
    {
        $access = app(ExamAccessService::class);
        $schoolIds = $access->staffSchoolIds(Auth::user());

        // System admins manage papers but have no school, so no children's marks.
        abort_unless($schoolIds !== [] && ($this->exam->school_id === null || in_array($this->exam->school_id, $schoolIds, true)), 403,
            'You can only see results for your own school.');
    }

    public function show(string $view): void
    {
        $this->view = $view === 'questions' ? 'questions' : 'students';
        $this->resetPage();
    }

    public function updatedOrder(): void
    {
        $this->resetPage();
    }

    private function attempts(): Builder
    {
        return app(ExamAccessService::class)->attemptsVisibleToStaff(Auth::user())
            ->where('exam_attempts.competitive_exam_id', $this->exam->id);
    }

    public function with(ExamAnalysisService $analysis): array
    {
        $this->authorizeSetter();

        $marked = $this->attempts()->whereNotNull('submitted_at');
        $data = [
            'inProgress' => $this->attempts()->whereNull('submitted_at')->count(),
            'submitted' => (clone $marked)->count(),
            'average' => $analysis::average((clone $marked)->get(['marks_awarded', 'marks_available'])),
        ];

        if ($this->view !== 'questions') {
            return $data + ['attempts' => $marked
                ->join('users', 'users.id', '=', 'exam_attempts.student_user_id')
                ->orderBy('users.name')->orderBy('exam_attempts.id')
                ->select('exam_attempts.*', 'users.name as student_name')->paginate(50)];
        }

        $stats = $analysis->questions($this->exam, $marked);
        $questions = $stats->keys()->map(fn (int $id, int $i): array => ['id' => $id, 'number' => $i + 1]);

        if ($this->order === 'hardest') {
            $questions = $questions->sortBy(fn (array $q): array => [$stats[$q['id']]['percent'] ?? 0, $q['number']])->values();
        }

        $shown = $questions->forPage($this->getPage(), 20)->values();
        $ids = $shown->pluck('id')->all();
        $models = ExamQuestion::with('options')->whereKey($ids)->get()->keyBy('id');

        return $data + [
            'ticks' => $analysis->ticks($ids, $marked),
            'rows' => new LengthAwarePaginator($shown->map(fn (array $q): array => [
                ...$q, 'question' => $models[$q['id']], 'stats' => $stats[$q['id']],
            ]), $questions->count(), 20, $this->getPage()),
        ];
    }
}; ?>

<div>
    <x-slot name="title">Results: {{ $exam->title }}</x-slot>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Results: {{ $exam->title }}</h2>
    </x-slot>

    <div class="py-8 max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-6">
        <div class="flex flex-wrap gap-6 text-sm">
            <a href="{{ route('competitive-exams.index') }}" wire:navigate class="text-indigo-600 hover:underline">All papers</a>
            <a href="{{ route('competitive-exams.analysis', ['paper' => $exam->id]) }}" wire:navigate class="text-indigo-600 hover:underline">Topics and classes</a>
        </div>
        <div class="bg-white rounded-lg shadow p-6">
            <p class="text-sm text-gray-600 mb-4">{{ $submitted }} submitted, {{ $inProgress }} in progress.@if ($submitted) Average {{ $average }}% of the marks.@endif</p>

            <div class="flex flex-wrap items-center justify-between gap-3 mb-6">
                <div class="flex gap-3" role="group" aria-label="Show results by">
                    @foreach (['students' => 'By student', 'questions' => 'By question'] as $key => $label)
                        <button type="button" wire:click="show('{{ $key }}')" aria-pressed="{{ $view === $key ? 'true' : 'false' }}"
                            class="px-4 py-2 text-sm rounded border {{ $view === $key ? 'bg-indigo-600 border-indigo-600 text-white' : 'border-gray-300 text-gray-700 hover:bg-gray-50' }}">{{ $label }}</button>
                    @endforeach
                </div>
                @if ($view === 'questions')
                    <select wire:model.live="order" aria-label="Order of questions" class="rounded border-gray-300 text-sm">
                        <option value="paper">In paper order</option>
                        <option value="hardest">Hardest first</option>
                    </select>
                @endif
            </div>

            @if ($view === 'questions')
                @if ($submitted === 0)
                    <p class="text-sm text-gray-500">Nobody has submitted this paper yet.</p>
                @else
                    @foreach ($rows as $row)
                        <div wire:key="question-{{ $row['id'] }}" class="py-4 border-b last:border-0">
                            <div class="flex items-start justify-between gap-4">
                                <div class="flex-1">
                                    <p class="text-sm font-medium text-gray-900">{{ $row['number'] }}. {{ $row['question']->question_text }}</p>
                                    <p class="text-xs text-gray-600 mt-1">{{ $row['question']->subject }}{{ $row['question']->topic ? ', '.$row['question']->topic : '' }}</p>
                                </div>
                                <div class="text-right text-sm">
                                    <div class="font-semibold text-gray-900">{{ $row['stats']['percent'] }}%</div>
                                    <div class="text-xs text-gray-600">of the marks</div>
                                </div>
                            </div>
                            <p class="text-sm text-gray-700 mt-2">
                                @foreach (ExamAnswer::RESULTS as $key => $label) {{ $label }}: {{ $row['stats'][$key] }}@if (! $loop->last) &middot; @endif @endforeach
                            </p>
                            <ul class="mt-2 space-y-1 text-sm">
                                @foreach ($row['question']->options as $option)
                                    <li class="flex justify-between gap-4 {{ $option->is_correct ? 'text-green-800 font-medium' : 'text-gray-600' }}">
                                        <span>{{ $option->letter() }}. {{ $option->option_text }}{{ $option->is_correct ? ' (correct)' : '' }}</span>
                                        <span class="tabular-nums whitespace-nowrap">{{ $ticks[$option->id] ?? 0 }} of {{ $row['stats']['given'] }} ticked</span>
                                    </li>
                                @endforeach
                                @if ($row['question']->none_correct || isset($ticks['none-'.$row['id']]))
                                    <li class="flex justify-between gap-4 {{ $row['question']->none_correct ? 'text-green-800 font-medium' : 'text-gray-600' }}"><span>None of these is correct{{ $row['question']->none_correct ? ' (correct)' : '' }}</span><span class="tabular-nums whitespace-nowrap">{{ $ticks['none-'.$row['id']] ?? 0 }} of {{ $row['stats']['given'] }} ticked</span></li>
                                @endif
                            </ul>
                        </div>
                    @endforeach
                    <div class="mt-4">{{ $rows->links() }}</div>
                @endif
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-sm text-left">
                        <thead class="text-gray-600 border-b">
                            <tr>@foreach (['Student', 'Class', 'Marks', '%', 'Level', 'Correct', 'Partly correct', 'Incorrect', 'Not answered'] as $heading) <th scope="col" class="py-2 pr-4">{{ $heading }}</th> @endforeach</tr>
                        </thead>
                        <tbody>
                            @forelse ($attempts as $attempt)
                                <tr wire:key="attempt-{{ $attempt->id }}" class="border-b last:border-0">
                                    <td class="py-2 pr-4"><a href="{{ route('competitive-exams.result', $attempt) }}" wire:navigate class="text-indigo-600 hover:underline">{{ $attempt->student_name }}</a></td>
                                    <td class="py-2 pr-4">{{ $attempt->class_grade ?? '—' }}</td>
                                    <td class="py-2 pr-4">{{ (float) $attempt->marks_awarded }} of {{ (float) $attempt->marks_available }}</td>
                                    <td class="py-2 pr-4">{{ $attempt->percentage() }}</td>
                                    <td class="py-2 pr-4">{{ ExamQuestion::LEVELS[$attempt->level_reached] ?? '—' }}</td>
                                    <td class="py-2 pr-4">{{ $attempt->correct_count }}</td>
                                    <td class="py-2 pr-4">{{ $attempt->partly_correct_count }}</td>
                                    <td class="py-2 pr-4">{{ $attempt->incorrect_count }}</td>
                                    <td class="py-2 pr-4">{{ $attempt->unanswered_count }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="9" class="py-4 text-gray-500">Nobody has submitted this paper yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <p class="text-xs text-gray-600 mt-4">Listed by name. Open a student to see every question and what they answered.</p>
                <div class="mt-4">{{ $attempts->links() }}</div>
            @endif
        </div>
    </div>
</div>
