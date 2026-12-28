<?php

namespace App\Services;

use App\Models\ClassTeaching;
use App\Models\ClassTopic;
use App\Models\ExamAnswer;
use App\Models\ExamAttempt;
use App\Models\ExamQuestionOption;
use App\Models\SchoolClass;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The full picture from the online papers: every subject of a class, every
 * student in a subject, every subject of a student. Chapters come from the
 * syllabus the teacher marked, marks from the chapter papers and the full
 * papers. By roll number and by syllabus order, never by marks.
 *
 * It decides nothing about who may look; SchoolErpAccess does, before it is
 * asked.
 */
class ProgressReportService
{
    /** Under this share of the marks, a chapter is one to go over again. */
    public const HELP_BELOW = 40;

    public function __construct(private readonly ClassTopicService $topics) {}

    /** @return Collection<int, ClassTeaching> */
    public function teachings(SchoolClass $class): Collection
    {
        return $class->teachings()->with(['subject:id,name,school_id', 'teacher:id,name', 'schoolClass'])->get()->sortBy(fn (ClassTeaching $t): string => $t->subject->name, SORT_NATURAL | SORT_FLAG_CASE)->values();
    }

    /** One line for each subject of the class. */
    public function subjects(SchoolClass $class): Collection
    {
        $students = $class->enrolments()->whereNull('ended_on')->count();

        return $this->teachings($class)->map(function (ClassTeaching $t) use ($students): array {
            $rows = $this->students($t);
            $plan = $this->topics->progress($t);
            $given = $rows->sum('given');

            return [
                'teaching' => $t, 'done' => $plan['done'], 'total' => $plan['total'], 'expected' => $plan['expected'], 'students' => $students,
                'answered' => $given > 0 ? (int) round($rows->sum('answered') / $given * 100) : null,
                'average' => self::percentOf($rows->sum('marks'), $rows->sum('full')),
                'help' => $rows->filter(fn (array $r): bool => $r['average'] !== null && $r['average'] < self::HELP_BELOW)->count(),
            ];
        });
    }

    /** One line for each student in one subject of the class, by roll number. */
    public function students(ClassTeaching $t): Collection
    {
        $class = $t->schoolClass;
        $enrolled = $class->enrolments()->whereNull('ended_on')->with('student:id,name')->orderBy('roll_no')->get();
        $chapters = $this->chapters($t);
        $attempts = $this->attempts($enrolled->pluck('student_user_id')->all(), $chapters);
        $full = $this->fullPapers($enrolled->pluck('student_user_id')->all(), $t->subject->name, $class->school_id);

        return $enrolled->map(fn ($e): array => ['roll' => $e->roll_no, 'student' => $e->student, ...$this->line($chapters, $attempts->get($e->student_user_id, collect()), $full[$e->student_user_id] ?? null)]);
    }

    /** One part for each subject of a student's class, with every chapter. */
    public function student(User $student, SchoolClass $class): Collection
    {
        return $this->teachings($class)->map(function (ClassTeaching $t) use ($student, $class): array {
            $chapters = $this->chapters($t);
            $mine = $this->attempts([$student->id], $chapters)->get($student->id, collect());
            $full = $this->fullPapers([$student->id], $t->subject->name, $class->school_id)[$student->id] ?? null;

            return ['subject' => $t->subject->name, 'teacher' => $t->teacher->name, ...$this->line($chapters, $mine, $full)];
        });
    }

    /** Chapters the class has completed that had a paper, in syllabus order. */
    private function chapters(ClassTeaching $t): Collection
    {
        return ClassTopic::where('school_class_id', $t->school_class_id)->where('school_subject_id', $t->school_subject_id)
            ->with('topic')->get()->sortBy(fn (ClassTopic $c): array => [$c->topic->position, $c->topic->id])->values();
    }

    /**
     * Marked short papers on these chapters: student id => attempts. A chapter
     * taught again has a second paper, and both are here.
     */
    private function attempts(array $studentIds, Collection $chapters): Collection
    {
        return ExamAttempt::whereIn('student_user_id', $studentIds)->whereNotNull('submitted_at')
            ->whereHas('exam', fn ($q) => $q->where('kind', 'topic')->whereIn('exam_topic_id', $chapters->pluck('exam_topic_id')->all()))
            ->with('exam:id,exam_topic_id,title')->oldest('submitted_at')->get()->toBase()->groupBy('student_user_id');
    }

