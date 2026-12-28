<?php

use App\Livewire\Concerns\ClearsOldErrors;
use App\Models\ExamClassSetting;
use App\Models\SchoolClass;
use App\Services\SchoolClassService;
use App\Services\SchoolErpAccess;
use App\Services\StudentAccountService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/** One class: its students and teachers. The management changes it, its teachers read it. */
new #[Layout('layouts.app')] class extends Component
{
    use ClearsOldErrors;

    #[Locked]
    public SchoolClass $class;

    public string $student = '';

    public string $rollNo = '';

    public string $classTeacher = '';

    public string $subject = '';

    public string $teacher = '';

    public string $newName = '';

    public string $newAdmissionNo = '';

    public string $newBorn = '';

    public string $newGender = '';

    public string $newRoll = '';

    public string $newEmail = '';

    /** Set after the warning: the management says these are two children. */
    public bool $notTheSameChild = false;

    #[Locked]
    public bool $askSameChild = false;

    /** One-time passwords, for this one page view. Never in the page's saved state. */
    protected array $slips = [];

    public string $flash = '';

    public function mount(SchoolClass $class): void
    {
        $this->class = $class;
        abort_unless($this->manages() || app(SchoolErpAccess::class)->teaches(Auth::user(), $class), 404);
        $this->classTeacher = (string) $class->class_teacher_user_id;
    }

    private function manages(): bool
    {
        return app(SchoolErpAccess::class)->manages(Auth::user(), $this->class->school_id);
    }

    public function enrol(SchoolClassService $classes): void
    {
        $v = $this->validate(['student' => ['required', 'integer'], 'rollNo' => ['nullable', 'integer', 'min:1', 'max:9999']], ['student.required' => 'Choose a student.']);
        $classes->enrol(Auth::user(), $this->class, (int) $v['student'], $v['rollNo'] === '' || $v['rollNo'] === null ? null : (int) $v['rollNo']);
        $this->reset(['student', 'rollNo']);
        $this->flash = 'Student added to the class.';
    }

    public function addStudent(StudentAccountService $accounts): void
    {
        try {
            $student = $accounts->create(Auth::user(), $this->class, [
                'admission_no' => trim($this->newAdmissionNo), 'full_name' => trim($this->newName), 'date_of_birth' => $this->newBorn,
                'gender' => $this->newGender, 'roll_no' => $this->newRoll === '' ? null : $this->newRoll, 'email' => mb_strtolower(trim($this->newEmail)) ?: null,
            ], notTheSameChild: $this->askSameChild && $this->notTheSameChild);
        } catch (ValidationException $e) {
            $this->askSameChild = isset($e->errors()['same_child']);

            // The service names its own fields; show each problem under the box it is about.
            $boxes = ['admission_no' => 'newAdmissionNo', 'full_name' => 'newName', 'date_of_birth' => 'newBorn', 'gender' => 'newGender', 'roll_no' => 'newRoll', 'email' => 'newEmail', 'rollNo' => 'newRoll', 'student' => 'newName', 'same_child' => 'sameChild'];

            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn (array $m, string $k): array => [$boxes[$k] ?? 'newName' => $m])->all());
        }

        $this->slips = [$accounts->giveSignIn(Auth::user(), $student)];
        $this->reset(['askSameChild', 'notTheSameChild', 'newName', 'newAdmissionNo', 'newBorn', 'newGender', 'newRoll', 'newEmail']);
        $this->flash = 'Student added to the class.';
    }

    public function makeSignIns(StudentAccountService $accounts): void
    {
        $this->slips = $accounts->giveClassSignIns(Auth::user(), $this->class);
        $this->flash = $this->slips === [] ? 'Everyone in this class already has their own password.' : '';
    }

    public function remove(int $enrolmentId, SchoolClassService $classes): void
    {
        $classes->remove(Auth::user(), $this->class->enrolments()->whereNull('ended_on')->findOrFail($enrolmentId));
        $this->flash = 'Student taken out of the class. Their attendance is kept.';
    }

    public function saveClassTeacher(SchoolClassService $classes): void
    {
        $classes->setClassTeacher(Auth::user(), $this->class, $this->classTeacher === '' ? null : (int) $this->classTeacher);
        $this->flash = 'Class teacher saved.';
    }

    public function saveTeaching(SchoolClassService $classes): void
    {
        $v = $this->validate(['subject' => ['required', 'integer']], ['subject.required' => 'Choose a subject.']);
        $classes->setTeaching(Auth::user(), $this->class, (int) $v['subject'], $this->teacher === '' ? null : (int) $this->teacher);
        $this->reset(['subject', 'teacher']);
        $this->flash = 'Subject teacher saved.';
    }

    public function with(SchoolClassService $classes): array
    {
        abort_unless($this->manages() || app(SchoolErpAccess::class)->teaches(Auth::user(), $this->class), 404);

        return [
            'manages' => $this->manages(),
            'slips' => $this->slips,
            'waitingSignIns' => $this->manages() ? $this->class->enrolments()->whereNull('ended_on')->whereHas('student', fn ($q) => $q->where('password_change_required', true)->where('managed_by_school_id', $this->class->school_id))->count() : 0,
            'enrolments' => $this->class->enrolments()->with('student:id,name')->whereNull('ended_on')->orderBy('roll_no')->get(),
            'teachings' => $this->class->teachings()->with(['subject:id,name', 'teacher:id,name'])->get()->sortBy('subject.name'),
            'candidates' => $this->manages() ? $classes->withoutClass($this->class->school_id) : collect(),
            'teachers' => $this->manages() ? $classes->teachers($this->class->school_id) : collect(),
            'online' => ExamClassSetting::where('school_class_id', $this->class->id)->whereHas('exam', fn ($q) => $q->where('kind', 'full'))->with('exam:id,title')->latest('opens_at')->limit(20)->get(),
            'subjects' => $this->class->school->subjects()->orderBy('name')->get(['id', 'name']),
        ];
    }
}; ?>

