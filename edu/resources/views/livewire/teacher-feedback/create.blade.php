<?php

use App\Models\AuditLog;
use App\Models\FraudFlag;
use App\Models\ParentSchoolRelationship;
use App\Models\Setting;
use App\Models\StudentSchoolRelationship;
use App\Models\TeacherFeedback;
use App\Models\TeacherRatingComponent;
use App\Models\TeacherSchoolRelationship;
use App\Models\User;
use App\Services\AIAssistService;
use App\Services\ComplaintRouteService;
use App\Services\FeedbackSummaryService;
use App\Services\TeacherEffectivenessIndexService;
use App\Support\FeedbackChoices;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.app')] class extends Component
{
    public User $teacher;
    /** Point => 1 to 5. Empty until the person chooses. */
    public array $scores = [];

    /** @var list<string> keys of FeedbackChoices */
    public array $ticked = [];

    public string $overallComment = '';

    public function mount(User $teacher): void
    {
        abort_unless($teacher->hasRole('teacher'), 404);

        $this->teacher = $teacher;
    }

    /**
     * Nobody rates themselves.
     *
     * One person can hold two hats: a teacher whose own child attends the
     * school they teach at is a verified teacher *and* a verified parent
     * there, which is all `sharedVerifiedSchoolId()` asks for. They may rate
     * their child's other teachers, but never themselves — the index the
     * platform publishes must not be gameable by its own subject (the same
     * objection as "a school cannot verify itself"), and the row would carry
     * `teacher_user_id` beside an `anonymous_ref` that resolves to the same
     * person, naming the submitter on their own anonymous feedback, which is
     * the one thing a feedback row must never do (see SECURITY_PRIVACY.md).
     */
    private function ratesThemselves(): bool
    {
        return Auth::id() !== null && (int) $this->teacher->id === (int) Auth::id();
    }

    /**
     * A parent/student may only rate a teacher who is verified at the same
     * school they themselves are verified at — same trust boundary as
     * complaints/school feedback.
     */
    private function sharedVerifiedSchoolId(): ?int
    {
        if ($this->ratesThemselves()) {
            return null;
        }

        $user = Auth::user();
        $teacherSchoolIds = TeacherSchoolRelationship::where('user_id', $this->teacher->id)
            ->where('status', 'verified')->pluck('school_id');

        if ($user->hasRole('parent')) {
            $mySchoolIds = ParentSchoolRelationship::where('user_id', $user->id)
                ->where('status', 'verified')->pluck('school_id');
        } else {
            $mySchoolIds = StudentSchoolRelationship::where('user_id', $user->id)
                ->where('status', 'verified')->pluck('school_id');
        }

        return $teacherSchoolIds->intersect($mySchoolIds)->first();
    }

    private function raterRole(): string
    {
        return Auth::user()->hasRole('parent') ? 'parent' : 'student';
    }

    public function submit(): void
    {
        abort_if($this->ratesThemselves(), 403, 'You cannot rate yourself.');

        $schoolId = $this->sharedVerifiedSchoolId();
        abort_unless($schoolId !== null, 403, 'You can only rate teachers verified at your own school.');

        $this->validate([
            'scores' => ['array'],
            'scores.*' => ['nullable', 'integer', 'between:1,5'],
            'ticked' => ['array'],
            'ticked.*' => ['string'],
            'overallComment' => ['nullable', 'string', 'max:2000'],
        ]);
        $known = TeacherRatingComponent::where('is_active', true)->pluck('key')->all();
        $scores = array_map('intval', array_filter(array_intersect_key($this->scores, array_flip($known))));
        $comment = trim($this->overallComment);

        if ($scores === [] && $this->ticked === [] && $comment === '') {
            throw ValidationException::withMessages(['scores' => 'Answer at least one question.']);
        }

        if ($comment !== '' && ($words = ComplaintRouteService::givesAway(Auth::user(), $comment)) !== []) {
            throw ValidationException::withMessages(['overallComment' => 'This could tell people who you are: '.implode(', ', $words).'. Please take it out.']);
        }

        $role = $this->raterRole();
        $anonymousRef = Auth::user()->anonymousRefFor(\App\Models\School::findOrFail($schoolId), $role);

        $feedback = FeedbackSummaryService::save(TeacherFeedback::class, ['teacher_user_id' => $this->teacher->id, 'school_id' => $schoolId], $anonymousRef, [
            'rater_role' => $role,
            'dimension_scores' => $scores,
            'ticked' => array_values(array_intersect($this->ticked, array_keys(FeedbackChoices::forTeacher($role)))),
            'overall_comment' => $comment ?: null,
        ]);

        AuditLog::recordAnonymous('teacher_feedback.submitted', $feedback, [
            'anonymous_ref' => $anonymousRef,
            'school_id' => $schoolId,
            'rater_role' => $role,
        ]);

        app(TeacherEffectivenessIndexService::class)->recalculate($this->teacher);
        $this->flagIfSpike();

        $this->redirect(route('feedback.index', ['thanks' => 1]), navigate: true);
    }

    /**
     * Rule-based coordinated-review check (spec section AE) — advisory only.
     */
    private function flagIfSpike(): void
    {
        $windowMinutes = (int) Setting::get('fraud.window_minutes', 10);
        $threshold = (int) Setting::get('fraud.threshold', 5);

        $timestamps = TeacherFeedback::where('teacher_user_id', $this->teacher->id)
            ->where('submitted_at', '>=', now()->subMinutes($windowMinutes * 3))
            ->pluck('submitted_at');

        $spiked = app(AIAssistService::class)->detectFeedbackSpike($timestamps, $windowMinutes, $threshold);

        if ($spiked && ! FraudFlag::where('subject_type', 'teacher')->where('subject_id', $this->teacher->id)
            ->where('flag_type', 'feedback_spike')->where('status', 'open')->exists()) {
            FraudFlag::create([
                'flag_type' => 'feedback_spike',
                'subject_type' => 'teacher',
                'subject_id' => $this->teacher->id,
                'details' => ['window_minutes' => $windowMinutes, 'threshold' => $threshold, 'detected_at' => now()->toIso8601String()],
                'status' => 'open',
            ]);
        }
    }

    public function with(): array
    {
        return ['components' => TeacherRatingComponent::where('is_active', true)->get(), 'choices' => FeedbackChoices::forTeacher($this->raterRole()), 'schoolId' => $this->sharedVerifiedSchoolId()];
    }
}; ?>

<div>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Rate {{ $teacher->name }}</h2>
    </x-slot>

    <div class="py-8 max-w-2xl mx-auto sm:px-6 lg:px-8">
        <div class="bg-white rounded-lg shadow p-6">
            <p class="text-sm text-gray-600 mb-6">
                Nobody is told who you are. {{ $teacher->name }} and the school see a summary, and the school also reads what
                people write, only after at least {{ App\Services\FeedbackSummaryService::ENOUGH }} people have rated. You can change your answer for 30 days.
            </p>

            <form wire:submit="submit" class="space-y-5">
                <x-rating-form :components="$components" :choices="$choices" comment="Write about the teacher (optional)">
                    @if ($schoolId) <a href="{{ route('safeguarding.report', $schoolId) }}" wire:navigate class="underline font-medium">Tell the child safety team</a>. @endif
                </x-rating-form>
                <x-primary-button>Submit Rating</x-primary-button>
            </form>
        </div>
    </div>
</div>
