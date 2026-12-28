<?php

namespace App\Services;

use App\Models\CompetitiveExam;
use App\Models\ExamAnswer;
use App\Models\ExamAttempt;
use App\Models\ExamQuestion;
use App\Models\ExamQuestionOption;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Turns marked papers into figures: by question, by topic, by class.
 *
 * It never decides who may see a paper. Callers pass a query of attempts that
 * ExamAccessService has already narrowed to what the viewer may see.
 *
 * A percentage is always marks earned over marks on offer, so a question left
 * blank counts as 0 rather than dropping out.
 */
class ExamAnalysisService
{
    public function __construct(private readonly ExamMarkingService $marking) {}

    /**
     * One marked paper, question by question and topic by topic.
     *
     * @return array{rows: Collection, subjects: Collection}
     */
    public function paper(ExamAttempt $attempt): array
    {
        $answers = $attempt->answers()->get()->keyBy('exam_question_id');

        $rows = $attempt->exam->questions()->with('options')->get()->values()->map(function (ExamQuestion $question, int $i) use ($answers): array {
            $selected = $answers->get($question->id)->selected_option_ids ?? [];

            return ['number' => $i + 1, 'question' => $question, 'selected' => $selected, ...$this->marking->mark($question, $selected)];
        });

        $score = fn (Collection $group): array => [
            'marks' => round($group->sum('marks'), 2),
            'full' => round($group->sum('full_marks'), 2),
            'percent' => self::percent($group->sum('marks'), $group->sum('full_marks')),
            'questions' => $group->count(),
        ];

        return [
            'rows' => $rows,
            'subjects' => $rows->groupBy(fn (array $r): string => $r['question']->subject)->map(fn (Collection $group): array => [
                ...$score($group),
                'topics' => $group->groupBy(fn (array $r): string => $r['question']->topicName())->map($score),
            ]),
        ];
    }

    /**
     * How a paper's questions were answered, keyed by question id.
     *
     * @param  Builder<ExamAttempt>  $attempts  marked attempts at this paper
     * @return Collection<int, array{correct: int, partly_correct: int, incorrect: int, unanswered: int, percent: int}>
     */
    public function questions(CompetitiveExam $exam, Builder $attempts): Collection
    {
        $sat = (clone $attempts)->count();
        $full = $this->fullMarks([$exam->id], 'exam_questions.id')->pluck('full', 'id');

        $given = ExamAnswer::query()
            ->whereIn('exam_attempt_id', (clone $attempts)->select('exam_attempts.id'))
            ->whereNotNull('result')
            ->groupBy('exam_question_id', 'result')
            ->selectRaw('exam_question_id, result, count(*) as answers, sum(marks_awarded) as marks')
            ->toBase()->get()->groupBy('exam_question_id');

        return $full->map(function ($fullMarks, $id) use ($given, $sat): array {
            $rows = $given->get($id, collect());
            $count = fn (string $result): int => (int) $rows->where('result', $result)->sum('answers');
            $answered = $count('correct') + $count('partly_correct') + $count('incorrect');

            return [
                'correct' => $count('correct'),
                'partly_correct' => $count('partly_correct'),
                'incorrect' => $count('incorrect'),
                // A question never opened has no answer row at all.
                'unanswered' => $sat - $answered,
                'percent' => self::percent((float) $rows->sum('marks'), (float) $fullMarks * $sat),
            ];
        });
    }

    /**
     * How many students ticked each option, for the questions on screen.
     *
     * @param  list<int>  $questionIds
     * @return array<int, int> option id => students
     */
    public function ticks(array $questionIds, Builder $attempts): array
    {
        $ticks = [];

        $answers = ExamAnswer::query()->whereIn('exam_question_id', $questionIds)
            ->whereIn('exam_attempt_id', (clone $attempts)->select('exam_attempts.id'))
            ->toBase()->select('selected_option_ids')->cursor();

        foreach ($answers as $answer) {
            foreach (json_decode($answer->selected_option_ids, true) ?? [] as $id) {
                $ticks[$id] = ($ticks[$id] ?? 0) + 1;
            }
        }

        return $ticks;
    }

