<?php

use App\Livewire\Concerns\ClearsOldErrors;
use App\Models\ClassEnrolment;
use App\Models\ParentSchoolRelationship;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\TimetableLesson;
use App\Services\SchoolErpAccess;
use App\Services\TimetableService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/** The week for a class, or a teacher's own lessons. The management changes it. */
new #[Layout('layouts.app')] class extends Component
{
    use ClearsOldErrors;

    #[Locked]
    public School $school;

    /** A class id, or 'mine' for a teacher's own lessons. */
    #[Url]
    public string $class = '';

    public string $weekday = '';

    public string $period = '';

    public string $teaching = '';

    public string $room = '';

    public string $flash = '';

    public const DAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

    public function mount(School $school): void
    {
        $this->school = $school;
        abort_unless($this->classes()->isNotEmpty() || $this->isTeacher() || app(SchoolErpAccess::class)->manages(Auth::user(), $school->id), 403, 'This timetable is for the school’s staff and families.');
        $this->class = $this->chosen();
    }

    private function isTeacher(): bool
    {
        return app(SchoolErpAccess::class)->isTeacherAt(Auth::user(), $this->school->id);
    }

    /** Classes this person may look at: their own as staff, and their or their child's class. */
    private function classes(): Collection
    {
        $user = Auth::user();
        $family = ParentSchoolRelationship::where('user_id', $user->id)->where('school_id', $this->school->id)->where('status', 'verified')->pluck('student_user_id')->push($user->id)->filter();
        $ids = ClassEnrolment::where('school_id', $this->school->id)->whereNull('ended_on')->whereIn('student_user_id', $family)->pluck('school_class_id')
            ->merge(app(SchoolErpAccess::class)->classesFor($user, $this->school->id)->pluck('id'));

        return SchoolClass::findMany($ids->unique())->sort(fn ($a, $b): int => strnatcasecmp($a->label(), $b->label()))->values();
    }

    private function chosen(): string
    {
        $classes = $this->classes();

        return match (true) {
            $classes->contains('id', (int) $this->class) => (string) (int) $this->class,
            $this->isTeacher() => 'mine',
            default => (string) $classes->first()?->id,
        };
    }

    public function updatedClass(): void
    {
        $this->class = $this->chosen();
        $this->teaching = '';
    }

    public function add(TimetableService $timetable): void
    {
        $class = $this->classes()->firstWhere('id', (int) $this->chosen());
        abort_if($class === null, 404);
        $v = $this->validate(['weekday' => ['required', 'integer', 'between:1,7'], 'period' => ['required', 'integer', 'min:1'], 'teaching' => ['required', 'integer'], 'room' => ['nullable', 'string', 'max:40']],
            ['weekday.required' => 'Choose a day.', 'period.required' => 'Choose a period.', 'teaching.required' => 'Choose a subject.']);
        $timetable->add(Auth::user(), $class, (int) $v['teaching'], (int) $v['weekday'], (int) $v['period'], $v['room']);
        $this->reset(['period', 'teaching', 'room']);
        $this->flash = 'Lesson added.';
    }

    public function remove(int $id, TimetableService $timetable): void
    {
        $timetable->remove(Auth::user(), TimetableLesson::whereHas('schoolClass', fn ($q) => $q->where('school_id', $this->school->id))->findOrFail($id));
        $this->flash = 'Lesson removed.';
    }

    public function with(TimetableService $timetable): array
    {
        $classes = $this->classes();
        $chosen = $this->chosen();
        $class = $classes->firstWhere('id', (int) $chosen);
        $lessons = $class ? $timetable->forClass($class) : ($chosen === 'mine' ? $timetable->forTeacher(Auth::user(), $this->school->id) : collect());

        return [
            'classes' => $classes, 'schoolClass' => $class, 'isTeacher' => $this->isTeacher(),
            'manages' => app(SchoolErpAccess::class)->manages(Auth::user(), $this->school->id),
            'days' => array_intersect_key($this::DAYS, array_flip($this->school->workingDays())),
            'lessons' => $lessons->keyBy(fn ($l): string => "{$l->weekday}-{$l->period}"),
            'teachings' => $class ? $class->teachings()->with(['subject:id,name', 'teacher:id,name'])->get()->sortBy('subject.name') : collect(),
        ];
    }
}; ?>

