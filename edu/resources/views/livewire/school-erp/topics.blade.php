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

    public function undo(int $id, ClassTopicService $topics): void
    {
        $done = ClassTopic::where('school_class_id', $this->chosen()?->school_class_id)->findOrFail($id);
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
            'known' => $t === null ? collect() : ExamTopic::where('standard', ExamAccessService::standardFrom($t->schoolClass->name) ?? 0)->orderBy('subject')->distinct()->pluck('subject'),
            'chosen' => $t,
            'mine' => $t !== null && app(SchoolErpAccess::class)->teachesSubject(Auth::user(), $t->schoolClass, $t->school_subject_id),
            'students' => $t?->schoolClass->enrolments()->whereNull('ended_on')->count() ?? 0,
            'rows' => $t === null ? collect() : $topics->syllabus($t->schoolClass, $t->subject)->map(function ($topic) use ($done, $attempts): array {
                $d = $done->get($topic->id);
                $sat = $attempts->get($d?->setting?->competitive_exam_id, collect());

                return ['topic' => $topic, 'done' => $d, 'sat' => $sat->count(), 'average' => ExamAnalysisService::average($sat)];
            }),
        ];
    }
}; ?>

<div>
    <x-slot name="title">Topics completed</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">Topics completed</h2></x-slot>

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
                <p class="text-sm text-gray-600 mt-4">{{ $rows->whereNotNull('done')->count() }} of {{ $rows->count() }} topics completed.@if ($mine && $rows->isNotEmpty()) Mark a topic when you have finished teaching it: the class gets a short paper on it the same day.@endif</p>
                <p class="text-sm mt-2"><a href="{{ route('school-erp.class-progress', ['class' => $chosen->school_class_id, 'teaching' => $chosen->id]) }}" wire:navigate class="text-indigo-600 hover:underline">Class report by subject and student</a></p>
            </div>

            <div class="bg-white rounded-lg shadow p-6">
                @forelse ($rows as $r)
                    @php $d = $r['done']; $set = $d?->setting; @endphp
                    <div wire:key="topic-{{ $r['topic']->id }}" class="flex flex-wrap items-center justify-between gap-3 py-4 border-b last:border-0 text-sm">
                        <div>
                            <h3 class="font-medium text-gray-900">{{ $r['topic']->name }}</h3>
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
                            @if ($set) <a href="{{ route('competitive-exams.class', [$set->competitive_exam_id, $set->school_class_id]) }}" wire:navigate aria-label="Report on {{ $r['topic']->name }}" class="text-indigo-600 hover:underline">Report</a> @endif
                            @if ($mine && ! $d) <x-erp-button type="button" wire:click="complete({{ $r['topic']->id }})" wire:loading.attr="disabled" aria-label="Mark {{ $r['topic']->name }} completed">Mark completed</x-erp-button>
                            @elseif ($mine && $r['sat'] === 0 && ! $set?->isClosed()) <button type="button" wire:click="undo({{ $d->id }})" wire:confirm="Open {{ $r['topic']->name }} again and take the paper away?" aria-label="Undo {{ $r['topic']->name }}" class="text-red-600 hover:underline">Undo</button> @endif
                        </span>
                    </div>
                @empty
                    <p class="text-sm text-gray-600">There are no topics for {{ $chosen->subject->name }} in Std {{ $chosen->schoolClass->name }} yet. The paper-setting team keeps the list{{ $known->isEmpty() ? '.' : ' and has topics for '.$known->join(', ', ' and ').'.' }}</p>
                @endforelse
            </div>
        @endif
    </div>
</div>
