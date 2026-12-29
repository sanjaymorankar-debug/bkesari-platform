<?php

namespace App\Services;

use App\Models\CompetitiveExam;
use App\Models\ExamAttempt;
use App\Models\ExamAttemptQuestion;
use App\Models\ExamQuestion;
use App\Models\ExamQuestionOption;
use App\Models\ExamTopic;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Chooses each student's questions.
 *
 * In an adaptive paper the answers so far choose the next question:
 *  - Everyone starts at medium. Two right answers in a row go one level up, one
 *    wrong or missing answer goes one level down. Partly right stays.
 *  - After a wrong or missing answer comes another question on the same part of
 *    the chapter, one level easier, up to twice. Then the paper moves on.
 *  - Each subject of a full paper keeps its number of questions and its own level.
 *
 * It draws on the paper's own questions and on the approved questions of the
 * bank for the same chapter (short papers) or the same standard and subjects
 * (full papers). A student meets a question they had before only when nothing
 * else is left. Nothing here is shown to the student during the exam.
 */
class DifficultyEngine
{
    public const START = 2;

    /** Right answers in a row that raise the level. */
    public const RAISE_AFTER = 2;

    /** Questions like the one just missed, before moving on. */
    public const REPEATS = 2;

    /** The level after these results, in order. @param iterable<?string> $results */
    public static function level(iterable $results): int
    {
        $level = self::START;
        $inARow = 0;

        foreach ($results as $result) {
            if ($result === 'correct') {
                if (++$inARow === self::RAISE_AFTER) {
                    $level = min($level + 1, max(array_keys(ExamQuestion::LEVELS)));
                    $inARow = 0;
                }

                continue;
            }

            $inARow = 0;
            $level = $result === 'partly_correct' ? $level : max($level - 1, min(array_keys(ExamQuestion::LEVELS)));
        }

        return $level;
    }

    /** Gives a sitting that has just begun its questions: the first one, or all of them. */
    public function begin(ExamAttempt $attempt): void
    {
        $exam = $attempt->exam;
        $own = $exam->questions()->get(['id', 'subject', 'competitive_exam_id']);
        $adaptive = $exam->question_order === 'adaptive' || $own->isEmpty();
        $pool = $adaptive ? $this->pool($exam) : $exam->questions()->reorder();

        $attempt->forceFill([
            'adaptive' => $adaptive,
            'question_total' => $own->isNotEmpty() ? $own->count() : min((int) $exam->bank_questions, (clone $pool)->count()),
            // Offered on every question of the paper, or its presence would be a hint.
            'offers_none' => (clone $pool)->where('none_correct', true)->exists(),
        ])->saveQuietly();

        if ($adaptive) {
            $this->next($attempt);

            return;
        }

        // Shuffled inside each subject: the paper still goes subject by subject.
        $ids = $exam->question_order === 'shuffled'
            ? $own->groupBy('subject')->flatMap(fn (Collection $group): Collection => $group->shuffle()->pluck('id')) : $own->pluck('id');
        $this->give($attempt, $ids->all(), 'paper', 1, $exam->question_order === 'shuffled');
    }

    /** Gives the next question of an adaptive sitting, or null when it has them all. */
    public function next(ExamAttempt $attempt): ?ExamAttemptQuestion
    {
        $given = $attempt->given()->with('question:id,subject,topic,point,difficulty')->get();

        if ($given->count() >= $attempt->question_total) {
            return null;
        }

        $subject = $this->subjectOf($attempt->exam, $given->count() + 1);
        $before = $subject === null ? $given : $given->filter(fn (ExamAttemptQuestion $g): bool => $g->question->subject === $subject)->values();
        $level = self::level($before->pluck('result'));
        $left = $this->left($attempt, $subject);
        $last = $before->last();
        $repeats = $before->reverse()->takeWhile(fn (ExamAttemptQuestion $g): bool => $g->reason === 'again')->count();
        $chosen = null;
        $reason = 'level';

        if ($last !== null && in_array($last->result, ['incorrect', 'unanswered', null], true) && $repeats < self::REPEATS) {
            // The level has already come down for the miss; it is never above the question missed.
            $easier = max(1, min($level, $last->question->difficulty - 1));
            $chosen = $left->filter(fn ($q): bool => $q->topic === $last->question->topic)
                ->sortBy(fn ($q): array => [$last->question->point !== null && $q->point !== $last->question->point, $q->had, abs($q->difficulty - $easier), $q->draw])->first();
            $reason = $chosen === null ? 'level' : 'again';
        }

        $asked = $before->countBy(fn (ExamAttemptQuestion $g): string => (string) $g->question->topic);
        $chosen ??= $left->sortBy(fn ($q): array => [$q->had, abs($q->difficulty - $level), $asked[(string) $q->topic] ?? 0, $q->draw])->first();

        if ($chosen === null) {
            // Questions were retired after this sitting began: it is shorter, not stuck.
            $attempt->forceFill(['question_total' => $given->count()])->saveQuietly();

            return null;
        }

        $this->give($attempt, [$chosen->id], $reason, $given->count() + 1, true);

        return $attempt->given()->where('position', $given->count() + 1)->first();
    }

