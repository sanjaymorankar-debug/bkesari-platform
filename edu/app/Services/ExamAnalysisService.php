<?php

namespace App\Services;

use App\Models\CompetitiveExam;
use App\Models\ExamAnswer;
use App\Models\ExamAttempt;
use App\Models\ExamAttemptQuestion;
use App\Models\ExamQuestion;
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
     * @return array{rows: Collection, subjects: Collection, levels: Collection}
     */
    public function paper(ExamAttempt $attempt): array
    {
        $answers = $attempt->answers()->get()->keyBy('exam_question_id');

        $rows = $attempt->given()->with('question.options')->get()->values()->map(function (ExamAttemptQuestion $given, int $i) use ($answers): array {
            $question = $given->asSeen();
            $selected = $answers->get($question->id)->selected_option_ids ?? [];

            return ['number' => $i + 1, 'question' => $question, 'reason' => $given->reason, 'selected' => $selected, ...$this->marking->mark($question, $selected)];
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
            // How the marks went at each level of difficulty.
            'levels' => collect(ExamQuestion::LEVELS)->map(fn (string $name, int $level): array => [
                'name' => $name, ...$score($rows->filter(fn (array $r): bool => $r['question']->difficulty === $level)),
            ])->filter(fn (array $l): bool => $l['questions'] > 0),
        ];
    }

    /**
     * How a paper's questions were answered, keyed by question id. Students of
     * an adaptive paper get different questions, so each has its own count.
     *
     * @param  Builder<ExamAttempt>  $attempts  marked attempts at this paper
     * @return Collection<int, array{given: int, correct: int, partly_correct: int, incorrect: int, unanswered: int, percent: int}>
     */
    public function questions(CompetitiveExam $exam, Builder $attempts): Collection
    {
        $offered = $this->offered($attempts)->groupBy('exam_questions.id')
            ->orderByRaw('min(case when exam_questions.competitive_exam_id is null then 1 else 0 end), min(exam_questions.position), exam_questions.id')
            ->selectRaw('exam_questions.id as id, count(*) as given, sum('.self::FULL.') as "full"')->get()->keyBy('id');

        $given = ExamAnswer::query()
            ->whereIn('exam_attempt_id', (clone $attempts)->select('exam_attempts.id'))
            ->whereNotNull('result')
            ->groupBy('exam_question_id', 'result')
            ->selectRaw('exam_question_id, result, count(*) as answers, sum(marks_awarded) as marks')
            ->toBase()->get()->groupBy('exam_question_id');

        return $offered->map(function ($offer, $id) use ($given): array {
            $rows = $given->get($id, collect());
            $count = fn (string $result): int => (int) $rows->where('result', $result)->sum('answers');
            $answered = $count('correct') + $count('partly_correct') + $count('incorrect');

            return [
                'given' => (int) $offer->given,
                'correct' => $count('correct'),
                'partly_correct' => $count('partly_correct'),
                'incorrect' => $count('incorrect'),
                // A question never opened has no answer row at all.
                'unanswered' => (int) $offer->given - $answered,
                'percent' => self::percent((float) $rows->sum('marks'), (float) $offer->full),
            ];
        });
    }

    /**
     * How many students ticked each option, for the questions on screen.
     *
     * @param  list<int>  $questionIds
     * @return array<int|string, int> option id => students, and "none-{question id}" for "None of these"
     */
    public function ticks(array $questionIds, Builder $attempts): array
    {
        $ticks = [];

        $answers = ExamAnswer::query()->whereIn('exam_question_id', $questionIds)
            ->whereIn('exam_attempt_id', (clone $attempts)->select('exam_attempts.id'))
            ->toBase()->select('exam_question_id', 'selected_option_ids')->cursor();

        foreach ($answers as $answer) {
            foreach (json_decode($answer->selected_option_ids, true) ?? [] as $id) {
                $key = $id === ExamQuestion::NONE ? 'none-'.$answer->exam_question_id : $id;
                $ticks[$key] = ($ticks[$key] ?? 0) + 1;
            }
        }

        return $ticks;
    }

    /**
     * Marks by topic for each attempt.
     *
     * @return array{topics: Collection, marks: array<int, array<string, float>>, offered: array<int, array<string, float>>}
     *                                                                                                                       topics: key => [subject, topic, questions] in paper order;
     *                                                                                                                       marks and offered: attempt id => topic key => marks earned, marks on offer
     */
    public function topics(CompetitiveExam $exam, Builder $attempts): array
    {
        $topics = $this->offered($attempts)->groupByRaw(self::TOPIC)->orderByRaw('min(exam_attempt_questions.position)')
            ->selectRaw(self::NAMED.', count(distinct exam_questions.id) as questions')->get()
            ->mapWithKeys(fn ($row): array => [self::key($row->subject, $row->topic) => ['subject' => $row->subject, 'topic' => $row->topic, 'questions' => (int) $row->questions]]);

        $marks = $offered = [];

        foreach ($this->topicMarks($attempts, ['exam_attempt_id'])->cursor() as $row) {
            $marks[$row->exam_attempt_id][self::key($row->subject, $row->topic)] = (float) $row->marks;
        }

        foreach ($this->offered($attempts)->groupByRaw('exam_attempt_questions.exam_attempt_id, '.self::TOPIC)
            ->selectRaw('exam_attempt_questions.exam_attempt_id, '.self::NAMED.', sum('.self::FULL.') as "full"')->cursor() as $row) {
            $offered[$row->exam_attempt_id][self::key($row->subject, $row->topic)] = (float) $row->full;
        }

        return ['topics' => $topics, 'marks' => $marks, 'offered' => $offered];
    }

    /**
     * Topics over any number of papers, weakest first.
     *
     * @return Collection<int, array{subject: string, topic: string, percent: int}>
     */
    public function topicsAcross(Builder $attempts): Collection
    {
        $offered = $this->offered($attempts)->groupByRaw(self::TOPIC)->selectRaw(self::NAMED.', sum('.self::FULL.') as "full"')->get()
            ->mapWithKeys(fn ($row): array => [self::key($row->subject, $row->topic) => (float) $row->full]);

        $earned = $this->topicMarks($attempts)->get()
            ->mapWithKeys(fn ($row): array => [self::key($row->subject, $row->topic) => (float) $row->marks]);

        return $offered->map(function (float $full, string $key) use ($earned): array {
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

    private const NAMED = 'exam_questions.subject as subject, coalesce(exam_questions.topic, exam_questions.subject) as topic';

    /** A question's full marks: its own where no option is right, else its right options'. */
    private const FULL = 'case when exam_questions.none_correct then coalesce(exam_questions.marks, 0) else '
        .'(select coalesce(sum(o.marks), 0) from exam_question_options o where o.exam_question_id = exam_questions.id and o.is_correct) end';

    private const TOPIC = 'exam_questions.subject, coalesce(exam_questions.topic, exam_questions.subject)';

    private static function key(string $subject, string $topic): string
    {
        return $subject."\t".$topic;
    }

    /** The questions given in these attempts, each with the marks it offered. */
    private function offered(Builder $attempts): \Illuminate\Database\Query\Builder
    {
        return ExamAttemptQuestion::query()->toBase()
            ->join('exam_questions', 'exam_questions.id', '=', 'exam_attempt_questions.exam_question_id')
            ->whereIn('exam_attempt_questions.exam_attempt_id', (clone $attempts)->reorder()->select('exam_attempts.id'));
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
