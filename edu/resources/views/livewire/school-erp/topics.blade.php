<?php

use App\Livewire\Concerns\ClearsOldErrors;
use App\Models\ClassTeaching;
use App\Models\ClassTopic;
use App\Models\ExamAttempt;
use App\Models\ExamClassSetting;
use App\Models\ExamTopic;
use App\Models\School;
use App\Services\ClassTopicService;
use App\Services\ExamAccessService;
use App\Services\ExamAnalysisService;
use App\Services\SchoolErpAccess;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * The topics of a class's subject. Its teacher marks one completed, the class
 * gets a short paper on it at once, and how they did shows beside it. School
 * management sees the same page and marks nothing.
 */
new #[Layout('layouts.app')] class extends Component
{
    use ClearsOldErrors;

    #[Locked]
    public School $school;

    #[Url]
    public string $class = '';

    /** A row of class_teachings: one subject in one class. */
    #[Url]
    public string $teaching = '';

    public string $againNote = '';

    public string $flash = '';

    public function mount(School $school): void
    {
        $this->school = $school;
        $access = app(SchoolErpAccess::class);
        abort_unless($access->manages(Auth::user(), $school->id) || $access->isTeacherAt(Auth::user(), $school->id), 403, 'This page is for the school’s teachers and management.');
        // So the box on the page names what the page shows.
        $this->teaching = (string) ($this->chosen()?->id ?? '');
    }

    /** Subjects in classes this person may see: all of them for management, their own classes for a teacher. */
    private function teachings()
    {
        return ClassTeaching::whereIn('school_class_id', app(SchoolErpAccess::class)->classesFor(Auth::user(), $this->school->id)->select('id'))
            ->with(['subject', 'schoolClass', 'teacher:id,name'])->get()
            // Your own subjects first.
            ->sortBy([fn ($a, $b): int => ($b->teacher_user_id === Auth::id()) <=> ($a->teacher_user_id === Auth::id()),
                fn ($a, $b): int => strnatcasecmp($a->schoolClass->label().$a->subject->name, $b->schoolClass->label().$b->subject->name)])->values();
    }

    private function chosen(): ?ClassTeaching
    {
        $all = $this->teachings();

        if ($asked = $all->firstWhere('id', (int) $this->teaching)) {
            return $asked;
        }

        $from = $all->where('school_class_id', (int) $this->class)->whenEmpty(fn () => $all);
        $topics = app(ClassTopicService::class);

        // Open on a subject that has topics, if there is one.
        return $from->first(fn (ClassTeaching $t): bool => $topics->syllabus($t->schoolClass, $t->subject)->isNotEmpty()) ?? $from->first();
    }

    public function complete(int $topicId, ClassTopicService $topics): void
    {
        $t = $this->chosen();
        abort_if($t === null, 404);
        $done = $topics->complete(Auth::user(), $t->schoolClass, $t->subject, $topicId);
        $this->flash = $done->setting
            ? "{$done->topic->name} is completed. Class {$t->schoolClass->label()} has a short paper on it, open until ".ExamClassSetting::at($done->setting->closes_at).'. You get the report when it closes.'
            : "{$done->topic->name} is completed. There is no paper on it yet; the paper-setting team can see that a class is waiting.";
    }

    private function doneTopic(int $id): ClassTopic
    {
        return ClassTopic::where('school_class_id', $this->chosen()?->school_class_id)->findOrFail($id);
    }

    public function planAgain(int $id, bool $again, ClassTopicService $topics): void
    {
        $this->validate(['againNote' => ['nullable', 'string', 'max:300']]);
        $done = $this->doneTopic($id);
        $topics->planAgain(Auth::user(), $done, $again, $this->againNote);
        $this->reset('againNote');
        $this->flash = $again ? "{$done->topic->name} is on your list to teach again." : "{$done->topic->name} is off your list.";
    }

    public function taughtAgain(int $id, ClassTopicService $topics): void
    {
        $done = $this->doneTopic($id);
        $this->flash = $topics->taughtAgain(Auth::user(), $done)
            ? "{$done->topic->name} is taught again, and the class has a new paper on it."
            : "{$done->topic->name} is taught again. There is no other paper on it yet.";
    }

    public function undo(int $id, ClassTopicService $topics): void
    {
        $done = $this->doneTopic($id);
        $topics->undo(Auth::user(), $done);
        $this->flash = $done->topic->name.' is open again.';
    }

    public function with(ClassTopicService $topics): array
    {
        $all = $this->teachings();
        $t = $this->chosen();
        $done = $t === null ? collect() : ClassTopic::where('school_class_id', $t->school_class_id)->with('setting')->get()->keyBy('exam_topic_id');
        $attempts = $t === null ? collect() : ExamAttempt::where('school_class_id', $t->school_class_id)->whereNotNull('submitted_at')
            ->whereIn('competitive_exam_id', $done->pluck('setting.competitive_exam_id')->filter()->all())->get()->groupBy('competitive_exam_id');

        return [
            'teachings' => $all,
            'plan' => $t === null ? [] : $topics->plan($t),
            'progress' => $t === null ? null : $topics->progress($t),
            'next' => $t === null ? null : $topics->next($t->schoolClass, $t->subject),
            'inOrder' => $t !== null && $topics->inOrder($topics->syllabus($t->schoolClass, $t->subject)),
            'today' => SchoolErpAccess::today(),
            'known' => $t === null ? collect() : ExamTopic::where('standard', ExamAccessService::standardFrom($t->schoolClass->name) ?? 0)->orderBy('subject')->distinct()->pluck('subject'),
            'chosen' => $t,
            'mine' => $t !== null && app(SchoolErpAccess::class)->teachesSubject(Auth::user(), $t->schoolClass, $t->school_subject_id),
            'students' => $t?->schoolClass->enrolments()->whereNull('ended_on')->count() ?? 0,
            'rows' => $t === null ? collect() : $topics->syllabus($t->schoolClass, $t->subject)->map(function ($topic) use ($done, $attempts, $topics): array {
                $d = $done->get($topic->id);
                $sat = $attempts->get($d?->setting?->competitive_exam_id, collect());

                return ['topic' => $topic, 'done' => $d, 'answered' => $d !== null && $topics->answered($d), 'sat' => $sat->count(), 'average' => ExamAnalysisService::average($sat)];
            }),
        ];
    }
}; ?>

