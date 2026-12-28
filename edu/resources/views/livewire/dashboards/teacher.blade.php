<?php

use App\Models\School;
use App\Models\SchoolClass;
use App\Models\SchoolExam;
use App\Models\SchoolExamPaper;
use App\Models\StudentLeaveRequest;
use App\Models\TeacherEffectivenessScore;
use App\Models\TeacherSchoolRelationship;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\ConsentService;
use App\Services\DevelopmentAccessService;
use App\Services\SchoolErpAccess;
use App\Services\SchoolExamService;
use App\Services\StudentLeaveService;
use App\Services\TimetableService;
use App\Support\Menu;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.app')] class extends Component
{
    public function with(): array
    {
        $user = Auth::user();

        $mySchools = TeacherSchoolRelationship::where('user_id', $user->id)
            ->with('school:id,name,city')->get();

        // Privacy-restricted: only the teacher themself sees this — never
        // public, never the school (spec section AI).
        $myEffectivenessScore = TeacherEffectivenessScore::where('teacher_user_id', $user->id)
            ->latest('calculated_at')->first();

        // Only students whose guardian has switched growth tracking on appear
        // here. A child with consent off is not listed at all — the teacher
        // has no view of them to open, which is the point.
        $consent = app(ConsentService::class);

        $myStudents = User::whereIn('id', app(DevelopmentAccessService::class)->accessibleStudentIds($user))
            ->orderBy('name')
            ->get(['id', 'name'])
            ->filter(fn (User $student): bool => $consent->hasConsent($student->id, 'capability_growth'))
            ->values();

        // The day at the school the menu opens (App\Support\Menu).
        $schoolId = Menu::schoolFor($user, 'teacher');
        $school = $schoolId ? School::find($schoolId) : null;
        $access = app(SchoolErpAccess::class);
        $attendance = app(AttendanceService::class);
        $today = SchoolErpAccess::today();
        $closed = $school ? $attendance->closedReason($school, $today) : null;
        $classes = $school ? $access->classesFor($user, $school->id)->get() : collect();

        // The class teacher takes the register; any of the class's teachers may.
        $unmarked = $closed || ! $school ? collect() : $classes->where('class_teacher_user_id', $user->id)
            ->filter(fn (SchoolClass $c): bool => $attendance->sheet($c, $today) === null && $attendance->roster($c, $today)->isNotEmpty())->values();

        $marks = SchoolExamPaper::where('status', 'draft')
            ->whereHas('exam', fn ($q) => $q->where('status', 'draft')->whereIn('school_class_id', $classes->pluck('id')->all()))
            ->with(['exam.schoolClass', 'subject:id,name'])->get()
            ->filter(fn (SchoolExamPaper $p): bool => app(SchoolExamService::class)->canEnter($user, $p));

        $leaves = app(StudentLeaveService::class);

        return [
            'school' => $school,
            'closed' => $closed,
            'unmarked' => $unmarked,
            'lessons' => $school ? app(TimetableService::class)->forTeacher($user, $school->id)->where('weekday', Carbon::parse($today)->isoWeekday())->sortBy('period')->values() : collect(),
            'marks' => $marks,
            'leaveCount' => $school ? $leaves->visibleTo($user, $school->id)->where('status', 'waiting')->get()->filter(fn (StudentLeaveRequest $l): bool => $leaves->canDecide($user, $l))->count() : 0,
            'toCheck' => SchoolExam::where('status', 'draft')->whereNull('checked_at')->whereIn('school_class_id', $classes->where('class_teacher_user_id', $user->id)->pluck('id')->all())
                ->has('papers')->whereDoesntHave('papers', fn ($q) => $q->where('status', 'draft'))->with('schoolClass')->get(),
            'mySchools' => $mySchools,
            'myEffectivenessScore' => $myEffectivenessScore,
            'myStudents' => $myStudents,
            'firstName' => Str::before(trim($user->name), ' ') ?: $user->name,
            'date' => now('Asia/Kolkata')->locale(app()->getLocale()),
        ];
    }

    public function rendering($view): void
    {
        $view->title(__('Teacher Dashboard'));
    }
}; ?>

