<?php

use App\Livewire\Concerns\ClearsOldErrors;
use App\Models\CompetitiveExam;
use App\Models\ExamClassSetting;
use App\Services\ExamAccessService;
use App\Services\ExamClassService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/** School management chooses which classes sit a paper, and when. */
new #[Layout('layouts.app')] class extends Component
{
    use ClearsOldErrors;

    #[Locked]
    public CompetitiveExam $exam;

    public string $setClass = '';

    /** Indian time, as the browser's date and time field gives it. */
    public string $opens = '';

    public string $closes = '';

    public string $flash = '';

    public function mount(CompetitiveExam $exam): void
    {
        $this->exam = $exam;
        $this->schoolIds();
    }

    /** @return list<int> the schools this person runs */
    private function schoolIds(): array
    {
        $ids = app(ExamAccessService::class)->managedSchoolIds(Auth::user());
        abort_unless($ids !== [] && $this->exam->isPublished() && ! $this->exam->isShort()
            && ($this->exam->school_id === null || in_array($this->exam->school_id, $ids, true)), 404);

        return $ids;
    }

    private function settings()
    {
        return $this->exam->classSettings()->whereHas('schoolClass', fn ($q) => $q->whereIn('school_id', $this->schoolIds()));
    }

    public function setForClass(ExamClassService $classes): void
    {
        $this->schoolIds();
        $data = $this->validate([
            'setClass' => ['required', 'integer'],
            'opens' => ['required', 'date_format:Y-m-d\TH:i'],
            'closes' => ['required', 'date_format:Y-m-d\TH:i'],
        ], ['setClass.required' => 'Choose a class.'], ['opens' => 'opening time', 'closes' => 'closing time']);

        $set = $classes->set(Auth::user(), $this->exam, (int) $data['setClass'], $data['opens'], $data['closes']);
        $this->reset(['setClass', 'opens', 'closes']);
        $this->flash = 'Set for class '.$set->schoolClass->label().', '.$set->when().'.';
    }

    public function takeAway(int $id, ExamClassService $classes): void
    {
        $classes->takeAway(Auth::user(), $this->settings()->findOrFail($id));
        $this->flash = 'Taken away from the class.';
    }

    public function with(ExamClassService $classes): array
    {
        return [
            'classes' => $classes->classesFor(Auth::user(), $this->exam),
            'settings' => $this->settings()->with('schoolClass')->get()->sortBy(fn (ExamClassSetting $s): string => $s->schoolClass->label(), SORT_NATURAL),
        ];
    }
}; ?>

<div>
    <x-slot name="title">Classes for {{ $exam->title }}</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">Classes and times: {{ $exam->title }}</h2></x-slot>

    <div class="py-8 max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-6">
        <a href="{{ route('competitive-exams.index') }}" wire:navigate class="text-sm text-indigo-600 hover:underline">All papers</a>
        @if ($flash) <div role="status" aria-live="polite" class="bg-green-50 border border-green-200 text-green-800 rounded-lg p-4 text-sm">{{ $flash }}</div> @endif

        <div class="bg-white rounded-lg shadow p-6 space-y-4">
            <p class="text-sm text-gray-600">Std {{ $exam->standard }}, {{ $exam->duration_minutes }} minutes. A class it is set for can sit it only between these times. Students see the right answers after the last class has closed, and families and teachers get the report automatically then.</p>
            @forelse ($settings as $set)
                <div wire:key="set-{{ $set->id }}" class="flex flex-wrap items-center justify-between gap-3 py-3 border-b text-sm">
                    <span class="text-gray-900"><strong>Class {{ $set->schoolClass->label() }}</strong>, {{ $set->when() }}</span>
                    <span class="flex gap-4">
                        <a href="{{ route('competitive-exams.class', [$exam, $set->school_class_id]) }}" wire:navigate aria-label="Report of class {{ $set->schoolClass->label() }}" class="text-indigo-600 hover:underline">Class report</a>
                        <button type="button" wire:click="takeAway({{ $set->id }})" wire:confirm="Take this paper away from class {{ $set->schoolClass->label() }}?" aria-label="Take away from class {{ $set->schoolClass->label() }}" class="text-red-600 hover:underline">Take away</button>
                    </span>
                </div>
            @empty
                <p class="text-sm text-gray-600">Not set for any class. Until it is, Std {{ $exam->standard }} students can practise with it at any time.</p>
            @endforelse
        </div>

        <form wire:submit="setForClass" class="bg-white rounded-lg shadow p-6 space-y-4">
            <h3 class="font-semibold text-gray-900">Set it for a class</h3>
            @if ($classes->isEmpty())
                <p class="text-sm text-gray-600">Your school has no Std {{ $exam->standard }} class this year.</p>
            @else
                <div class="grid sm:grid-cols-3 gap-4">
                    <x-erp-field label="Class" name="setClass" type="select">
                        <option value="">Choose</option>
                        @foreach ($classes as $c) <option value="{{ $c->id }}">{{ $c->label() }}</option> @endforeach
                    </x-erp-field>
                    <x-erp-field label="Opens (Indian time)" name="opens" type="datetime-local" />
                    <x-erp-field label="Closes (Indian time)" name="closes" type="datetime-local" />
                </div>
                <x-erp-button>Set for this class</x-erp-button>
            @endif
        </form>
    </div>
</div>
