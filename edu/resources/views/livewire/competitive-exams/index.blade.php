<?php

use App\Models\CompetitiveExam;
use App\Models\ExamAttempt;
use App\Models\ParentSchoolRelationship;
use App\Models\School;
use App\Services\ExamAccessService;
use App\Services\ExamAttemptService;
use App\Services\ExamPaperService;
use App\Services\ExamReportCardService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/**
 * One front door for competitive exams: students see papers to sit, guardians
 * see their children's marks, setters see the papers they write.
 */
new #[Layout('layouts.app')] class extends Component
{
    public string $title = '';

    public string $standard = '4';

    public string $duration = '180';

    /** '' is a platform paper, which only a system admin may write. */
    public string $schoolId = '';

    public string $copyId = '';

    public function mount(ExamAccessService $access, ExamAttemptService $attempts): void
    {
        $attempts->submitExpired();
        $this->schoolId = (string) ($access->setterSchoolIds(Auth::user())[0] ?? '');
    }

    /** The school a new paper belongs to, checked against what this user may set for. */
    private function targetSchool(): ?int
    {
        $user = Auth::user();

        if ($this->schoolId === '') {
            abort_unless($user->hasRole('system_admin'), 403, 'Only a system admin can write platform papers.');

            return null;
        }

        abort_unless(in_array((int) $this->schoolId, app(ExamAccessService::class)->setterSchoolIds($user), true), 403,
            'You can only write papers for your own school.');

        return (int) $this->schoolId;
    }

    public function create(): void
    {
        $schoolId = $this->targetSchool();

        $data = $this->validate([
            'title' => ['required', 'string', 'max:150'],
            'standard' => ['required', 'integer', 'between:'.CompetitiveExam::FIRST_STANDARD.','.CompetitiveExam::LAST_STANDARD],
            'duration' => ['required', 'integer', 'between:10,480'],
        ]);

        $exam = CompetitiveExam::create([
            'school_id' => $schoolId,
            'title' => $data['title'],
            'standard' => (int) $data['standard'],
            'duration_minutes' => (int) $data['duration'],
            'created_by_user_id' => Auth::id(),
        ]);

        $this->redirectRoute('competitive-exams.edit', $exam, navigate: true);
    }

    public function copy(ExamPaperService $papers): void
    {
        $schoolId = $this->targetSchool();
        $this->validate(['copyId' => ['required', 'integer']], [], ['copyId' => 'paper']);

        // A platform paper, or one of the same setter's own.
        $source = CompetitiveExam::findOrFail((int) $this->copyId);
        abort_unless($source->school_id === null || app(ExamAccessService::class)->canManage(Auth::user(), $source), 403);

        $this->redirectRoute('competitive-exams.edit', $papers->copy($source, $schoolId, Auth::user()), navigate: true);
    }

    public function with(ExamAccessService $access): array
    {
        $user = Auth::user();
        $schoolIds = $access->setterSchoolIds($user);
        $isAdmin = $user->hasRole('system_admin');
        $isSetter = $isAdmin || $schoolIds !== [];

        $children = $user->hasRole('parent')
            ? ParentSchoolRelationship::where('user_id', $user->id)->where('status', 'verified')
                ->whereNotNull('student_user_id')->pluck('student_user_id')->unique()
            : collect();

        $papers = $user->hasRole('student')
            ? $access->papersFor($user)->withCount('questions')->orderBy('title')->get()
            : CompetitiveExam::query()->whereRaw('1 = 0')->get();
        $myAttempts = ExamAttempt::where('student_user_id', $user->id)->with('exam')->latest('started_at')->get()->keyBy('competitive_exam_id');

        return [
            'isStudent' => $user->hasRole('student'),
            'teaches' => $schoolIds !== [],
            'manages' => $access->managedSchoolIds($user) !== [],
            'isSetter' => $isSetter,
            'isAdmin' => $isAdmin,
            'papers' => $papers,
            'myAttempts' => $myAttempts,
            // A child who has moved up a class still finds last year's marks.
            'pastAttempts' => $myAttempts->except($papers->modelKeys())->filter(fn (ExamAttempt $a): bool => $a->isSubmitted()),
            'childAttempts' => $children->isEmpty() ? collect() : ExamAttempt::whereIn('student_user_id', $children)
                ->whereNotNull('submitted_at')->with(['exam', 'student:id,name'])->latest('submitted_at')->get(),
            'isParent' => $user->hasRole('parent'),
            'getsEmail' => app(ExamReportCardService::class)->canEmail($user),
            'managed' => $isSetter
                ? CompetitiveExam::when(! $isAdmin, fn ($q) => $q->whereIn('school_id', $schoolIds))
                    ->with('school:id,name')->withCount(['questions', 'attempts'])->latest('id')->get()
                : collect(),
            // Platform papers this setter's own students have started.
            'satPlatformPapers' => $schoolIds === [] ? collect()
                : CompetitiveExam::whereNull('school_id')
                    ->whereIn('id', $access->attemptsVisibleToSetter($user)->select('competitive_exam_id'))
                    ->orderBy('standard')->orderBy('id')->get(['id', 'title', 'standard']),
            'platformPapers' => $isSetter
                ? CompetitiveExam::whereNull('school_id')->orderBy('standard')->orderBy('id')->get(['id', 'title', 'standard'])
                : collect(),
            'schools' => School::whereIn('id', $schoolIds)->orderBy('name')->get(['id', 'name']),
        ];
    }
}; ?>

