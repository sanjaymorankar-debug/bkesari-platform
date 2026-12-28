<?php

use App\Models\AuditLog;
use App\Models\FraudFlag;
use App\Models\ParentSchoolRelationship;
use App\Models\School;
use App\Models\SchoolFeedback;
use App\Models\SchoolRatingComponent;
use App\Models\Setting;
use App\Models\StudentSchoolRelationship;
use App\Services\AIAssistService;
use App\Services\ComplaintRouteService;
use App\Services\FeedbackSummaryService;
use App\Services\SchoolQualityIndexService;
use App\Support\FeedbackChoices;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.app')] class extends Component
{
    public School $school;
    /** Point => 1 to 5. Empty until the person chooses. */
    public array $scores = [];

    /** @var list<string> keys of FeedbackChoices */
    public array $ticked = [];

    public string $overallComment = '';

    public function mount(School $school): void
    {
        $this->school = $school;
    }

    private function verifiedRole(): ?string
    {
        $user = Auth::user();

        if ($user->hasRole('parent') && ParentSchoolRelationship::where('user_id', $user->id)
            ->where('school_id', $this->school->id)->where('status', 'verified')->exists()) {
            return 'parent';
        }

        if ($user->hasRole('student') && StudentSchoolRelationship::where('user_id', $user->id)
            ->where('school_id', $this->school->id)->where('status', 'verified')->exists()) {
            return 'student';
        }

        return null;
    }

    public function submit(): void
    {
        $role = $this->verifiedRole();
        abort_unless($role !== null, 403, 'You must be a verified parent or student of this school to rate it.');

        $this->validate([
            'scores' => ['array'],
            'scores.*' => ['nullable', 'integer', 'between:1,5'],
            'ticked' => ['array'],
            'ticked.*' => ['string'],
            'overallComment' => ['nullable', 'string', 'max:2000'],
        ]);
        $known = SchoolRatingComponent::where('is_active', true)->pluck('key')->all();
        $scores = array_map('intval', array_filter(array_intersect_key($this->scores, array_flip($known))));
        $comment = trim($this->overallComment);

        if ($scores === [] && $this->ticked === [] && $comment === '') {
            throw ValidationException::withMessages(['scores' => 'Answer at least one question.']);
        }

        if ($comment !== '' && ($words = ComplaintRouteService::givesAway(Auth::user(), $comment)) !== []) {
            throw ValidationException::withMessages(['overallComment' => 'This could tell people who you are: '.implode(', ', $words).'. Please take it out.']);
        }

        $anonymousRef = Auth::user()->anonymousRefFor($this->school, $role);

        $feedback = FeedbackSummaryService::save(SchoolFeedback::class, ['school_id' => $this->school->id], $anonymousRef, [
            'rater_role' => $role,
            'dimension_scores' => $scores,
            'ticked' => array_values(array_intersect($this->ticked, array_keys(FeedbackChoices::SCHOOL))),
            'overall_comment' => $comment ?: null,
        ]);

        AuditLog::recordAnonymous('school_feedback.submitted', $feedback, [
            'anonymous_ref' => $anonymousRef,
            'school_id' => $this->school->id,
            'rater_role' => $role,
        ]);

        app(SchoolQualityIndexService::class)->recalculate($this->school);
        $this->flagIfSpike();

        $this->redirect(route('feedback.index', ['thanks' => 1]), navigate: true);
    }

    /**
     * Rule-based coordinated-review check (spec section AE) — runs on every
     * submission, advisory only. Never blocks the submission itself.
     */
    private function flagIfSpike(): void
    {
        $windowMinutes = (int) Setting::get('fraud.window_minutes', 10);
        $threshold = (int) Setting::get('fraud.threshold', 5);

        $timestamps = SchoolFeedback::where('school_id', $this->school->id)
            ->where('submitted_at', '>=', now()->subMinutes($windowMinutes * 3))
            ->pluck('submitted_at');

        $spiked = app(AIAssistService::class)->detectFeedbackSpike($timestamps, $windowMinutes, $threshold);

        if ($spiked && ! FraudFlag::where('subject_type', 'school')->where('subject_id', $this->school->id)
            ->where('flag_type', 'feedback_spike')->where('status', 'open')->exists()) {
            FraudFlag::create([
                'flag_type' => 'feedback_spike',
                'subject_type' => 'school',
                'subject_id' => $this->school->id,
                'details' => ['window_minutes' => $windowMinutes, 'threshold' => $threshold, 'detected_at' => now()->toIso8601String()],
                'status' => 'open',
            ]);
        }
    }

    public function with(): array
    {
        return ['components' => SchoolRatingComponent::where('is_active', true)->get()];
    }
}; ?>

<div>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Rate {{ $school->name }}</h2>
    </x-slot>

    <div class="py-8 max-w-2xl mx-auto sm:px-6 lg:px-8">
        <div class="bg-white rounded-lg shadow p-6">
            <p class="text-sm text-gray-600 mb-6">
                Nobody is told who you are. Scores count in the school's public rating. The school reads what people write only after
                at least {{ App\Services\FeedbackSummaryService::ENOUGH }} people have rated. You can change your answer for 30 days.
            </p>

            <form wire:submit="submit" class="space-y-5">
                <x-rating-form :components="$components" :choices="App\Support\FeedbackChoices::SCHOOL" comment="Write about the school (optional)">
                    <a href="{{ route('safeguarding.report', $school) }}" wire:navigate class="underline font-medium">Tell the child safety team</a>.
                </x-rating-form>
                <x-primary-button>Submit Rating</x-primary-button>
            </form>
        </div>
    </div>
</div>
