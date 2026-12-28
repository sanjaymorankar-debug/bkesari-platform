<?php

use App\Models\CompetitiveExam;
use App\Models\ExamAttempt;
use App\Models\School;
use App\Services\ExamAccessService;
use App\Services\ExamAnalysisService;
use App\Services\ExamAttemptService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/** For school management: every paper, class, topic and result in one school. */
new #[Layout('layouts.app')] class extends Component
{
    use WithPagination;

    #[Url]
    public string $school = '';

    #[Url]
    public string $paper = '';

    #[Url]
    public string $class = '';

    public string $search = '';

    public function mount(ExamAttemptService $attempts): void
    {
        $this->schoolId();
        $attempts->submitExpired();
    }

    /** The chosen school, only ever one this user helps to run. */
    private function schoolId(): int
    {
        $ids = app(ExamAccessService::class)->managedSchoolIds(Auth::user());
        abort_unless($ids !== [], 403, 'This page is for school management.');

        return in_array((int) $this->school, $ids, true) ? (int) $this->school : $ids[0];
    }

    public function updated(string $property): void
    {
        if ($property === 'school') {
            $this->paper = $this->class = '';
        }
        $this->resetPage();
    }

    public function with(ExamAccessService $access, ExamAnalysisService $analysis): array
    {
        $schoolId = $this->schoolId();
        // Short papers have the topics page.
        $marked = $access->attemptsInSchools([$schoolId])->whereNotNull('submitted_at')->whereHas('exam', fn ($q) => $q->where('kind', 'full'));

        $every = (clone $marked)->toBase()->get(['id', 'competitive_exam_id', 'student_user_id', 'class_grade', 'marks_awarded', 'marks_available']);
        $papers = CompetitiveExam::whereKey($every->pluck('competitive_exam_id')->unique()->all())
            ->orderBy('standard')->orderBy('title')->orderBy('id')->get();
        $classes = $every->pluck('class_grade')->map(fn ($c): string => $c ?? 'Not recorded')->uniqueStrict()
            ->sort(fn (string $a, string $b): int => strnatcasecmp($a, $b))->values();

        // A filter that no longer matches anything is ignored, not obeyed.
        $paper = $papers->contains('id', (int) $this->paper) ? (int) $this->paper : null;
        $class = $classes->contains($this->class) ? $this->class : null;

        $filtered = (clone $marked)
            ->when($paper, fn ($q) => $q->where('exam_attempts.competitive_exam_id', $paper))
            ->when($class !== null, fn ($q) => $class === 'Not recorded' ? $q->whereNull('exam_attempts.class_grade') : $q->where('exam_attempts.class_grade', $class));
        $rows = $every->when($paper, fn ($c) => $c->where('competitive_exam_id', $paper))
            ->when($class !== null, fn ($c) => $c->filter(fn ($r): bool => ($r->class_grade ?? 'Not recorded') === $class));

        $summary = fn (Collection $group): array => [
            'students' => $group->pluck('student_user_id')->unique()->count(),
            'sat' => $group->count(),
            'percent' => $analysis::average($group),
        ];
        $name = '%'.addcslashes(mb_strtolower(trim($this->search)), '%_\\').'%';

        return [
            'schools' => School::whereIn('id', $access->managedSchoolIds(Auth::user()))->orderBy('name')->get(['id', 'name']),
            'schoolId' => $schoolId,
            'papers' => $papers,
            'classes' => $classes,
            'total' => $summary($rows),
            'byPaper' => $papers->filter(fn ($p): bool => $rows->contains('competitive_exam_id', $p->id))
                ->map(fn ($p): array => ['paper' => $p, ...$summary($rows->where('competitive_exam_id', $p->id))]),
            'byClass' => $rows->groupBy(fn ($r): string => $r->class_grade ?? 'Not recorded')->sortKeysUsing('strnatcasecmp')->map($summary),
            'topics' => $analysis->topicsAcross($filtered)->groupBy('subject')->sortKeys(),
            'results' => (clone $filtered)
                ->join('users', 'users.id', '=', 'exam_attempts.student_user_id')
                ->when(trim($this->search) !== '', fn ($q) => $q->whereRaw("lower(users.name) like ? escape '\\'", [$name]))
                ->with('exam:id,title')
                ->orderBy('users.name')->orderBy('exam_attempts.id')
                ->select('exam_attempts.*', 'users.name as student_name')->paginate(50),
        ];
    }
}; ?>

