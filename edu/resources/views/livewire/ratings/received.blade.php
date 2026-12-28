<?php

use App\Models\School;
use App\Models\SchoolFeedback;
use App\Models\SchoolRatingComponent;
use App\Models\SchoolStaff;
use App\Models\TeacherFeedback;
use App\Models\TeacherRatingComponent;
use App\Support\RatingForm;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/**
 * What students and parents answered in the last twelve months, all together: a
 * teacher sees their own, school management the school's. Nobody sees a single
 * rating, a date or a role, and nothing shows before five people have answered.
 */
new #[Layout('layouts.app')] class extends Component
{
    /** @return array<string, mixed> */
    private function summary(string $title, string $about, Builder $query, Collection $components, array $questions, array $boxes): array
    {
        $rows = $query->where('submitted_at', '>=', now()->subYear())->orderByDesc('submitted_at')->limit(2000)->get();
        $people = $rows->pluck('anonymous_ref')->unique()->count();

        if ($people < RatingForm::SHOW_FROM) {
            return ['title' => $title, 'about' => $about, 'people' => 0];
        }

        return [
            'title' => $title, 'about' => $about, 'people' => $people,
            'scores' => $components->map(fn ($c): array => ['label' => $questions[$c->key] ?? $c->label, 'average' => ($v = $rows->pluck('dimension_scores.'.$c->key)->filter())->isEmpty() ? null : round($v->avg(), 1)])->sortBy(fn (array $s): float => $s['average'] ?? 9)->values(),
            'feelings' => collect(RatingForm::FEELINGS)->map(fn (string $l, string $k): array => ['label' => $l, 'count' => $rows->where('feeling', $k)->count()])->values(),
            'ticks' => collect($boxes)->map(fn (string $l, string $k): array => ['label' => $l, 'count' => $rows->filter(fn ($r): bool => in_array($k, $r->ticked ?? [], true))->count()])->filter(fn (array $t): bool => $t['count'] > 0)->sortByDesc('count')->values(),
            // In no order, so the newest cannot be matched to whoever just rated.
            'comments' => $rows->pluck('overall_comment')->filter()->sortBy(fn (string $c): string => md5($c))->values()->take(100),
        ];
    }

    public function with(): array
    {
        $user = Auth::user();
        $parts = collect();

        if ($user->hasRole('teacher')) {
            $parts->push($this->summary('My teaching', 'Only you see this.', TeacherFeedback::where('teacher_user_id', $user->id), TeacherRatingComponent::where('is_active', true)->get(), RatingForm::TEACHER, RatingForm::TEACHER_BOXES));
        }

        if ($user->hasRole('school_admin')) {
            foreach (School::whereKey(SchoolStaff::where('user_id', $user->id)->select('school_id'))->orderBy('name')->get() as $school) {
                $parts->push($this->summary($school->name, 'About the school. Ratings of a teacher go to that teacher alone.', SchoolFeedback::where('school_id', $school->id), SchoolRatingComponent::where('is_active', true)->get(), [], RatingForm::SCHOOL_BOXES));
            }
        }

        abort_if($parts->isEmpty(), 403, 'This page is for teachers and school management.');

        return ['parts' => $parts];
    }
}; ?>

<div>
    <x-slot name="title">What students and parents say</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">What students and parents say</h2></x-slot>

    <div class="py-8 max-w-4xl mx-auto sm:px-6 lg:px-8 space-y-6">
        @foreach ($parts as $p)
            <section class="bg-white rounded-lg shadow p-6 space-y-6">
                <div><h3 class="font-semibold text-gray-900">{{ $p['title'] }}</h3><p class="text-sm text-gray-600">{{ $p['about'] }}</p></div>
                @if ($p['people'] === 0)
                    <p class="text-sm text-gray-600">The answers show here once at least {{ RatingForm::SHOW_FROM }} people have rated, so that nobody can be recognised.</p>
                @else
                    <p class="text-sm text-gray-700">{{ $p['people'] }} people in the last twelve months.</p>
                    <div>
                        <h4 class="font-medium text-gray-900 mb-2">Scores out of 5, lowest first</h4>
                        <ul class="text-sm text-gray-700 space-y-1">@foreach ($p['scores'] as $s) <li class="flex justify-between gap-4"><span>{{ $s['label'] }}</span><span class="tabular-nums">{{ $s['average'] ?? '—' }}</span></li> @endforeach</ul>
                    </div>
                    <div>
                        <h4 class="font-medium text-gray-900 mb-2">How they feel</h4>
                        <p class="text-sm text-gray-700">@foreach ($p['feelings'] as $f) {{ $f['label'] }}: {{ $f['count'] }}@if (! $loop->last) &middot; @endif @endforeach</p>
                    </div>
                    @if ($p['ticks']->isNotEmpty())
                        <div>
                            <h4 class="font-medium text-gray-900 mb-2">What they ticked</h4>
                            <ul class="text-sm text-gray-700 space-y-1">@foreach ($p['ticks'] as $t) <li class="flex justify-between gap-4"><span>{{ $t['label'] }}</span><span class="tabular-nums">{{ $t['count'] }}</span></li> @endforeach</ul>
                        </div>
                    @endif
                    @if ($p['comments']->isNotEmpty())
                        <div>
                            <h4 class="font-medium text-gray-900 mb-2">In their own words</h4>
                            <ul class="space-y-3">@foreach ($p['comments'] as $c) <li class="text-sm text-gray-700 whitespace-pre-line border-b pb-3 last:border-0">{{ $c }}</li> @endforeach</ul>
                        </div>
                    @endif
                @endif
            </section>
        @endforeach
    </div>
</div>