    /**
     * The questions a student never reached, given at the level they were at.
     * Without them, handing in after three right answers would be full marks.
     */
    public function giveUnreached(ExamAttempt $attempt): void
    {
        $given = $attempt->given()->with('question:id,subject')->get();
        $position = $given->count() + 1;
        $wanted = [];

        for ($p = $position; $p <= $attempt->question_total; $p++) {
            $subject = $this->subjectOf($attempt->exam, $p);
            $wanted[$subject ?? ''] = ($wanted[$subject ?? ''] ?? 0) + 1;
        }

        foreach ($wanted as $subject => $count) {
            $subject = $subject === '' ? null : (string) $subject;
            $level = self::level($given->filter(fn (ExamAttemptQuestion $g): bool => $subject === null || $g->question->subject === $subject)->pluck('result'));
            $ids = $this->left($attempt, $subject)->sortBy(fn ($q): array => [$q->had, abs($q->difficulty - $level), $q->draw])->take($count)->pluck('id')->all();
            $this->give($attempt, $ids, 'unreached', $position, true);
            $position += count($ids);
        }
    }

    /** The level reached, over the subjects of the paper; questions never reached do not count. */
    public function reached(ExamAttempt $attempt): int
    {
        $given = $attempt->given()->where('reason', '!=', 'unreached')->with('question:id,subject')->get();

        // The question on screen when the paper was handed in or time ran out says nothing about the level.
        if ($given->last()?->result === 'unanswered') {
            $given->pop();
        }

        $levels = $given->groupBy(fn (ExamAttemptQuestion $g): string => $g->question->subject)
            ->map(fn (Collection $group): int => self::level($group->pluck('result')));

        return $levels->isEmpty() ? self::START : (int) round($levels->average());
    }

    /** Every question this paper can ask. @return Builder<ExamQuestion> */
    private function pool(CompetitiveExam $exam): Builder
    {
        return ExamQuestion::query()->where(fn (Builder $any) => $any
            ->where('competitive_exam_id', $exam->id)
            ->orWhere(fn (Builder $bank) => $bank->where('bank_status', 'approved')
                ->whereNotIn('question_text', ExamQuestion::where('competitive_exam_id', $exam->id)->select('question_text'))
                ->when($exam->isShort(), fn (Builder $q) => $q->where('exam_topic_id', $exam->exam_topic_id), fn (Builder $q) => $q
                    ->whereIn('subject', ExamQuestion::where('competitive_exam_id', $exam->id)->select('subject'))
                    ->whereIn('exam_topic_id', ExamTopic::where('standard', $exam->standard)->select('id')))));
    }

    /** What the pool still has for this student, each with a random draw for ties. */
    private function left(ExamAttempt $attempt, ?string $subject): Collection
    {
        $left = $this->pool($attempt->exam)->whereNotIn('id', $attempt->given()->reorder()->select('exam_question_id'))
            ->when($subject !== null, fn (Builder $q) => $q->where('subject', $subject))
            ->toBase()->get(['id', 'topic', 'point', 'difficulty']);
        $had = ExamAttemptQuestion::whereIn('exam_question_id', $left->pluck('id'))
            ->whereIn('exam_attempt_id', ExamAttempt::where('student_user_id', $attempt->student_user_id)->whereKeyNot($attempt->id)->select('id'))
            ->pluck('exam_question_id')->flip();

        return $left->each(function ($q) use ($had): void {
            $q->had = $had->has($q->id);
            $q->draw = random_int(0, PHP_INT_MAX);
        });
    }

    /** The subject at a place of a full paper: as many of each, in the order the team wrote them. Null for a short paper. */
    private function subjectOf(CompetitiveExam $exam, int $position): ?string
    {
        if ($exam->isShort()) {
            return null;
        }

        $this->subjects[$exam->id] ??= $exam->questions()->pluck('subject')->countBy()->all();

        foreach ($this->subjects[$exam->id] as $subject => $count) {
            if (($position -= $count) <= 0) {
                return (string) $subject;
            }
        }

        return null;
    }

    /** @var array<int, array<string, int>> */
    private array $subjects = [];

    /** @param list<int> $questionIds */
    private function give(ExamAttempt $attempt, array $questionIds, string $reason, int $from, bool $shuffle): void
    {
        $now = now()->toDateTimeString();
        $options = $shuffle ? ExamQuestionOption::whereIn('exam_question_id', $questionIds)->orderBy('position')->get(['id', 'exam_question_id', 'option_text'])->groupBy('exam_question_id') : collect();

        $rows = array_map(fn (int $id, int $i): array => [
            'exam_attempt_id' => $attempt->id, 'exam_question_id' => $id, 'position' => $from + $i, 'reason' => $reason,
            'option_order' => $shuffle ? json_encode($this->shuffled($options->get($id, collect()))) : null, 'created_at' => $now, 'updated_at' => $now,
        ], array_values($questionIds), array_keys(array_values($questionIds)));

        foreach (array_chunk($rows, 100) as $chunk) {
            ExamAttemptQuestion::insert($chunk);
        }
    }

    /** @return list<int> option ids in a new order, unless an option speaks of the others ("Both A and B", "All of the above") */
    private function shuffled(Collection $options): array
    {
        $placed = $options->contains(fn (ExamQuestionOption $o): bool => preg_match('/\b(above|below|both|all of|none of|neither|either)\b|\b[A-F]\s*(,|and|or|&)\s*[A-F]\b/iu', $o->option_text) === 1);

        return ($placed ? $options : $options->shuffle())->pluck('id')->all();
    }
}
