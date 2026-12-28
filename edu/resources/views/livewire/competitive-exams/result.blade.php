<?php

use App\Models\ExamAnswer;
use App\Models\ExamAttempt;
use App\Models\ExamClassSetting;
use App\Models\ExamQuestion;
use App\Models\ExamReportEmail;
use App\Services\ConsentService;
use App\Services\ExamAccessService;
use App\Services\ExamAnalysisService;
use App\Services\ExamReportCardService;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/** A marked paper: the total, the marks by subject and topic, and every question worked through. */
new #[Layout('layouts.app')] class extends Component
{
    use WithPagination;

    #[Locked]
    public ExamAttempt $attempt;

    public string $filter = '';

    public string $flash = '';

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

    private function isGuardian(): bool
    {
        return app(ConsentService::class)->isVerifiedGuardian(Auth::user(), $this->attempt->student_user_id);
    }

    /** A guardian asks for the report card at their own address, and only there. */
    public function emailReport(ExamReportCardService $reports): void
    {
        abort_unless($this->isGuardian(), 403, 'Only a guardian can have the report card emailed.');

        $sent = null;
        $allowed = RateLimiter::attempt('exam-report:'.Auth::id(), 5, function () use ($reports, &$sent): void {
            $sent = $reports->resend($this->attempt, Auth::user());
        }, 3600);

        $this->flash = match (true) {
            ! $allowed => 'You have asked for several emails already. Try again in an hour.',
            $sent => 'Report card sent to '.Auth::user()->email.'.',
            default => 'The email could not be sent. The full report is on this page.',
        };
    }

    public function with(ExamAnalysisService $analysis, ExamReportCardService $reports): array
    {
        // Checked again on every request: a link to a school can end while a page is open.
        $this->authorizeViewer();

        ['rows' => $rows, 'subjects' => $subjects, 'levels' => $levels] = $analysis->paper($this->attempt);
        $guardian = $this->isGuardian();

        $heldUntil = app(ExamAccessService::class)->answersHeldUntil(Auth::user(), $this->attempt);
        $rows = $heldUntil === null ? $rows : $rows->take(0);
        $shown = $this->filter === '' ? $rows : $rows->where('result', $this->filter);
        $page = $this->getPage();

        return [
            'subjects' => $subjects,
            'levels' => $levels,
            'heldUntil' => $heldUntil,
            'guardian' => $guardian,
            'canEmail' => $guardian && $reports->canEmail(Auth::user()),
            'emailedAt' => $guardian ? ExamReportEmail::where('exam_attempt_id', $this->attempt->id)
                ->where('guardian_user_id', Auth::id())->value('sent_at') : null,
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
            @if ($attempt->level_reached) <p class="text-sm text-gray-900 mt-2">Level reached: <strong>{{ ExamQuestion::LEVELS[$attempt->level_reached] }}</strong>. <span class="text-gray-600">The questions got harder or easier with the answers, so read the marks together with the level.</span></p> @endif

            <dl class="grid grid-cols-2 sm:grid-cols-4 gap-4 mt-6">
                @foreach (ExamAnswer::RESULTS as $key => $label)
                    <div class="bg-gray-50 rounded p-4">
                        <dt class="text-sm text-gray-600">{{ $label }}</dt>
                        <dd class="text-2xl font-semibold text-gray-900">{{ $counts[$key] }}</dd>
                    </div>
                @endforeach
            </dl>

            @if ($guardian)
                <div class="flex flex-wrap items-center gap-3 mt-6 text-sm">
                    @if ($canEmail)
                        <button type="button" wire:click="emailReport" wire:loading.attr="disabled" class="px-4 py-2 rounded border border-gray-300 text-gray-700 hover:bg-gray-50">{{ $emailedAt ? 'Email it again' : 'Email me this report card' }}</button>
                        @if ($emailedAt) <span class="text-gray-600">Emailed to you {{ $emailedAt->timezone('Asia/Kolkata')->format('j M Y, g:i a') }} IST</span> @endif
                    @else
                        <p class="text-gray-600">Report cards are emailed only to a confirmed address. <a href="{{ route('verification.notice') }}" wire:navigate class="text-indigo-600 hover:underline">Confirm your email</a></p>
                    @endif
                    <p role="status" class="text-gray-900">{{ $flash }}</p>
                </div>
            @endif
        </div>

        <div class="bg-white rounded-lg shadow p-6">
            <h3 class="font-semibold text-gray-900 mb-4">Marks by subject and topic</h3>
            <div class="space-y-6">
                @foreach ($subjects as $subject => $score)
                    <div>
                        <div class="flex justify-between text-sm font-medium text-gray-900 mb-1"><span>{{ $subject }}</span><span>{{ $score['marks'] }} of {{ $score['full'] }} ({{ $score['percent'] }}%)</span></div>
                        <div class="h-2 bg-gray-200 rounded-full"><div class="h-2 bg-indigo-600 rounded-full" style="width: {{ $score['percent'] }}%"></div></div>
                        @if ($score['topics']->count() > 1)
                            <ul class="grid sm:grid-cols-2 gap-x-8 gap-y-1 mt-3 text-sm text-gray-700">
                                @foreach ($score['topics'] as $topic => $part)
                                    <li class="flex justify-between gap-4"><span>{{ $topic }}</span><span class="tabular-nums whitespace-nowrap">{{ $part['marks'] }} of {{ $part['full'] }} ({{ $part['percent'] }}%)</span></li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>

        @if ($attempt->adaptive && $levels->isNotEmpty())
            <div class="bg-white rounded-lg shadow p-6">
                <h3 class="font-semibold text-gray-900 mb-4">Marks at each level</h3>
                <ul class="text-sm text-gray-700 space-y-1">
                    @foreach ($levels as $l) <li class="flex justify-between gap-4"><span>{{ $l['name'] }}, {{ $l['questions'] }} {{ Str::plural('question', $l['questions']) }}</span><span class="tabular-nums">{{ $l['marks'] }} of {{ $l['full'] }} ({{ $l['percent'] }}%)</span></li> @endforeach
                </ul>
            </div>
        @endif

        @if ($heldUntil)
            <div class="bg-white rounded-lg shadow p-6">
                <h3 class="font-semibold text-gray-900 mb-1">Every question</h3>
                <p class="text-sm text-gray-600">Other students are still to write this paper. The questions and answers open here after {{ ExamClassSetting::at($heldUntil) }}.</p>
            </div>
        @else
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
                            <div class="text-xs text-gray-600">{{ $row['reason'] === 'unreached' ? 'Not reached' : ExamAnswer::RESULTS[$row['result']].($row['result'] === 'partly_correct' ? ', '.$row['percent'].'%' : '') }}</div>
                        </div>
                    </div>
                    @if ($row['question']->description) <p class="text-sm text-gray-600 mt-1 whitespace-pre-line">{{ $row['question']->description }}</p> @endif
                    <ul class="mt-2 space-y-1 text-sm">
                        @foreach ($row['question']->options as $option)
                            @php $picked = in_array($option->id, $row['selected'], true); @endphp
                            <li @class(['text-green-800 font-medium' => $option->is_correct, 'text-red-600' => $picked && ! $option->is_correct, 'text-gray-600' => ! $picked && ! $option->is_correct])>
                                {{ $option->letter() }}. {{ $option->option_text }}
                                @if ($option->is_correct) (correct) @endif
                                @if ($picked) &middot; {{ $own ? 'your answer' : 'ticked' }} @endif
                            </li>
                        @endforeach
                        @if ($attempt->offers_none)
                            @php $picked = in_array(ExamQuestion::NONE, $row['selected'], true); $right = $row['question']->none_correct; @endphp
                            @if ($picked || $right)
                                <li @class(['text-green-800 font-medium' => $right, 'text-red-600' => ! $right])>None of these is correct @if ($right) (correct) @endif @if ($picked) &middot; {{ $own ? 'your answer' : 'ticked' }} @endif</li>
                            @endif
                        @endif
                    </ul>
                    @if ($row['question']->explanation) <p class="text-sm text-gray-600 mt-2">{{ $row['question']->explanation }}</p> @endif
                </div>
            @empty
                <p class="text-sm text-gray-500">No questions here.</p>
            @endforelse
            <div class="mt-4">{{ $rows->links() }}</div>
        </div>
        @endif
    </div>
</div>
