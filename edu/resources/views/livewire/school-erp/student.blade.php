<?php

use App\Livewire\Concerns\ClearsOldErrors;
use App\Livewire\Concerns\SendsMailSafely;
use App\Mail\SchoolInvitationMail;
use App\Models\AttendanceMark;
use App\Models\ParentSchoolRelationship;
use App\Models\School;
use App\Models\StudentLeaveRequest;
use App\Models\StudentSchoolRelationship;
use App\Models\User;
use App\Rules\NotReservedEmail;
use App\Services\AttendanceService;
use App\Services\ExamAccessService;
use App\Services\SchoolErpAccess;
use App\Services\SchoolExamService;
use App\Services\StudentAccountService;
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
    use ClearsOldErrors, SendsMailSafely, WithPagination;

    #[Locked]
    public School $school;

    #[Locked]
    public User $student;

    public string $leaveFrom = '';

    public string $leaveTo = '';

    public string $leaveReason = '';

    public string $guardianEmail = '';

    #[Locked]
    public string $guardianLink = '';

    protected array $slips = [];

    public string $flash = '';

    public function mount(School $school, User $student): void
    {
        $this->school = $school;
        $this->student = $student;
        $this->authorizeViewer();
    }

    private function authorizeViewer(): void
    {
        abort_unless(app(SchoolErpAccess::class)->canViewStudent(Auth::user(), $this->student->id, $this->school->id), 404);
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

    public function giveSignIn(StudentAccountService $accounts): void
    {
        $this->slips = [$accounts->giveSignIn(Auth::user(), $this->student)];
    }

    public function inviteGuardian(StudentAccountService $accounts): void
    {
        $v = $this->validate(['guardianEmail' => ['required', 'email', 'max:255', new NotReservedEmail]], [], ['guardianEmail' => 'email']);
        $invitation = $accounts->inviteGuardian(Auth::user(), $this->student->id, $this->school->id, mb_strtolower($v['guardianEmail']));
        $this->guardianLink = route('invitations.show', $invitation->token);
        $this->tryMail($invitation->email, fn () => new SchoolInvitationMail($invitation->load('school'), $this->guardianLink));
        $this->reset('guardianEmail');
        $this->flash = 'Invitation made.';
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

        $manages = $access->manages(Auth::user(), $this->school->id);
        $accounts = app(StudentAccountService::class);

        return [
            'manages' => $manages,
            'slips' => $this->slips,
            'admissionNo' => StudentSchoolRelationship::where('school_id', $this->school->id)->where('user_id', $this->student->id)->value('admission_no'),
            'canGiveSignIn' => $manages && $accounts->canGiveSignIn(Auth::user(), $this->student->refresh()),
            'guardians' => $manages ? ParentSchoolRelationship::where('school_id', $this->school->id)->where('student_user_id', $this->student->id)->where('status', 'verified')->with('user:id,name')->get() : collect(),
            'schoolClass' => $class,
            'summary' => $attendance->summary($this->student->id, $this->school->id),
            'days' => $attendance->marksOf($this->student->id, $this->school->id)->paginate(31),
            'labels' => AttendanceMark::MARKS,
            'canAsk' => $class && $access->isGuardianAt(Auth::user(), $this->student->id, $this->school->id),
            'leave' => $seesLeave ? StudentLeaveRequest::where('school_id', $this->school->id)->where('student_user_id', $this->student->id)->orderByDesc('from_day')->limit(20)->get() : null,
            'cards' => $exams->cardsOf($this->student->id, $this->school->id),
            'online' => app(ExamAccessService::class)->attemptsInSchools([$this->school->id])->where('student_user_id', $this->student->id)
                ->whereNotNull('submitted_at')->with('exam')->latest('submitted_at')->paginate(10, pageName: 'online'),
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
            <p class="text-sm text-gray-600">{{ $school->name }}. {{ $schoolClass ? 'Class '.$schoolClass->label() : 'Not in a class now' }}.@if ($admissionNo) Admission number {{ $admissionNo }}.@endif</p>
            @if ($schoolClass) <p class="text-sm mt-2"><a href="{{ route('school-erp.timetable', ['school' => $school, 'class' => $schoolClass->id]) }}" wire:navigate class="text-indigo-600 hover:underline">Timetable</a> · <a href="{{ route('school-erp.notices', $school) }}" wire:navigate class="text-indigo-600 hover:underline">Notices</a></p> @endif
            <p class="text-sm mt-2"><a href="{{ route('school-erp.student-progress', [$school, $student]) }}" wire:navigate class="text-indigo-600 hover:underline">Progress by subject and topic</a> · <a href="{{ route('school-erp.history', $student) }}" wire:navigate class="text-indigo-600 hover:underline">History, class by class</a></p>
            <h3 class="font-semibold text-gray-900 mt-4 mb-1">Attendance this year</h3>
            @if ($summary['percent'] === null)
                <p class="text-sm text-gray-600">No attendance taken yet.</p>
            @else
                <p class="text-2xl font-semibold text-gray-900">{{ $summary['percent'] }}%</p>
                <p class="text-sm text-gray-600">Attended {{ $summary['attended'] }} of {{ $summary['total'] }} days. At least {{ $school->min_attendance }}% is needed.@if ($summary['percent'] < $school->min_attendance) <strong class="text-red-600">This is below it.</strong>@endif</p>
            @endif
        </div>

        <x-erp-slips :slips="$slips" />

        @if ($manages)
            <div class="bg-white rounded-lg shadow p-6 space-y-4">
                <h3 class="font-semibold text-gray-900">Sign-in and family</h3>
                @if ($canGiveSignIn)
                    <p class="text-sm text-gray-600">The school made this sign-in. A new password replaces the old one and signs the student out everywhere.</p>
                    <x-erp-button type="button" quiet wire:click="giveSignIn" wire:confirm="Make a new one-time password for {{ $student->name }}?">Make a new sign-in</x-erp-button>
                @else
                    <p class="text-sm text-gray-600">This account belongs to the student. The school cannot reset its password.</p>
                @endif
                <p class="text-sm text-gray-700">Parents and guardians: {{ $guardians->isEmpty() ? 'none linked yet' : $guardians->map(fn ($g) => $g->user->name)->join(', ') }}.</p>
                @if ($guardianLink !== '')
                    <p class="text-sm text-gray-700">If the email does not arrive, give them this link: <span class="font-mono break-all">{{ $guardianLink }}</span></p>
                @endif
                <form wire:submit="inviteGuardian" class="grid sm:grid-cols-3 gap-4 items-end">
                    <x-erp-field label="Invite a parent or guardian by email" name="guardianEmail" type="email" />
                    <x-erp-button>Send invitation</x-erp-button>
                </form>
            </div>
        @endif

        <div class="bg-white rounded-lg shadow p-6">
            <h3 class="font-semibold text-gray-900 mb-4">Report cards</h3>
            @forelse ($cards as $card)
                <p wire:key="card-{{ $card->id }}" class="text-sm py-1"><a href="{{ route('school-erp.report-card', $card) }}" wire:navigate class="text-indigo-600 hover:underline">{{ $card->exam->name }}, class {{ $card->body['class'] }}, {{ $card->body['year'] }}</a>@if ($card->version > 1) (corrected)@endif</p>
            @empty
                <p class="text-sm text-gray-600">No school results are published yet.</p>
            @endforelse
        </div>

        @if ($online->isNotEmpty())
            <div class="bg-white rounded-lg shadow p-6">
                <h3 class="font-semibold text-gray-900 mb-4">Online exams and topic papers</h3>
                @foreach ($online as $a)
                    <p wire:key="online-{{ $a->id }}" class="flex flex-wrap justify-between gap-3 text-sm py-2 border-b last:border-0"><a href="{{ route('competitive-exams.result', $a) }}" wire:navigate class="text-indigo-600 hover:underline">{{ $a->exam->title }}</a>
                        <span class="text-gray-700">{{ (float) $a->marks_awarded }} of {{ (float) $a->marks_available }} marks ({{ $a->percentage() }}%), {{ $a->submitted_at->timezone('Asia/Kolkata')->format('j M Y') }}</span></p>
                @endforeach
                <div class="mt-4">{{ $online->links() }}</div>
            </div>
        @endif

        @if ($leave !== null)
            <div id="leave" class="bg-white rounded-lg shadow p-6 space-y-4">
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
