<?php

use App\Models\CompetitiveExam;
use App\Models\ExamAttempt;
use App\Models\ExamAttemptQuestion;
use App\Models\ExamQuestion;
use App\Services\ExamAccessService;
use App\Services\ExamAttemptService;
use App\Services\ExamReportCardService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/**
 * The exam itself. Answers save as they are ticked. Nothing sent to the page
 * says which option is right or how many are, so the marks on offer for a
 * question are not shown until it has been marked.
 */
new #[Layout('layouts.app')] class extends Component
{
    #[Locked]
    public CompetitiveExam $exam;

    #[Locked]
    public ?int $attemptId = null;

    #[Locked]
    public int $number = 1;

    /** Option ids ticked for the question on screen. */
    public array $ticked = [];

    public string $chosen = '';

    public bool $review = false;

    public function mount(CompetitiveExam $exam, ExamAccessService $access): void
    {
        $this->exam = $exam;
        $attempt = ExamAttempt::where('competitive_exam_id', $exam->id)->where('student_user_id', Auth::id())->first();

        // A sitting already begun stays open to its student whatever changes around it.
        abort_unless($attempt || $access->canSit(Auth::user(), $exam), 403, 'This paper is not open to you.');

        if ($attempt) {
            $this->attemptId = $attempt->id;
            $this->finishIfOver() || $this->show($this->first());
        }
    }

    public function begin(ExamAttemptService $attempts): void
    {
        $this->attemptId = $attempts->start(Auth::user(), $this->exam)->id;
        $this->finishIfOver() || $this->show($this->first());
    }

    private function attempt(): ExamAttempt
    {
        return ExamAttempt::where('student_user_id', Auth::id())->findOrFail($this->attemptId);
    }

    /** Marks the paper and leaves the page if it is submitted or out of time. */
    private function finishIfOver(): bool
    {
        $attempt = $this->attempt();

        if (! $attempt->isSubmitted() && ! $attempt->isOutOfTime()) {
            return false;
        }

        $this->handIn($attempt);

        return true;
    }

    /** Where to open the paper: an adaptive one goes on from its newest question. */
    private function first(): int
    {
        $attempt = $this->attempt();

        return $attempt->adaptive ? (int) $attempt->given()->max('position') : 1;
    }

    private function questionId(int $number): int
    {
        return (int) $this->attempt()->given()->where('position', $number)->firstOrFail()->exam_question_id;
    }

    public function show(int $number): void
    {
        if ($this->finishIfOver()) {
            return;
        }

        $attempt = $this->attempt();
        $number = max(1, min($number, (int) $attempt->given()->max('position')));

        // An answer the student has moved on from is final, so it is not opened again.
        if ($attempt->adaptive && $attempt->given()->where('position', $number)->first()->isLocked()) {
            $number = (int) ($attempt->given()->where(fn ($q) => $q->whereNull('result')->orWhere('result', 'unanswered'))->max('position') ?? $number);
        }

        $this->resetValidation();
        $this->number = $number;
        $answer = $attempt->answers()->where('exam_question_id', $this->questionId($this->number))->first();
        $ids = array_map('strval', $answer->selected_option_ids ?? []);

        $this->ticked = $ids;
        $this->chosen = $ids[0] ?? '';
        $this->review = (bool) ($answer->marked_for_review ?? false);
    }

    /** On to the next question. In an adaptive paper this settles the answer first. */
    public function next(ExamAttemptService $attempts): void
    {
        if ($this->finishIfOver()) {
            return;
        }

        $attempts->moveOn($this->attempt(), $this->number);
        $this->show($this->attempt()->adaptive ? $this->first() : $this->number + 1);
    }

    /** "None of these is correct" and the options exclude each other. */
    public function updatedTicked(): void
    {
        $none = (string) ExamQuestion::NONE;

        if (count($this->ticked) > 1 && in_array($none, $this->ticked, true)) {
            $this->ticked = end($this->ticked) === $none ? [$none] : array_values(array_diff($this->ticked, [$none]));
        }
    }

    public function updated(string $property): void
    {
        if ($property === 'chosen') {
            $this->ticked = $this->chosen === '' ? [] : [$this->chosen];
        }

        $this->save();
    }

    public function clear(): void
    {
        $this->ticked = [];
        $this->chosen = '';
        $this->save();
    }

    private function save(): void
    {
        if (! $this->finishIfOver()) {
            app(ExamAttemptService::class)->saveAnswer($this->attempt(), $this->questionId($this->number), $this->ticked, $this->review);
        }
    }

    public function submit(): void
    {
        $this->handIn($this->attempt());
    }

    private function handIn(ExamAttempt $attempt): void
    {
        $attempt = app(ExamAttemptService::class)->submit($attempt);

        // After the page has gone back to the student: mail can take seconds.
        // Whatever fails here, the exams:finish sweep tries again. Named in full,
        // because the Swoole extension has a global defer() of its own.
        \Illuminate\Support\defer(fn () => app(ExamReportCardService::class)->sendFor($attempt));

        $this->redirectRoute('competitive-exams.result', $attempt, navigate: true);
    }

    /** Called when the countdown reaches zero; the server's clock decides. */
    public function timeUp(): void
    {
        $this->finishIfOver();
    }

    public function with(): array
    {
        $attempt = $this->attemptId ? $this->attempt() : null;

        if (! $attempt) {
            return ['attempt' => null, 'total' => $this->exam->length()];
        }

        $given = $attempt->given()->with('question:id,subject')->get();
        $now = $attempt->given()->where('position', $this->number)->with('question.options')->firstOrFail();
        $answers = $attempt->answers()->get()->keyBy('exam_question_id');

        return [
            'attempt' => $attempt,
            'total' => $attempt->question_total,
            'question' => $now->asSeen(),
            'locked' => $attempt->adaptive && $now->isLocked(),
            'last' => $this->number >= $attempt->question_total,
            'secondsLeft' => max(0, (int) ceil(now()->diffInSeconds($attempt->ends_at, false))),
            'answered' => $answers->filter(fn ($a): bool => $a->selected_option_ids !== [])->count(),
            'palette' => $given->map(fn (ExamAttemptQuestion $g): array => [
                'number' => $g->position,
                'subject' => $g->question->subject,
                'answered' => ($answers->get($g->exam_question_id)->selected_option_ids ?? []) !== [],
                'review' => (bool) ($answers->get($g->exam_question_id)->marked_for_review ?? false),
                'locked' => $attempt->adaptive && $g->isLocked(),
            ])->groupBy('subject'),
        ];
    }
}; ?>

