<?php

use App\Livewire\Concerns\CollectsRating;
use App\Models\AuditLog;
use App\Models\FraudFlag;
use App\Models\ParentSchoolRelationship;
use App\Models\School;
use App\Models\SchoolFeedback;
use App\Models\SchoolRatingComponent;
use App\Models\Setting;
use App\Models\StudentSchoolRelationship;
use App\Services\AIAssistService;
use App\Services\SchoolQualityIndexService;
use App\Support\RatingForm;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.app')] class extends Component
{
    use CollectsRating;

    public School $school;

    public function mount(School $school): void
    {
        $this->school = $school;
        foreach (SchoolRatingComponent::where('is_active', true)->get() as $dimension) {
            $this->scores[$dimension->key] = null;
        }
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

        $anonymousRef = Auth::user()->anonymousRefFor($this->school, $role);

        $answers = $this->ratingAnswers(SchoolRatingComponent::where('is_active', true)->pluck('key')->all(), array_keys(RatingForm::SCHOOL_BOXES));
        $feedback = SchoolFeedback::where('school_id', $this->school->id)->where('anonymous_ref', $anonymousRef)->where('submitted_at', '>=', $this->monthStart())->first()
            ?? new SchoolFeedback(['school_id' => $this->school->id, 'anonymous_ref' => $anonymousRef, 'rater_role' => $role]);
        $feedback->fill($answers)->save();

        AuditLog::recordAnonymous('school_feedback.submitted', $feedback, [
            'anonymous_ref' => $anonymousRef,
            'school_id' => $this->school->id,
            'rater_role' => $role,
        ]);

        app(SchoolQualityIndexService::class)->recalculate($this->school);
        $this->flagIfSpike();

        $this->thank($this->school->name);
        $this->redirect(route('ratings.index'), navigate: true);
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
            <p class="text-sm text-gray-600 mb-6">Your name is not kept with this. The school sees the answers of everyone together, and only when at least {{ RatingForm::SHOW_FROM }} people have rated.</p>

            <form wire:submit="submit" class="space-y-8">
                <x-rating-fields :components="$components" :scale="RatingForm::SCHOOL_SCALE" :boxes="RatingForm::SCHOOL_BOXES"
                    :feeling-label="auth()->user()->hasRole('parent') ? 'How does your child feel at this school?' : 'How do you feel at this school?'" comment-label="Do you want to write something about the school?" />

                <x-primary-button>Submit Rating</x-primary-button>
            </form>
        </div>
    </div>
</div>