<div>
    <x-slot name="title">Exam results for the school</x-slot>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Exam results for the school</h2>
    </x-slot>

    <div class="py-8 max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
        <a href="{{ route('competitive-exams.index') }}" wire:navigate class="text-sm text-indigo-600 hover:underline">All papers</a>

        <div class="bg-white rounded-lg shadow p-6">
            <div class="grid sm:grid-cols-3 gap-4">
                @if ($schools->count() > 1)
                    <div>
                        <label for="school" class="block text-sm font-medium text-gray-700 mb-1">School</label>
                        <select wire:model.live="school" id="school" class="w-full rounded border-gray-300 text-sm">
                            @foreach ($schools as $s) <option value="{{ $s->id }}" @selected($s->id === $schoolId)>{{ $s->name }}</option> @endforeach
                        </select>
                    </div>
                @endif
                <div>
                    <label for="paper" class="block text-sm font-medium text-gray-700 mb-1">Paper</label>
                    <select wire:model.live="paper" id="paper" class="w-full rounded border-gray-300 text-sm">
                        <option value="">All papers</option>
                        @foreach ($papers as $p) <option value="{{ $p->id }}">{{ $p->title }} (Std {{ $p->standard }})</option> @endforeach
                    </select>
                </div>
                <div>
                    <label for="class" class="block text-sm font-medium text-gray-700 mb-1">Class</label>
                    <select wire:model.live="class" id="class" class="w-full rounded border-gray-300 text-sm">
                        <option value="">All classes</option>
                        @foreach ($classes as $c) <option value="{{ $c }}">{{ $c }}</option> @endforeach
                    </select>
                </div>
            </div>
            <dl class="grid grid-cols-3 gap-4 mt-6">
                @foreach (['Students' => $total['students'], 'Papers marked' => $total['sat'], 'Average' => $total['percent'].'%'] as $label => $value)
                    <div class="bg-gray-50 rounded p-4"><dt class="text-sm text-gray-600">{{ $label }}</dt><dd class="text-2xl font-semibold text-gray-900">{{ $value }}</dd></div>
                @endforeach
            </dl>
        </div>

        @if ($total['sat'] === 0)
            <div class="bg-white rounded-lg shadow p-6 text-sm text-gray-600">No student at this school has submitted a paper yet.</div>
        @else
            <div class="grid lg:grid-cols-2 gap-6 items-start">
                <div class="bg-white rounded-lg shadow p-6 overflow-x-auto">
                    <h3 class="font-semibold text-gray-900 mb-4">By paper</h3>
                    <table class="w-full text-sm text-left">
                        <thead class="text-gray-600 border-b"><tr><th scope="col" class="py-2 pr-4">Paper</th><th scope="col" class="py-2 pr-4 text-right">Students</th><th scope="col" class="py-2 pr-4 text-right">Average</th></tr></thead>
                        <tbody>
                            @foreach ($byPaper as $row)
                                <tr wire:key="paper-{{ $row['paper']->id }}" class="border-b last:border-0">
                                    <th scope="row" class="py-2 pr-4 font-normal"><a href="{{ route('competitive-exams.analysis', ['paper' => $row['paper']->id]) }}" wire:navigate class="text-indigo-600 hover:underline">{{ $row['paper']->title }}</a></th>
                                    <td class="py-2 pr-4 text-right tabular-nums">{{ $row['students'] }}</td><td class="py-2 pr-4 text-right tabular-nums">{{ $row['percent'] }}%</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="bg-white rounded-lg shadow p-6 overflow-x-auto">
                    <h3 class="font-semibold text-gray-900 mb-4">By class</h3>
                    <table class="w-full text-sm text-left">
                        <thead class="text-gray-600 border-b"><tr><th scope="col" class="py-2 pr-4">Class</th><th scope="col" class="py-2 pr-4 text-right">Students</th><th scope="col" class="py-2 pr-4 text-right">Papers marked</th><th scope="col" class="py-2 pr-4 text-right">Average</th></tr></thead>
                        <tbody>
                            @foreach ($byClass as $label => $row)
                                <tr wire:key="class-{{ $loop->index }}" class="border-b last:border-0">
                                    <th scope="row" class="py-2 pr-4 font-normal text-gray-900">{{ $label }}</th>
                                    <td class="py-2 pr-4 text-right tabular-nums">{{ $row['students'] }}</td><td class="py-2 pr-4 text-right tabular-nums">{{ $row['sat'] }}</td><td class="py-2 pr-4 text-right tabular-nums">{{ $row['percent'] }}%</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="bg-white rounded-lg shadow p-6">
                <h3 class="font-semibold text-gray-900 mb-1">By topic</h3>
                <p class="text-sm text-gray-600 mb-4">Marks earned, as a percentage of the marks on offer. Weakest topics first in each subject.</p>
                <div class="grid md:grid-cols-2 gap-x-10 gap-y-6">
                    @foreach ($topics as $subject => $group)
                        <div wire:key="subject-{{ $loop->index }}">
                            <h4 class="font-medium text-gray-900 mb-2">{{ $subject }}</h4>
                            <ul class="text-sm text-gray-700 space-y-1">
                                @foreach ($group as $t) <li class="flex justify-between gap-4"><span>{{ $t['topic'] }}</span><span class="tabular-nums">{{ $t['percent'] }}%</span></li> @endforeach
                            </ul>
                        </div>
                    @endforeach
                </div>
            </div>

            <div class="bg-white rounded-lg shadow p-6">
                <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
                    <h3 class="font-semibold text-gray-900">All results</h3>
                    <input type="search" wire:model.live.debounce.400ms="search" aria-label="Search by student name" placeholder="Student name" maxlength="100" class="rounded border-gray-300 text-sm">
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm text-left">
                        <thead class="text-gray-600 border-b"><tr>@foreach (['Student', 'Class', 'Paper', 'Marks', '%', 'Submitted'] as $heading) <th scope="col" class="py-2 pr-4">{{ $heading }}</th> @endforeach</tr></thead>
                        <tbody>
                            @forelse ($results as $attempt)
                                <tr wire:key="result-{{ $attempt->id }}" class="border-b last:border-0">
                                    <td class="py-2 pr-4"><a href="{{ route('competitive-exams.result', $attempt) }}" wire:navigate class="text-indigo-600 hover:underline">{{ $attempt->student_name }}</a></td>
                                    <td class="py-2 pr-4">{{ $attempt->class_grade ?? '—' }}</td>
                                    <td class="py-2 pr-4">{{ $attempt->exam->title }}</td>
                                    <td class="py-2 pr-4 whitespace-nowrap">{{ (float) $attempt->marks_awarded }} of {{ (float) $attempt->marks_available }}</td>
                                    <td class="py-2 pr-4">{{ $attempt->percentage() }}</td>
                                    <td class="py-2 pr-4 whitespace-nowrap">{{ $attempt->submitted_at->timezone('Asia/Kolkata')->format('j M Y') }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="py-4 text-gray-500">No student of that name has a result here.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <p class="text-xs text-gray-600 mt-4">Listed by name.</p>
                <div class="mt-4">{{ $results->links() }}</div>
            </div>
        @endif
    </div>
</div>
