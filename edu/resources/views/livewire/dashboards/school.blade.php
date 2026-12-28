<?php

use App\Models\AttendanceSheet;
use App\Models\ClassEnrolment;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\SchoolExam;
use App\Models\SchoolMarkCorrection;
use App\Models\StudentLeaveRequest;
use App\Services\AttendanceService;
use App\Services\SchoolErpAccess;
use App\Services\StudentLeaveService;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use App\Livewire\Concerns\SendsMailSafely;
use App\Mail\SchoolInvitationMail;
use App\Models\AuditLog;
use App\Models\Invitation;
use App\Models\ParentSchoolRelationship;
use App\Models\SchoolStaff;
use App\Models\StudentSchoolRelationship;
use App\Models\TeacherSchoolRelationship;
use App\Notifications\RelationshipApproved;
use App\Rules\NotReservedEmail;
use App\Services\EmailSignIn;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.app')] class extends Component
{
    use SendsMailSafely;

    public string $inviteEmail = '';
    public string $inviteRole = 'parent';
    public string $inviteStudentName = '';
    public ?string $inviteLink = null;

    /** The box that finds a student in a class by name. */
    public string $find = '';

    /**
     * A school-initiated invite is pre-trusted — the resulting relationship
     * is created 'verified' on acceptance, no separate approval step (the
     * invite itself is the vetting). Link shown on-screen since this
     * environment has no real mail sending.
     */
    public function sendInvite(): void
    {
        $school = $this->myFirstSchool();
        abort_unless($school, 404);

        $validated = $this->validate([
            'inviteEmail' => ['required', 'email', 'max:255', new NotReservedEmail],
            'inviteRole' => ['required', 'in:parent,student,teacher'],
            'inviteStudentName' => ['nullable', 'string', 'max:255'],
        ]);

        // A school-initiated invite is pre-trusted: accepting it creates the
        // relationship already `verified`, with no approval step. Inviting
        // your own address would therefore be the same self-grant the
        // approval queue refuses, by a different door. Blocked here for a
        // clear message, and again in the acceptance itself, which is where
        // the standing is actually minted.
        // Lowercased the way PostgreSQL's citext does (`EmailSignIn::normalize`,
        // the same mapping `BuiltinAdmins::isReservedEmail` needs), not with
        // `strcasecmp`: that only folds ASCII, so a dotted capital I would
        // slip an address the database considers your own past the guard.
        if (EmailSignIn::normalize($validated['inviteEmail']) === EmailSignIn::normalize((string) Auth::user()->email)) {
            $this->addError('inviteEmail', 'You cannot invite your own address — another member of staff has to decide your own link to this school.');

            return;
        }

        $invitation = Invitation::create([
            'school_id' => $school->id,
            'invited_by_user_id' => Auth::id(),
            'email' => $validated['inviteEmail'],
            'role' => $validated['inviteRole'],
            'student_name' => $validated['inviteStudentName'] ?: null,
            'token' => Invitation::generateToken(),
            'status' => 'pending',
        ]);

        AuditLog::record('invitation.created', Auth::id(), $invitation, [
            'school_id' => $school->id,
            'role' => $invitation->role,
            'email' => $invitation->email,
        ]);

        $this->inviteLink = route('invitations.show', $invitation->token);
        $this->tryMail($invitation->email, fn () => new SchoolInvitationMail($invitation->load('school'), $this->inviteLink));

        $this->inviteEmail = '';
        $this->inviteStudentName = '';
    }

    public function revokeInvite(int $id): void
    {
        $invitation = Invitation::findOrFail($id);
        $mySchoolIds = SchoolStaff::where('user_id', Auth::id())->pluck('school_id');
        abort_unless($mySchoolIds->contains($invitation->school_id), 403);

        $invitation->update(['status' => 'revoked']);

        AuditLog::record('invitation.revoked', Auth::id(), $invitation, [
            'school_id' => $invitation->school_id,
            'role' => $invitation->role,
        ]);
    }

    private function myFirstSchool()
    {
        $schoolIds = SchoolStaff::where('user_id', Auth::id())->pluck('school_id');

        return \App\Models\School::whereIn('id', $schoolIds)->first();
    }

    public function approveParent(int $id): void
    {
        $this->decide(ParentSchoolRelationship::findOrFail($id), 'parent', 'verified');
    }

    public function rejectParent(int $id): void
    {
        $this->decide(ParentSchoolRelationship::findOrFail($id), 'parent', 'rejected');
    }

    public function approveStudent(int $id): void
    {
        $this->decide(StudentSchoolRelationship::findOrFail($id), 'student', 'verified');
    }

    public function rejectStudent(int $id): void
    {
        $this->decide(StudentSchoolRelationship::findOrFail($id), 'student', 'rejected');
    }

    public function approveTeacher(int $id): void
    {
        $this->decide(TeacherSchoolRelationship::findOrFail($id), 'teacher', 'verified');
    }

    public function rejectTeacher(int $id): void
    {
        $this->decide(TeacherSchoolRelationship::findOrFail($id), 'teacher', 'rejected');
    }

    /**
     * The one path all six approve/reject buttons go through, so the
     * jurisdiction check, the attribution, the audit entry and the
     * notification can't drift apart between roles — which is how the
     * rejections ended up with no record of who made them.
     */
    private function decide(
        ParentSchoolRelationship|StudentSchoolRelationship|TeacherSchoolRelationship $relationship,
        string $role,
        string $status
    ): void {
        $relationship = $this->authorizeRelationship($relationship);
        $relationship->recordDecision($status, Auth::user());

        AuditLog::record('relationship.'.($status === 'verified' ? 'approved' : 'rejected'), Auth::id(), $relationship, [
            'role' => $role,
            'school_id' => $relationship->school_id,
            'subject_user_id' => $relationship->user_id,
        ]);

        if ($status === 'verified') {
            $relationship->user?->notify(new RelationshipApproved($relationship->school, $role));
        }
    }

    /**
     * Every approve/reject action re-checks the relationship's school_id
     * against this admin's own school_staff assignment — a school admin
     * must never be able to approve a link for a different school.
     */
    private function authorizeRelationship(ParentSchoolRelationship|StudentSchoolRelationship|TeacherSchoolRelationship $relationship): ParentSchoolRelationship|StudentSchoolRelationship|TeacherSchoolRelationship
    {
        $mySchoolIds = SchoolStaff::where('user_id', Auth::id())->pluck('school_id');
        abort_unless($mySchoolIds->contains($relationship->school_id), 403);

        // And never your own request. A member of staff whose own child
        // attends the school they work at files this link like any other
        // parent, but approving it themselves is the self-grant that unlocks
        // everything else: verified standing here is what lets someone file
        // anonymous complaints, feedback, teacher ratings and safeguarding
        // reports about this school. Every dual-role refusal elsewhere in the
        // platform (ComplaintPolicy's respond/review, the appeal screen's
        // canReview, SafeguardingService::canView) assumes that standing was
        // granted by somebody else. A colleague decides it instead.
        abort_if($relationship->user_id === Auth::id(), 403, 'Another member of staff has to decide your own request to link this school.');

        return $relationship;
    }

    /** Attendance so far today, and what waits for the office in the school ERP. */
    private function officeDay(School $school): array
    {
        $attendance = app(AttendanceService::class);
        $today = SchoolErpAccess::today();
        $year = $school->years()->where('is_current', true)->first();
        $classes = $year ? $year->classes()->with('classTeacher:id,name')->withCount(['enrolments' => fn ($q) => $q->whereNull('ended_on')])->get()
            ->sort(fn (SchoolClass $a, SchoolClass $b): int => strnatcasecmp($a->label(), $b->label()))->values() : collect();
        $sheets = AttendanceSheet::whereIn('school_class_id', $classes->pluck('id')->all())->whereDate('day', $today)
            ->withCount(['marks as here' => fn ($q) => $q->whereIn('mark', ['present', 'late']), 'marks as marked'])->get()->keyBy('school_class_id');
        $leaves = app(StudentLeaveService::class);
        $inSchool = fn ($q) => $q->where('school_id', $school->id);

        return [
            'year' => $year,
            'closed' => $attendance->closedReason($school, $today),
            'classes' => $classes->where('enrolments_count', '>', 0)->values(),
            'sheets' => $sheets,
            'leaveCount' => $leaves->visibleTo(Auth::user(), $school->id)->where('status', 'waiting')->get()->filter(fn (StudentLeaveRequest $l): bool => $leaves->canDecide(Auth::user(), $l))->count(),
            'corrections' => SchoolMarkCorrection::where('status', 'waiting')->where('asked_by_user_id', '!=', Auth::id())->whereHas('paper.exam.schoolClass', $inSchool)->count(),
            'readyExams' => SchoolExam::where('status', 'draft')->whereNotNull('checked_at')->whereHas('schoolClass', $inSchool)->with('schoolClass')->get(),
            // From three months before the year ends.
            'planYear' => $year && $today >= $year->ends_on->copy()->subMonths(3)->toDateString(),
            'found' => $this->findStudents($school),
        ];
    }

    private function findStudents(School $school): Collection
    {
        $name = trim($this->find);

        return mb_strlen($name) < 2 ? collect() : ClassEnrolment::where('school_id', $school->id)->whereNull('ended_on')
            ->whereHas('student', fn ($q) => $q->whereLike('name', '%'.addcslashes($name, '%_\\').'%'))
            ->with(['student:id,name', 'schoolClass'])->limit(8)->get();
    }

    public function with(): array
    {
        $schoolIds = SchoolStaff::where('user_id', Auth::id())->pluck('school_id');
        $school = \App\Models\School::whereIn('id', $schoolIds)->with('latestQualityScore')->first();

        $complaints = $school
            ? $school->complaints()->where('hidden_from_school', false)->with('category:id,name')->latest()->limit(20)->get()
            : collect();

        $stats = [
            'open' => $complaints->whereNotIn('status', ['resolved', 'closed'])->count(),
            'overdue' => $complaints->where('status', 'submitted')->where('created_at', '<', now()->subDays(7))->count(),
            'resolved' => $complaints->whereIn('status', ['resolved', 'closed'])->count(),
        ];

        $pendingParents = $school ? ParentSchoolRelationship::where('school_id', $school->id)->where('status', 'pending')->with(['user:id,name', 'student:id,name'])->get() : collect();
        $pendingStudents = $school ? StudentSchoolRelationship::where('school_id', $school->id)->where('status', 'pending')->with('user:id,name')->get() : collect();
        $pendingTeachers = $school ? TeacherSchoolRelationship::where('school_id', $school->id)->where('status', 'pending')->with('user:id,name')->get() : collect();

        $sentInvitations = $school ? Invitation::where('school_id', $school->id)->latest()->limit(10)->get() : collect();

        $office = $school ? $this->officeDay($school) : [];
        $firstName = Str::before(trim(Auth::user()->name), ' ') ?: Auth::user()->name;
        $date = now('Asia/Kolkata')->locale(app()->getLocale());

        return $office + compact('firstName', 'date', 'school', 'complaints', 'stats', 'pendingParents', 'pendingStudents', 'pendingTeachers', 'sentInvitations');
    }

    public function rendering($view): void
    {
        $view->title(__('School Dashboard'));
    }
}; ?>

