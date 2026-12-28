<?php

use App\Models\AnonymousIdentity;
use App\Models\AttendanceMark;
use App\Models\ClassEnrolment;
use App\Models\ConsentRecord;
use App\Models\GrowthGoal;
use App\Models\GrowthPlan;
use App\Models\HealthFollowup;
use App\Models\ParentSchoolRelationship;
use App\Models\User;
use App\Services\ConsentService;
use App\Services\DevelopmentAccessService;
use App\Services\SchoolErpAccess;
use App\Services\SchoolExamService;
use App\Support\Look;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.app')] class extends Component
{
    /** Class, today's mark and the newest report card, from the school the child is in a class at. */
    private function schoolDay(User $child, Collection $schoolIds): array
    {
        $enrolment = ClassEnrolment::where('student_user_id', $child->id)->whereIn('school_id', $schoolIds)->whereNull('ended_on')->with('schoolClass')->first();
        $mark = $enrolment === null ? null : AttendanceMark::where('student_user_id', $child->id)
            ->whereHas('sheet', fn ($q) => $q->where('school_class_id', $enrolment->school_class_id)->whereDate('day', SchoolErpAccess::today()))->value('mark');

        return [
            'look' => Look::forStudent($child),
            'class' => $enrolment?->schoolClass->label(),
            'class_id' => $enrolment?->school_class_id,
            'school_id' => $enrolment?->school_id,
            'mark' => $mark,
            'card' => $enrolment === null ? null : app(SchoolExamService::class)->cardsOf($child->id, $enrolment->school_id)->first(),
        ];
    }

    public function with(): array
    {
        $user = Auth::user();

        $myRefs = AnonymousIdentity::where('user_id', $user->id)->pluck('anonymous_ref');

        $myComplaints = \App\Models\Complaint::whereIn('anonymous_ref', $myRefs)
            ->with('school:id,name')->latest()->get();

        $mySchools = ParentSchoolRelationship::where('user_id', $user->id)
            ->with('school:id,name,city')->get();

        // Children this parent is verified for, with whether growth data is
        // switched on — the consent state is shown here rather than hidden,
        // so a parent always knows what is and isn't being collected.
        $consent = app(ConsentService::class);

        $myChildren = User::whereIn('id', app(DevelopmentAccessService::class)->guardianChildIds($user))
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (User $child): array => [
                'id' => $child->id,
                'name' => $child->name,
                'growth_consent' => $growth = $consent->hasConsent($child->id, 'capability_growth'),
                // This term's goals and where each one stands: what the
                // growth record itself shows a guardian, from the latest plan
                // shared with them. Statuses only, never a figure: the
                // framework forbids adding a child's record up into a score.
                'goals' => $growth
                    ? (GrowthPlan::where('student_user_id', $child->id)
                        ->whereNotNull('shared_with_parent_at')
                        ->with('goals')
                        ->latest('academic_term')
                        ->first()?->goals ?? collect())
                        ->map(fn (GrowthGoal $goal): array => [
                            'statement' => $goal->goal_statement,
                            'status' => $goal->status,
                            'label' => __($goal->statusLabel()),
                        ])->all()
                    : [],
                'never_asked' => ! ConsentRecord::where('student_user_id', $child->id)->exists(),
                ...$this->schoolDay($child, $mySchools->where('status', 'verified')->where('student_user_id', $child->id)->pluck('school_id')),
                'health_consent' => $consent->hasConsent($child->id, 'physical_health'),
                // Schools where this parent is the child's guardian and the child is, or was, in a class.
                'school_records' => ClassEnrolment::where('student_user_id', $child->id)
                    ->whereIn('school_id', $mySchools->where('status', 'verified')->where('student_user_id', $child->id)->pluck('school_id'))
                    ->distinct()->pluck('school_id')->all(),
                // Open follow-ups are surfaced on the dashboard rather than
                // only inside the record: a screening finding nobody acted on
                // is exactly what a parent needs pushed at them.
                'open_followups' => HealthFollowup::where('student_user_id', $child->id)
                    ->whereNotIn('status', ['completed', 'closed'])->count(),
            ]);

        // One next step, and with it the screen's one primary action: what
        // this parent most needs to do now, in the order the platform
        // unlocks things (link a school, wait for it, follow a complaint).
        $openComplaint = $myComplaints->first(fn ($c) => ! in_array($c->status, ['resolved', 'closed'], true));
        $next = match (true) {
            $mySchools->isEmpty() => ['title' => __('Link your school'), 'text' => __('Your school approves the link. Then you can rate it, raise a concern and, with your consent, follow your child’s growth.'), 'href' => route('onboarding'), 'action' => __('Link my school')],
            ! $mySchools->contains('status', 'verified') => ['title' => __('Waiting for your school'), 'text' => __('Your school has not approved your link yet. You can still look around.'), 'href' => route('schools.index'), 'action' => __('Find a school')],
            $openComplaint !== null => ['title' => __('Your complaint :number', ['number' => $openComplaint->complaint_number]), 'text' => __('Status: :status. See what has happened since.', ['status' => __(ucfirst(str_replace('_', ' ', $openComplaint->status)))]), 'href' => route('complaints.show', $openComplaint), 'action' => __('Open complaint')],
            default => ['title' => __('Something not right at school?'), 'text' => __('It goes to the government officers, with a copy to the central vigilance team. Nobody sees your name.'), 'href' => route('complaints.create'), 'action' => __('Report a problem')],
        };

        // What needs an answer from this parent, most pressing first. A
        // complaint is here only when it waits for them.
        $needs = collect();

        if ($mySchools->isEmpty() || ! $mySchools->contains('status', 'verified')) {
            $needs->push(['icon' => 'school', ...$next]);
        }

        foreach ($myComplaints->whereIn('status', ['action_taken', 'school_responded']) as $complaint) {
            $needs->push(['icon' => 'chat', 'title' => __('Has the school solved this?'), 'text' => $complaint->subject, 'href' => route('complaints.show', $complaint), 'action' => __('Read and answer')]);
        }

        foreach ($myChildren as $child) {
            if ($child['open_followups'] > 0 && $child['health_consent']) {
                $needs->push(['icon' => 'heart', 'title' => $child['name'], 'text' => trans_choice(':count health follow-up still open.|:count health follow-ups still open.', $child['open_followups']), 'href' => route('health.show', $child['id']), 'action' => __('Health record')]);
            }
        }

        // One page answers for every child, so it is one thing to do.
        $unasked = $myChildren->where('never_asked', true)->pluck('name');

        if ($unasked->isNotEmpty()) {
            $needs->push(['icon' => 'shield', 'title' => __('What may the school keep about :name?', ['name' => $unasked->join(', ')]), 'text' => __('Nothing is saved unless you say yes. You can change your mind later.'), 'href' => route('consent.manage'), 'action' => __('Read and answer')]);
        }

        return [
            'needs' => $needs,
            'openComplaint' => $openComplaint,
            'myComplaints' => $myComplaints,
            'mySchools' => $mySchools,
            'myChildren' => $myChildren,
            'firstName' => Str::before(trim($user->name), ' ') ?: $user->name,
        ];
    }

    public function rendering($view): void
    {
        $view->title(__('Parent Dashboard'));
    }
}; ?>