<div>
    <x-slot name="title">Syllabus</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">Syllabus</h2></x-slot>

    <div class="py-8 max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-6">
        @if ($flash) <div role="status" aria-live="polite" class="bg-green-50 border border-green-200 text-green-800 rounded-lg p-4 text-sm">{{ $flash }}</div> @endif
        <x-input-error :messages="$errors->get('topic')" />

        @if ($chosen === null)
            <p class="bg-white rounded-lg shadow p-6 text-sm text-gray-600">No subject teacher is chosen for a class yet. The school office sets this on the class page.</p>
        @else
            <div class="bg-white rounded-lg shadow p-6">
                <label for="teaching" class="block text-sm font-medium text-gray-700 mb-1">Class and subject</label>
                <select wire:model.live="teaching" id="teaching" class="w-full rounded border-gray-300 text-sm">
                    @foreach ($teachings as $t) <option value="{{ $t->id }}" @selected($t->id === $chosen->id)>{{ $t->schoolClass->label() }}, {{ $t->subject->name }}{{ $t->teacher_user_id === auth()->id() ? '' : ' ('.$t->teacher->name.')' }}</option> @endforeach
                </select>
                @if ($rows->isNotEmpty())
                    <p class="text-sm text-gray-700 mt-4">{{ $progress['done'] }} of {{ $progress['total'] }} chapters completed{{ $plan ? ', '.$progress['expected'].' planned before today' : '' }}.@if ($progress['expected'] > $progress['done']) <strong class="text-amber-900">{{ $progress['expected'] - $progress['done'] }} behind the plan.</strong>@elseif ($plan && $progress['done'] > $progress['expected']) Ahead of the plan.@endif</p>
                    @if ($mine && ! $inOrder) <p class="text-sm text-gray-600 mt-2">The paper-setting team has not confirmed the teaching order yet, so you can complete any chapter. The class gets a paper on it at once, and you get the report.</p> @endif
                    <p class="text-sm mt-2"><a href="{{ route('school-erp.class-progress', ['class' => $chosen->school_class_id, 'teaching' => $chosen->id]) }}" wire:navigate class="text-indigo-600 hover:underline">Report of every student in this subject</a></p>
                @endif
            </div>

            @if ($next)
                <section class="bg-white rounded-lg shadow p-6" aria-labelledby="today-title">
                    <h3 id="today-title" class="text-sm text-gray-600">{{ $mine ? 'Teach now' : 'Being taught now' }}</h3>
                    <p class="text-2xl font-semibold text-gray-900">{{ $next->name }}</p>
                    @isset ($plan[$next->id]) <p class="text-sm text-gray-600">Planned for {{ \Illuminate\Support\Carbon::parse($plan[$next->id]['from'])->format('j M') }}{{ $plan[$next->id]['to'] !== $plan[$next->id]['from'] ? ' to '.\Illuminate\Support\Carbon::parse($plan[$next->id]['to'])->format('j M') : '' }}.</p> @endisset
                    @if ($mine)
                        <p class="text-sm text-gray-600 mt-3 mb-3">When you have finished teaching it, mark it. Every student in the class gets a paper on it at once, and you get the report.</p>
                        <x-erp-button type="button" wire:click="complete({{ $next->id }})" wire:loading.attr="disabled" aria-label="Mark {{ $next->name }} completed">This chapter is completed</x-erp-button>
                    @endif
                </section>
            @endif

            @php $again = $rows->filter(fn ($r) => $r['done']?->revisit); @endphp
            @if ($again->isNotEmpty())
                <section class="bg-white rounded-lg shadow p-6" aria-labelledby="again-title">
                    <h3 id="again-title" class="font-semibold text-gray-900 mb-2">To teach again</h3>
                    @foreach ($again as $r)
                        <div wire:key="again-{{ $r['done']->id }}" class="flex flex-wrap items-center justify-between gap-3 py-3 border-b last:border-0 text-sm">
                            <span class="text-gray-900"><strong>{{ $r['topic']->name }}</strong>@if ($r['done']->revisit_note)<br><span class="text-gray-600">{{ $r['done']->revisit_note }}</span>@endif</span>
                            @if ($mine)
                                <span class="flex items-center gap-4">
                                    <x-erp-button type="button" quiet wire:click="taughtAgain({{ $r['done']->id }})" aria-label="{{ $r['topic']->name }} is taught again">Taught again</x-erp-button>
                                    <button type="button" wire:click="planAgain({{ $r['done']->id }}, false)" aria-label="Take {{ $r['topic']->name }} off the list" class="text-red-600 hover:underline">Take off</button>
                                </span>
                            @endif
                        </div>
                    @endforeach
                </section>
            @endif

            <div class="bg-white rounded-lg shadow p-6">
                @forelse ($rows as $r)
                    @php $d = $r['done']; $set = $d?->setting; @endphp
                    <div wire:key="topic-{{ $r['topic']->id }}" class="flex flex-wrap items-center justify-between gap-3 py-4 border-b last:border-0 text-sm">
                        <div>
                            <h3 class="font-medium text-gray-900">{{ $loop->iteration }}. {{ $r['topic']->name }}</h3>
                            @if (! $d && isset($plan[$r['topic']->id])) <p class="text-gray-600">Planned {{ \Illuminate\Support\Carbon::parse($plan[$r['topic']->id]['to'])->format('j M') }}@if ($plan[$r['topic']->id]['to'] < $today), <strong class="text-amber-900">late</strong>@endif</p> @endif
                            @if ($d)
                                <p class="text-gray-600">Completed {{ $d->completed_on->format('j M') }}.
                                    @if (! $set) Waiting for a paper on it.
                                    @elseif (! $set->isClosed()) Paper open until {{ ExamClassSetting::at($set->closes_at) }}: {{ $r['sat'] }} of {{ $students }} answered.
                                    @elseif ($r['sat']) {{ $r['sat'] }} of {{ $students }} answered, class average {{ $r['average'] }}%.
                                    @else Nobody answered the paper. @endif
                                </p>
                            @endif
                        </div>
                        <span class="flex items-center gap-4">
                            @if ($mine && ! $inOrder && ! $d) <x-erp-button type="button" quiet wire:click="complete({{ $r['topic']->id }})" wire:loading.attr="disabled" aria-label="Mark {{ $r['topic']->name }} completed">Completed</x-erp-button> @endif
                            @if ($set) <a href="{{ route('competitive-exams.class', [$set->competitive_exam_id, $set->school_class_id]) }}" wire:navigate aria-label="Report on {{ $r['topic']->name }}" class="text-indigo-600 hover:underline">Report</a> @endif
                            @if ($mine && $d && ! $d->revisit && $r['answered']) <button type="button" wire:click="planAgain({{ $d->id }}, true)" aria-label="Teach {{ $r['topic']->name }} again" class="text-indigo-600 hover:underline">Teach again</button> @endif
                            @if ($mine && ! $r['answered'] && $d && ! $set?->isClosed()) <button type="button" wire:click="undo({{ $d->id }})" wire:confirm="Open {{ $r['topic']->name }} again and take the paper away?" aria-label="Undo {{ $r['topic']->name }}" class="text-red-600 hover:underline">Undo</button> @endif
                        </span>
                    </div>
                @empty
                    <p class="text-sm text-gray-600">There are no chapters for {{ $chosen->subject->name }} in Std {{ $chosen->schoolClass->name }} yet. The paper-setting team keeps the list{{ $known->isEmpty() ? '.' : ' and has chapters for '.$known->join(', ', ' and ').'.' }}</p>
                @endforelse
            </div>
        @endif
    </div>
</div>
