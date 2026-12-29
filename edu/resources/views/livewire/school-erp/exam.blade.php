<?php

use App\Livewire\Concerns\ClearsOldErrors;
use App\Models\SchoolExam;
use App\Services\SchoolErpAccess;
use App\Services\SchoolExamService;
use App\Services\SchoolReportCardEmailService;
use App\Support\MarksRules;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/** One exam of one class: its subjects, totals, remarks and publishing. */
new #[Layout('layouts.app')] class extends Component
{
    use ClearsOldErrors;

    #[Locked]
    public SchoolExam $exam;

    public string $subject = '';

    public string $rule = '';

    public string $day = '';

    /** @var array<int|string, string> */
    public array $remarks = [];

    public string $flash = '';

    public function mount(SchoolExam $exam): void
    {
        $this->exam = $exam;
        $this->authorizeStaff();
        // Public properties reach the browser, so only the class teacher's page holds the remarks.
        if (app(SchoolErpAccess::class)->leads(Auth::user(), $exam->schoolClass)) {
            $this->remarks = $exam->remarks()->pluck('remark', 'student_user_id')->all();
        }
    }

    private function authorizeStaff(): void
    {
        $access = app(SchoolErpAccess::class);
        $class = $this->exam->schoolClass;
        abort_unless($access->manages(Auth::user(), $class->school_id) || $access->teaches(Auth::user(), $class), 404);
    }

    public function addPaper(SchoolExamService $exams): void
    {
        $v = $this->validate(['subject' => ['required', 'integer'], 'rule' => ['required', 'string'], 'day' => ['nullable', 'date_format:Y-m-d']],
            ['subject.required' => 'Choose a subject.', 'rule.required' => 'Choose a marks rule.']);
        $exams->addPaper(Auth::user(), $this->exam, (int) $v['subject'], $v['rule'], $v['day']);
        $this->reset(['subject', 'day']);
        $this->flash = 'Subject added.';
    }

    public function removePaper(int $id, SchoolExamService $exams): void
    {
        $exams->removePaper(Auth::user(), $this->exam->papers()->findOrFail($id));
        $this->flash = 'Subject removed.';
    }

    public function returnPaper(int $id, SchoolExamService $exams): void
    {
        $exams->returnToTeacher(Auth::user(), $this->exam->papers()->findOrFail($id));
        $this->flash = 'Returned to the teacher.';
    }

    public function saveRemarks(SchoolExamService $exams): void
    {
        $exams->saveRemarks(Auth::user(), $this->exam, $this->remarks);
        $this->flash = 'Remarks saved.';
    }

    public function check(SchoolExamService $exams): void
    {
        $exams->check(Auth::user(), $this->exam);
        $this->flash = 'Checked. The school’s management can publish now.';
    }

    public function publish(SchoolExamService $exams): void
    {
        $exams->publish(Auth::user(), $this->exam);
        $this->flash = 'Published. Families can see the report cards now.';
    }

    public function with(SchoolErpAccess $access, SchoolExamService $exams): array
    {
        $this->authorizeStaff();
        $class = $this->exam->schoolClass;
        $papers = $this->exam->papers()->with(['subject:id,name', 'marks'])->get()->sortBy('subject.name')->values();
        $students = $exams->roster($this->exam);
        $open = $access->studentsOpenTo(Auth::user(), $class);

        return [
            'schoolClass' => $class,
            'manages' => $access->manages(Auth::user(), $class->school_id),
            'leads' => $access->leads(Auth::user(), $class),
            'papers' => $papers,
            'missing' => $papers->mapWithKeys(fn ($p): array => [$p->id => $exams->missing($p)]),
            'mine' => $papers->filter(fn ($p): bool => $exams->canEnter(Auth::user(), $p))->modelKeys(),
            'students' => $students,
            'reach' => app(SchoolReportCardEmailService::class)->reach($this->exam, $students->pluck('student_user_id')->all()),
            'totals' => $students->mapWithKeys(fn ($e): array => [$e->student_user_id => $papers->mapWithKeys(fn ($p): array => [
                $p->id => MarksRules::calculate($p->rule, $p->marks->firstWhere('student_user_id', $e->student_user_id)->scores ?? []),
            ])]),
            'cards' => $this->exam->reportCards()->whereIn('student_user_id', $open)->orderBy('version')->get()->keyBy('student_user_id'),
            'subjects' => $class->school->subjects()->whereNotIn('id', $papers->pluck('school_subject_id'))->orderBy('name')->get(['id', 'name']),
            'rules' => MarksRules::all(),
        ];
    }
}; ?>

