<?php

use App\Livewire\Concerns\ClearsOldErrors;
use App\Models\CompetitiveExam;
use App\Models\ExamTopic;
use App\Services\ExamAccessService;
use App\Services\ExamPaperService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * The paper-setting team's syllabus: the topics of each standard and subject,
 * and the short papers on them. It says how many classes wait for a paper, not
 * which school or teacher they belong to.
 */
new #[Layout('layouts.app')] class extends Component
{
    use ClearsOldErrors;

    #[Url]
    public string $standard = '4';

    #[Url]
    public string $subject = '';

    public string $newSubject = '';

    public string $newTopic = '';

    public string $flash = '';

    public function mount(): void
    {
        $this->authorizeSetter();
        $this->standard = (string) $this->std();
        $this->subject = $this->shown();
    }

    private function subjects()
    {
        return ExamTopic::where('standard', $this->std())->orderBy('subject')->distinct()->pluck('subject');
    }

    private function shown(): string
    {
        return $this->subjects()->contains($this->subject) ? $this->subject : (string) $this->subjects()->first();
    }

    private function authorizeSetter(): void
    {
        abort_unless(app(ExamAccessService::class)->canSet(Auth::user()), 403, 'Only the paper-setting team can write papers.');
    }

    private function std(): int
    {
        return in_array((int) $this->standard, CompetitiveExam::standards(), true) ? (int) $this->standard : CompetitiveExam::FIRST_STANDARD;
    }

    public function updatedStandard(): void
    {
        $this->subject = $this->shown();
    }

    public function add(): void
    {
        $this->authorizeSetter();
        $v = $this->validate(['newSubject' => ['required', 'string', 'max:60'], 'newTopic' => ['required', 'string', 'min:2', 'max:80']], [], ['newSubject' => 'subject', 'newTopic' => 'topic']);
        $topic = ExamTopic::firstOrCreate(['standard' => $this->std(), 'subject' => trim($v['newSubject']), 'name' => trim($v['newTopic'])]);
        $this->flash = $topic->wasRecentlyCreated ? $topic->name.' added.' : $topic->name.' is already on the list.';
        $this->subject = $topic->subject;
        $this->reset('newTopic');
    }

    /** One place up or down in the teaching order. */
    public function move(int $id, int $by): void
    {
        $this->authorizeSetter();
        $topic = ExamTopic::findOrFail($id);
        $list = ExamTopic::where('standard', $topic->standard)->where('subject', $topic->subject)->orderBy('position')->orderBy('id')->get()->values();
        $at = $list->search(fn (ExamTopic $t): bool => $t->id === $topic->id);
        $to = $at + ($by < 0 ? -1 : 1);

        if (! $list->has($to)) {
            return;
        }

        $list->splice($at, 1);
        $list->splice($to, 0, [$topic]);
        $list->values()->each(fn (ExamTopic $t, int $i) => $t->position === $i + 1 || $t->update(['position' => $i + 1]));
    }

    /** From now on teachers follow the order shown. */
    public function confirmOrder(): void
    {
        $this->authorizeSetter();
        ExamTopic::where('standard', $this->std())->where('subject', $this->shown())->update(['in_order' => true]);
        $this->flash = "Std {$this->std()} {$this->shown()}: teachers now follow this order.";
    }

    public function setDays(int $id, string $days): void
    {
        $this->authorizeSetter();
        ExamTopic::findOrFail($id)->update(['days' => max(1, min(60, (int) $days))]);
        $this->flash = 'Saved. Every class’s plan follows the new days.';
    }

    public function remove(int $id): void
    {
        $this->authorizeSetter();
        $topic = ExamTopic::findOrFail($id);

        if ($topic->papers()->exists() || $topic->completions()->exists()) {
            $this->addError('newTopic', "{$topic->name} has papers, or classes have completed it, so it stays on the list.");

            return;
        }

        $topic->delete();
        $this->flash = $topic->name.' removed.';
    }

    public function write(int $id, ExamPaperService $papers): void
    {
        $this->authorizeSetter();
        $this->redirectRoute('competitive-exams.edit', $papers->startShort(ExamTopic::findOrFail($id), Auth::user()), navigate: true);
    }

    public function with(): array
    {
        $this->authorizeSetter();
        $shown = $this->shown();

        return [
            'subjects' => $this->subjects(),
            'shown' => $shown,
            'topics' => ExamTopic::where('standard', $this->std())->where('subject', $shown)->with(['papers' => fn ($q) => $q->withCount('questions')->orderBy('id')])
                ->withCount(['completions as waiting' => fn ($q) => $q->whereNull('exam_class_setting_id')])->orderBy('position')->orderBy('id')->get(),
        ];
    }
}; ?>

