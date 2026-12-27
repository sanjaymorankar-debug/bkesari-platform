<?php

use App\Models\CompetitiveExam;
use App\Services\ExamAccessService;
use App\Services\ExamAttemptService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/**
 * A paper's results for the setters at one school. Listed by name, not by
 * marks: this is for helping students, not for ranking them.
 */
new #[Layout('layouts.app')] class extends Component
{
    use WithPagination;

    #[Locked]
    public CompetitiveExam $exam;

    public function mount(CompetitiveExam $exam, ExamAttemptService $attempts): void
    {
        $this->exam = $exam;
        $this->authorizeSetter();
        $attempts->submitExpired();
    }

    private function authorizeSetter(): void
    {
        $access = app(ExamAccessService::class);
        $schoolIds = $access->setterSchoolIds(Auth::user());

        // System admins manage papers but have no school, so no children's marks.
        abort_unless($schoolIds !== [] && ($this->exam->school_id === null || in_array($this->exam->school_id, $schoolIds, true)), 403,
            'You can only see results for your own school.');
    }

    public function with(ExamAccessService $access): array
    {
        $this->authorizeSetter();

        $visible = fn () => $access->attemptsVisibleToSetter(Auth::user())->where('exam_attempts.competitive_exam_id', $this->exam->id);

        return [
            'inProgress' => $visible()->whereNull('submitted_at')->count(),
            'attempts' => $visible()->whereNotNull('submitted_at')
                ->join('users', 'users.id', '=', 'exam_attempts.student_user_id')
                ->orderBy('users.name')->orderBy('exam_attempts.id')
                ->select('exam_attempts.*', 'users.name as student_name')->paginate(50),
        ];
    }
}; ?>

<div>
    <x-slot name="title">Results: {{ $exam->title }}</x-slot>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Results: {{ $exam->title }}</h2>
    </x-slot>

    <div class="py-8 max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-6">
        <a href="{{ route('competitive-exams.index') }}" wire:navigate class="text-sm text-indigo-600 hover:underline">All papers</a>
        <div class="bg-white rounded-lg shadow p-6">
            <p class="text-sm text-gray-600 mb-4">{{ $attempts->total() }} submitted, {{ $inProgress }} in progress. Listed by name.</p>
            <div class="overflow-x-auto">
                <table class="w-full text-sm text-left">
                    <thead class="text-gray-600 border-b">
                        <tr><th class="py-2 pr-4">Student</th><th class="py-2 pr-4">Marks</th><th class="py-2 pr-4">Correct</th><th class="py-2 pr-4">Partly correct</th><th class="py-2 pr-4">Incorrect</th><th class="py-2 pr-4">Not answered</th></tr>
                    </thead>
                    <tbody>
                        @forelse ($attempts as $attempt)
                            <tr wire:key="attempt-{{ $attempt->id }}" class="border-b last:border-0">
                                <td class="py-2 pr-4"><a href="{{ route('competitive-exams.result', $attempt) }}" wire:navigate class="text-indigo-600 hover:underline">{{ $attempt->student_name }}</a></td>
                                <td class="py-2 pr-4">{{ (float) $attempt->marks_awarded }} of {{ (float) $attempt->marks_available }}</td>
                                <td class="py-2 pr-4">{{ $attempt->correct_count }}</td>
                                <td class="py-2 pr-4">{{ $attempt->partly_correct_count }}</td>
                                <td class="py-2 pr-4">{{ $attempt->incorrect_count }}</td>
                                <td class="py-2 pr-4">{{ $attempt->unanswered_count }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="py-4 text-gray-500">Nobody has submitted this paper yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="mt-4">{{ $attempts->links() }}</div>
        </div>
    </div>
</div>
