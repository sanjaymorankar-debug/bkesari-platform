<?php

use App\Models\CompetitiveExam;
use App\Models\ExamAttempt;
use App\Services\ExamAccessService;
use App\Services\ExamAnalysisService;
use App\Services\ExamAttemptService;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/**
 * For teachers: how students did on every topic of a paper, class by class
 * and student by student. Listed by name; nobody is ranked.
 */
new #[Layout('layouts.app')] class extends Component
{
    use WithPagination;

    #[Url]
    public string $paper = '';

    #[Url]
    public string $class = '';

    /** '' shows whole subjects; a subject shows its topics. */
    #[Url]
    public string $subject = '';

    public function mount(ExamAttemptService $attempts): void
    {
        $this->authorizeSetter();
        $attempts->submitExpired();
    }

    private function authorizeSetter(): void
    {
        abort_unless(app(ExamAccessService::class)->staffSchoolIds(Auth::user()) !== [], 403,
            'This page is for teachers and school admins of a verified school.');
    }

    public function updated(string $property): void
    {
        if ($property === 'paper') {
            $this->class = $this->subject = '';
        }
        $this->resetPage();
    }

    public function with(ExamAccessService $access, ExamAnalysisService $analysis): array
    {
        $this->authorizeSetter();

        // Short papers have the topics page.
        $marked = $access->attemptsVisibleToStaff(Auth::user())->whereNotNull('submitted_at')->whereHas('exam', fn ($q) => $q->where('kind', 'full'));
        $papers = CompetitiveExam::whereIn('id', (clone $marked)->select('competitive_exam_id'))
            ->orderBy('standard')->orderBy('title')->orderBy('id')->get();
        $exam = $papers->firstWhere('id', (int) $this->paper) ?? $papers->first();

        if (! $exam) {
            return ['exam' => null];
        }

        $marked->where('exam_attempts.competitive_exam_id', $exam->id);
        ['topics' => $topics, 'marks' => $marks, 'offered' => $offered] = $analysis->topics($exam, $marked);

        $all = $marked->with('student:id,name')->get();
        $classOf = fn (ExamAttempt $a): string => $a->class_grade ?? 'Not recorded';
        $byClass = $all->groupBy($classOf)->sortKeysUsing('strnatcasecmp');
        $inView = $byClass->get($this->class) ?? $all;

        $score = function (Collection $attempts, array $keys) use ($marks, $offered): ?int {
            $sum = fn (array $of): float => $attempts->sum(fn (ExamAttempt $a): float => array_sum(array_intersect_key($of[$a->id] ?? [], array_flip($keys))));
            $full = $sum($offered);

            // Null: an adaptive paper gave these students no question on it.
            return $full > 0 ? ExamAnalysisService::percent($sum($marks), $full) : null;
        };

        $subjects = $topics->groupBy('subject', preserveKeys: true);
        $shown = $subjects->has($this->subject) ? $this->subject : '';
        // Column heading => the topics it adds up.
        $columns = $shown === ''
            ? $subjects->map(fn (Collection $t): array => $t->keys()->all())
            : $subjects[$shown]->mapWithKeys(fn (array $t, string $key): array => [$t['topic'] => [$key]]);

        $students = $inView->sortBy([fn ($a, $b): int => strnatcasecmp($a->student->name, $b->student->name), ['id', 'asc']])->values();
        $page = $this->getPage();

        return [
            'exam' => $exam,
            'papers' => $papers,
            'classes' => $byClass->keys(),
            'subjects' => $subjects->keys(),
            'sat' => $inView->count(),
            'average' => $analysis::average($inView),
            'weakest' => $topics->map(fn (array $t, string $key): array => [...$t, 'percent' => $score($inView, [$key])])
                ->whereNotNull('percent')                ->sortBy('percent')->take(5)->values(),
            'topicRows' => $subjects->map(fn (Collection $group): Collection => $group->map(fn (array $t, string $key): array => [
                'topic' => $t['topic'], 'questions' => $t['questions'], 'all' => $score($all, [$key]),
                'classes' => $byClass->map(fn (Collection $a): ?int => $score($a, [$key])),
            ])->values()),
            'columns' => $columns->keys(),
            'shown' => $shown,
            'students' => new LengthAwarePaginator($students->forPage($page, 50)->map(fn (ExamAttempt $a): array => [
                'attempt' => $a, 'class' => $classOf($a),
                'scores' => $columns->map(fn (array $keys): ?int => $score(collect([$a]), $keys)),
            ])->values(), $students->count(), 50, $page),
        ];
    }
}; ?>

