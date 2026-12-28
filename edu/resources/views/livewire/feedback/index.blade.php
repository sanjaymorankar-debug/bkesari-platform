<?php

use App\Models\ClassTeaching;
use App\Models\ParentSchoolRelationship;
use App\Models\School;
use App\Models\StudentSchoolRelationship;
use App\Models\TeacherSchoolRelationship;
use App\Models\User;
use App\Services\SchoolErpAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/** The teachers and schools this student, or this parent's children, can rate. */
new #[Layout('layouts.app')] class extends Component
{
    #[Url]
    public string $thanks = '';

    /** @return Collection<int, array{school: School, child: ?User, teachers: Collection}> */
    private function groups(): Collection
    {
        $user = Auth::user();
        $links = $user->hasRole('parent')
            ? ParentSchoolRelationship::where('user_id', $user->id)->where('status', 'verified')->get()->map(fn ($r): array => [$r->school_id, $r->student_user_id])
            : StudentSchoolRelationship::where('user_id', $user->id)->where('status', 'verified')->get()->map(fn ($r): array => [$r->school_id, $user->id]);

        return $links->toBase()->map(function (array $link) use ($user): array {
            [$schoolId, $studentId] = $link;
            $class = $studentId === null ? null : app(SchoolErpAccess::class)->currentClass($studentId, $schoolId);
            $teachings = $class === null ? collect() : $class->teachings()->with(['teacher:id,name', 'subject:id,name'])->get();
            $verified = TeacherSchoolRelationship::where('school_id', $schoolId)->where('status', 'verified')->pluck('user_id');

            // The teachers of the child's own class; without a class, every teacher of the school.
            $teachers = $class === null
                ? User::whereIn('id', $verified)->orderBy('name')->get(['id', 'name'])->map(fn (User $t): array => ['teacher' => $t, 'what' => ''])
                : $teachings->groupBy('teacher_user_id')->map(fn (Collection $all): array => ['teacher' => $all->first()->teacher, 'what' => $all->map(fn (ClassTeaching $t): string => $t->subject->name)->join(', ')])
                    ->when($class->class_teacher_user_id, fn (Collection $c) => $c->has($class->class_teacher_user_id) ? $c : $c->put($class->class_teacher_user_id, ['teacher' => $class->classTeacher, 'what' => 'Class teacher']));

            return [
                'school' => School::find($schoolId), 'child' => $studentId !== null && $studentId !== $user->id ? User::find($studentId, ['id', 'name']) : null,
                'teachers' => $teachers->filter(fn (array $t): bool => $t['teacher']->id !== $user->id && $verified->contains($t['teacher']->id))->sortBy('teacher.name')->values(),
            ];
        });
    }

    public function with(): array
    {
        return ['groups' => $this->groups()];
    }
}; ?>

<div>
    <x-slot name="title">Rate teachers and school</x-slot>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">Rate teachers and school</h2></x-slot>

    <div class="py-8 max-w-3xl mx-auto sm:px-6 lg:px-8 space-y-6">
        @if ($thanks) <div role="status" class="bg-green-50 border border-green-200 text-green-800 rounded-lg p-4 text-sm">Thank you. Your rating is saved. You can change it for 30 days by rating again.</div> @endif
        <p class="text-sm text-gray-600">Say how it is going: what helps you learn, and what does not. Nobody is told who you are.</p>

        @forelse ($groups as $g)
            <div class="bg-white rounded-lg shadow p-6" wire:key="group-{{ $g['school']->id }}-{{ $g['child']?->id }}">
                <h3 class="font-semibold text-gray-900">{{ $g['child'] ? $g['child']->name.', ' : '' }}{{ $g['school']->name }}</h3>
                <div class="mt-3">
                    @foreach ($g['teachers'] as $t)
                        <div wire:key="teacher-{{ $g['child']?->id }}-{{ $t['teacher']->id }}" class="flex flex-wrap items-center justify-between gap-3 py-3 border-b text-sm">
                            <span class="text-gray-900">{{ $t['teacher']->name }}@if ($t['what']) <span class="text-gray-600">{{ $t['what'] }}</span> @endif</span>
                            <a href="{{ route('teacher-feedback.create', $t['teacher']) }}" wire:navigate aria-label="Rate {{ $t['teacher']->name }}" class="px-4 py-2 rounded bg-indigo-600 text-white hover:bg-indigo-700">Rate</a>
                        </div>
                    @endforeach
                    <div class="flex flex-wrap items-center justify-between gap-3 py-3 text-sm">
                        <span class="text-gray-900 font-medium">The school</span>
                        <a href="{{ route('feedback.create', $g['school']) }}" wire:navigate aria-label="Rate {{ $g['school']->name }}" class="px-4 py-2 rounded border border-gray-300 text-gray-700 hover:bg-gray-50">Rate the school</a>
                    </div>
                </div>
            </div>
        @empty
            <p class="bg-white rounded-lg shadow p-6 text-sm text-gray-600">You can rate once a school has approved your link to it.</p>
        @endforelse

        <p class="text-sm text-gray-600">Something is wrong and has to be put right? <a href="{{ route('complaints.create') }}" wire:navigate class="text-indigo-600 hover:underline">Make a complaint to the authorities</a>. It goes up four levels until it is solved.</p>
    </div>
</div>
