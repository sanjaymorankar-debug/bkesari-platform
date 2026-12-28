<?php

use App\Models\AnonymousIdentity;
use App\Models\ClassEnrolment;
use App\Models\School;
use App\Models\StudentSchoolRelationship;
use App\Services\AttendanceService;
use App\Services\ExamAccessService;
use App\Services\SchoolErpAccess;
use App\Services\SchoolExamService;
use App\Services\TimetableService;
use App\Support\Look;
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

        $myRefs = AnonymousIdentity::where('user_id', $user->id)->pluck('anonymous_ref');

        $myComplaints = \App\Models\Complaint::whereIn('anonymous_ref', $myRefs)
            ->with('school:id,name')->latest()->get();

        $mySchools = StudentSchoolRelationship::where('user_id', $user->id)
            ->with('school:id,name,city')->get();

        $openReport = $myComplaints->first(fn ($c) => ! in_array($c->status, ['resolved', 'closed'], true));

        // "Getting started" is about the account, never about the student:
        // the growth framework forbids turning a child's record into a
        // figure (STUDENT_GROWTH_FRAMEWORK.md, rule 1), so the ring counts
        // setup steps and nothing else.
        $steps = [
            ['label' => __('Account created'), 'done' => true],
            ['label' => __('School link requested'), 'done' => $mySchools->isNotEmpty()],
            ['label' => __('School approved your link'), 'done' => $mySchools->contains('status', 'verified')],
        ];
        $stepsDone = collect($steps)->where('done', true)->count();

        $continue = match (true) {
            $mySchools->isEmpty() => ['title' => __('Link your school'), 'text' => __('Your school approves the link, then your growth record and reports open up.'), 'href' => route('onboarding'), 'action' => __('Link my school')],
            ! $mySchools->contains('status', 'verified') => ['title' => __('Waiting for your school'), 'text' => __('Your school has not approved your link yet. You can still look around.'), 'href' => route('schools.index'), 'action' => __('Find a school')],
            $openReport !== null => ['title' => __('Your report :number', ['number' => $openReport->complaint_number]), 'text' => __('Status: :status. See what has happened since.', ['status' => __(ucfirst(str_replace('_', ' ', $openReport->status)))]), 'href' => route('complaints.show', $openReport), 'action' => __('Open report')],
            default => ['title' => __('My growth'), 'text' => __('What you are doing well, and what you are working on this term.'), 'href' => route('growth.show', $user->id), 'action' => __('Open my growth')],
        };

        $look = Look::forStudent($user);
        $schoolId = Menu::schoolFor($user, 'student');
        $school = $schoolId ? School::find($schoolId) : null;
        $class = $school ? app(SchoolErpAccess::class)->currentClass($user->id, $school->id) : null;
        $todayDate = SchoolErpAccess::today();

        return [
            'look' => $look,
            'school' => $school,
            'schoolClass' => $class,
            'verified' => $mySchools->contains('status', 'verified'),
            // The timetable knows periods, not clock times, so nothing here says "now".
            'lessons' => $class ? app(TimetableService::class)->forClass($class)->where('weekday', Carbon::parse($todayDate)->isoWeekday())->sortBy('period')->values() : collect(),
            'closed' => $class ? app(AttendanceService::class)->closedReason($school, $todayDate) : null,
            'papers' => $look === Look::LITTLE ? collect() : app(ExamAccessService::class)->papersFor($user)->whereDoesntHave('attempts', fn ($q) => $q->where('student_user_id', $user->id)->whereNotNull('submitted_at'))->orderByRaw("case when kind = 'topic' then 0 else 1 end")->orderByDesc('published_at')->limit(2)->get()->filter(fn ($p, int $i): bool => $i === 0 || $p->isShort()),
            'card' => $school ? app(SchoolExamService::class)->cardsOf($user->id, $school->id)->first() : null,
            'own' => ! $user->isSchoolMade(),
            'openReport' => $openReport,
            'date' => now('Asia/Kolkata')->locale(app()->getLocale()),
            'schoolRecords' => ClassEnrolment::where('student_user_id', $user->id)->distinct()->pluck('school_id')->all(),
            'myComplaints' => $myComplaints,
            'mySchools' => $mySchools,
            'steps' => $steps,
            'stepsDone' => $stepsDone,
            'continue' => $continue,
            'firstName' => Str::before(trim($user->name), ' ') ?: $user->name,
        ];
    }

    public function rendering($view): void
    {
        $view->title(__('My Dashboard'));
    }
}; ?>

<div class="look-home" data-look="{{ $look }}">
    @include('livewire.dashboards.student.'.$look)

    {{-- What every age has below its own picture of the day. --}}
    <div class="look-stack">
        @if (! $verified || $openReport)
            <section class="look-card" aria-labelledby="continue-title">
                <h2 id="continue-title">{{ $continue['title'] }}</h2>
                <p>{{ $continue['text'] }}</p>
                <a href="{{ $continue['href'] }}" wire:navigate class="look-btn">{{ $continue['action'] }} <x-edu-icon name="arrow-right" /></a>
                @unless ($verified)
                    <ol class="look-steps">
                        @foreach ($steps as $step)
                            <li @class(['is-done' => $step['done']])><x-edu-icon :name="$step['done'] ? 'check' : 'pending'" /><span>{{ $step['label'] }}<span class="k-sr-only">: {{ $step['done'] ? __('done') : __('not yet') }}</span></span></li>
                        @endforeach
                    </ol>
                @endunless
            </section>
        @endif

        <x-new-notices />

        @if ($look !== \App\Support\Look::LITTLE)
            <nav class="look-links" aria-label="{{ __('More for you') }}">
                @if ($own)
                    <a href="{{ route('growth.show', Auth::id()) }}" wire:navigate><x-edu-icon name="sprout" />{{ __('My Growth') }}</a>
                    <a href="{{ route('career.show', Auth::id()) }}" wire:navigate><x-edu-icon name="heart" />{{ __('My Interests') }}</a>
                @endif
                @foreach ($schoolRecords as $schoolId)
                    <a href="{{ route('school-erp.student', [$schoolId, Auth::id()]) }}" wire:navigate><x-edu-icon name="atip" />{{ __('Attendance and results') }}</a>
                @endforeach
                <a href="{{ route('ratings.index') }}" wire:navigate><x-edu-icon name="star" />{{ __('Rate my teachers') }}</a>
                <a href="{{ route('help') }}" wire:navigate><x-edu-icon name="hand" />{{ __('Get help') }}</a>
            </nav>
        @endif

        @if ($myComplaints->isNotEmpty())
            <section class="look-card" aria-labelledby="reports-title">
                <h2 id="reports-title">{{ __('My Reports') }}</h2>
                <ul class="edu-rows" role="list">
                    @foreach ($myComplaints as $complaint)
                        <li class="edu-rows__item--link">
                            <div class="edu-rows__main">
                                <a href="{{ route('complaints.show', $complaint) }}" wire:navigate class="edu-stretch edu-rows__title">{{ $complaint->subject }}</a>
                                <p class="edu-rows__sub">{{ $complaint->complaint_number }} &middot; {{ $complaint->created_at->format('j M Y') }}</p>
                            </div>
                            <x-complaint-status :status="$complaint->status" />
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        @foreach ($mySchools->where('status', '!=', 'verified') as $rel)
            <p class="look-note">{{ $rel->school->name }}: {{ __(ucfirst($rel->status)) }}</p>
        @endforeach
    </div>
</div>
