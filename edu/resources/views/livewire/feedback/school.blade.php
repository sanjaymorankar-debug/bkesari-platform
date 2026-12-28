<?php

use App\Models\School;
use App\Models\SchoolRatingComponent;
use App\Models\TeacherRatingComponent;
use App\Models\User;
use App\Services\FeedbackSummaryService;
use App\Services\SchoolClassService;
use App\Services\SchoolErpAccess;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/** School management: the school's and each teacher's summary, with what people wrote. Teachers are by name, not by score. */
new #[Layout('layouts.app')] class extends Component
{
    #[Locked]
    public School $school;

    public function mount(School $school): void
    {
        $this->school = $school;
        $this->authorizeManager();
    }

    private function authorizeManager(): void
    {
        abort_unless(app(SchoolErpAccess::class)->manages(Auth::user(), $this->school->id), 404);
    }

    public function with(FeedbackSummaryService $feedback, SchoolClassService $classes): array
    {
        $this->authorizeManager();

        return [
            'whole' => $feedback->ofSchool($this->school->id),
            'schoolLabels' => SchoolRatingComponent::pluck('label', 'key'),
            'teacherLabels' => TeacherRatingComponent::pluck('label', 'key'),
            // Somebody who both manages and teaches does not read what is written about themselves.
            'teachers' => $classes->teachers($this->school->id)->map(fn (User $t): array => ['teacher' => $t, 'own' => $t->id === Auth::id(), 'summary' => $feedback->ofTeacher($t->id, $this->school->id)]),
        ];
    }
}; ?>

<div>
    <x-slot name="title">What students and parents say</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">What students and parents say: {{ $school->name }}</h2></x-slot>
    <div class="py-8 max-w-4xl mx-auto sm:px-6 lg:px-8 space-y-6">
        <p class="text-sm text-gray-600">Nobody’s name, class or date is shown. Please do not try to find out who wrote something: reporting is protected, and a child or parent who is treated badly for it can report that too.</p>
        <div class="bg-white rounded-lg shadow p-6"><h3 class="font-semibold text-gray-900 mb-2">The school</h3><x-feedback-summary :summary="$whole" :labels="$schoolLabels" comments /></div>
        @foreach ($teachers as $r)
            <div wire:key="teacher-{{ $r['teacher']->id }}" class="bg-white rounded-lg shadow p-6"><h3 class="font-semibold text-gray-900 mb-2">{{ $r['teacher']->name }}</h3><x-feedback-summary :summary="$r['summary']" :labels="$teacherLabels" :comments="! $r['own']" /></div>
        @endforeach
    </div>
</div>