<div>
    <x-slot name="title">Competitive exams</x-slot>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Competitive exams</h2>
    </x-slot>

    <div class="py-8 max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-6">
        @if ($teaches)
            <nav aria-label="Results" class="bg-white rounded-lg shadow p-6 flex flex-wrap gap-3">
                <a href="{{ route('competitive-exams.analysis') }}" wire:navigate class="px-4 py-2 text-sm rounded bg-indigo-600 text-white hover:bg-indigo-700">Topics and classes</a>
                @if ($manages) <a href="{{ route('competitive-exams.school') }}" wire:navigate class="px-4 py-2 text-sm rounded border border-gray-300 text-gray-700 hover:bg-gray-50">Results for the whole school</a> @endif
            </nav>
        @endif

        @if ($isStudent)
            <div class="bg-white rounded-lg shadow p-6">
                <h3 class="font-semibold text-gray-900 mb-1">Papers for your class</h3>
                <p class="text-sm text-gray-600 mb-4">You can sit each paper once. The clock keeps running after you start, even if you close the page.</p>
                @forelse ($papers as $paper)
                    @php $attempt = $myAttempts->get($paper->id); @endphp
                    <div wire:key="paper-{{ $paper->id }}" class="flex flex-wrap items-center justify-between gap-3 py-3 border-b last:border-0">
                        <div>
                            <div class="text-sm font-medium text-gray-900">{{ $paper->title }}</div>
                            <div class="text-xs text-gray-500">Std {{ $paper->standard }} &middot; {{ $paper->questions_count }} questions &middot; {{ $paper->duration_minutes }} minutes</div>
                        </div>
                        @if ($attempt?->isSubmitted())
                            <a href="{{ route('competitive-exams.result', $attempt) }}" wire:navigate class="px-4 py-2 text-sm rounded border border-gray-300 text-gray-700 hover:bg-gray-50">See result</a>
                        @else
                            <a href="{{ route('competitive-exams.take', $paper) }}" wire:navigate class="px-4 py-2 text-sm rounded bg-indigo-600 text-white hover:bg-indigo-700">{{ $attempt ? 'Continue' : 'Open paper' }}</a>
                        @endif
                    </div>
                @empty
                    <p class="text-sm text-gray-500">No paper is open for you yet. Papers appear once your school has verified you in Std 4 to 12 and a paper for your class is published.</p>
                @endforelse

                @if ($pastAttempts->isNotEmpty())
                    <h4 class="font-medium text-gray-900 mt-6 mb-2">Earlier papers</h4>
                    @foreach ($pastAttempts as $attempt)
                        <div wire:key="past-{{ $attempt->id }}" class="flex flex-wrap items-center justify-between gap-3 py-3 border-b last:border-0">
                            <span class="text-sm text-gray-900">{{ $attempt->exam->title }}</span>
                            <a href="{{ route('competitive-exams.result', $attempt) }}" wire:navigate class="px-4 py-2 text-sm rounded border border-gray-300 text-gray-700 hover:bg-gray-50">See result</a>
                        </div>
                    @endforeach
                @endif
            </div>
        @endif

        @if ($isParent)
            <div class="bg-white rounded-lg shadow p-6">
                <h3 class="font-semibold text-gray-900 mb-1">Your children's report cards</h3>
                <p class="text-sm text-gray-600 mb-4">
                    @if ($getsEmail) Each report card is also emailed to you after your child submits a paper.
                    @else To get report cards by email, <a href="{{ route('verification.notice') }}" wire:navigate class="text-indigo-600 hover:underline">confirm your email address</a>. @endif
                </p>
                @forelse ($childAttempts->groupBy('student_user_id') as $reports)
                    <h4 class="font-medium text-gray-900 mt-4">{{ $reports->first()->student->name }}</h4>
                    @foreach ($reports as $attempt)
                        <div wire:key="child-{{ $attempt->id }}" class="flex flex-wrap items-center justify-between gap-3 py-3 border-b last:border-0">
                            <div>
                                <div class="text-sm text-gray-900">{{ $attempt->exam->title }}</div>
                                <div class="text-xs text-gray-600">{{ $attempt->submitted_at->timezone('Asia/Kolkata')->format('j M Y') }} &middot; {{ (float) $attempt->marks_awarded }} of {{ (float) $attempt->marks_available }} marks ({{ $attempt->percentage() }}%) &middot; {{ $attempt->correct_count }} correct, {{ $attempt->partly_correct_count }} partly correct, {{ $attempt->incorrect_count }} incorrect, {{ $attempt->unanswered_count }} not answered</div>
                            </div>
                            <a href="{{ route('competitive-exams.result', $attempt) }}" wire:navigate class="px-4 py-2 text-sm rounded border border-gray-300 text-gray-700 hover:bg-gray-50">See report card</a>
                        </div>
                    @endforeach
                @empty
                    <p class="text-sm text-gray-500">No results yet.</p>
                @endforelse
            </div>
        @endif

        @if ($isSetter)
            <div class="bg-white rounded-lg shadow p-6">
                <h3 class="font-semibold text-gray-900 mb-4">Papers you manage</h3>
                @forelse ($managed as $paper)
                    <div wire:key="managed-{{ $paper->id }}" class="flex flex-wrap items-center justify-between gap-3 py-3 border-b last:border-0">
                        <div>
                            <div class="text-sm font-medium text-gray-900">{{ $paper->title }}</div>
                            <div class="text-xs text-gray-500">
                                Std {{ $paper->standard }} &middot; {{ $paper->school?->name ?? 'Platform paper' }} &middot;
                                {{ $paper->questions_count }} of {{ CompetitiveExam::QUESTIONS_PER_EXAM }} questions &middot;
                                {{ $paper->isPublished() ? 'Published' : 'Draft' }}
                            </div>
                        </div>
                        <div class="flex gap-4 text-sm">
                            <a href="{{ route('competitive-exams.edit', $paper) }}" wire:navigate class="text-indigo-600 hover:underline">{{ $paper->isPublished() ? 'View' : 'Edit' }}</a>
                            @if (! $isAdmin)
                                <a href="{{ route('competitive-exams.results', $paper) }}" wire:navigate class="text-indigo-600 hover:underline">Results</a>
                            @endif
                        </div>
                    </div>
                @empty
                    <p class="text-sm text-gray-500">No papers yet. Copy a starter paper below, or write one from scratch.</p>
                @endforelse
            </div>

            @if ($satPlatformPapers->isNotEmpty())
                <div class="bg-white rounded-lg shadow p-6">
                    <h3 class="font-semibold text-gray-900 mb-4">Platform papers your students have taken</h3>
                    @foreach ($satPlatformPapers as $paper)
                        <div wire:key="sat-{{ $paper->id }}" class="flex flex-wrap items-center justify-between gap-3 py-3 border-b last:border-0 text-sm">
                            <span class="text-gray-900">{{ $paper->title }}</span>
                            <a href="{{ route('competitive-exams.results', $paper) }}" wire:navigate class="text-indigo-600 hover:underline">Results</a>
                        </div>
                    @endforeach
                </div>
            @endif

            <div class="bg-white rounded-lg shadow p-6 space-y-6">
                @if ($schools->count() + ($isAdmin ? 1 : 0) > 1)
                    <div>
                        <label for="schoolId" class="block text-sm font-medium text-gray-700 mb-1">New papers belong to</label>
                        <select wire:model="schoolId" id="schoolId" class="w-full rounded border-gray-300 text-sm">
                            @if ($isAdmin) <option value="">The platform (every school)</option> @endif
                            @foreach ($schools as $school) <option value="{{ $school->id }}">{{ $school->name }}</option> @endforeach
                        </select>
                    </div>
                @endif

                <form wire:submit="copy">
                    <h3 class="font-semibold text-gray-900 mb-1">Start from a ready paper</h3>
                    <p class="text-sm text-gray-600 mb-3">Copies all 200 questions into a draft you can change. Read it through before publishing.</p>
                    <label for="copyId" class="block text-sm font-medium text-gray-700 mb-1">Paper</label>
                    <div class="flex flex-wrap gap-3">
                        <select wire:model="copyId" id="copyId" class="flex-1 min-w-48 rounded border-gray-300 text-sm">
                            <option value="">Choose a paper</option>
                            @foreach ($platformPapers as $paper) <option value="{{ $paper->id }}">{{ $paper->title }} (Std {{ $paper->standard }})</option> @endforeach
                            @foreach ($managed->whereNotNull('school_id') as $paper) <option value="{{ $paper->id }}">{{ $paper->title }} (Std {{ $paper->standard }})</option> @endforeach
                        </select>
                        <button type="submit" wire:loading.attr="disabled" class="px-4 py-2 text-sm rounded bg-indigo-600 text-white hover:bg-indigo-700">Copy paper</button>
                    </div>
                    @error('copyId') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                </form>

                <form wire:submit="create" class="border-t pt-6">
                    <h3 class="font-semibold text-gray-900 mb-3">Write a new paper</h3>
                    <div class="grid sm:grid-cols-3 gap-4">
                        <div>
                            <label for="title" class="block text-sm font-medium text-gray-700 mb-1">Title</label>
                            <input type="text" wire:model="title" id="title" maxlength="150" class="w-full rounded border-gray-300 text-sm">
                            @error('title') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="standard" class="block text-sm font-medium text-gray-700 mb-1">Standard</label>
                            <select wire:model="standard" id="standard" class="w-full rounded border-gray-300 text-sm">
                                @foreach (CompetitiveExam::standards() as $std) <option value="{{ $std }}">Std {{ $std }}</option> @endforeach
                            </select>
                            @error('standard') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="duration" class="block text-sm font-medium text-gray-700 mb-1">Time (minutes)</label>
                            <input type="number" wire:model="duration" id="duration" min="10" max="480" class="w-full rounded border-gray-300 text-sm">
                            @error('duration') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                        </div>
                    </div>
                    <button type="submit" class="mt-4 px-4 py-2 text-sm rounded border border-gray-300 text-gray-700 hover:bg-gray-50">Create draft</button>
                </form>
            </div>
        @endif

        @if (! $isStudent && ! $isParent && ! $isSetter)
            <div class="bg-white rounded-lg shadow p-6 text-sm text-gray-600">
                Competitive exams are for students, their guardians, and teachers and school admins. If you teach, your school has to verify you first.
            </div>
        @endif
    </div>
</div>
