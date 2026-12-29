<?php

use App\Livewire\Concerns\ClearsOldErrors;
use App\Models\School;
use App\Models\SchoolExam;
use App\Models\SchoolMarkCorrection;
use App\Services\SchoolErpAccess;
use App\Services\SchoolExamService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/** A school's own exams, this year's or an earlier one's, and corrections waiting for the management. */
new #[Layout('layouts.app')] class extends Component
{
    use ClearsOldErrors;

    #[Locked]
    public School $school;

    /** '' is this year; else a row of school_years. */
    #[Url]
    public string $year = '';

    public string $examClass = '';

    public string $examName = '';

    public string $flash = '';

    public function mount(School $school): void
    {
        $this->school = $school;
        $access = app(SchoolErpAccess::class);
        abort_unless($access->manages(Auth::user(), $school->id) || $access->isTeacherAt(Auth::user(), $school->id), 403, 'School exams are for this school’s staff.');
    }

    public function add(SchoolExamService $exams): void
    {
        $v = $this->validate(['examClass' => ['required', 'integer'], 'examName' => ['required', 'string', 'min:2', 'max:80']], ['examClass.required' => 'Choose a class.'], ['examName' => 'name']);
        $class = app(SchoolErpAccess::class)->classesFor(Auth::user(), $this->school->id)->findOrFail((int) $v['examClass']);
        $exam = $exams->add(Auth::user(), $class, trim($v['examName']));
        $this->redirect(route('school-erp.exam', $exam), navigate: true);
    }

    public function decide(int $id, bool $approve, SchoolExamService $exams): void
    {
        $exams->decideCorrection(Auth::user(), $this->corrections()->findOrFail($id), $approve);
        $this->flash = $approve ? 'Corrected. The family sees the new report card.' : 'Correction refused.';
    }

    private function corrections()
    {
        return SchoolMarkCorrection::where('status', 'waiting')->whereHas('paper.exam.schoolClass', fn ($q) => $q->where('school_id', $this->school->id));
    }

    public function with(SchoolErpAccess $access): array
    {
        $years = $access->yearsFor(Auth::user(), $this->school->id);
        $year = $years->firstWhere('id', (int) $this->year) ?? $years->first();
        $classes = $access->classesFor(Auth::user(), $this->school->id, $year?->id)->get()->sort(fn ($a, $b): int => strnatcasecmp($a->label(), $b->label()))->values();
        $manages = $access->manages(Auth::user(), $this->school->id);

        return [
            'manages' => $manages,
            'years' => $years,
            'shownYear' => $year,
            'classes' => $classes,
            'exams' => SchoolExam::whereIn('school_class_id', $classes->modelKeys())->with('schoolClass')
                ->withCount(['papers', 'papers as sent_count' => fn ($q) => $q->where('status', 'sent')])->orderBy('status')->orderByDesc('id')->get(),
            'corrections' => $manages ? $this->corrections()->with(['student:id,name', 'askedBy:id,name', 'paper.subject:id,name', 'paper.exam:id,name'])->oldest()->get() : collect(),
        ];
    }
}; ?>

