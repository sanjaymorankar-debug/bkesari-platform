<?php

use App\Models\School;
use App\Models\SchoolHoliday;
use App\Models\SchoolSubject;
use App\Models\SchoolYear;
use App\Services\SchoolClassService;
use App\Services\SchoolErpAccess;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/** Setting up the school: its year, classes, subjects, working days and holidays. */
new #[Layout('layouts.app')] class extends Component
{
    #[Locked]
    public School $school;

    public string $yearName = '';

    public string $yearStarts = '';

    public string $yearEnds = '';

    public string $className = '';

    public string $division = 'A';

    public string $seats = '40';

    public string $subjectName = '';

    public string $holidayDay = '';

    public string $holidayName = '';

    /** @var list<string> */
    public array $workingDays = [];

    public string $minAttendance = '';

    public string $periods = '';

    public string $flash = '';

    public const DAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

    public function mount(School $school): void
    {
        $this->school = $school;
        $this->authorizeManager();
        $this->workingDays = array_map('strval', $school->workingDays());
        $this->minAttendance = (string) $school->min_attendance;
        $this->periods = (string) $school->periods_per_day;

        $start = now('Asia/Kolkata')->month >= 4 ? now('Asia/Kolkata')->year : now('Asia/Kolkata')->year - 1;
        $this->yearName = $start.'-'.substr((string) ($start + 1), 2);
        $this->yearStarts = "{$start}-04-01";
        $this->yearEnds = ($start + 1).'-03-31';
    }

    private function authorizeManager(): void
    {
        abort_unless(app(SchoolErpAccess::class)->manages(Auth::user(), $this->school->id), 403, 'Only this school’s management can set up classes.');
    }

    private function currentYear(): ?SchoolYear
    {
        return $this->school->years()->where('is_current', true)->first();
    }

    public function addYear(SchoolClassService $classes): void
    {
        $this->authorizeManager();
        $v = $this->validate(['yearName' => ['required', 'string', 'max:20'], 'yearStarts' => ['required', 'date_format:Y-m-d'], 'yearEnds' => ['required', 'date_format:Y-m-d']]);
        $classes->addYear(Auth::user(), $this->school, trim($v['yearName']), $v['yearStarts'], $v['yearEnds']);
        $this->flash = 'Year added. Now add the classes.';
    }

    public function addClass(SchoolClassService $classes): void
    {
        $this->authorizeManager();
        $year = $this->currentYear();
        abort_if($year === null, 422, 'Add the school year first.');
        $v = $this->validate([
            'className' => ['required', 'string', 'max:20'],
            'division' => ['required', 'string', 'max:10'],
            'seats' => ['required', 'integer', 'min:1', 'max:500'],
        ], [], ['className' => 'class']);
        $class = $classes->addClass(Auth::user(), $year, trim($v['className']), mb_strtoupper(trim($v['division'])), (int) $v['seats']);
        $this->reset('className');
        $this->flash = "Class {$class->label()} added.";
    }

    public function addSubject(): void
    {
        $this->authorizeManager();
        $name = trim($this->validate(['subjectName' => ['required', 'string', 'min:2', 'max:80']], [], ['subjectName' => 'subject'])['subjectName']);

        if ($this->school->subjects()->where('name', $name)->exists()) {
            $this->addError('subjectName', 'This subject is already added.');

            return;
        }

        SchoolSubject::create(['school_id' => $this->school->id, 'name' => $name]);
        $this->reset('subjectName');
        $this->flash = 'Subject added.';
    }

    public function saveDays(): void
    {
        $this->authorizeManager();
        $v = $this->validate([
            'workingDays' => ['required', 'array', 'min:1'], 'workingDays.*' => ['integer', 'between:1,7'],
            'minAttendance' => ['required', 'integer', 'between:0,100'],
            'periods' => ['required', 'integer', 'between:1,12'],
        ], ['workingDays.required' => 'Choose at least one working day.'], ['minAttendance' => 'lowest attendance']);
        $days = array_unique(array_map('intval', $v['workingDays']));
        sort($days);
        $this->school->forceFill(['working_days' => implode(',', $days), 'min_attendance' => (int) $v['minAttendance'], 'periods_per_day' => (int) $v['periods']])->save();
        $this->flash = 'Working days saved.';
    }

    public function addHoliday(): void
    {
        $this->authorizeManager();
        $v = $this->validate(['holidayDay' => ['required', 'date_format:Y-m-d'], 'holidayName' => ['required', 'string', 'min:2', 'max:100']], [], ['holidayDay' => 'date', 'holidayName' => 'holiday name']);
        $taken = \App\Models\AttendanceSheet::whereDate('day', $v['holidayDay'])->whereHas('schoolClass', fn ($q) => $q->where('school_id', $this->school->id))->exists();

        if ($taken || $this->school->holidays()->whereDate('day', $v['holidayDay'])->exists()) {
            $this->addError('holidayDay', $taken ? 'Attendance is already taken on this date.' : 'This date is already a holiday.');

            return;
        }

        SchoolHoliday::create(['school_id' => $this->school->id, 'day' => $v['holidayDay'], 'name' => trim($v['holidayName'])]);
        $this->reset(['holidayDay', 'holidayName']);
        $this->flash = 'Holiday added.';
    }

    public function removeHoliday(int $id): void
    {
        $this->authorizeManager();
        $this->school->holidays()->findOrFail($id)->delete();
        $this->flash = 'Holiday removed.';
    }

    public function with(): array
    {
        $year = $this->currentYear();

        return [
            'year' => $year,
            'classes' => $year ? $year->classes()->with('classTeacher:id,name')->withCount(['enrolments' => fn ($q) => $q->whereNull('ended_on')])
                ->get()->sort(fn ($a, $b): int => strnatcasecmp($a->label(), $b->label()))->values() : collect(),
            'subjects' => $this->school->subjects()->orderBy('name')->get(),
            'holidays' => $this->school->holidays()->when($year, fn ($q) => $q->whereDate('day', '>=', $year->starts_on))->orderBy('day')->get(),
        ];
    }
}; ?>

