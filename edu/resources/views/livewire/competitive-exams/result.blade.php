<?php

use App\Models\ExamAnswer;
use App\Models\ExamAttempt;
use App\Services\ExamAccessService;
use App\Services\ExamMarkingService;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/** A marked paper: the total, the marks by subject, and every question worked through. */
new #[Layout('layouts.app')] class extends Component
{
    use WithPagination;

    #[Locked]
    public ExamAttempt $attempt;

    public string $filter = '';

    public function mount(ExamAttempt $attempt): void
    {
        $this->attempt = $attempt;
        $this->authorizeViewer();
        abort_unless($attempt->isSubmitted(), 404, 'This paper has not been submitted yet.');
    }

    private function authorizeViewer(): void
    {
        abort_unless(app(ExamAccessService::class)->canViewAttempt(Auth::user(), $this->attempt), 403, 'You cannot see this result.');
    }

    public function updatedFilter(): void
    {
        $this->resetPage();
    }

    public function with(ExamMarkingService $marking): array
    {
        // Checked again on every request: a link to a school can end while a page is open.
        $this->authorizeViewer();

        $answers = $this->attempt->answers()->get()->keyBy('exam_question_id');
        $rows = $this->attempt->exam->questions()->with('options')->get()->values()->map(fn ($question, int $i): array => [
            'number' => $i + 1,
            'question' => $question,
            'selected' => $answers->get($question->id)->selected_option_ids ?? [],
            ...$marking->mark($question, $answers->get($question->id)->selected_option_ids ?? []),
        ]);

        $shown = $this->filter === '' ? $rows : $rows->where('result', $this->filter);
        $page = $this->getPage();

        return [
            'subjects' => $rows->groupBy(fn (array $r): string => $r['question']->subject)->map(fn ($group): array => [
                'marks' => $group->sum('marks'),
                'full' => $group->sum('full_marks'),
                'percent' => $group->sum('full_marks') > 0 ? (int) round($group->sum('marks') / $group->sum('full_marks') * 100) : 0,
            ]),
            'rows' => new LengthAwarePaginator($shown->forPage($page, 20), $shown->count(), 20, $page),
            'counts' => [
                'correct' => $this->attempt->correct_count,
                'partly_correct' => $this->attempt->partly_correct_count,
                'incorrect' => $this->attempt->incorrect_count,
                'unanswered' => $this->attempt->unanswered_count,
            ],
            'own' => $this->attempt->student_user_id === Auth::id(),
        ];
    }
}; ?>

<div>
    <x-slot name="title">Result: {{ $attempt->exam->title }}</x-slot>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ $attempt->exam->title }}</h2>
    </x-slot>

    <div class="py-8 max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-6">
        <a href="{{ route('competitive-exams.index') }}" wire:navigate class="text-sm text-indigo-600 hover:underline">All exams</a>

        <div class="bg-white rounded-lg shadow p-6">
            @unless ($own) <p class="text-sm text-gray-600 mb-1">{{ $attempt->student->name }}</p> @endunless
            <p class="text-3xl font-bold text-gray-900">{{ (float) $attempt->marks_awarded }} of {{ (float) $attempt->marks_available }} marks</p>
            <p class="text-sm text-gray-600 mt-1">{{ $attempt->percentage() }}% &middot; submitted {{ $attempt->submitted_at->timezone('Asia/Kolkata')->format('j M Y, g:i a') }} IST</p>

            <dl class="grid grid-cols-2 sm:grid-cols-4 gap-4 mt-6">
                @foreach (ExamAnswer::RESULTS as $key => $label)
                    <div class="bg-gray-50 rounded p-4">
                        <dt class="text-sm text-gray-600">{{ $label }}</dt>
                        <dd class="text-2xl font-semibold text-gray-900">{{ $counts[$key] }}</dd>
                    </div>
                @endforeach
            </dl>
        </div>

        <div class="bg-white rounded-lg shadow p-6">
            <h3 class="font-semibold text-gray-900 mb-4">Marks by subject</h3>
            <div class="space-y-4">
                @foreach ($subjects as $subject => $score)
                    <div>
                        <div class="flex justify-between text-sm text-gray-900 mb-1"><span>{{ $subject }}</span><span>{{ $score['marks'] }} of {{ $score['full'] }}</span></div>
                        <div class="h-2 bg-gray-200 rounded-full"><div class="h-2 bg-indigo-600 rounded-full" style="width: {{ $score['percent'] }}%"></div></div>
                    </div>
                @endforeach
            </div>
        </div>

        <div class="bg-white rounded-lg shadow p-6">
            <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
                <h3 class="font-semibold text-gray-900">Every question</h3>
                <select wire:model.live="filter" aria-label="Show questions" class="rounded border-gray-300 text-sm">
                    <option value="">All questions</option>
                    @foreach (ExamAnswer::RESULTS as $key => $label) <option value="{{ $key }}">{{ $label }}</option> @endforeach
                </select>
            </div>

            @forelse ($rows as $row)
                <div wire:key="row-{{ $row['number'] }}" class="py-4 border-b last:border-0">
                    <div class="flex items-start justify-between gap-4">
                        <p class="flex-1 text-sm font-medium text-gray-900">{{ $row['number'] }}. {{ $row['question']->question_text }}</p>
                        <div class="text-right text-sm">
                            <div class="font-semibold text-gray-900">{{ $row['marks'] }} of {{ $row['full_marks'] }}</div>
                            <div class="text-xs text-gray-600">{{ ExamAnswer::RESULTS[$row['result']].($row['result'] === 'partly_correct' ? ', '.$row['percent'].'%' : '') }}</div>
                        </div>
                    </div>
                    <ul class="mt-2 space-y-1 text-sm">
                        @foreach ($row['question']->options as $option)
                            @php $picked = in_array($option->id, $row['selected'], true); @endphp
                            <li @class(['text-green-800 font-medium' => $option->is_correct, 'text-red-600' => $picked && ! $option->is_correct, 'text-gray-600' => ! $picked && ! $option->is_correct])>
                                {{ $option->letter() }}. {{ $option->option_text }}
                                @if ($option->is_correct) (correct) @endif
                                @if ($picked) &middot; {{ $own ? 'your answer' : 'ticked' }} @endif
                            </li>
                        @endforeach
                    </ul>
                    @if ($row['question']->explanation) <p class="text-sm text-gray-600 mt-2">{{ $row['question']->explanation }}</p> @endif
                </div>
            @empty
                <p class="text-sm text-gray-500">No questions here.</p>
            @endforelse
            <div class="mt-4">{{ $rows->links() }}</div>
        </div>
    </div>
</div>
