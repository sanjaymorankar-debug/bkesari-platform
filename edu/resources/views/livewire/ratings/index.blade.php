<?php

use App\Models\ClassEnrolment;
use App\Models\ClassTeaching;
use App\Models\ParentSchoolRelationship;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\StudentSchoolRelationship;
use App\Models\TeacherSchoolRelationship;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/** The teachers and schools a student or a parent can rate: the child's own teachers first. */
new #[Layout('layouts.app')] class extends Component
{
    /** @return Collection<int, array{id: int, name: string, subjects: string}> */
    private function teachersOf(SchoolClass $class): Collection
    {
        $teachings = ClassTeaching::where('school_class_id', $class->id)->with(['subject:id,name', 'teacher:id,name'])->get();
        $rows = $teachings->groupBy('teacher_user_id')->map(fn (Collection $t): array => ['id' => $t->first()->teacher->id, 'name' => $t->first()->teacher->name, 'subjects' => $t->pluck('subject.name')->sort()->join(', ')]);

        if ($class->classTeacher && ! $rows->has($class->class_teacher_user_id)) {
            $rows[$class->class_teacher_user_id] = ['id' => $class->classTeacher->id, 'name' => $class->classTeacher->name, 'subjects' => 'Class teacher'];
        }

        return $rows->sortBy('name')->values();
    }

    private function teachersAt(int $schoolId): Collection
    {
        return User::whereIn('id', TeacherSchoolRelationship::where('school_id', $schoolId)->where('status', 'verified')->select('user_id'))
            ->orderBy('name')->get(['id', 'name'])->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name, 'subjects' => '']);
    }

    public function with(): array
    {
        $user = Auth::user();
        $parent = $user->hasRole('parent');
        $links = $parent
            ? ParentSchoolRelationship::where('user_id', $user->id)->where('status', 'verified')->with('student:id,name')->get()
            : StudentSchoolRelationship::where('user_id', $user->id)->where('status', 'verified')->get();

        $groups = $links->map(function ($link) use ($parent, $user): array {
            $student = $parent ? $link->student_user_id : $user->id;
            $class = $student === null ? null : ClassEnrolment::where('student_user_id', $student)->where('school_id', $link->school_id)->whereNull('ended_on')->first()?->schoolClass;
            $teachers = $class ? $this->teachersOf($class) : collect();

            return [
                'title' => $parent ? ($link->student?->name ?? 'Teachers') : 'My teachers',
                'class' => $class?->label(), 'school_id' => $link->school_id,
                'teachers' => ($teachers->isEmpty() ? $this->teachersAt($link->school_id) : $teachers)->reject(fn (array $t): bool => $t['id'] === $user->id)->values(),
            ];
        });

        return ['parent' => $parent, 'groups' => $groups, 'schools' => School::whereKey($links->pluck('school_id')->unique()->all())->orderBy('name')->get(['id', 'name'])];
    }
}; ?>

<div>
    <x-slot name="title">Rate teachers and school</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">Rate teachers and school</h2></x-slot>

    <div class="py-8 max-w-3xl mx-auto sm:px-6 lg:px-8 space-y-6">
        @if (session('rated'))
            <div role="status" class="bg-green-50 border border-green-200 text-green-800 rounded-lg p-4 text-sm">Thank you. Your rating of {{ session('rated') }} is saved without your name.</div>
        @endif
        @if (session('rated_serious'))
            <div role="alert" class="bg-white rounded-lg shadow p-6 space-y-3 text-sm text-gray-900">
                <h3 class="font-semibold">Nobody is allowed to hurt, shame or scare you</h3>
                <p>A rating alone does not bring help. You can call Childline on <a href="tel:1098" class="text-indigo-600 underline">1098</a> now: free, day and night. Or write to the child safety team.</p>
                @foreach ($schools as $s) <p><a href="{{ route('safeguarding.report', $s) }}" wire:navigate class="inline-block px-4 py-2 rounded bg-red-600 text-white">Tell the child safety team{{ $schools->count() > 1 ? ', '.$s->name : '' }}</a></p> @endforeach
            </div>
        @endif

        <p class="text-sm text-gray-600">Your name is not kept with a rating. A teacher sees the answers only when at least {{ App\Support\RatingForm::SHOW_FROM }} people have rated, all together. You can rate each one once a month; a new rating replaces that month's.</p>

        @forelse ($groups as $i => $g)
            <section class="bg-white rounded-lg shadow p-6" aria-labelledby="group-{{ $i }}">
                <h3 id="group-{{ $i }}" class="font-semibold text-gray-900 mb-2">{{ $g['title'] }}@if ($g['class']), class {{ $g['class'] }}@endif</h3>
                @forelse ($g['teachers'] as $t)
                    <div wire:key="teacher-{{ $i }}-{{ $t['id'] }}" class="flex flex-wrap items-center justify-between gap-3 py-3 border-b last:border-0 text-sm">
                        <span class="text-gray-900"><strong>{{ $t['name'] }}</strong>@if ($t['subjects'])<br><span class="text-gray-600">{{ $t['subjects'] }}</span>@endif</span>
                        <a href="{{ route('teacher-feedback.create', $t['id']) }}" wire:navigate aria-label="Rate {{ $t['name'] }}" class="px-4 py-2 rounded border border-gray-300 text-gray-700 hover:bg-gray-50">Rate</a>
                    </div>
                @empty
                    <p class="text-sm text-gray-600">No teachers to show yet.</p>
                @endforelse
            </section>
        @empty
            <p class="bg-white rounded-lg shadow p-6 text-sm text-gray-600">Once your school has approved you, its teachers show here.</p>
        @endforelse

        @if ($schools->isNotEmpty())
            <section class="bg-white rounded-lg shadow p-6" aria-labelledby="school-title">
                <h3 id="school-title" class="font-semibold text-gray-900 mb-2">{{ $schools->count() > 1 ? 'Schools' : 'School' }}</h3>
                @foreach ($schools as $s)
                    <div wire:key="school-{{ $s->id }}" class="flex flex-wrap items-center justify-between gap-3 py-3 border-b last:border-0 text-sm">
                        <strong class="text-gray-900">{{ $s->name }}</strong>
                        <a href="{{ route('feedback.create', $s) }}" wire:navigate aria-label="Rate {{ $s->name }}" class="px-4 py-2 rounded border border-gray-300 text-gray-700 hover:bg-gray-50">Rate</a>
                    </div>
                @endforeach
            </section>
        @endif

        @unless (auth()->user()->isSchoolMade())
            <p class="text-sm text-gray-600">Do you want someone to act on a problem? <a href="{{ route('complaints.create') }}" wire:navigate class="text-indigo-600 hover:underline">Make a complaint</a>. It goes to the government officers, without your name.</p>
        @endunless
    </div>
</div>