<div>
    <x-slot name="title">Syllabus and short papers</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">Syllabus and short papers</h2></x-slot>

    <div class="py-8 max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-6">
        <a href="{{ route('competitive-exams.index') }}" wire:navigate class="text-sm text-indigo-600 hover:underline">All papers</a>
        @if ($flash) <div role="status" aria-live="polite" class="bg-green-50 border border-green-200 text-green-800 rounded-lg p-4 text-sm">{{ $flash }}</div> @endif

        <div class="bg-white rounded-lg shadow p-6">
            <p class="text-sm text-gray-600 mb-4">Put the chapters in teaching order. The days say how long each chapter takes, and give every class its plan. When a teacher marks a chapter completed, the class gets the short paper on it at once.</p>
            <div class="grid sm:grid-cols-2 gap-4 mb-6">
                <div>
                    <label for="standard" class="block text-sm font-medium text-gray-700 mb-1">Standard</label>
                    <select wire:model.live="standard" id="standard" class="w-full rounded border-gray-300 text-sm">@foreach (CompetitiveExam::standards() as $s) <option value="{{ $s }}">Std {{ $s }}</option> @endforeach</select>
                </div>
                <div>
                    <label for="subject" class="block text-sm font-medium text-gray-700 mb-1">Subject</label>
                    <select wire:model.live="subject" id="subject" class="w-full rounded border-gray-300 text-sm">@foreach ($subjects as $s) <option value="{{ $s }}" @selected($s === $shown)>{{ $s }}</option> @endforeach</select>
                </div>
            </div>
            @if ($topics->isNotEmpty())
                @if ($topics->every('in_order'))
                    <p class="text-sm text-gray-700 mb-2">Teachers follow this order. A change here changes it for every class at once.</p>
                @else
                    <div class="flex flex-wrap items-center justify-between gap-3 bg-amber-50 border border-amber-200 rounded-lg p-4 mb-2">
                        <p class="text-sm text-amber-900">This order is not confirmed. Until it is, teachers complete chapters in any order and see no planned dates.</p>
                        <x-erp-button type="button" wire:click="confirmOrder">This is the teaching order</x-erp-button>
                    </div>
                @endif
            @endif
            @forelse ($topics as $t)
                <div wire:key="topic-{{ $t->id }}" class="py-4 border-b last:border-0 text-sm">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h3 class="font-medium text-gray-900">{{ $loop->iteration }}. {{ $t->name }}</h3>
                            @if ($t->waiting > 0) <p class="text-amber-900">{{ $t->waiting }} {{ Str::plural('class', $t->waiting) }} waiting for a paper</p> @endif
                        </div>
                        <span class="flex flex-wrap items-center gap-4">
                            <label class="flex items-center gap-2 text-gray-700">Days <input type="number" min="1" max="60" value="{{ $t->days }}" wire:change="setDays({{ $t->id }}, $event.target.value)" aria-label="Teaching days for {{ $t->name }}" class="w-20 rounded border-gray-300 text-sm"></label>
                            @unless ($loop->first) <button type="button" wire:click="move({{ $t->id }}, -1)" aria-label="Move {{ $t->name }} up" class="text-indigo-600 hover:underline">Up</button> @endunless
                            @unless ($loop->last) <button type="button" wire:click="move({{ $t->id }}, 1)" aria-label="Move {{ $t->name }} down" class="text-indigo-600 hover:underline">Down</button> @endunless
                            <button type="button" wire:click="write({{ $t->id }})" aria-label="Write a short paper on {{ $t->name }}" class="text-indigo-600 hover:underline">Write a short paper</button>
                            <a href="{{ route('competitive-exams.bank', ['standard' => $t->standard, 'subject' => $t->subject, 'chapter' => $t->id]) }}" wire:navigate aria-label="Question bank of {{ $t->name }}" class="text-indigo-600 hover:underline">Question bank</a>
                            @if ($t->papers->isEmpty()) <button type="button" wire:click="remove({{ $t->id }})" wire:confirm="Remove {{ $t->name }} from the list?" aria-label="Remove {{ $t->name }}" class="text-red-600 hover:underline">Remove</button> @endif
                        </span>
                    </div>
                    @foreach ($t->papers as $p)
                        <p class="mt-1"><a href="{{ route('competitive-exams.edit', $p) }}" wire:navigate class="text-indigo-600 hover:underline">{{ $p->title }}</a> <span class="text-gray-600">{{ $p->length() }} questions{{ $p->isFromBank() ? ' from the bank' : '' }}, {{ $p->isPublished() ? 'published' : 'draft' }}</span></p>
                    @endforeach
                </div>
            @empty
                <p class="text-sm text-gray-600">No chapters for Std {{ $standard }} yet. Add the first one below.</p>
            @endforelse
        </div>

        <form wire:submit="add" class="bg-white rounded-lg shadow p-6 space-y-4">
            <h3 class="font-semibold text-gray-900">Add a chapter to Std {{ $standard }}</h3>
            <div class="grid sm:grid-cols-2 gap-4">
                <x-erp-field label="Subject" name="newSubject" list="known-subjects" maxlength="60" />
                <x-erp-field label="Chapter" name="newTopic" maxlength="80" />
            </div>
            <datalist id="known-subjects">@foreach ($subjects as $s) <option value="{{ $s }}"></option> @endforeach</datalist>
            <x-erp-button>Add chapter</x-erp-button>
        </form>
    </div>
</div>
