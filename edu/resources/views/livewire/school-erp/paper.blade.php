<?php

use App\Livewire\Concerns\ClearsOldErrors;
use App\Models\SchoolExamPaper;
use App\Services\SchoolExamService;
use App\Support\MarksRules;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/** A teacher entering one subject's marks, or asking for a correction after publishing. */
new #[Layout('layouts.app')] class extends Component
{
    use ClearsOldErrors;

    #[Locked]
    public SchoolExamPaper $paper;

    /** @var array<int|string, array<string, string>> student id => part => mark */
    public array $scores = [];

    public string $fixStudent = '';

    /** @var array<string, string> */
    public array $fix = [];

    public string $reason = '';

    public string $flash = '';

    public function mount(SchoolExamPaper $paper): void
    {
        $this->paper = $paper;
        $this->authorizeTeacher();
        $saved = $paper->marks()->get()->keyBy('student_user_id');

        foreach (app(SchoolExamService::class)->students($paper->exam->schoolClass) as $e) {
            foreach ($paper->rule['parts'] as $part) {
                $this->scores[$e->student_user_id][$part['key']] = $saved->get($e->student_user_id)->scores[$part['key']] ?? '';
            }
        }
    }

    private function authorizeTeacher(): void
    {
        abort_unless(app(SchoolExamService::class)->canEnter(Auth::user(), $this->paper), 403, 'Only the teacher of this subject can enter these marks.');
    }

    public function save(SchoolExamService $exams): void
    {
        $exams->saveMarks(Auth::user(), $this->paper, $this->scores);
        $this->flash = 'Saved as a draft.';
    }

    public function send(SchoolExamService $exams): void
    {
        $exams->saveMarks(Auth::user(), $this->paper, $this->scores);
        $exams->send(Auth::user(), $this->paper);
        $this->paper->refresh();
        $this->flash = 'Sent to the school’s management.';
    }

    public function takeBack(SchoolExamService $exams): void
    {
        $exams->returnToTeacher(Auth::user(), $this->paper);
        $this->paper->refresh();
        $this->flash = 'You can change the marks again.';
    }

    public function updatedFixStudent(): void
    {
        $this->fix = $this->paper->marks()->where('student_user_id', (int) $this->fixStudent)->first()->scores ?? [];
    }

    public function askCorrection(SchoolExamService $exams): void
    {
        $v = $this->validate(['fixStudent' => ['required', 'integer'], 'reason' => ['required', 'string', 'min:3', 'max:300']], ['fixStudent.required' => 'Choose a student.']);
        $exams->askCorrection(Auth::user(), $this->paper, (int) $v['fixStudent'], $this->fix, trim($v['reason']));
        $this->reset(['fixStudent', 'fix', 'reason']);
        $this->flash = 'Correction sent to the school’s management.';
    }

    public function with(SchoolExamService $exams): array
    {
        $this->authorizeTeacher();

        return [
            'exam' => $this->paper->exam,
            'parts' => $this->paper->rule['parts'],
            'students' => $exams->students($this->paper->exam->schoolClass),
            // Kept from the marks, so a correction can still be asked for after the class has moved on.
            'marked' => $this->paper->marks()->with('student:id,name')->get()->sortBy('student.name'),
            'open' => $this->paper->status === 'draft' && ! $this->paper->exam->isPublished(),
        ];
    }
}; ?>

<div>
    <x-slot name="title">{{ $paper->subject->name }} marks</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ $paper->subject->name }}, {{ $exam->name }}, class {{ $exam->schoolClass->label() }}</h2></x-slot>

    <div class="py-8 max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
        <a href="{{ route('school-erp.exam', $exam) }}" wire:navigate class="text-sm text-indigo-600 hover:underline">Back to the exam</a>
        @if ($flash)
            <div role="status" aria-live="polite" class="bg-green-50 border border-green-200 text-green-800 rounded-lg p-4 text-sm">{{ $flash }}</div>
        @endif

        <form wire:submit="save" class="bg-white rounded-lg shadow p-6 space-y-4">
            <p class="text-sm text-gray-600">{{ $paper->rule['title'] }}. Write a number, or AB for absent.@unless ($open) {{ $exam->isPublished() ? 'These results are published.' : 'These marks are sent.' }}@endunless</p>
            <x-input-error :messages="$errors->get('marks')" />
            <div class="overflow-x-auto">
                <table class="w-full text-sm text-left">
                    <thead class="text-gray-600 border-b"><tr><th scope="col" class="py-2 pr-4">Student</th>@foreach ($parts as $p) <th scope="col" class="py-2 pr-4">{{ $p['label'] }} ({{ $p['max'] }})</th> @endforeach</tr></thead>
                    <tbody>
                        @foreach ($students as $e)
                            <tr wire:key="row-{{ $e->id }}" class="border-b last:border-0">
                                <th scope="row" class="py-2 pr-4 font-normal">{{ $e->roll_no }}. {{ $e->student->name }}</th>
                                @foreach ($parts as $p)
                                    <td class="py-2 pr-4">@if ($open)<input type="text" wire:model="scores.{{ $e->student_user_id }}.{{ $p['key'] }}" maxlength="6" autocomplete="off" aria-label="{{ $e->student->name }}, {{ $p['label'] }}" class="rounded border-gray-300 text-sm w-20">@else{{ $scores[$e->student_user_id][$p['key']] ?? '' }}@endif</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($open)
                <button type="submit" class="px-4 py-2 text-sm rounded border border-gray-300 text-gray-700">Save draft</button>
                <button type="button" wire:click="send" class="px-4 py-2 text-sm rounded bg-indigo-600 text-white hover:bg-indigo-700">Save and send</button>
            @elseif (! $exam->isPublished())
                <button type="button" wire:click="takeBack" class="px-4 py-2 text-sm rounded border border-gray-300 text-gray-700">Take back to change</button>
            @endif
        </form>

        @if ($exam->isPublished())
            <form wire:submit="askCorrection" class="bg-white rounded-lg shadow p-6 space-y-4">
                <h3 class="font-semibold text-gray-900">Ask for a correction</h3>
                <p class="text-sm text-gray-600">Someone else decides. The family then gets a new report card, and the old one stays on record.</p>
                <x-input-error :messages="[...$errors->get('correction'), ...$errors->get('fixStudent')]" />
                <div class="grid sm:grid-cols-3 gap-4">
                    <div>
                        <label for="fixStudent" class="block text-sm font-medium text-gray-700 mb-1">Student</label>
                        <select wire:model.live="fixStudent" id="fixStudent" class="w-full rounded border-gray-300 text-sm"><option value="">Choose</option>@foreach ($marked as $m) <option value="{{ $m->student_user_id }}">{{ $m->student->name }}</option> @endforeach</select>
                    </div>
                    @if ($fixStudent !== '') @foreach ($parts as $p) <x-erp-field wire:key="fix-{{ $p['key'] }}" :label="$p['label'].' ('.$p['max'].')'" :name="'fix.'.$p['key']" maxlength="6" /> @endforeach @endif
                </div>
                <x-erp-field label="Reason" name="reason" maxlength="300" />
                <button type="submit" class="px-4 py-2 text-sm rounded bg-indigo-600 text-white hover:bg-indigo-700">Ask for the correction</button>
            </form>
        @endif
    </div>
</div>
