<?php

use App\Models\School;
use App\Models\TeacherRatingComponent;
use App\Models\TeacherSchoolRelationship;
use App\Services\FeedbackSummaryService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/** A teacher's own summary. What people wrote goes to the school, not here: a teacher may know the handwriting. */
new #[Layout('layouts.app')] class extends Component
{
    public function with(FeedbackSummaryService $feedback): array
    {
        $schools = School::whereIn('id', TeacherSchoolRelationship::where('user_id', Auth::id())->where('status', 'verified')->select('school_id'))->orderBy('name')->get();

        return [
            'labels' => TeacherRatingComponent::pluck('label', 'key'),
            'rows' => $schools->map(fn (School $s): array => ['school' => $s, 'summary' => $feedback->ofTeacher(Auth::id(), $s->id)]),
        ];
    }
}; ?>

<div>
    <x-slot name="title">What students and parents say</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">What students and parents say about my teaching</h2></x-slot>
    <div class="py-8 max-w-3xl mx-auto sm:px-6 lg:px-8 space-y-6">
        @forelse ($rows as $r)
            <div class="bg-white rounded-lg shadow p-6"><h3 class="font-semibold text-gray-900 mb-2">{{ $r['school']->name }}</h3><x-feedback-summary :summary="$r['summary']" :labels="$labels" /></div>
        @empty
            <p class="bg-white rounded-lg shadow p-6 text-sm text-gray-600">Your school has to verify you first.</p>
        @endforelse
        <p class="text-sm text-gray-600">The school’s management reads the comments and can talk them over with you.</p>
    </div>
</div>
