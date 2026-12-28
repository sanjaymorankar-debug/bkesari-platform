<?php

use App\Livewire\Concerns\CollectsRating;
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
use App\Services\TeacherEffectivenessIndexService;
use App\Support\RatingForm;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.app')] class extends Component
{
    use CollectsRating;

    public User $teacher;

    public function mount(User $teacher): void
    {
        abort_unless($teacher->hasRole('teacher'), 404);

        $this->teacher = $teacher;
        foreach (TeacherRatingComponent::where('is_active', true)->get() as $dimension) {
            $this->scores[$dimension->key] = null;
        }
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

    public function submit(): void
    {
        abort_if($this->ratesThemselves(), 403, 'You cannot rate yourself.');

        $schoolId = $this->sharedVerifiedSchoolId();
        abort_unless($schoolId !== null, 403, 'You can only rate teachers verified at your own school.');

        $role = Auth::user()->hasRole('parent') ? 'parent' : 'student';
        $anonymousRef = Auth::user()->anonymousRefFor(\App\Models\School::findOrFail($schoolId), $role);

        $answers = $this->ratingAnswers(TeacherRatingComponent::where('is_active', true)->pluck('key')->all(), array_keys(RatingForm::TEACHER_BOXES));
        $feedback = TeacherFeedback::where('teacher_user_id', $this->teacher->id)->where('anonymous_ref', $anonymousRef)->where('submitted_at', '>=', $this->monthStart())->first()
            ?? new TeacherFeedback(['teacher_user_id' => $this->teacher->id, 'school_id' => $schoolId, 'anonymous_ref' => $anonymousRef, 'rater_role' => $role]);
        $feedback->fill($answers)->save();

        AuditLog::recordAnonymous('teacher_feedback.submitted', $feedback, [
            'anonymous_ref' => $anonymousRef,
            'school_id' => $schoolId,
            'rater_role' => $role,
        ]);

        app(TeacherEffectivenessIndexService::class)->recalculate($this->teacher);
        $this->flagIfSpike();

        $this->thank($this->teacher->name);
        $this->redirect(route('ratings.index'), navigate: true);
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
        return ['components' => TeacherRatingComponent::where('is_active', true)->get()];
    }
}; ?>

<div>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Rate {{ $teacher->name }}</h2>
    </x-slot>

    <div class="py-8 max-w-2xl mx-auto sm:px-6 lg:px-8">
        <div class="bg-white rounded-lg shadow p-6">
            <p class="text-sm text-gray-600 mb-6">Your name is not kept with this. The teacher sees the answers of everyone together, and only when at least {{ RatingForm::SHOW_FROM }} people have rated. The school does not see them.</p>

            <form wire:submit="submit" class="space-y-8">
                <x-rating-fields :components="$components" :questions="RatingForm::TEACHER" :scale="RatingForm::SCALE" :boxes="RatingForm::TEACHER_BOXES"
                    :feeling-label="auth()->user()->hasRole('parent') ? 'How does your child feel in this teacher’s lessons?' : 'How do you feel in this teacher’s lessons?'" comment-label="Do you want to write something about the teacher?" />

                <x-primary-button>Submit Rating</x-primary-button>
            </form>
        </div>
    </div>
</div>
