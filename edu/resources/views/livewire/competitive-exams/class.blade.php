<?php

use App\Models\CompetitiveExam;
use App\Models\ExamAnswer;
use App\Models\ExamAttempt;
use App\Models\ExamClassSetting;
use App\Models\ExamQuestion;
use App\Models\SchoolClass;
use App\Services\ExamAnalysisService;
use App\Services\ExamAttemptService;
use App\Services\ExamClassService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/**
 * One paper in one class: who answered and who did not, how the class did on
 * each topic and question, and who may need help. By roll number, not by marks.
 */
new #[Layout('layouts.app')] class extends Component
{
    /** Under this share of the marks, a student is listed as one to help. */
    public const HELP_BELOW = 40;

    #[Locked]
    public CompetitiveExam $exam;

    #[Locked]
    public SchoolClass $class;

    public function mount(CompetitiveExam $exam, SchoolClass $class, ExamAttemptService $attempts): void
    {
        $this->exam = $exam;
        $this->class = $class;
        $this->setting();
        $attempts->submitExpired();
    }

    private function setting(): ExamClassSetting
    {
        abort_unless(app(ExamClassService::class)->maySee(Auth::user(), $this->class), 404);

        return $this->exam->classSettings()->where('school_class_id', $this->class->id)->firstOrFail();
    }

    public function with(ExamClassService $classes, ExamAnalysisService $analysis): array
    {
        $setting = $this->setting();
        $roster = $classes->roster($setting);
        $sat = $roster->where('status', 'Submitted');
        $marked = ExamAttempt::whereKey($sat->pluck('attempt.id')->all());
        $closed = $setting->isClosed();
        // The questions stay with the students until the paper has closed.
        $stats = $closed && $this->exam->isShort() && $sat->isNotEmpty() ? $analysis->questions($this->exam, $marked) : collect();
        $questions = $stats->isEmpty() ? collect() : ExamQuestion::with('options')->findMany($stats->keys())->sortBy(fn (ExamQuestion $q): int => $stats->keys()->search($q->id))->values();

        return [
            'setting' => $setting,
            'closed' => $closed,
            'roster' => $roster,
            'sat' => $sat->count(),
            'average' => $analysis::average($sat->pluck('attempt')),
            'topics' => $sat->isEmpty() || $this->exam->isShort() ? collect() : $analysis->topicsAcross($marked),
            'help' => $sat->filter(fn (array $r): bool => $r['attempt']->percentage() < self::HELP_BELOW),
            'stats' => $stats,
            'questions' => $questions,
            'ticks' => $questions->isEmpty() ? [] : $analysis->ticks($questions->modelKeys(), $marked),
        ];
    }
}; ?>