<div>
    <x-slot name="title">Timetable</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">Timetable — {{ $school->name }}</h2></x-slot>
    <div class="py-8 max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
        <x-erp-done :message="$flash" />
        @if ($classes->isEmpty() && ! $isTeacher)
            <div class="bg-white rounded-lg shadow p-6 text-sm text-gray-600">Add classes first.</div>
        @else
            <div class="bg-white rounded-lg shadow p-6 space-y-4">
                @if ($classes->count() + ($isTeacher ? 1 : 0) > 1)
                    <div>
                        <label for="class" class="block text-sm font-medium text-gray-700 mb-1">Show</label>
                        <select wire:model.live="class" id="class" class="rounded border-gray-300 text-sm">
                            @if ($isTeacher) <option value="mine">My own lessons</option> @endif
                            @foreach ($classes as $c) <option value="{{ $c->id }}">Class {{ $c->label() }}</option> @endforeach
                        </select>
                    </div>
                @endif
                <h3 class="font-semibold text-gray-900">{{ $schoolClass ? 'Class '.$schoolClass->label() : 'My own lessons' }}</h3>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm text-left">
                        <thead class="text-gray-600 border-b"><tr><th scope="col" class="py-2 pr-4">Period</th>@foreach ($days as $d) <th scope="col" class="py-2 pr-4">{{ $d }}</th> @endforeach</tr></thead>
                        <tbody>
                            @for ($p = 1; $p <= $school->periods_per_day; $p++)
                                <tr class="border-b last:border-0"><th scope="row" class="py-2 pr-4 font-normal">{{ $p }}</th>
                                    @foreach ($days as $n => $d)
                                        @php $l = $lessons->get("{$n}-{$p}"); @endphp
                                        <td class="py-2 pr-4">
                                            @if ($l)
                                                <span class="font-medium text-gray-900">{{ $l->teaching->subject->name }}</span><br>
                                                <span class="text-xs text-gray-600">{{ $schoolClass ? $l->teaching->teacher->name : 'Class '.$l->schoolClass->label() }}@if ($l->room), {{ $l->room }}@endif</span>
                                                @if ($manages && $schoolClass) <br><button type="button" wire:click="remove({{ $l->id }})" aria-label="Remove {{ $l->teaching->subject->name }}, {{ $d }} period {{ $p }}" class="text-xs text-red-600 hover:underline">Remove</button> @endif
                                            @else <span class="text-xs text-gray-600">Free</span> @endif
                                        </td>
                                    @endforeach
                                </tr>
                            @endfor
                        </tbody>
                    </table>
                </div>
            </div>
            @if ($manages && $schoolClass)
                <form wire:submit="add" class="bg-white rounded-lg shadow p-6 space-y-4">
                    <h3 class="font-semibold text-gray-900">Add a lesson for class {{ $schoolClass->label() }}</h3>
                    @if ($teachings->isEmpty())
                        <p class="text-sm text-gray-600">Choose the subject teachers first, on the <a href="{{ route('school-erp.class', $schoolClass) }}" wire:navigate class="text-indigo-600 hover:underline">class page</a>.</p>
                    @else
                        <div class="grid sm:grid-cols-2 gap-4">
                            <x-erp-field label="Day" name="weekday" type="select"><option value="">Choose</option>@foreach ($days as $n => $d) <option value="{{ $n }}">{{ $d }}</option> @endforeach</x-erp-field>
                            <x-erp-field label="Period" name="period" type="select"><option value="">Choose</option>@for ($p = 1; $p <= $school->periods_per_day; $p++) <option value="{{ $p }}">{{ $p }}</option> @endfor</x-erp-field>
                            <x-erp-field label="Subject and teacher" name="teaching" type="select"><option value="">Choose</option>@foreach ($teachings as $t) <option value="{{ $t->id }}">{{ $t->subject->name }}, {{ $t->teacher->name }}</option> @endforeach</x-erp-field>
                            <x-erp-field label="Room (optional)" name="room" maxlength="40" />
                        </div>
                        <x-erp-button>Add lesson</x-erp-button>
                    @endif
                </form>
            @endif
        @endif
    </div>
</div>