<div>
    <x-slot name="title">Classes</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">Classes — {{ $school->name }}</h2></x-slot>

    <div class="py-8 max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-6">
        @if ($flash)
            <div role="status" aria-live="polite" class="bg-green-50 border border-green-200 text-green-800 rounded-lg p-4 text-sm">{{ $flash }}</div>
        @endif

        @if ($year)
            <p class="text-sm"><a href="{{ route('school-erp.import', $school) }}" wire:navigate class="text-indigo-600 hover:underline">Import students</a> · <a href="{{ route('school-erp.timetable', $school) }}" wire:navigate class="text-indigo-600 hover:underline">Timetable</a> · <a href="{{ route('school-erp.new-year', $school) }}" wire:navigate class="text-indigo-600 hover:underline">New school year</a></p>
        @endif

        @if (! $year)
            <form wire:submit="addYear" class="bg-white rounded-lg shadow p-6 space-y-4">
                <h3 class="font-semibold text-gray-900">Start with the school year</h3>
                <div class="grid sm:grid-cols-3 gap-4">
                    <x-erp-field label="Year" name="yearName" />
                    <x-erp-field label="First day" name="yearStarts" type="date" />
                    <x-erp-field label="Last day" name="yearEnds" type="date" />
                </div>
                <button type="submit" class="px-4 py-2 text-sm rounded bg-indigo-600 text-white hover:bg-indigo-700">Add year</button>
            </form>
        @else
            <div class="bg-white rounded-lg shadow p-6 overflow-x-auto">
                <h3 class="font-semibold text-gray-900 mb-4">Classes in {{ $year->name }} ({{ $classes->count() }})</h3>
                @if ($classes->isEmpty())
                    <p class="text-sm text-gray-600">No classes yet. Add the first one below.</p>
                @else
                    <table class="w-full text-sm text-left">
                        <thead class="text-gray-600 border-b"><tr>@foreach (['Class', 'Students', 'Class teacher'] as $h) <th scope="col" class="py-2 pr-4">{{ $h }}</th> @endforeach</tr></thead>
                        <tbody>
                            @foreach ($classes as $class)
                                <tr wire:key="class-{{ $class->id }}" class="border-b last:border-0">
                                    <th scope="row" class="py-2 pr-4 font-normal"><a href="{{ route('school-erp.class', $class) }}" wire:navigate class="text-indigo-600 hover:underline">{{ $class->label() }}</a></th>
                                    <td class="py-2 pr-4">{{ $class->enrolments_count }} of {{ $class->seats }}</td>
                                    <td class="py-2 pr-4">{{ $class->classTeacher?->name ?? 'Not chosen' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </div>

            <form wire:submit="addClass" class="bg-white rounded-lg shadow p-6 space-y-4">
                <h3 class="font-semibold text-gray-900">Add a class</h3>
                <div class="grid sm:grid-cols-3 gap-4">
                    <x-erp-field label="Class" name="className" placeholder="e.g. 8" maxlength="20" />
                    <x-erp-field label="Division" name="division" maxlength="10" />
                    <x-erp-field label="Seats" name="seats" type="number" min="1" max="500" />
                </div>
                <button type="submit" class="px-4 py-2 text-sm rounded bg-indigo-600 text-white hover:bg-indigo-700">Add class</button>
            </form>
        @endif

        <div class="grid lg:grid-cols-2 gap-6 items-start">
            <div class="bg-white rounded-lg shadow p-6 space-y-4">
                <h3 class="font-semibold text-gray-900">Subjects</h3>
                <p class="text-sm text-gray-600">{{ $subjects->isEmpty() ? 'No subjects yet.' : $subjects->pluck('name')->join(', ') }}</p>
                <form wire:submit="addSubject" class="space-y-3">
                    <x-erp-field label="Add a subject" name="subjectName" maxlength="80" />
                    <button type="submit" class="px-4 py-2 text-sm rounded bg-indigo-600 text-white hover:bg-indigo-700">Add subject</button>
                </form>
            </div>

            <form wire:submit="saveDays" class="bg-white rounded-lg shadow p-6 space-y-4">
                <fieldset>
                    <legend class="font-semibold text-gray-900 mb-2">Working days</legend>
                    <div class="grid grid-cols-2 gap-2">
                        @foreach ($this::DAYS as $n => $day)
                            <label class="flex items-center gap-2 text-sm text-gray-700"><input type="checkbox" wire:model="workingDays" value="{{ $n }}" class="rounded border-gray-300"> {{ $day }}</label>
                        @endforeach
                    </div>
                    <x-input-error :messages="$errors->get('workingDays')" class="mt-2" />
                </fieldset>
                <x-erp-field label="Periods in a day" name="periods" type="number" min="1" max="12" />
                <x-erp-field label="Lowest attendance needed (%)" name="minAttendance" type="number" min="0" max="100" />
                <button type="submit" class="px-4 py-2 text-sm rounded bg-indigo-600 text-white hover:bg-indigo-700">Save</button>
            </form>
        </div>

        <div class="bg-white rounded-lg shadow p-6 space-y-4">
            <h3 class="font-semibold text-gray-900">Holidays</h3>
            @forelse ($holidays as $holiday)
                <div wire:key="holiday-{{ $holiday->id }}" class="flex items-center justify-between gap-3 py-2 border-b text-sm">
                    <span>{{ $holiday->day->format('l, j M Y') }}: {{ $holiday->name }}</span>
                    <button type="button" wire:click="removeHoliday({{ $holiday->id }})" aria-label="Remove {{ $holiday->name }}" class="text-xs text-red-600 hover:underline">Remove</button>
                </div>
            @empty
                <p class="text-sm text-gray-600">No holidays added.</p>
            @endforelse
            <form wire:submit="addHoliday" class="grid sm:grid-cols-3 gap-4 items-end">
                <x-erp-field label="Date" name="holidayDay" type="date" />
                <x-erp-field label="Name" name="holidayName" maxlength="100" />
                <button type="submit" class="px-4 py-2 text-sm rounded bg-indigo-600 text-white hover:bg-indigo-700">Add holiday</button>
            </form>
        </div>
    </div>
</div>