<div>
    <x-slot name="title">{{ $exam->title }}</x-slot>

    @if (! $attempt)
        <div class="py-8 max-w-2xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="bg-white rounded-lg shadow p-6 space-y-4">
                <h2 class="text-xl font-semibold text-gray-900">{{ $exam->title }}</h2>
                <p class="text-gray-700">{{ $total }} questions in {{ $exam->duration_minutes }} minutes, for Std {{ $exam->standard }}.</p>
                @if ($exam->instructions) <p class="text-gray-700 whitespace-pre-line">{{ $exam->instructions }}</p> @endif
                <ul class="list-disc ps-5 text-sm text-gray-700 space-y-1">
                    <li>Some questions have a note on how to answer them. Read it before you choose.</li>
                    <li>Round buttons mean one answer is correct. Square boxes mean two or more are correct.</li>
                    <li>Where several answers are correct, you earn marks for each correct one you tick.</li>
                    <li>Questions can carry different marks. Some wrong answers may take marks off that question, but never below 0.</li>
                    @if ($exam->question_order === 'adaptive' || $exam->isFromBank())
                        <li>Your next question depends on your answers, so classmates get different questions. Once you press Next, an answer stays. You can come back to a question you left empty.</li>
                    @endif
                    <li>Answers save as you tick them. You can sit this paper once.</li>
                    <li>The clock keeps running if you close the page. When time is up, the paper is handed in for you.</li>
                </ul>
                <button type="button" wire:click="begin" wire:loading.attr="disabled" class="px-4 py-2 rounded bg-indigo-600 text-white hover:bg-indigo-700">Start the exam</button>
            </div>
        </div>
    @else
        <div class="py-6 max-w-7xl mx-auto px-4 sm:px-6 lg:px-8" x-data="{ confirming: false }">
            <div class="sticky top-[64px] z-10 bg-gray-100 py-3 flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="font-semibold text-gray-900">{{ $exam->title }}</h2>
                    <p class="text-sm text-gray-600">{{ $answered }} of {{ $total }} answered</p>
                </div>
                <div class="flex items-center gap-4">
                    <div wire:ignore role="timer" aria-label="Time left" class="text-xl font-semibold tabular-nums text-gray-900"
                        x-data="{
                            end: Date.now() + {{ $secondsLeft }} * 1000, left: {{ $secondsLeft }}, clock: null,
                            init() { this.clock = setInterval(() => this.tick(), 500) },
                            destroy() { clearInterval(this.clock) },
                            tick() {
                                this.left = Math.max(0, Math.ceil((this.end - Date.now()) / 1000));
                                if (this.left === 0) { clearInterval(this.clock); setTimeout(() => $wire.timeUp(), 1500) }
                            },
                            text() { const p = n => String(n).padStart(2, '0'); return Math.floor(this.left / 3600) + ':' + p(Math.floor(this.left / 60) % 60) + ':' + p(this.left % 60) },
                        }"
                        x-text="text()" :class="left < 300 && 'text-red-600'"></div>
                    <button type="button" x-on:click="confirming = true" class="px-4 py-2 text-sm rounded bg-gray-800 text-white hover:bg-gray-700">Submit paper</button>
                </div>
                <div x-show="confirming" style="display: none" role="alertdialog" aria-label="Submit paper" class="bg-white rounded-lg shadow p-6 w-full">
                    <p class="text-gray-900 mb-4">Hand in your paper? {{ $total - $answered }} {{ Str::plural('question', $total - $answered) }} still {{ $total - $answered === 1 ? 'has' : 'have' }} no answer. You cannot come back after this.</p>
                    <div class="flex gap-3">
                        <button type="button" wire:click="submit" wire:loading.attr="disabled" class="px-4 py-2 text-sm rounded bg-indigo-600 text-white hover:bg-indigo-700">Yes, submit</button>
                        <button type="button" x-on:click="confirming = false" class="px-4 py-2 text-sm rounded border border-gray-300 text-gray-700 hover:bg-gray-50">Keep working</button>
                    </div>
                </div>
            </div>

            <div class="grid lg:grid-cols-3 gap-6 items-start">
                <div class="lg:col-span-2 bg-white rounded-lg shadow p-6" wire:key="question-{{ $question->id }}">
                    <p class="text-sm text-gray-600 mb-2">Question {{ $number }} of {{ $total }} &middot; {{ $question->subject }}</p>
                    <fieldset>
                        <legend class="text-lg text-gray-900 whitespace-pre-line">{{ $question->question_text }}</legend>
                        @if ($question->description) <p class="text-sm text-gray-900 bg-gray-50 border border-gray-200 rounded p-3 mt-3 whitespace-pre-line">{{ $question->description }}</p> @endif
                        <p class="text-sm text-gray-600 mt-2 mb-4">{{ $question->answer_type === 'one_correct' ? 'Choose one answer.' : 'Tick every answer that is correct.' }}</p>
                        <div class="space-y-3">
                            @foreach ($question->options as $option)
                                <label wire:key="option-{{ $option->id }}" class="flex items-center gap-3 p-3 rounded border border-gray-300 hover:bg-gray-50 cursor-pointer">
                                    @if ($question->answer_type === 'one_correct')
                                        <input type="radio" wire:model.live="chosen" name="answer-{{ $question->id }}" value="{{ $option->id }}" @disabled($locked) class="text-indigo-600">
                                    @else
                                        <input type="checkbox" wire:model.live="ticked" value="{{ $option->id }}" @disabled($locked) class="rounded text-indigo-600">
                                    @endif
                                    <span class="text-gray-900">{{ $option->letter() }}. {{ $option->option_text }}</span>
                                </label>
                            @endforeach
                            @if ($attempt->offers_none)
                                <label wire:key="none-{{ $question->id }}" class="flex items-center gap-3 p-3 rounded border border-gray-300 hover:bg-gray-50 cursor-pointer">
                                    @if ($question->answer_type === 'one_correct')
                                        <input type="radio" wire:model.live="chosen" name="answer-{{ $question->id }}" value="{{ ExamQuestion::NONE }}" @disabled($locked) class="text-indigo-600">
                                    @else
                                        <input type="checkbox" wire:model.live="ticked" value="{{ ExamQuestion::NONE }}" @disabled($locked) class="rounded text-indigo-600">
                                    @endif
                                    <span class="text-gray-900">None of these is correct</span>
                                </label>
                            @endif
                        </div>
                    </fieldset>
                    @error('answer') <p role="alert" class="text-sm text-red-600 mt-3">{{ $message }}</p> @enderror
                    <p wire:offline class="text-sm text-red-600 mt-3">You are offline. Answers are not being saved.</p>

                    <div class="flex flex-wrap items-center justify-between gap-3 mt-6">
                        @if ($attempt->adaptive)
                            <p class="text-sm text-gray-600">{{ $locked ? 'You have answered every question. Submit your paper when you are ready.' : ($last ? 'This is the last question.' : 'Leave it empty to come back to it later.') }}</p>
                            @unless ($locked) <button type="button" wire:click="next" wire:loading.attr="disabled" class="px-4 py-2 text-sm rounded bg-indigo-600 text-white hover:bg-indigo-700">{{ $last ? 'Save answer' : 'Next' }}</button> @endunless
                        @else
                        <div class="flex items-center gap-4 text-sm">
                            <label class="flex items-center gap-2"><input type="checkbox" wire:model.live="review" class="rounded text-indigo-600"> Come back to this</label>
                            <button type="button" wire:click="clear" class="text-gray-600 hover:underline">Clear answer</button>
                        </div>
                        <div class="flex gap-3">
                            <button type="button" wire:click="show({{ $number - 1 }})" @disabled($number === 1) class="px-4 py-2 text-sm rounded border border-gray-300 text-gray-700 hover:bg-gray-50 disabled:opacity-50">Previous</button>
                            <button type="button" wire:click="next" @disabled($number === $total) class="px-4 py-2 text-sm rounded bg-indigo-600 text-white hover:bg-indigo-700 disabled:opacity-50">Next</button>
                        </div>
                        @endif
                    </div>
                </div>

                <nav aria-label="All questions" class="bg-white rounded-lg shadow p-6 space-y-4">
                    <p class="text-xs text-gray-600">{{ $attempt->adaptive ? 'Filled: answered. Empty: left for later, press to go back.' : 'Filled: answered. Amber: come back to this.' }}</p>
                    @foreach ($palette as $subject => $items)
                        <div wire:key="palette-{{ $loop->index }}">
                            <h3 class="text-sm font-medium text-gray-900 mb-2">{{ $subject }}</h3>
                            <div class="flex flex-wrap gap-1">
                                @foreach ($items as $item)
                                    <button type="button" wire:click="show({{ $item['number'] }})" wire:key="go-{{ $item['number'] }}" @disabled($item['locked'])
                                        @if ($item['number'] === $number) aria-current="true" @endif
                                        aria-label="Question {{ $item['number'] }}, {{ $item['answered'] ? 'answered' : 'not answered' }}{{ $item['review'] ? ', come back to this' : '' }}"
                                        @class([
                                            'w-9 h-9 text-xs rounded border',
                                            'ring-2 ring-indigo-600 ring-offset-1' => $item['number'] === $number,
                                            'bg-amber-100 border-amber-200 text-amber-900' => $item['review'],
                                            'bg-indigo-600 border-indigo-600 text-white' => $item['answered'] && ! $item['review'],
                                            'bg-white border-gray-300 text-gray-700' => ! $item['answered'] && ! $item['review'],
                                        ])>{{ $item['number'] }}</button>
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                </nav>
            </div>
        </div>
    @endif
</div>
