<?php

use App\Livewire\Concerns\ClearsOldErrors;
use App\Models\AttendanceMark;
use App\Models\School;
use App\Models\SchoolClass;
use App\Services\AttendanceService;
use App\Services\SchoolErpAccess;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/** Marking one class for one day. */
new #[Layout('layouts.app')] class extends Component
{
    use ClearsOldErrors;

    #[Locked]
    public School $school;

    #[Url]
    public string $class = '';

    #[Url]
    public string $day = '';

    /** @var array<int|string, string> student id => mark */
    public array $marks = [];

    public string $reason = '';

    public string $flash = '';

    public function mount(School $school): void
    {
        $this->school = $school;
        $access = app(SchoolErpAccess::class);
        abort_unless($access->manages(Auth::user(), $school->id) || $access->isTeacherAt(Auth::user(), $school->id), 403, 'Attendance is for this school’s staff.');
        $this->fillMarks();
    }

    /** Only ever a class this person may open, and a real date. */
    private function chosen(): array
    {
        $classes = app(SchoolErpAccess::class)->classesFor(Auth::user(), $this->school->id)->get()
            ->sort(fn (SchoolClass $a, SchoolClass $b): int => strnatcasecmp($a->label(), $b->label()))->values();
        $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->day) && checkdate((int) substr($this->day, 5, 2), (int) substr($this->day, 8, 2), (int) substr($this->day, 0, 4))
            ? $this->day : SchoolErpAccess::today();

        return [$classes, $classes->firstWhere('id', (int) $this->class) ?? $classes->first(), $day];
    }

    private function fillMarks(): void
    {
        [, $class, $day] = $this->chosen();
        // The boxes always show what is really open, whatever the address asked for.
        $this->class = (string) $class?->id;
        $this->day = $day;
        $this->marks = [];
        $this->reason = '';

        if ($class === null) {
            return;
        }

        $service = app(AttendanceService::class);
        $leave = $service->onLeave($this->school->id, $day);
        $saved = $service->sheet($class, $day)?->marks()->pluck('mark', 'student_user_id') ?? collect();

        foreach ($service->roster($class, $day) as $e) {
            $this->marks[$e->student_user_id] = $saved[$e->student_user_id] ?? (in_array($e->student_user_id, $leave, true) ? 'leave' : '');
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['class', 'day'], true)) {
            $this->resetErrorBag();
            $this->flash = '';
            $this->fillMarks();
        }
    }

    /** Fills only the empty ones, so approved leave stays. */
    public function everyonePresent(): void
    {
        $this->marks = array_map(fn ($mark): string => $mark ?: 'present', $this->marks);
    }

    public function save(AttendanceService $attendance): void
    {
        [, $class, $day] = $this->chosen();
        abort_if($class === null, 403);
        $this->validate(['reason' => ['nullable', 'string', 'max:300']]);
        $attendance->save(Auth::user(), $class, $day, $this->marks, $this->reason);
        $this->fillMarks();
        $this->flash = 'Attendance saved. Families can see it now.';
    }

    public function with(AttendanceService $attendance): array
    {
        [$classes, $class, $day] = $this->chosen();

        return [
            'classes' => $classes,
            'chosen' => $class,
            'date' => $day,
            'today' => SchoolErpAccess::today(),
            'closed' => $class ? $attendance->closedReason($this->school, $day) : null,
            'roster' => $class ? $attendance->roster($class, $day) : collect(),
            'sheet' => $class ? $attendance->sheet($class, $day)?->load('takenBy:id,name') : null,
            'canMark' => $class && $attendance->canMark(Auth::user(), $class, $day),
            'options' => AttendanceMark::MARKS,
        ];
    }
}; ?>

<div>
    <x-slot name="title">Attendance</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">Attendance — {{ $school->name }}</h2></x-slot>

    <div class="py-8 max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-6">
        @if ($flash)
            <div role="status" aria-live="polite" class="bg-green-50 border border-green-200 text-green-800 rounded-lg p-4 text-sm">{{ $flash }}</div>
        @endif

        @if (! $chosen)
            <div class="bg-white rounded-lg shadow p-6 text-sm text-gray-600">No class is given to you yet. The school’s management sets up classes and their teachers.</div>
        @else
            <div class="bg-white rounded-lg shadow p-6 grid sm:grid-cols-2 gap-4">
                <div>
                    <label for="class" class="block text-sm font-medium text-gray-700 mb-1">Class</label>
                    <select wire:model.live="class" id="class" class="w-full rounded border-gray-300 text-sm">
                        @foreach ($classes as $c) <option value="{{ $c->id }}">{{ $c->label() }}</option> @endforeach
                    </select>
                </div>
                <div>
                    <label for="day" class="block text-sm font-medium text-gray-700 mb-1">Date</label>
                    <input type="date" wire:model.live="day" id="day" max="{{ $today }}" class="w-full rounded border-gray-300 text-sm">
                </div>
            </div>

            <div class="bg-white rounded-lg shadow p-6">
                <h3 class="font-semibold text-gray-900 mb-1">{{ $chosen->label() }}, {{ \Illuminate\Support\Carbon::parse($date)->format('l, j M Y') }}</h3>

                @if ($closed)
                    <p class="text-sm text-gray-600">{{ $closed }}. No attendance is taken.</p>
                @elseif ($roster->isEmpty())
                    <p class="text-sm text-gray-600">No students were in this class on this day.</p>
                @else
                    <p class="text-sm text-gray-600 mb-4">{{ $sheet ? 'Taken by '.($sheet->takenBy?->name ?? 'a former member of staff').'.' : 'Not taken yet.' }}
                        @unless ($canMark) Teachers can mark today only. Ask the school’s management to correct an earlier day. @endunless</p>
                    <x-input-error :messages="[...$errors->get('marks'), ...$errors->get('day')]" class="mb-4" />

                    <form wire:submit="save" class="space-y-4">
                        @if ($canMark)
                            <button type="button" wire:click="everyonePresent" class="px-4 py-2 text-sm rounded border border-gray-300 text-gray-700">Mark the rest present</button>
                        @endif
                        @foreach ($roster as $e)
                            <fieldset wire:key="mark-{{ $e->student_user_id }}-{{ $date }}" class="flex flex-wrap items-center justify-between gap-3 py-2 border-b text-sm" @disabled(! $canMark)>
                                <legend class="sr-only">{{ $e->student->name }}</legend>
                                <span aria-hidden="true">{{ $e->roll_no }}. {{ $e->student->name }}</span>
                                <span class="flex flex-wrap gap-4">
                                    @foreach ($options as $value => $label)
                                        <label class="flex items-center gap-2"><input type="radio" wire:model="marks.{{ $e->student_user_id }}" name="mark-{{ $e->student_user_id }}" value="{{ $value }}"> {{ $label }}</label>
                                    @endforeach
                                </span>
                            </fieldset>
                        @endforeach
                        @if ($canMark)
                            @if ($date !== $today) <x-erp-field label="Reason for changing an earlier day" name="reason" maxlength="300" /> @endif
                            <button type="submit" class="px-4 py-2 text-sm rounded bg-indigo-600 text-white hover:bg-indigo-700">{{ $sheet ? 'Save correction' : 'Save attendance' }}</button>
                        @endif
                    </form>
                @endif
            </div>
        @endif
    </div>
</div>