<div>
    <x-slot name="title">Topics and classes</x-slot>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Topics and classes</h2>
    </x-slot>

    <div class="py-8 max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
        <a href="{{ route('competitive-exams.index') }}" wire:navigate class="text-sm text-indigo-600 hover:underline">All papers</a>

        @if (! $exam)
            <div class="bg-white rounded-lg shadow p-6 text-sm text-gray-600">None of your students has submitted a paper yet. The analysis appears here once one has.</div>
        @else
            <div class="bg-white rounded-lg shadow p-6">
                <div class="grid sm:grid-cols-2 gap-4">
                    <div>
                        <label for="paper" class="block text-sm font-medium text-gray-700 mb-1">Paper</label>
                        <select wire:model.live="paper" id="paper" class="w-full rounded border-gray-300 text-sm">
                            @foreach ($papers as $p) <option value="{{ $p->id }}" @selected($p->id === $exam->id)>{{ $p->title }} (Std {{ $p->standard }})</option> @endforeach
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
                <p class="text-gray-900 mt-6"><span class="text-3xl font-bold">{{ $average }}%</span> average of the marks, {{ $sat }} {{ Str::plural('student', $sat) }}</p>

                <h3 class="font-semibold text-gray-900 mt-6 mb-2">Topics to go over first</h3>
                <ol class="text-sm text-gray-700 space-y-1">
                    @foreach ($weakest as $t)
                        <li class="flex justify-between gap-4"><span>{{ $t['topic'] }}{{ $t['topic'] !== $t['subject'] ? ' ('.$t['subject'].')' : '' }}</span><span class="tabular-nums">{{ $t['percent'] }}%</span></li>
                    @endforeach
                </ol>
            </div>

            <div class="bg-white rounded-lg shadow p-6">
                <h3 class="font-semibold text-gray-900 mb-1">Every topic, class by class</h3>
                <p class="text-sm text-gray-600 mb-4">Marks earned, as a percentage of the marks on offer. Questions left blank count as 0.</p>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm text-left">
                        <thead class="text-gray-600 border-b">
                            <tr>
                                <th scope="col" class="py-2 pr-4">Topic</th><th scope="col" class="py-2 pr-4 text-right">Questions</th><th scope="col" class="py-2 pr-4 text-right">All</th>
                                @foreach ($classes as $c) <th scope="col" class="py-2 pr-4 text-right whitespace-nowrap">{{ $c }}</th> @endforeach
                            </tr>
                        </thead>
                        @foreach ($topicRows as $name => $rows)
                            <tbody wire:key="topics-{{ $loop->index }}">
                                <tr class="bg-gray-50"><th scope="rowgroup" colspan="{{ 3 + $classes->count() }}" class="py-2 font-semibold text-gray-900">{{ $name }}</th></tr>
                                @foreach ($rows as $row)
                                    <tr class="border-b">
                                        <th scope="row" class="py-2 pr-4 font-normal text-gray-900">{{ $row['topic'] }}</th>
                                        <td class="py-2 pr-4 text-right tabular-nums">{{ $row['questions'] }}</td>
                                        <td class="py-2 pr-4 text-right tabular-nums font-medium">{{ $row['all'] === null ? '—' : $row['all'].'%' }}</td>
                                        @foreach ($classes as $c) <td class="py-2 pr-4 text-right tabular-nums">{{ $row['classes'][$c] === null ? '—' : $row['classes'][$c].'%' }}</td> @endforeach
                                    </tr>
                                @endforeach
                            </tbody>
                        @endforeach
                    </table>
                </div>
            </div>

            <div class="bg-white rounded-lg shadow p-6">
                <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
                    <h3 class="font-semibold text-gray-900">Every student{{ $classes->contains($class) ? ', '.$class : '' }}</h3>
                    <select wire:model.live="subject" aria-label="Columns" class="rounded border-gray-300 text-sm">
                        <option value="">All subjects</option>
                        @foreach ($subjects as $s) <option value="{{ $s }}">Topics in {{ $s }}</option> @endforeach
                    </select>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm text-left">
                        <thead class="text-gray-600 border-b">
                            <tr>
                                <th scope="col" class="py-2 pr-4">Student</th><th scope="col" class="py-2 pr-4">Class</th><th scope="col" class="py-2 pr-4 text-right">Total</th>
                                @foreach ($columns as $column) <th scope="col" class="py-2 pr-4 text-right">{{ $column }}</th> @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($students as $row)
                                <tr wire:key="student-{{ $row['attempt']->id }}" class="border-b last:border-0">
                                    <th scope="row" class="py-2 pr-4 font-normal whitespace-nowrap"><a href="{{ route('competitive-exams.result', $row['attempt']) }}" wire:navigate class="text-indigo-600 hover:underline">{{ $row['attempt']->student->name }}</a></th>
                                    <td class="py-2 pr-4 whitespace-nowrap">{{ $row['class'] }}</td>
                                    <td class="py-2 pr-4 text-right tabular-nums font-medium">{{ $row['attempt']->percentage() }}%</td>
                                    @foreach ($row['scores'] as $percent) <td class="py-2 pr-4 text-right tabular-nums">{{ $percent === null ? '—' : $percent.'%' }}</td> @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="text-xs text-gray-600 mt-4">Listed by name. Open a student for every topic and every answer.</p>
                <div class="mt-4">{{ $students->links() }}</div>
            </div>
        @endif
    </div>
</div>