<div>
    <x-slot name="title">{{ $exam->title }}, class {{ $class->label() }}</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ $exam->title }}, class {{ $class->label() }}</h2></x-slot>

    <div class="py-8 max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-6">
        <a href="{{ $exam->isShort() ? route('school-erp.topics', ['school' => $class->school_id, 'class' => $class->id]) : route('competitive-exams.index') }}" wire:navigate class="text-sm text-indigo-600 hover:underline">{{ $exam->isShort() ? 'Topics of this class' : 'All papers' }}</a>

        <div class="bg-white rounded-lg shadow p-6">
            <p class="text-sm text-gray-600">Open {{ $setting->when() }}.{{ $closed ? '' : ' The report fills in as students answer, and is complete once it has closed.' }}</p>
            <dl class="grid sm:grid-cols-3 gap-4 mt-4">
                <div class="bg-gray-50 rounded p-4"><dt class="text-sm text-gray-600">Answered</dt><dd class="text-2xl font-semibold text-gray-900">{{ $sat }} of {{ $roster->count() }}</dd></div>
                <div class="bg-gray-50 rounded p-4"><dt class="text-sm text-gray-600">Class average</dt><dd class="text-2xl font-semibold text-gray-900">{{ $sat ? $average.'%' : '—' }}</dd></div>
                <div class="bg-gray-50 rounded p-4"><dt class="text-sm text-gray-600">May need help</dt><dd class="text-2xl font-semibold text-gray-900">{{ $sat ? $help->count() : '—' }}</dd></div>
            </dl>
            @if ($help->isNotEmpty())
                <p class="text-sm text-gray-700 mt-4">Under {{ self::HELP_BELOW }}% of the marks: {{ $help->map(fn ($r) => $r['student']->name)->join(', ') }}.@if ($exam->isShort() && $closed) If the chapter needs another lesson, put it on your list with “Teach again” on the syllabus page.@endif</p>
            @endif
        </div>

        @if ($topics->isNotEmpty())
            <div class="bg-white rounded-lg shadow p-6">
                <h3 class="font-semibold text-gray-900 mb-2">Topics to go over first</h3>
                <ol class="text-sm text-gray-700 space-y-1">
                    @foreach ($topics->take(10) as $t) <li class="flex justify-between gap-4"><span>{{ $t['topic'] }}{{ $t['topic'] !== $t['subject'] ? ' ('.$t['subject'].')' : '' }}</span><span class="tabular-nums">{{ $t['percent'] }}%</span></li> @endforeach
                </ol>
                <p class="text-sm mt-4"><a href="{{ route('competitive-exams.analysis', ['paper' => $exam->id]) }}" wire:navigate class="text-indigo-600 hover:underline">Every topic, by student</a></p>
            </div>
        @endif

        <div class="bg-white rounded-lg shadow p-6 overflow-x-auto">
            <h3 class="font-semibold text-gray-900 mb-4">Every student</h3>
            <table class="w-full text-sm text-left">
                <thead class="text-gray-600 border-b"><tr>@foreach (['Roll no.', 'Name', 'Status', 'Marks', '%', 'Level'] as $h) <th scope="col" class="py-2 pr-4">{{ $h }}</th> @endforeach</tr></thead>
                <tbody>
                    @foreach ($roster as $r)
                        <tr wire:key="student-{{ $r['student']->id }}" class="border-b last:border-0">
                            <td class="py-2 pr-4">{{ $r['roll'] ?? '—' }}</td>
                            <th scope="row" class="py-2 pr-4 font-normal">
                                @if ($r['status'] === 'Submitted') <a href="{{ route('competitive-exams.result', $r['attempt']) }}" wire:navigate class="text-indigo-600 hover:underline">{{ $r['student']->name }}</a> @else {{ $r['student']->name }} @endif
                            </th>
                            <td class="py-2 pr-4">{{ $r['status'] }}{{ $r['roll'] === null ? ', has left the class' : '' }}</td>
                            <td class="py-2 pr-4 tabular-nums">{{ $r['status'] === 'Submitted' ? (float) $r['attempt']->marks_awarded.' of '.(float) $r['attempt']->marks_available : '—' }}</td>
                            <td class="py-2 pr-4 tabular-nums">{{ $r['status'] === 'Submitted' ? $r['attempt']->percentage() : '—' }}</td>
                            <td class="py-2 pr-4">{{ $r['status'] === 'Submitted' ? (ExamQuestion::LEVELS[$r['attempt']->level_reached] ?? '—') : '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            @if ($roster->contains(fn ($r) => $r['attempt']?->adaptive)) <p class="text-xs text-gray-600 mt-4">Questions got harder or easier with each student’s answers, so read the marks together with the level.</p> @endif
        </div>

        @if ($exam->isShort() && $sat && ! $closed)
            <p class="bg-white rounded-lg shadow p-6 text-sm text-gray-600">How the class did on each question shows here after the paper has closed.</p>
        @endif
        @if ($questions->isNotEmpty())
            <div class="bg-white rounded-lg shadow p-6">
                <h3 class="font-semibold text-gray-900 mb-4">Every question</h3>
                @foreach ($questions as $i => $q)
                    <div wire:key="question-{{ $q->id }}" class="py-4 border-b last:border-0">
                        <div class="flex items-start justify-between gap-4 text-sm">
                            <p class="flex-1 font-medium text-gray-900">{{ $i + 1 }}. {{ $q->question_text }}</p>
                            <p class="text-right"><strong>{{ $stats[$q->id]['percent'] }}%</strong><br><span class="text-xs text-gray-600">of the marks</span></p>
                        </div>
                        <p class="text-sm text-gray-700 mt-2">@foreach (ExamAnswer::RESULTS as $key => $label) {{ $label }}: {{ $stats[$q->id][$key] }}@if (! $loop->last) &middot; @endif @endforeach</p>
                        <ul class="mt-2 space-y-1 text-sm">
                            @foreach ($q->options as $o)
                                <li class="flex justify-between gap-4 {{ $o->is_correct ? 'text-green-800 font-medium' : 'text-gray-600' }}"><span>{{ $o->letter() }}. {{ $o->option_text }}{{ $o->is_correct ? ' (correct)' : '' }}</span><span class="tabular-nums whitespace-nowrap">{{ $ticks[$o->id] ?? 0 }} of {{ $stats[$q->id]['given'] }} ticked</span></li>
                            @endforeach
                            @if ($q->none_correct) <li class="flex justify-between gap-4 text-green-800 font-medium"><span>None of these is correct (correct)</span><span class="tabular-nums whitespace-nowrap">{{ $ticks['none-'.$q->id] ?? 0 }} of {{ $stats[$q->id]['given'] }} ticked</span></li> @endif
                        </ul>
                    </div>
                @endforeach
            </div>
        @endif
    </div>
</div>
