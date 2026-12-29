<?php

use App\Models\CompetitiveExam;
use App\Models\ExamAttempt;
use App\Models\ExamClassSetting;
use App\Models\ParentSchoolRelationship;
use App\Models\School;
use App\Services\ExamAccessService;
use App\Services\ExamAttemptService;
use App\Services\ExamPaperService;
use App\Services\ExamReportCardService;
use App\Services\QuestionBankService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/**
 * One front door for competitive exams: students see papers to sit, guardians
 * see their children's marks, teachers and school management see the reports,
 * and the paper-setting team writes the papers.
 */
new #[Layout('layouts.app')] class extends Component
{
    public string $title = '';

    public string $standard = '4';

    public string $duration = '180';

    public string $copyId = '';

    public function mount(ExamAttemptService $attempts): void
    {
        $attempts->submitExpired();
    }

    private function authorizeSetter(): void
    {
        abort_unless(app(ExamAccessService::class)->canSet(Auth::user()), 403, 'Only the paper-setting team can write papers.');
    }

    public function create(): void
    {
        $this->authorizeSetter();

        $data = $this->validate([
            'title' => ['required', 'string', 'max:150'],
            'standard' => ['required', 'integer', 'between:'.CompetitiveExam::FIRST_STANDARD.','.CompetitiveExam::LAST_STANDARD],
            'duration' => ['required', 'integer', 'between:10,480'],
        ]);

        $exam = CompetitiveExam::create([
            'title' => $data['title'],
            'standard' => (int) $data['standard'],
            'duration_minutes' => (int) $data['duration'],
            'created_by_user_id' => Auth::id(),
        ]);

        $this->redirectRoute('competitive-exams.edit', $exam, navigate: true);
    }

    public function copy(ExamPaperService $papers): void
    {
        $this->authorizeSetter();
        $this->validate(['copyId' => ['required', 'integer']], [], ['copyId' => 'paper']);

        $source = CompetitiveExam::findOrFail((int) $this->copyId);

        $this->redirectRoute('competitive-exams.edit', $papers->copy($source, null, Auth::user()), navigate: true);
    }

    public function with(ExamAccessService $access): array
    {
        $user = Auth::user();
        $schoolIds = $access->staffSchoolIds($user);
        $isSetter = $access->canSet($user);
        $manages = $access->managedSchoolIds($user) !== [];

        $children = $user->hasRole('parent')
            ? ParentSchoolRelationship::where('user_id', $user->id)->where('status', 'verified')
                ->whereNotNull('student_user_id')->pluck('student_user_id')->unique()
            : collect();

        $papers = $user->hasRole('student')
            ? $access->papersFor($user)->withCount('questions')->orderByRaw("case when kind = 'topic' then 0 else 1 end")->orderBy('title')->get()
            : CompetitiveExam::query()->whereRaw('1 = 0')->get();
        $myAttempts = ExamAttempt::where('student_user_id', $user->id)->with('exam')->latest('started_at')->get()->keyBy('competitive_exam_id');

        return [
            'isStudent' => $user->hasRole('student'),
            'teaches' => $schoolIds !== [],
            'manages' => $manages,
            'isSetter' => $isSetter,
            'writesBank' => app(QuestionBankService::class)->canWrite($user),
            'papers' => $papers,
            'closing' => $access->closingTimes($user, $papers->modelKeys()),
            'comingUp' => $user->hasRole('student') ? $access->comingUpFor($user) : collect(),
            'myAttempts' => $myAttempts,
            // A child who has moved up a class still finds last year's marks.
            'pastAttempts' => $myAttempts->except($papers->modelKeys())->filter(fn (ExamAttempt $a): bool => $a->isSubmitted()),
            'childAttempts' => $children->isEmpty() ? collect() : ExamAttempt::whereIn('student_user_id', $children)
                ->whereNotNull('submitted_at')->with(['exam', 'student:id,name'])->latest('submitted_at')->get(),
            'isParent' => $user->hasRole('parent'),
            'getsEmail' => app(ExamReportCardService::class)->canEmail($user),
            'managed' => $isSetter
                ? CompetitiveExam::where('kind', 'full')->with('school:id,name')->withCount(['questions', 'attempts'])->latest('id')->get()
                : collect(),
            // Full papers the school can set for its classes, or has.
            'toSet' => $manages ? CompetitiveExam::where('kind', 'full')->where('status', 'published')
                ->where(fn ($q) => $q->whereNull('school_id')->orWhereIn('school_id', $schoolIds))->orderBy('standard')->orderBy('id')->get() : collect(),
            // Every paper this person's own students have sat.
            'satPapers' => $schoolIds === [] ? collect()
                : CompetitiveExam::where('kind', 'full')->whereIn('id', $access->attemptsVisibleToStaff($user)->select('competitive_exam_id'))
                    ->orderBy('standard')->orderBy('id')->get(['id', 'title', 'standard']),
            'topicSchools' => School::whereIn('id', $schoolIds)->orderBy('name')->get(['id', 'name']),
            'platformPapers' => $isSetter
                ? CompetitiveExam::where('kind', 'full')->orderBy('standard')->orderBy('id')->get(['id', 'title', 'standard'])
                : collect(),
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
                @foreach ($topicSchools as $s) <a href="{{ route('school-erp.topics', $s) }}" wire:navigate class="px-4 py-2 text-sm rounded border border-gray-300 text-gray-700 hover:bg-gray-50">Syllabus{{ $topicSchools->count() > 1 ? ', '.$s->name : '' }}</a> @endforeach
                @if ($manages) <a href="{{ route('competitive-exams.school') }}" wire:navigate class="px-4 py-2 text-sm rounded border border-gray-300 text-gray-700 hover:bg-gray-50">Results for the whole school</a> @endif
            </nav>
        @endif

        @if ($writesBank)
            <div class="bg-white rounded-lg shadow p-6 flex flex-wrap items-center justify-between gap-4">
                <p class="text-sm text-gray-700">{{ $isSetter ? 'Questions by chapter and level, from the team and from teachers.' : 'Write questions for your chapters. Students get them once the paper-setting team has approved them.' }}</p>
                <a href="{{ route('competitive-exams.bank') }}" wire:navigate class="px-4 py-2 text-sm rounded border border-gray-300 text-gray-700 hover:bg-gray-50">Question bank</a>
            </div>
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
                            <div class="text-xs text-gray-500">Std {{ $paper->standard }} &middot; {{ $paper->length() }} questions &middot; {{ $paper->duration_minutes }} minutes @isset ($closing[$paper->id]) &middot; closes {{ ExamClassSetting::at($closing[$paper->id]) }} @endisset</div>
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

                @if ($comingUp->isNotEmpty())
                    <h4 class="font-medium text-gray-900 mt-6 mb-2">Coming up</h4>
                    @foreach ($comingUp as $set)
                        <div wire:key="coming-{{ $set->id }}" class="py-3 border-b last:border-0">
                            <div class="text-sm text-gray-900">{{ $set->exam->title }}</div>
                            <div class="text-xs text-gray-600">{{ $set->when() }} &middot; {{ $set->exam->duration_minutes }} minutes</div>
                        </div>
                    @endforeach
                @endif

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
                    @if ($getsEmail) Each report card is also emailed to you: a full paper as soon as it is submitted, and the day’s chapter papers together in the evening.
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

        @if ($satPapers->isNotEmpty())
            <div class="bg-white rounded-lg shadow p-6">
                <h3 class="font-semibold text-gray-900 mb-4">Reports: papers your students have sat</h3>
                @foreach ($satPapers as $paper)
                    <div wire:key="sat-{{ $paper->id }}" class="flex flex-wrap items-center justify-between gap-3 py-3 border-b last:border-0 text-sm">
                        <span class="text-gray-900">{{ $paper->title }} <span class="text-gray-600">(Std {{ $paper->standard }})</span></span>
                        <a href="{{ route('competitive-exams.results', $paper) }}" wire:navigate aria-label="Report of {{ $paper->title }}" class="text-indigo-600 hover:underline">Report</a>
                    </div>
                @endforeach
            </div>
        @endif

        @if ($manages)
            <div class="bg-white rounded-lg shadow p-6">
                <h3 class="font-semibold text-gray-900 mb-1">Set a paper for a class</h3>
                <p class="text-sm text-gray-600 mb-4">The paper-setting team writes the papers. You choose which class sits one, and when.</p>
                @forelse ($toSet as $paper)
                    <div wire:key="toset-{{ $paper->id }}" class="flex flex-wrap items-center justify-between gap-3 py-3 border-b last:border-0 text-sm">
                        <span class="text-gray-900">{{ $paper->title }} <span class="text-gray-600">(Std {{ $paper->standard }}, {{ $paper->duration_minutes }} minutes)</span></span>
                        <a href="{{ route('competitive-exams.schedule', $paper) }}" wire:navigate aria-label="Set {{ $paper->title }} for a class" class="text-indigo-600 hover:underline">Classes and times</a>
                    </div>
                @empty
                    <p class="text-sm text-gray-500">No paper is published yet.</p>
                @endforelse
            </div>
        @endif

        @if ($isSetter)
            <nav aria-label="Paper setting" class="bg-white rounded-lg shadow p-6">
                <a href="{{ route('competitive-exams.topics') }}" wire:navigate class="inline-block px-4 py-2 text-sm rounded bg-indigo-600 text-white hover:bg-indigo-700">Syllabus and short papers</a>
            </nav>
            <div class="bg-white rounded-lg shadow p-6">
                <h3 class="font-semibold text-gray-900 mb-4">Full papers</h3>
                @forelse ($managed as $paper)
                    <div wire:key="managed-{{ $paper->id }}" class="flex flex-wrap items-center justify-between gap-3 py-3 border-b last:border-0">
                        <div>
                            <div class="text-sm font-medium text-gray-900">{{ $paper->title }}</div>
                            <div class="text-xs text-gray-500">
                                Std {{ $paper->standard }} &middot; {{ $paper->school?->name ?? 'Every school' }} &middot;
                                {{ $paper->questions_count }} of {{ CompetitiveExam::QUESTIONS_PER_EXAM }} questions &middot;
                                {{ $paper->isPublished() ? 'Published' : 'Draft' }}
                            </div>
                        </div>
                        <a href="{{ route('competitive-exams.edit', $paper) }}" wire:navigate aria-label="{{ $paper->isPublished() ? 'View' : 'Edit' }} {{ $paper->title }}" class="text-sm text-indigo-600 hover:underline">{{ $paper->isPublished() ? 'View' : 'Edit' }}</a>
                    </div>
                @empty
                    <p class="text-sm text-gray-500">No papers yet. Copy a starter paper below, or write one from scratch.</p>
                @endforelse
            </div>

            <div class="bg-white rounded-lg shadow p-6 space-y-6">
                <form wire:submit="copy">
                    <h3 class="font-semibold text-gray-900 mb-1">Start from a ready paper</h3>
                    <p class="text-sm text-gray-600 mb-3">Copies all 200 questions into a draft you can change. Read it through before publishing.</p>
                    <label for="copyId" class="block text-sm font-medium text-gray-700 mb-1">Paper</label>
                    <div class="flex flex-wrap gap-3">
                        <select wire:model="copyId" id="copyId" class="flex-1 min-w-48 rounded border-gray-300 text-sm">
                            <option value="">Choose a paper</option>
                            @foreach ($platformPapers as $paper) <option value="{{ $paper->id }}">{{ $paper->title }} (Std {{ $paper->standard }})</option> @endforeach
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

        @if (! $isStudent && ! $isParent && ! $isSetter && ! $teaches)
            <div class="bg-white rounded-lg shadow p-6 text-sm text-gray-600">
                Competitive exams are for students, their guardians, teachers, school admins and the paper-setting team. If you teach, your school has to verify you first.
            </div>
        @endif
    </div>
</div>