    /** @param array{marks: float, full: float}|null $fullPapers */
    private function line(Collection $chapters, Collection $attempts, ?array $fullPapers): array
    {
        $byTopic = $attempts->groupBy(fn (ExamAttempt $a): int => $a->exam->exam_topic_id);
        $withPaper = $chapters->filter(fn (ClassTopic $c): bool => $c->exam_class_setting_id !== null || $byTopic->has($c->exam_topic_id));

        $rows = $withPaper->map(function (ClassTopic $c) use ($byTopic): array {
            // The last paper counts: it shows where the student is now.
            $last = $byTopic->get($c->exam_topic_id)?->last();

            return ['chapter' => $c->topic->name, 'on' => $c->completed_on, 'attempt' => $last, 'percent' => $last ? (int) round($last->percentage()) : null];
        })->values();

        $sat = $rows->pluck('attempt')->filter();

        return [
            'chapters' => $rows, 'given' => $rows->count(), 'answered' => $sat->count(),
            'marks' => (float) $sat->sum('marks_awarded'), 'full' => (float) $sat->sum('marks_available'),
            'average' => self::percentOf((float) $sat->sum('marks_awarded'), (float) $sat->sum('marks_available')),
            'again' => $rows->filter(fn (array $r): bool => $r['percent'] !== null && $r['percent'] < self::HELP_BELOW)->pluck('chapter')->values(),
            'fullPapers' => $fullPapers === null ? null : self::percentOf($fullPapers['marks'], $fullPapers['full']),
        ];
    }

    /**
     * Marks in one subject over the full papers these students have sat.
     *
     * @return array<int, array{marks: float, full: float}> by student id
     */
    private function fullPapers(array $studentIds, string $subject, int $schoolId): array
    {
        $attempts = ExamAttempt::whereIn('student_user_id', $studentIds)->whereNotNull('submitted_at')
            ->whereHas('exam', fn ($q) => $q->where('kind', 'full')->where(fn ($s) => $s->whereNull('school_id')->orWhere('school_id', $schoolId)))
            ->get(['id', 'student_user_id', 'competitive_exam_id']);

        if ($attempts->isEmpty()) {
            return [];
        }

        $key = ClassTopicService::subjectKey($subject);
        $same = fn ($row): bool => ClassTopicService::subjectKey($row->subject) === $key;
        $offered = ExamQuestionOption::query()->toBase()->join('exam_questions', 'exam_questions.id', '=', 'exam_question_options.exam_question_id')
            ->whereIn('exam_questions.competitive_exam_id', $attempts->pluck('competitive_exam_id')->unique()->all())->where('exam_question_options.is_correct', true)
            ->groupBy('exam_questions.competitive_exam_id', 'exam_questions.subject')
            ->selectRaw('exam_questions.competitive_exam_id as exam, exam_questions.subject as subject, sum(exam_question_options.marks) as marks')->get()->filter($same)->groupBy('exam')->map(fn ($g): float => (float) $g->sum('marks'));
        $earned = ExamAnswer::query()->toBase()->join('exam_questions', 'exam_questions.id', '=', 'exam_answers.exam_question_id')
            ->whereIn('exam_answers.exam_attempt_id', $attempts->pluck('id')->all())->groupBy('exam_answers.exam_attempt_id', 'exam_questions.subject')
            ->selectRaw('exam_answers.exam_attempt_id as attempt, exam_questions.subject as subject, sum(coalesce(exam_answers.marks_awarded, 0)) as marks')->get()->filter($same)->groupBy('attempt')->map(fn ($g): float => (float) $g->sum('marks'));

        $out = [];

        foreach ($attempts as $a) {
            if (($on = $offered[$a->competitive_exam_id] ?? 0) > 0) {
                $out[$a->student_user_id]['marks'] = ($out[$a->student_user_id]['marks'] ?? 0) + ($earned[$a->id] ?? 0);
                $out[$a->student_user_id]['full'] = ($out[$a->student_user_id]['full'] ?? 0) + $on;
            }
        }

        return $out;
    }

    private static function percentOf(float $marks, float $full): ?int
    {
        return $full > 0 ? (int) round($marks / $full * 100) : null;
    }
}