<div class="look-home" data-look="work">
    <header class="look-hello look-hello--office">
        <div>
            <p>{{ $date->translatedFormat('l j F') }}</p>
            <h1>{{ __('Namaste, :name', ['name' => $firstName]) }}</h1>
            @if ($school)
                <p>{{ $school->name }} <span class="k-chip {{ $school->recognition_status === 'verified' ? 'k-chip--success' : 'k-chip--warning' }}">{{ __(ucfirst(str_replace('_', ' ', $school->recognition_status))) }}</span></p>
            @endif
        </div>
        @if ($school)
            <div class="office-tools">
                <div class="office-find">
                    <label for="find" class="k-sr-only">{{ __('Find a student') }}</label>
                    <input type="search" id="find" wire:model.live.debounce.300ms="find" class="k-input" placeholder="{{ __('Find a student') }}" autocomplete="off" maxlength="100">
                    @if (mb_strlen(trim($find)) >= 2)
                        <ul role="list" aria-live="polite">
                            @forelse ($found as $e)
                                <li wire:key="found-{{ $e->id }}"><a href="{{ route('school-erp.student', [$school, $e->student_user_id]) }}" wire:navigate>{{ $e->student->name }}<span>{{ __('Class :grade', ['grade' => $e->schoolClass->label()]) }}</span></a></li>
                            @empty
                                <li><p>{{ __('No student of that name is in a class.') }}</p></li>
                            @endforelse
                        </ul>
                    @endif
                </div>
                <a href="{{ route('school-erp.classes', $school) }}" wire:navigate class="look-btn"><x-edu-icon name="users" /> {{ __('Classes and students') }}</a>
            </div>
        @endif
    </header>

    <div class="look-stack">
        <x-new-notices />
        @if (! $school)
            <div class="k-card k-empty">
                <span class="k-picon k-picon--lg"><x-k-icon name="school" /></span>
                <h2 class="edu-empty-title">{{ __('No school is linked to your account yet.') }}</h2>
                <p>{{ __('Register your school, or ask the person who registered it to add you as staff.') }}</p>
                <a href="{{ route('schools.register') }}" wire:navigate class="k-btn">{{ __('Register a School') }}</a>
            </div>
        @else
            @if ($school->recognition_status !== 'verified')
                <div class="k-banner k-banner--warning" role="status">
                    <x-k-icon name="pending" />
                    <p>{{ __('This school is not verified yet, so it won’t appear in public search or ratings until a District or State Officer verifies it. You can still manage its profile and respond to complaints in the meantime.') }}</p>
                </div>
            @endif

            @php
                $pendingTotal = $pendingParents->count() + $pendingStudents->count() + $pendingTeachers->count();
                $waiting = array_filter([
                    $stats['overdue'] > 0 ? ['alert', trans_choice(':count complaint has waited more than 7 days|:count complaints have waited more than 7 days', $stats['overdue']), __('Families have had no answer yet'), '#complaints', __('Reply')] : null,
                    $pendingTotal > 0 ? ['users', trans_choice(':count person wants to join the school|:count people want to join the school', $pendingTotal), __('Check that they belong here'), '#approvals', __('Check')] : null,
                    $leaveCount > 0 ? ['calendar', trans_choice(':count leave request|:count leave requests', $leaveCount), __('Families are waiting for your answer'), route('school-erp.leave', $school), __('Decide')] : null,
                    $corrections > 0 ? ['repeat', trans_choice(':count marks correction|:count marks corrections', $corrections), __('Asked for by a teacher'), route('school-erp.exams', $school), __('Decide')] : null,
                    ...$readyExams->map(fn ($exam) => ['pencil', __(':exam, class :grade is ready', ['exam' => $exam->name, 'grade' => $exam->schoolClass->label()]), __('Every subject is sent and the class teacher has checked it'), route('school-erp.exam', $exam), __('Publish')]),
                ]);
            @endphp
            <div class="office-split">
                <section class="look-card" aria-labelledby="waiting-title">
                    <h2 id="waiting-title">{{ __('Waiting for you') }}</h2>
                    @if ($waiting === [])
                        <p>{{ __('Nothing is waiting for you.') }}</p>
                    @else
                        <ul class="office-waiting" role="list">
                            @foreach ($waiting as [$icon, $title, $text, $href, $action])
                                <li><x-edu-icon :name="$icon" /><div><strong>{{ $title }}</strong><span>{{ $text }}</span></div><a href="{{ $href }}" class="look-outline" aria-label="{{ $action }}: {{ $title }}">{{ $action }}</a></li>
                            @endforeach
                        </ul>
                    @endif
                </section>

                <section class="look-card" aria-labelledby="attendance-title">
                    <h2 id="attendance-title">{{ __('Attendance today') }}</h2>
                    @if ($closed)
                        <p>{{ __('No school today') }}</p>
                    @elseif ($classes->isEmpty())
                        <p>{{ __('No student is in a class yet.') }} <a href="{{ route('school-erp.classes', $school) }}" wire:navigate>{{ __('Set up classes') }}</a></p>
                    @else
                        <table class="office-table">
                            <thead><tr><th scope="col">{{ __('Class') }}</th><th scope="col">{{ __('Class teacher') }}</th><th scope="col">{{ __('In school') }}</th></tr></thead>
                            <tbody>
                                @foreach ($classes as $class)
                                    @php $sheet = $sheets->get($class->id); @endphp
                                    <tr wire:key="today-{{ $class->id }}">
                                        <th scope="row"><a href="{{ route('school-erp.attendance', ['school' => $school, 'class' => $class->id]) }}" wire:navigate>{{ $class->label() }}</a></th>
                                        <td>{{ $class->classTeacher?->name ?? __('Not chosen') }}</td>
                                        <td>@if ($sheet){{ __(':here of :all', ['here' => $sheet->here, 'all' => $sheet->marked]) }}@else<strong>{{ __('Not taken') }}</strong>@endif</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                </section>
            </div>

            @if ($planYear)
                <section class="look-need" aria-labelledby="year-title">
                    <x-edu-icon name="calendar" />
                    <div><h2 id="year-title">{{ __('The school year ends on :day', ['day' => $year->ends_on->translatedFormat('j F')]) }}</h2><p>{{ __('Copy the classes, then plan where each student goes.') }}</p></div>
                    <a href="{{ route('school-erp.new-year', $school) }}" wire:navigate class="look-btn">{{ __('Plan the new year') }}</a>
                </section>
            @endif

            <section id="approvals" class="look-card edu-panel" aria-labelledby="pending-title">
                <div class="edu-panel__head">
                    <h2 id="pending-title">{{ __('Pending verifications') }}</h2>
                    @if ($pendingTotal > 0)
                        <span class="k-badge" aria-hidden="true">{{ $pendingTotal }}</span>
                        <span class="k-sr-only">{{ trans_choice(':count person waiting|:count people waiting', $pendingTotal) }}</span>
                    @endif
                </div>
                <p class="edu-panel__intro">{{ __('Parents, students and teachers who asked to link their account to this school. Approve only people you can confirm belong here.') }}</p>

                @if ($pendingTotal === 0)
                    <p class="edu-none"><x-k-icon name="check" class="k-icon--sm" /> {{ __('No one is waiting for approval.') }}</p>
                @else
                    <ul class="edu-rows" role="list">
                        @foreach ([['parent', $pendingParents, 'Parent'], ['student', $pendingStudents, 'Student'], ['teacher', $pendingTeachers, 'Teacher']] as [$kind, $list, $label])
                            @foreach ($list as $rel)
                                <li wire:key="pending-{{ $kind }}-{{ $rel->id }}">
                                    <div class="edu-rows__main">
                                        <p class="edu-rows__title">{{ $rel->user->name }}</p>
                                        <p class="edu-rows__sub">
                                            {{ __($label) }}
                                            @if ($kind === 'student' && $rel->class_grade)
                                                &middot; {{ __('Class :grade', ['grade' => $rel->class_grade]) }}
                                            @endif
                                            {{-- Approving opens this child's records to them, so say which child. --}}
                                            @if ($kind === 'parent' && $rel->student)
                                                &middot; {{ __('Child: :name', ['name' => $rel->student->name]) }}
                                            @endif
                                        </p>
                                    </div>
                                    @if ($rel->user_id === auth()->id())
                                        {{-- Your own request: a colleague decides it, so the buttons would only 403. --}}
                                        <p class="edu-rows__sub">{{ __('Your own request — another member of staff has to decide it') }}</p>
                                    @else
                                        <div class="edu-actions">
                                            <button type="button" wire:click="approve{{ ucfirst($kind) }}({{ $rel->id }})" class="k-btn k-btn--soft"
                                                aria-label="{{ __('Approve :name as :role', ['name' => $rel->user->name, 'role' => __($label)]) }}"><x-k-icon name="check" /> {{ __('Approve') }}</button>
                                            <button type="button" wire:click="reject{{ ucfirst($kind) }}({{ $rel->id }})" class="k-btn k-btn--secondary"
                                                aria-label="{{ __('Reject :name as :role', ['name' => $rel->user->name, 'role' => __($label)]) }}">{{ __('Reject') }}</button>
                                        </div>
                                    @endif
                                </li>
                            @endforeach
                        @endforeach
                    </ul>
                @endif
            </section>

            <section id="invite" class="look-card edu-panel" aria-labelledby="invite-title">
                <h2 id="invite-title" class="edu-panel__title">{{ __('Invite a member') }}</h2>
                <p class="edu-panel__intro">{{ __('School-initiated invites are trusted immediately — no separate approval step once accepted.') }}</p>

                @if ($inviteLink)
                    <div class="k-banner k-banner--success" role="status">
                        <x-k-icon name="check" />
                        <div class="min-w-0">
                            <p>{{ __('Invitation created. If the email does not arrive, share this link directly:') }}</p>
                            <p class="font-mono text-sm break-all">{{ $inviteLink }}</p>
                        </div>
                    </div>
                @endif

                <form wire:submit="sendInvite" class="edu-invite" novalidate>
                    <div class="k-field">
                        <x-input-label for="inviteEmail" :value="__('Email')" />
                        <x-text-input wire:model="inviteEmail" id="inviteEmail" type="email" autocomplete="off" />
                        <x-input-error :messages="$errors->get('inviteEmail')" />
                    </div>
                    <div class="k-field">
                        <x-input-label for="inviteRole" :value="__('Role')" />
                        <select wire:model="inviteRole" id="inviteRole" class="k-select">
                            <option value="parent">{{ __('Parent') }}</option>
                            <option value="student">{{ __('Student') }}</option>
                            <option value="teacher">{{ __('Teacher') }}</option>
                        </select>
                    </div>
                    <div class="k-field">
                        <x-input-label for="inviteStudentName" :value="__('For student (optional)')" />
                        <x-text-input wire:model="inviteStudentName" id="inviteStudentName" aria-describedby="inviteStudentName-hint" />
                        <p id="inviteStudentName-hint" class="k-hint">{{ __('The child’s name, when you invite a parent.') }}</p>
                    </div>
                    <div class="edu-invite__submit">
                        <button type="submit" class="k-btn" wire:loading.attr="aria-busy" wire:target="sendInvite"><x-k-icon name="mail" /> {{ __('Send invite') }}</button>
                    </div>
                </form>

                @if ($sentInvitations->isNotEmpty())
                    <h3 class="edu-subhead">{{ __('Recent invitations') }}</h3>
                    <ul class="edu-rows" role="list">
                        @foreach ($sentInvitations as $invite)
                            <li wire:key="invite-{{ $invite->id }}">
                                <div class="edu-rows__main">
                                    <p class="edu-rows__title break-all">{{ $invite->email }}</p>
                                    <p class="edu-rows__sub">{{ __(ucfirst($invite->role)) }}{{ $invite->student_name ? ' · '.$invite->student_name : '' }}</p>
                                </div>
                                <div class="edu-actions">
                                    <span class="k-chip {{ $invite->status === 'accepted' ? 'k-chip--success' : ($invite->status === 'revoked' ? '' : 'k-chip--warning') }}">{{ __(ucfirst($invite->status)) }}</span>
                                    @if ($invite->status === 'pending')
                                        <button type="button" wire:click="revokeInvite({{ $invite->id }})" class="k-btn k-btn--ghost"
                                            aria-label="{{ __('Revoke the invitation to :email', ['email' => $invite->email]) }}">{{ __('Revoke') }}</button>
                                    @endif
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>

            <section id="complaints" class="look-card edu-panel" aria-labelledby="complaints-title">
                <h2 id="complaints-title" class="edu-panel__title">{{ __('Complaints') }}</h2>
                <p class="edu-panel__intro">{{ __('The 20 most recent. You see what was raised, never who raised it.') }}</p>
                @if ($complaints->isEmpty())
                    <p class="edu-none">{{ __('No complaints yet.') }}</p>
                @else
                    <ul class="edu-rows" role="list">
                        @foreach ($complaints as $complaint)
                            <li class="edu-rows__item--link">
                                <div class="edu-rows__main">
                                    <a href="{{ route('complaints.show', $complaint) }}" wire:navigate class="edu-stretch edu-rows__title">{{ $complaint->category->name }}</a>
                                    <p class="edu-rows__sub">{{ $complaint->complaint_number }} &middot; {{ $complaint->created_at->format('j M Y') }}</p>
                                </div>
                                <x-complaint-status :status="$complaint->status" />
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
            <section class="look-card" aria-labelledby="page-title">
                <h2 id="page-title">{{ __('What families see') }}</h2>
                <p>{{ __('School Quality Index') }}: <strong>{{ $school->latestQualityScore?->score ?? '—' }}</strong></p>
                <div class="look-actions">
                    <a href="{{ route('schools.show', $school) }}" wire:navigate class="look-soft">{{ __('View public profile') }}</a>
                    <a href="{{ route('improvement.show', $school) }}" wire:navigate class="look-soft">{{ __('Improvement over time') }}</a>
                </div>
            </section>
        @endif
    </div>
</div>