<div>
    <x-slot name="title">{{ $exam->name }}</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ $exam->name }}, class {{ $schoolClass->label() }}, {{ $schoolClass->year->name }}</h2></x-slot>

    <div class="py-8 max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
        <a href="{{ route('school-erp.exams', $schoolClass->year->is_current ? $schoolClass->school_id : ['school' => $schoolClass->school_id, 'year' => $schoolClass->school_year_id]) }}" wire:navigate class="text-sm text-indigo-600 hover:underline">All school exams</a>
        @if ($flash)
            <div role="status" aria-live="polite" class="bg-green-50 border border-green-200 text-green-800 rounded-lg p-4 text-sm">{{ $flash }}</div>
        @endif
        <x-input-error :messages="[...$errors->get('publish'), ...$errors->get('marks'), ...$errors->get('paper')]" />

        <div class="bg-white rounded-lg shadow p-6 overflow-x-auto">
            <h3 class="font-semibold text-gray-900 mb-4">Subjects</h3>
            @if ($papers->isEmpty())
                <p class="text-sm text-gray-600">No subjects yet.</p>
            @else
                <table class="w-full text-sm text-left">
                    <thead class="text-gray-600 border-b"><tr>@foreach (['Subject', 'Day', 'Marks entered', 'Rule', 'Status', 'Change'] as $h) <th scope="col" class="py-2 pr-4">{{ $h }}</th> @endforeach</tr></thead>
                    <tbody>
                        @foreach ($papers as $p)
                            <tr wire:key="paper-{{ $p->id }}" class="border-b last:border-0">
                                <th scope="row" class="py-2 pr-4 font-normal">@if (in_array($p->id, $mine, true))<a href="{{ route('school-erp.paper', $p) }}" wire:navigate class="text-indigo-600 hover:underline">{{ $p->subject->name }}</a>@else{{ $p->subject->name }}@endif</th>
                                <td class="py-2 pr-4">{{ $p->day?->format('j M Y') ?? 'Not set' }}</td>
                                <td class="py-2 pr-4">{{ $students->count() - $missing[$p->id] }} of {{ $students->count() }}</td>
                                <td class="py-2 pr-4">{{ $p->rule['title'] }}</td>
                                <td class="py-2 pr-4">{{ $exam->isPublished() ? 'Published' : ($p->status === 'sent' ? 'Sent' : 'Draft') }}</td>
                                <td class="py-2 pr-4">
                                    @if ($manages && ! $exam->isPublished())
                                        @if ($p->status === 'sent')
                                            <button type="button" wire:click="returnPaper({{ $p->id }})" aria-label="Return {{ $p->subject->name }} to its teacher" class="text-xs text-indigo-600 hover:underline">Return to teacher</button>
                                        @elseif ($p->marks->isEmpty())
                                            <button type="button" wire:click="removePaper({{ $p->id }})" aria-label="Remove {{ $p->subject->name }}" class="text-xs text-red-600 hover:underline">Remove</button>
                                        @endif
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>

        @if ($manages && ! $exam->isPublished())
            <form wire:submit="addPaper" class="bg-white rounded-lg shadow p-6 space-y-4">
                <h3 class="font-semibold text-gray-900">Add a subject</h3>
                <p class="text-sm text-gray-600">Check the marks rule against your board’s own document before you use it.</p>
                <div class="grid sm:grid-cols-3 gap-4">
                    <x-erp-field label="Subject" name="subject" type="select"><option value="">Choose</option>@foreach ($subjects as $s) <option value="{{ $s->id }}">{{ $s->name }}</option> @endforeach</x-erp-field>
                    <x-erp-field label="Marks rule" name="rule" type="select"><option value="">Choose</option>@foreach ($rules as $key => $r) <option value="{{ $key }}">{{ $r['title'] }}</option> @endforeach</x-erp-field>
                    <x-erp-field label="Exam day (optional)" name="day" type="date" />
                </div>
                <button type="submit" class="px-4 py-2 text-sm rounded bg-indigo-600 text-white hover:bg-indigo-700">Add subject</button>
            </form>
        @endif

        @if ($papers->isNotEmpty() && $students->isNotEmpty())
            <div class="bg-white rounded-lg shadow p-6 overflow-x-auto">
                <h3 class="font-semibold text-gray-900 mb-1">Totals</h3>
                <p class="text-sm text-gray-600 mb-4">Out of 100, by roll number. No ranks are made.</p>
                <table class="w-full text-sm text-left">
                    <thead class="text-gray-600 border-b"><tr><th scope="col" class="py-2 pr-4">Student</th>@foreach ($papers as $p) <th scope="col" class="py-2 pr-4">{{ $p->subject->name }}</th> @endforeach @if ($exam->isPublished()) <th scope="col" class="py-2 pr-4">Report card</th> @endif</tr></thead>
                    <tbody>
                        @foreach ($students as $e)
                            <tr wire:key="total-{{ $e->id }}" class="border-b last:border-0">
                                <th scope="row" class="py-2 pr-4 font-normal">{{ $e->roll_no }}. {{ $e->student->name }}</th>
                                @foreach ($papers as $p) @php $r = $totals[$e->student_user_id][$p->id]; @endphp <td class="py-2 pr-4">{{ $r ? $r['total'].' '.$r['grade'] : 'Missing' }}</td> @endforeach
                                @if ($exam->isPublished()) <td class="py-2 pr-4">@if ($card = $cards->get($e->student_user_id))<a href="{{ route('school-erp.report-card', $card) }}" wire:navigate aria-label="Report card of {{ $e->student->name }}" class="text-indigo-600 hover:underline">Open</a>@endif</td> @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if ($leads && ! $exam->isPublished() && $students->isNotEmpty())
            <form wire:submit="saveRemarks" class="bg-white rounded-lg shadow p-6 space-y-4">
                <h3 class="font-semibold text-gray-900">Class teacher’s remarks</h3>
                <p class="text-sm text-gray-600">What the student does well, and one thing to work on. Printed on the report card.</p>
                @foreach ($students as $e) <x-erp-field wire:key="remark-{{ $e->id }}" :label="$e->roll_no.'. '.$e->student->name" :name="'remarks.'.$e->student_user_id" maxlength="400" /> @endforeach
                <button type="submit" class="px-4 py-2 text-sm rounded bg-indigo-600 text-white hover:bg-indigo-700">Save remarks</button>
            </form>
        @endif

        @if ($leads && ! $exam->isPublished() && $papers->isNotEmpty() && $papers->every(fn ($p) => $p->status === 'sent'))
            <div class="bg-white rounded-lg shadow p-6 space-y-4">
                <h3 class="font-semibold text-gray-900">Class teacher’s check</h3>
                @if ($exam->checked_at)
                    <p class="text-sm text-gray-600">You checked these results. If a subject goes back to its teacher, they need checking again.</p>
                @else
                    <p class="text-sm text-gray-600">Compare each name with its marks in the table above. Look for marks that do not fit the student, such as two neighbours swapped. If something is wrong, ask the management to return that subject.</p>
                    <button type="button" wire:click="check" wire:confirm="Have you compared every name with its marks?" class="px-4 py-2 text-sm rounded bg-indigo-600 text-white hover:bg-indigo-700">I have checked names and marks</button>
                @endif
            </div>
        @endif

        @if ($manages && $students->isNotEmpty())
            <div class="bg-white rounded-lg shadow p-6 space-y-2">
                <h3 class="font-semibold text-gray-900">Report cards by email</h3>
                <p class="text-sm text-gray-600">{{ $reach['reachable'] }} of {{ $reach['students'] }} students have a parent verified at this school with a confirmed email address.@if ($exam->isPublished()) Report cards emailed for {{ $reach['emailed'] }} of them so far.@endif</p>
                <p class="text-sm text-gray-600">{{ $exam->isPublished() ? 'Emails go out a few at a time. A parent verified within 30 days of publishing still gets it by email.' : 'After you publish, each of these parents gets the report card by email.' }}@if ($reach['reachable'] < $reach['students']) Ask the other parents to register and link to their child. Their report card is on screen once they are verified.@endif</p>
            </div>
        @endif

        @if ($manages && ! $exam->isPublished() && $papers->isNotEmpty())
            <div class="bg-white rounded-lg shadow p-6 space-y-4">
                <h3 class="font-semibold text-gray-900">Publish</h3>
                @if ($exam->checked_at)
                    <p class="text-sm text-gray-600">Checked by {{ $exam->checkedBy?->name ?? 'the class teacher' }}, {{ $exam->checked_at->timezone('Asia/Kolkata')->format('j M Y') }}.</p>
                    <p class="text-sm text-gray-600">Families see the results at once. After this, a mark changes only through a correction that stays on record.</p>
                    <button type="button" wire:click="publish" wire:confirm="Publish these results to families now?" class="px-4 py-2 text-sm rounded bg-indigo-600 text-white hover:bg-indigo-700">Publish results</button>
                @else
                    <p class="text-sm text-gray-600">You can publish when every subject is sent by its teacher and the class teacher has checked the results.{{ $schoolClass->class_teacher_user_id ? '' : ' This class has no class teacher yet: choose one on the class page.' }}</p>
                @endif
            </div>
        @endif
    </div>
</div>