<div>
    <x-slot name="title">Class {{ $class->label() }}</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">Class {{ $class->label() }}, {{ $class->year->name }}</h2></x-slot>

    <div class="py-8 max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-6">
        @if ($manages)
            <a href="{{ route('school-erp.classes', $class->school_id) }}" wire:navigate class="text-sm text-indigo-600 hover:underline">All classes</a>
        @endif
        @if ($flash)
            <div role="status" aria-live="polite" class="bg-green-50 border border-green-200 text-green-800 rounded-lg p-4 text-sm">{{ $flash }}</div>
        @endif

        <x-erp-slips :slips="$slips" />

        <div class="bg-white rounded-lg shadow p-6 overflow-x-auto">
            <h3 class="font-semibold text-gray-900 mb-4">Students ({{ $enrolments->count() }} of {{ $class->seats }})</h3>
            @if ($enrolments->isEmpty())
                <p class="text-sm text-gray-600">No students in this class yet.</p>
            @else
                <table class="w-full text-sm text-left">
                    <thead class="text-gray-600 border-b"><tr><th scope="col" class="py-2 pr-4">Roll no.</th><th scope="col" class="py-2 pr-4">Name</th>@if ($manages)<th scope="col" class="py-2 pr-4">Change</th>@endif</tr></thead>
                    <tbody>
                        @foreach ($enrolments as $e)
                            <tr wire:key="enrolment-{{ $e->id }}" class="border-b last:border-0">
                                <td class="py-2 pr-4">{{ $e->roll_no }}</td>
                                <th scope="row" class="py-2 pr-4 font-normal"><a href="{{ route('school-erp.student', [$class->school_id, $e->student_user_id]) }}" wire:navigate class="text-indigo-600 hover:underline">{{ $e->student->name }}</a></th>
                                @if ($manages)
                                    <td class="py-2 pr-4"><button type="button" wire:click="remove({{ $e->id }})" wire:confirm="Take {{ $e->student->name }} out of this class?" aria-label="Take {{ $e->student->name }} out of the class" class="text-xs text-red-600 hover:underline">Take out</button></td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>

        <div class="bg-white rounded-lg shadow p-6 space-y-2 text-sm">
            <h3 class="font-semibold text-gray-900">Online exams</h3>
            <p><a href="{{ route('school-erp.topics', ['school' => $class->school_id, 'class' => $class->id]) }}" wire:navigate class="text-indigo-600 hover:underline">Syllabus and chapter papers</a> &middot; <a href="{{ route('school-erp.progress', ['school' => $class->school_id, 'class' => $class->id]) }}" wire:navigate class="text-indigo-600 hover:underline">Progress report</a></p>
            @foreach ($online as $set) <p wire:key="online-{{ $set->id }}"><a href="{{ route('competitive-exams.class', [$set->competitive_exam_id, $class->id]) }}" wire:navigate class="text-indigo-600 hover:underline">{{ $set->exam->title }}</a> <span class="text-gray-600">{{ $set->when() }}</span></p> @endforeach
        </div>

        @if ($manages)
            @if ($waitingSignIns > 0)
                <div class="bg-white rounded-lg shadow p-6 space-y-3">
                    <h3 class="font-semibold text-gray-900">Sign-ins</h3>
                    <p class="text-sm text-gray-600">{{ $waitingSignIns }} {{ Str::plural('student', $waitingSignIns) }} in this class {{ $waitingSignIns === 1 ? 'has' : 'have' }} not chosen a password yet. New one-time passwords replace any slip you gave them before.</p>
                    <x-erp-button type="button" quiet wire:click="makeSignIns" wire:loading.attr="disabled">Make sign-ins for them</x-erp-button>
                </div>
            @endif

            <form wire:submit="addStudent" class="bg-white rounded-lg shadow p-6 space-y-4">
                <h3 class="font-semibold text-gray-900">Add a new student</h3>
                <p class="text-sm text-gray-600">For a student who has no Education account. For many at once, <a href="{{ route('school-erp.import', $class->school_id) }}" wire:navigate class="text-indigo-600 hover:underline">import a file</a>.</p>
                <div class="grid sm:grid-cols-3 gap-4">
                    <x-erp-field label="Full name" name="newName" maxlength="120" />
                    <x-erp-field label="Admission number" name="newAdmissionNo" maxlength="30" />
                    <x-erp-field label="Date of birth" name="newBorn" type="date" />
                    <x-erp-field label="Gender" name="newGender" type="select"><option value="">Choose</option><option value="female">Female</option><option value="male">Male</option><option value="other">Other</option></x-erp-field>
                    <x-erp-field label="Roll number (optional)" name="newRoll" type="number" min="1" max="9999" />
                    <x-erp-field label="Student’s own email (optional)" name="newEmail" type="email" />
                </div>
                @if ($askSameChild)
                    <div role="alert" class="space-y-2">
                        <x-input-error :messages="$errors->get('sameChild')" />
                        <label class="flex items-center gap-2 text-sm text-gray-700"><input type="checkbox" wire:model="notTheSameChild" class="rounded border-gray-300"> I have checked: these are two different children</label>
                    </div>
                @endif
                <x-erp-button>Add new student</x-erp-button>
            </form>

            <form wire:submit="enrol" class="bg-white rounded-lg shadow p-6 space-y-4">
                <h3 class="font-semibold text-gray-900">Add a student who has an account</h3>
                <p class="text-sm text-gray-600">Only students the school has approved, and who are in no class now, are listed.</p>
                <div class="grid sm:grid-cols-2 gap-4">
                    <x-erp-field label="Student" name="student" type="select">
                        <option value="">Choose</option>
                        @foreach ($candidates as $s) <option value="{{ $s->id }}">{{ $s->name }}</option> @endforeach
                    </x-erp-field>
                    <x-erp-field label="Roll number (blank for the next one)" name="rollNo" type="number" min="1" max="9999" />
                </div>
                <button type="submit" class="px-4 py-2 text-sm rounded bg-indigo-600 text-white hover:bg-indigo-700">Add student</button>
            </form>
        @endif

        <div class="bg-white rounded-lg shadow p-6 space-y-4">
            <h3 class="font-semibold text-gray-900">Teachers</h3>
            <ul class="text-sm text-gray-700 space-y-1">
                <li>Class teacher: {{ $class->classTeacher?->name ?? 'not chosen' }}</li>
                @foreach ($teachings as $t) <li wire:key="teaching-{{ $t->id }}">{{ $t->subject->name }}: {{ $t->teacher->name }}</li> @endforeach
            </ul>
            @if ($manages)
                <form wire:submit="saveClassTeacher" class="grid sm:grid-cols-3 gap-4 items-end">
                    <x-erp-field label="Class teacher" name="classTeacher" type="select">
                        <option value="">Not chosen</option>
                        @foreach ($teachers as $t) <option value="{{ $t->id }}">{{ $t->name }}</option> @endforeach
                    </x-erp-field>
                    <button type="submit" class="px-4 py-2 text-sm rounded bg-indigo-600 text-white hover:bg-indigo-700">Save class teacher</button>
                </form>
                <form wire:submit="saveTeaching" class="grid sm:grid-cols-3 gap-4 items-end">
                    <x-erp-field label="Subject" name="subject" type="select">
                        <option value="">Choose</option>
                        @foreach ($subjects as $s) <option value="{{ $s->id }}">{{ $s->name }}</option> @endforeach
                    </x-erp-field>
                    <x-erp-field label="Taught by" name="teacher" type="select">
                        <option value="">Nobody</option>
                        @foreach ($teachers as $t) <option value="{{ $t->id }}">{{ $t->name }}</option> @endforeach
                    </x-erp-field>
                    <button type="submit" class="px-4 py-2 text-sm rounded bg-indigo-600 text-white hover:bg-indigo-700">Save subject teacher</button>
                </form>
            @endif
        </div>
    </div>
</div>