<div>
    <x-slot name="title">School exams</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">School exams — {{ $school->name }}</h2></x-slot>

    <div class="py-8 max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-6">
        @if ($flash)
            <div role="status" aria-live="polite" class="bg-green-50 border border-green-200 text-green-800 rounded-lg p-4 text-sm">{{ $flash }}</div>
        @endif
        <p class="text-sm text-gray-600">Exams held in school, with marks entered by teachers. Papers students sit online are under
            <a href="{{ route('competitive-exams.index') }}" wire:navigate class="text-indigo-600 hover:underline">competitive exams</a>.</p>

        @if ($corrections->isNotEmpty())
            <div class="bg-white rounded-lg shadow p-6 space-y-4">
                <h3 class="font-semibold text-gray-900">Corrections asked for ({{ $corrections->count() }})</h3>
                <x-input-error :messages="$errors->get('correction')" />
                @foreach ($corrections as $c)
                    <div wire:key="correction-{{ $c->id }}" class="py-2 border-b last:border-0 text-sm space-y-2">
                        <p class="font-medium text-gray-900">{{ $c->student->name }}, {{ $c->paper->subject->name }}, {{ $c->paper->exam->name }}</p>
                        <p class="text-gray-700">{{ $c->askedBy?->name }}: {{ $c->reason }}</p>
                        <p class="text-gray-700">New marks: {{ collect($c->paper->rule['parts'])->map(fn ($p) => $p['label'].' '.$c->scores[$p['key']])->join(', ') }}</p>
                        @if ($c->asked_by_user_id === Auth::id())
                            <p class="text-xs text-gray-600">You asked for this, so another person must decide it.</p>
                        @else
                            <button type="button" wire:click="decide({{ $c->id }}, true)" aria-label="Approve the correction for {{ $c->student->name }}" class="px-4 py-2 text-sm rounded bg-indigo-600 text-white hover:bg-indigo-700">Approve and publish again</button>
                            <button type="button" wire:click="decide({{ $c->id }}, false)" aria-label="Refuse the correction for {{ $c->student->name }}" class="px-4 py-2 text-sm rounded border border-gray-300 text-gray-700">Refuse</button>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif

        <div class="bg-white rounded-lg shadow p-6 overflow-x-auto">
            <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
                <h3 class="font-semibold text-gray-900">{{ $shownYear ? 'Exams in '.$shownYear->name : 'Exams' }}</h3>
                @if ($years->count() > 1)
                    <div class="flex items-center gap-2">
                        <label for="year" class="text-sm font-medium text-gray-700">School year</label>
                        <select wire:model.live="year" id="year" class="rounded border-gray-300 text-sm">
                            @foreach ($years as $y) <option value="{{ $y->is_current ? '' : $y->id }}">{{ $y->name }}</option> @endforeach
                        </select>
                    </div>
                @endif
            </div>
            @if ($exams->isEmpty())
                <p class="text-sm text-gray-600">{{ $shownYear?->is_current === false ? 'No school exams in this year.' : 'No school exams yet.' }}</p>
            @else
                <table class="w-full text-sm text-left">
                    <thead class="text-gray-600 border-b"><tr>@foreach (['Exam', 'Class', 'Subjects sent', 'Status'] as $h) <th scope="col" class="py-2 pr-4">{{ $h }}</th> @endforeach</tr></thead>
                    <tbody>
                        @foreach ($exams as $e)
                            <tr wire:key="exam-{{ $e->id }}" class="border-b last:border-0">
                                <th scope="row" class="py-2 pr-4 font-normal"><a href="{{ route('school-erp.exam', $e) }}" wire:navigate class="text-indigo-600 hover:underline">{{ $e->name }}</a></th>
                                <td class="py-2 pr-4">{{ $e->schoolClass->label() }}</td>
                                <td class="py-2 pr-4">{{ $e->sent_count }} of {{ $e->papers_count }}</td>
                                <td class="py-2 pr-4">{{ $e->isPublished() ? 'Published' : 'Marks being entered' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>

        @if ($manages && $shownYear?->is_current !== false)
            <form wire:submit="add" class="bg-white rounded-lg shadow p-6 space-y-4">
                <h3 class="font-semibold text-gray-900">Add an exam</h3>
                <div class="grid sm:grid-cols-2 gap-4">
                    <x-erp-field label="Class" name="examClass" type="select">
                        <option value="">Choose</option>
                        @foreach ($classes as $c) <option value="{{ $c->id }}">{{ $c->label() }}</option> @endforeach
                    </x-erp-field>
                    <x-erp-field label="Name" name="examName" placeholder="e.g. Term 1" maxlength="80" />
                </div>
                <button type="submit" class="px-4 py-2 text-sm rounded bg-indigo-600 text-white hover:bg-indigo-700">Add exam</button>
            </form>
        @endif
    </div>
</div>