<div class="look-home" data-look="family">
    <header class="look-hello"><div>
        <h1>{{ __('Namaste, :name', ['name' => $firstName]) }}</h1>
        <p>{{ $needs->isEmpty() ? __('Nothing needs you now') : trans_choice(':count thing needs you|:count things need you', $needs->count()) }}</p>
    </div></header>

    <div class="look-stack">
        @foreach ($needs as $need)
            <section class="look-need" wire:key="need-{{ $loop->index }}">
                <x-edu-icon :name="$need['icon']" />
                <div><h2>{{ $need['title'] }}</h2><p>{{ $need['text'] }}</p></div>
                <a href="{{ $need['href'] }}" wire:navigate class="look-btn">{{ $need['action'] }}</a>
            </section>
        @endforeach

        <x-new-notices />

        <section id="children" aria-labelledby="children-title" class="look-stack__part">
            <div class="look-bar-head"><h2 id="children-title">{{ __('My Children') }}</h2><a href="{{ route('consent.manage') }}" wire:navigate>{{ __('Consent settings') }}</a></div>
            @if ($myChildren->isEmpty())
                <div class="look-card"><p>{{ __('No child linked to your account yet. Once a school verifies your link to your child, their growth record appears here.') }}</p></div>
            @else
                <ul class="look-children" role="list">
                    @foreach ($myChildren as $child)
                        <li class="look-card" wire:key="child-{{ $child['id'] }}">
                            <div class="look-child">
                                {{-- The badge wears the colours of the child's own home screen. --}}
                                <span class="look-child__badge" data-look="{{ $child['look'] }}" aria-hidden="true">{{ mb_strtoupper(mb_substr($child['name'], 0, 1)) }}</span>
                                <div><h3>{{ $child['name'] }}</h3>@if ($child['class'])<p>{{ __('Class :grade', ['grade' => $child['class']]) }}</p>@endif</div>
                                @if ($child['mark'])
                                    <p class="look-child__mark {{ $child['mark'] === 'absent' ? 'look-child__mark--absent' : '' }}"><x-edu-icon :name="['present' => 'check', 'late' => 'clock', 'absent' => 'close', 'leave' => 'calendar'][$child['mark']]" />{{ ['present' => __('Present today'), 'late' => __('Late today'), 'absent' => __('Absent today'), 'leave' => __('On leave today')][$child['mark']] }}</p>
                                @endif
                            </div>
                            @if ($child['card'])
                                <a href="{{ route('school-erp.report-card', $child['card']) }}" wire:navigate class="look-line">{{ __(':exam report card', ['exam' => $child['card']->exam->name]) }}<x-edu-icon name="arrow-right" /></a>
                            @endif
                            <div class="look-actions">
                                @if ($child['school_id'])
                                    <a href="{{ route('school-erp.student', [$child['school_id'], $child['id']]) }}#leave" class="look-soft" aria-label="{{ __('Ask for leave for :name', ['name' => $child['name']]) }}">{{ __('Ask for leave') }}</a>
                                    <a href="{{ route('school-erp.timetable', ['school' => $child['school_id'], 'class' => $child['class_id']]) }}" wire:navigate class="look-soft" aria-label="{{ __('Timetable of :name', ['name' => $child['name']]) }}">{{ __('Timetable') }}</a>
                                @endif
                                @foreach ($child['school_records'] as $schoolId)
                                    <a href="{{ route('school-erp.student', [$schoolId, $child['id']]) }}" wire:navigate class="look-soft" aria-label="{{ __('School record of :name', ['name' => $child['name']]) }}">{{ __('School record') }}</a>
                                @endforeach
                                @if ($child['growth_consent'])
                                    <a href="{{ route('growth.show', $child['id']) }}" wire:navigate class="look-soft" aria-label="{{ __('View growth record of :name', ['name' => $child['name']]) }}">{{ __('View growth') }}</a>
                                @endif
                                @if ($child['health_consent'])
                                    <a href="{{ route('health.show', $child['id']) }}" wire:navigate class="look-soft" aria-label="{{ __('Health record of :name', ['name' => $child['name']]) }}">{{ __('Health record') }}</a>
                                @endif
                            </div>
                            @unless ($child['growth_consent'])
                                <p class="look-note">{{ __('Growth tracking is off — nothing is being collected.') }}</p>
                            @endunless
                            @if ($child['growth_consent'])
                                <div class="edu-goals">
                                    @if (count($child['goals']))
                                        <h4>{{ __('This term’s goals') }}</h4>
                                        <ul role="list">
                                            @foreach ($child['goals'] as $goal)
                                                <li>
                                                    <span>{{ $goal['statement'] }}</span>
                                                    <span class="k-chip {{ match ($goal['status']) { 'achieved' => 'k-chip--success', 'in_progress' => 'k-chip--info', 'continuing' => 'k-chip--warning', default => '' } }}">{{ $goal['label'] }}</span>
                                                </li>
                                            @endforeach
                                        </ul>
                                    @else
                                        <p class="edu-none">{{ __('No growth plan has been shared with you yet this term.') }}</p>
                                    @endif
                                </div>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <section class="look-card" aria-labelledby="complaints-title">
            <div class="look-bar-head"><h2 id="complaints-title">{{ __('My Complaints') }}</h2><a href="{{ route('complaints.create') }}" wire:navigate>{{ __('Report a problem') }}</a></div>
            <p>{{ __('It goes to the government officers, with a copy to the central vigilance team. Nobody sees your name.') }}</p>
            @if ($openComplaint)
                <p><strong>{{ $openComplaint->subject }}.</strong> {{ __('Status: :status. See what has happened since.', ['status' => __(ucfirst(str_replace('_', ' ', $openComplaint->status)))]) }}</p>
            @endif
            @if ($myComplaints->isEmpty())
                <p class="edu-none">{{ __("You haven't submitted any complaints.") }}</p>
            @else
                <ul class="edu-rows" role="list">
                    @foreach ($myComplaints as $complaint)
                        <li class="edu-rows__item--link">
                            <div class="edu-rows__main">
                                <a href="{{ route('complaints.show', $complaint) }}" wire:navigate class="edu-stretch edu-rows__title">{{ $complaint->subject }}</a>
                                <p class="edu-rows__sub">{{ $complaint->complaint_number }} &middot; {{ $complaint->school?->name }} &middot; {{ $complaint->created_at->format('j M Y') }}</p>
                            </div>
                            <x-complaint-status :status="$complaint->status" />
                        </li>
                    @endforeach
                </ul>
            @endif
            <p class="look-note">{{ __('Facing pressure or unfair treatment after raising a concern? Report it separately; it is reviewed first.') }} <a href="{{ route('retaliation.create') }}" wire:navigate>{{ __('Report Retaliation') }}</a></p>
        </section>

        @if ($mySchools->contains('status', 'verified'))
            <a href="{{ route('ratings.index') }}" wire:navigate class="look-go look-go--plain"><x-edu-icon name="star" /><span><strong>{{ __('Rate teachers and school') }}</strong>{{ __('Your name is not kept with it') }}</span><x-edu-icon name="arrow-right" /></a>
        @endif

        <section class="look-card" aria-labelledby="schools-title">
            <div class="look-bar-head"><h2 id="schools-title">{{ __('My Schools') }}</h2><a href="{{ route('schools.index') }}" wire:navigate>{{ __('Find School') }}</a></div>
                @if ($mySchools->isEmpty())
                    <p class="edu-none">{{ __('No linked schools yet. Use "Find School" to link one.') }}</p>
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