    /**
     * Marks by topic for each attempt.
     *
     * @return array{topics: Collection, marks: array<int, array<string, float>>}
     *                                                                            topics: key => [subject, topic, questions, full] in paper order;
     *                                                                            marks: attempt id => topic key => marks
     */
    public function topics(CompetitiveExam $exam, Builder $attempts): array
    {
        $topics = $this->fullMarks([$exam->id], self::TOPIC)->mapWithKeys(fn ($row): array => [
            self::key($row->subject, $row->topic) => [
                'subject' => $row->subject, 'topic' => $row->topic,
                'questions' => (int) $row->questions, 'full' => (float) $row->full,
            ],
        ]);

        $marks = [];

        foreach ($this->topicMarks($attempts, ['exam_attempt_id'])->cursor() as $row) {
            $marks[$row->exam_attempt_id][self::key($row->subject, $row->topic)] = (float) $row->marks;
        }

        return ['topics' => $topics, 'marks' => $marks];
    }

    /**
     * Topics over any number of papers, weakest first.
     *
     * @return Collection<int, array{subject: string, topic: string, percent: int}>
     */
    public function topicsAcross(Builder $attempts): Collection
    {
        $sat = (clone $attempts)->reorder()->toBase()->groupBy('exam_attempts.competitive_exam_id')
            ->selectRaw('exam_attempts.competitive_exam_id as exam, count(*) as sat')->pluck('sat', 'exam');

        $offered = [];

        foreach ($this->fullMarks($sat->keys()->all(), self::TOPIC) as $row) {
            $key = self::key($row->subject, $row->topic);
            $offered[$key] = ($offered[$key] ?? 0) + (float) $row->full * $sat[$row->competitive_exam_id];
        }

        $earned = $this->topicMarks($attempts)->get()
            ->mapWithKeys(fn ($row): array => [self::key($row->subject, $row->topic) => (float) $row->marks]);

        return collect($offered)->map(function (float $full, string $key) use ($earned): array {
            [$subject, $topic] = explode("\t", $key);

            return ['subject' => $subject, 'topic' => $topic, 'percent' => self::percent($earned[$key] ?? 0, $full)];
        })->sortBy('percent')->values();
    }

    public static function percent(float $marks, float $full): int
    {
        return $full > 0 ? (int) round($marks / $full * 100) : 0;
    }

    /** Marks earned over marks on offer, for a set of marked attempts. */
    public static function average(Collection $attempts): int
    {
        return self::percent((float) $attempts->sum('marks_awarded'), (float) $attempts->sum('marks_available'));
    }

    private const TOPIC = 'exam_questions.subject, coalesce(exam_questions.topic, exam_questions.subject)';

    private static function key(string $subject, string $topic): string
    {
        return $subject."\t".$topic;
    }

    /** Marks on offer, for each group of questions, in paper order. */
    private function fullMarks(array $examIds, string $groupBy): Collection
    {
        $select = $groupBy === self::TOPIC
            ? 'exam_questions.subject as subject, coalesce(exam_questions.topic, exam_questions.subject) as topic'
            : 'exam_questions.id as id';

        return ExamQuestionOption::query()->toBase()
            ->join('exam_questions', 'exam_questions.id', '=', 'exam_question_options.exam_question_id')
            ->whereIn('exam_questions.competitive_exam_id', $examIds)
            ->groupByRaw('exam_questions.competitive_exam_id, '.$groupBy)
            ->orderByRaw('min(exam_questions.position)')
            ->selectRaw("exam_questions.competitive_exam_id, {$select}, count(distinct exam_questions.id) as questions, "
                .'sum(case when exam_question_options.is_correct then exam_question_options.marks else 0 end) as "full"')
            ->get();
    }

    /** @param list<string> $alsoBy */
    private function topicMarks(Builder $attempts, array $alsoBy = []): \Illuminate\Database\Query\Builder
    {
        $columns = implode('', array_map(fn (string $c): string => "exam_answers.{$c}, ", $alsoBy));

        return ExamAnswer::query()->toBase()
            ->join('exam_questions', 'exam_questions.id', '=', 'exam_answers.exam_question_id')
            ->whereIn('exam_answers.exam_attempt_id', (clone $attempts)->reorder()->select('exam_attempts.id'))
            ->groupByRaw($columns.self::TOPIC)
            ->selectRaw($columns.'exam_questions.subject as subject, coalesce(exam_questions.topic, exam_questions.subject) as topic, '
                .'sum(coalesce(exam_answers.marks_awarded, 0)) as marks');
    }
}
