<?php

use App\Models\AttendanceMark;
use App\Models\School;
use App\Models\StudentLeaveRequest;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\SchoolErpAccess;
use App\Services\SchoolExamService;
use App\Services\StudentLeaveService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/** One child at one school: class, attendance, leave and report cards. */
new #[Layout('layouts.app')] class extends Component
{
    use WithPagination;

    #[Locked]
    public School $school;

    #[Locked]
    public User $student;

    public string $leaveFrom = '';

    public string $leaveTo = '';

    public string $leaveReason = '';

    public string $flash = '';

    public function mount(School $school, User $student): void
    {
        $this->school = $school;
        $this->student = $student;
        $this->authorizeViewer();
    }

    private function authorizeViewer(): void
    {
        abort_unless(app(SchoolErpAccess::class)->canViewStudent(Auth::user(), $this->student->id, $this->school->id), 403, 'You cannot open this school record.');
    }

    public function askLeave(StudentLeaveService $service): void
    {
        $v = $this->validate([
            'leaveFrom' => ['required', 'date_format:Y-m-d'], 'leaveTo' => ['required', 'date_format:Y-m-d'],
            'leaveReason' => ['required', 'string', 'min:3', 'max:500'],
        ], [], ['leaveFrom' => 'first day', 'leaveTo' => 'last day', 'leaveReason' => 'reason']);
        $service->ask(Auth::user(), $this->student->id, $this->school->id, $v['leaveFrom'], $v['leaveTo'], trim($v['leaveReason']));
        $this->reset(['leaveFrom', 'leaveTo', 'leaveReason']);
        $this->flash = 'Leave request sent.';
    }

    public function cancelLeave(int $id, StudentLeaveService $service): void
    {
        $service->cancel(Auth::user(), StudentLeaveRequest::where('school_id', $this->school->id)->where('student_user_id', $this->student->id)->findOrFail($id));
        $this->flash = 'Leave request cancelled.';
    }

    public function with(SchoolErpAccess $access, AttendanceService $attendance, SchoolExamService $exams): array
    {
        $this->authorizeViewer();
        $class = $access->currentClass($this->student->id, $this->school->id);

        // Reasons can touch on health, so a subject teacher sees attendance but no leave.
        $family = $this->student->id === Auth::id() || $access->isGuardianAt(Auth::user(), $this->student->id, $this->school->id);
        $seesLeave = $family || $access->manages(Auth::user(), $this->school->id) || ($class && $access->leads(Auth::user(), $class));

        return [
            'schoolClass' => $class,
            'summary' => $attendance->summary($this->student->id, $this->school->id),
            'days' => $attendance->marksOf($this->student->id, $this->school->id)->paginate(31),
            'labels' => AttendanceMark::MARKS,
            'canAsk' => $class && $access->isGuardianAt(Auth::user(), $this->student->id, $this->school->id),
            'leave' => $seesLeave ? StudentLeaveRequest::where('school_id', $this->school->id)->where('student_user_id', $this->student->id)->orderByDesc('from_day')->limit(20)->get() : null,
            'cards' => $exams->cardsOf($this->student->id, $this->school->id),
        ];
    }
}; ?>

<div>
    <x-slot name="title">School record</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">School record — {{ $student->name }}</h2></x-slot>

    <div class="py-8 max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-6">
        @if ($flash)
            <div role="status" aria-live="polite" class="bg-green-50 border border-green-200 text-green-800 rounded-lg p-4 text-sm">{{ $flash }}</div>
        @endif
        <x-input-error :messages="$errors->get('leave')" />

        <div class="bg-white rounded-lg shadow p-6">
            <p class="text-sm text-gray-600">{{ $school->name }}. {{ $schoolClass ? 'Class '.$schoolClass->label() : 'Not in a class now' }}.</p>
            <h3 class="font-semibold text-gray-900 mt-4 mb-1">Attendance this year</h3>
            @if ($summary['percent'] === null)
                <p class="text-sm text-gray-600">No attendance taken yet.</p>
            @else
                <p class="text-2xl font-semibold text-gray-900">{{ $summary['percent'] }}%</p>
                <p class="text-sm text-gray-600">Attended {{ $summary['attended'] }} of {{ $summary['total'] }} days. At least {{ $school->min_attendance }}% is needed.@if ($summary['percent'] < $school->min_attendance) <strong class="text-red-600">This is below it.</strong>@endif</p>
            @endif
        </div>

        <div class="bg-white rounded-lg shadow p-6">
            <h3 class="font-semibold text-gray-900 mb-4">Report cards</h3>
            @forelse ($cards as $card)
                <p wire:key="card-{{ $card->id }}" class="text-sm py-1"><a href="{{ route('school-erp.report-card', $card) }}" wire:navigate class="text-indigo-600 hover:underline">{{ $card->exam->name }}, class {{ $card->body['class'] }}, {{ $card->body['year'] }}</a>@if ($card->version > 1) (corrected)@endif</p>
            @empty
                <p class="text-sm text-gray-600">No school results are published yet.</p>
            @endforelse
        </div>

        @if ($leave !== null)
            <div class="bg-white rounded-lg shadow p-6 space-y-4">
                <h3 class="font-semibold text-gray-900">Leave</h3>
                @forelse ($leave as $l)
                    <div wire:key="leave-{{ $l->id }}" class="flex flex-wrap items-center justify-between gap-3 py-2 border-b text-sm">
                        <span>{{ $l->from_day->format('j M') }} to {{ $l->to_day->format('j M Y') }}: {{ $l->reason }}@if ($l->decision_note) ({{ $l->decision_note }})@endif</span>
                        <span>{{ ucfirst($l->status) }}
                            @if ($l->status === 'waiting' && $l->asked_by_user_id === Auth::id())
                                <button type="button" wire:click="cancelLeave({{ $l->id }})" aria-label="Cancel leave from {{ $l->from_day->format('j M') }}" class="text-xs text-red-600 hover:underline">Cancel</button>
                            @endif</span>
                    </div>
                @empty
                    <p class="text-sm text-gray-600">No leave asked for.</p>
                @endforelse
                @if ($canAsk)
                    <form wire:submit="askLeave" class="space-y-4">
                        <div class="grid sm:grid-cols-2 gap-4">
                            <x-erp-field label="First day" name="leaveFrom" type="date" />
                            <x-erp-field label="Last day" name="leaveTo" type="date" />
                        </div>
                        <x-erp-field label="Reason (leave out private medical details)" name="leaveReason" maxlength="500" />
                        <button type="submit" class="px-4 py-2 text-sm rounded bg-indigo-600 text-white hover:bg-indigo-700">Ask for leave</button>
                    </form>
                @endif
            </div>
        @endif

        @if ($days->isNotEmpty())
            <div class="bg-white rounded-lg shadow p-6 overflow-x-auto">
                <h3 class="font-semibold text-gray-900 mb-4">Day by day</h3>
                <table class="w-full text-sm text-left">
                    <thead class="text-gray-600 border-b"><tr><th scope="col" class="py-2 pr-4">Date</th><th scope="col" class="py-2 pr-4">Mark</th></tr></thead>
                    <tbody>
                        @foreach ($days as $d)
                            <tr wire:key="day-{{ $d->id }}" class="border-b last:border-0"><th scope="row" class="py-2 pr-4 font-normal">{{ Carbon::parse($d->day)->format('D, j M Y') }}</th><td class="py-2 pr-4">{{ $labels[$d->mark] }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
                <div class="mt-4">{{ $days->links() }}</div>
            </div>
        @endif
    </div>
</div>