<div class="look-home" data-look="work">
    <header class="work-head">
        <p>{{ $date->translatedFormat('l j F') }}</p>
        <h1>{{ __('Namaste, :name', ['name' => $firstName]) }}</h1>
        @foreach ($unmarked as $class)
            <a href="{{ route('school-erp.attendance', ['school' => $school, 'class' => $class->id]) }}" wire:navigate class="work-do"><x-edu-icon name="check" /><span><strong>{{ __('Take attendance') }}</strong>{{ __('Class :grade, not taken yet', ['grade' => $class->label()]) }}</span><x-edu-icon name="arrow-right" /></a>
        @endforeach
        @if ($school && $unmarked->isEmpty())
            <a href="{{ route('school-erp.attendance', $school) }}" wire:navigate class="work-do work-do--calm"><x-edu-icon :name="$closed ? 'sun' : 'check'" /><span><strong>{{ $closed ? __('No school today') : __('Attendance') }}</strong>{{ $closed ? __('No attendance is taken today.') : __('Nothing is waiting for you.') }}</span><x-edu-icon name="arrow-right" /></a>
        @endif
    </header>

    <div class="look-stack">
        <x-new-notices />

        @if ($leaveCount > 0 || $marks->isNotEmpty() || $toCheck->isNotEmpty())
            <section class="look-stack__part" aria-labelledby="waiting-title">
                <h2 id="waiting-title">{{ __('Waiting for you') }}</h2>
                @if ($leaveCount > 0)
                    <a href="{{ route('school-erp.leave', $school) }}" wire:navigate class="look-go look-go--plain"><x-edu-icon name="calendar" /><span><strong>{{ trans_choice(':count leave request|:count leave requests', $leaveCount) }}</strong>{{ __('Families are waiting for your answer') }}</span><x-edu-icon name="arrow-right" /></a>
                @endif
                @foreach ($toCheck as $exam)
                    <a href="{{ route('school-erp.exam', $exam) }}" wire:navigate class="look-go look-go--plain"><x-edu-icon name="shield" /><span><strong>{{ __('Check :exam, class :grade', ['exam' => $exam->name, 'grade' => $exam->schoolClass->label()]) }}</strong>{{ __('Compare names and marks before they go to families') }}</span><x-edu-icon name="arrow-right" /></a>
                @endforeach
                @foreach ($marks as $paper)
                    <a href="{{ route('school-erp.paper', $paper) }}" wire:navigate class="look-go look-go--plain"><x-edu-icon name="pencil" /><span><strong>{{ __(':exam marks, :subject', ['exam' => $paper->exam->name, 'subject' => $paper->subject->name]) }}</strong>{{ __('Class :grade, not sent yet', ['grade' => $paper->exam->schoolClass->label()]) }}</span><x-edu-icon name="arrow-right" /></a>
                @endforeach
            </section>
        @endif

        @if ($school)
            <section class="look-stack__part" aria-labelledby="lessons-title">
                <h2 id="lessons-title">{{ __('Your lessons today') }}</h2>
                @if ($lessons->isEmpty() || $closed)
                    <p class="look-card">{{ $closed ? __('No school today') : __('No lessons to show today') }}</p>
                @else
                    <ol class="look-lessons">
                        @foreach ($lessons as $lesson)
                            <li><span>{{ __('Period :n', ['n' => $lesson->period]) }}</span><strong>{{ $lesson->schoolClass->label() }}</strong><span>{{ $lesson->teaching->subject->name }}@if ($lesson->room), {{ $lesson->room }}@endif</span></li>
                        @endforeach
                    </ol>
                @endif
                <a href="{{ route('school-erp.topics', $school) }}" wire:navigate class="look-go look-go--plain"><x-edu-icon name="check" /><span><strong>{{ __('Today’s chapters') }}</strong>{{ __('Mark a chapter completed: the class gets a paper on it, and you get the report') }}</span><x-edu-icon name="arrow-right" /></a>
            </section>
        @endif

        @foreach ($mySchools->where('status', 'verified')->where('school_id', '!=', $school?->id) as $rel)
            <section class="look-card edu-panel" aria-labelledby="work-title-{{ $rel->school_id }}" wire:key="work-{{ $rel->school_id }}">
                <h2 id="work-title-{{ $rel->school_id }}" class="edu-panel__title">{{ __('My classes at :school', ['school' => $rel->school->name]) }}</h2>
                <div class="edu-actions">
                    <a href="{{ route('school-erp.attendance', $rel->school_id) }}" wire:navigate class="k-btn k-btn--soft">{{ __('Attendance') }}</a>
                    <a href="{{ route('school-erp.exams', $rel->school_id) }}" wire:navigate class="k-btn k-btn--secondary">{{ __('School exams') }}</a>
                    <a href="{{ route('school-erp.timetable', $rel->school_id) }}" wire:navigate class="k-btn k-btn--secondary">{{ __('Timetable') }}</a>
                    <a href="{{ route('school-erp.notices', $rel->school_id) }}" wire:navigate class="k-btn k-btn--secondary">{{ __('Notices') }}</a>
                    <a href="{{ route('school-erp.leave', $rel->school_id) }}" wire:navigate class="k-btn k-btn--secondary">{{ __('Student leave') }}</a>
                </div>
            </section>
        @endforeach

        <section class="look-card edu-panel" aria-labelledby="students-title">
            <h2 id="students-title" class="edu-panel__title">{{ __('Student Growth') }}</h2>
            <p class="edu-panel__intro">
                {{ __('Students whose guardian has agreed to growth tracking. A child whose family has not agreed does not appear here, and no record exists for them.') }}
            </p>
            @if ($myStudents->isEmpty())
                <p class="edu-none">{{ __('No students with growth tracking enabled yet.') }}</p>
            @else
                <ul class="edu-rows" role="list">
                    @foreach ($myStudents as $student)
                        <li wire:key="student-{{ $student->id }}">
                            <span class="edu-rows__main flex items-center gap-3">
                                <span class="k-avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($student->name, 0, 1)) }}</span>
                                <span class="edu-rows__title">{{ $student->name }}</span>
                            </span>
                            <div class="edu-actions">
                                <a href="{{ route('growth.show', $student->id) }}" wire:navigate class="k-btn k-btn--secondary" aria-label="{{ __('View growth record of :name', ['name' => $student->name]) }}">{{ __('View') }}</a>
                                <a href="{{ route('growth.observe', $student->id) }}" wire:navigate class="k-btn k-btn--soft" aria-label="{{ __('Add an observation for :name', ['name' => $student->name]) }}"><x-k-icon name="plus" /> {{ __('Add observation') }}</a>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <section class="look-card edu-panel" aria-labelledby="tei-title">
            <div class="edu-panel__head">
                <h2 id="tei-title">{{ __('My Teacher Effectiveness Index') }}</h2>
                <span class="k-chip k-chip--plain"><x-k-icon name="lock" class="k-icon--sm" /> {{ __('Only you') }}</span>
            </div>
            <p class="edu-panel__intro">{{ __('Private to you — never shown publicly, to the school, or to parents/students. See spec section AI.') }}</p>
            @if ($myEffectivenessScore)
                <div class="edu-tei">
                    <div>
                        <p class="edu-score__value">{{ $myEffectivenessScore->score }}</p>
                        <p class="edu-rows__sub">{{ __(':level confidence', ['level' => __(ucfirst(str_replace('_', ' ', $myEffectivenessScore->confidence)))]) }} &middot; {{ trans_choice(':count response|:count responses', $myEffectivenessScore->response_count) }}</p>
                    </div>
                    <ul class="k-bars edu-bars--grid" role="list">
                        @foreach (($myEffectivenessScore->component_breakdown ?? []) as $key => $dimension)
                            <li>
                                <span class="k-bars__label">{{ $dimension['label'] }}</span>
                                <span class="k-bars__value">{{ $dimension['average'] ?? '—' }}<span class="edu-of">/5</span></span>
                                <span class="k-bars__track" aria-hidden="true"><span class="k-bars__fill" style="--v: {{ isset($dimension['average']) ? round((float) $dimension['average'] / 5 * 100) : 0 }}"></span></span>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @else
                <p class="edu-none">{{ __('Not enough feedback yet to calculate a score.') }}</p>
            @endif
            <p><a href="{{ route('ratings.received') }}" wire:navigate class="k-link-arrow">{{ __('What students say') }} <x-k-icon name="arrow-right" /></a></p>
        </section>

        <section class="look-card edu-panel" aria-labelledby="schools-title">
            <div class="edu-panel__head">
                <h2 id="schools-title">{{ __('My Schools') }}</h2>
                <a href="{{ route('schools.index') }}" wire:navigate class="k-link-arrow">{{ __('Find School') }} <x-k-icon name="arrow-right" /></a>
            </div>
            @if ($mySchools->isEmpty())
                <p class="edu-none">{{ __('No linked school yet. Use "Find School" to link one.') }}</p>
            @else
                <ul class="edu-rows" role="list">
                    @foreach ($mySchools as $rel)
                        <li>
                            <div class="edu-rows__main">
                                <a href="{{ route('schools.show', $rel->school_id) }}" wire:navigate class="edu-rows__title k-link">{{ $rel->school->name }}</a>
                                <p class="edu-rows__sub">{{ $rel->school->city }}</p>
                            </div>
                            <span class="k-chip {{ $rel->status === 'verified' ? 'k-chip--success' : ($rel->status === 'rejected' ? 'k-chip--danger' : 'k-chip--warning') }}">{{ __(ucfirst($rel->status)) }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    </div>
</div>
