<?php

namespace App\Services;

use App\Models\CompetitiveExam;
use App\Models\ExamAnswer;
use App\Models\ExamAttempt;
use App\Models\ExamAttemptQuestion;
use App\Models\ExamQuestion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * One student's sitting of one paper: start, save answers, submit, mark.
 *
 * The clock is the server's. The countdown on the page is only a display, so
 * changing the device's time or keeping the page open buys nothing.
 */
class ExamAttemptService
{
    public function __construct(
        private readonly ExamAccessService $access,
        private readonly ExamMarkingService $marking,
        private readonly DifficultyEngine $engine,
    ) {}

    /** Start the paper, or return to the sitting already in progress. */
    public function start(User $student, CompetitiveExam $exam): ExamAttempt
    {
        // Locked so a setter cannot reopen the paper for editing in between.
        return DB::transaction(function () use ($student, $exam): ExamAttempt {
            $exam = CompetitiveExam::whereKey($exam->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->access->canSit($student, $exam), 403, 'This paper is not open to you.');

            $now = now()->startOfSecond();
            $class = $this->access->schoolClassFor($student, $exam);
            $ends = $now->copy()->addMinutes($exam->duration_minutes);
            // Whoever starts late has until the paper closes for the class.
            $closes = $class === null ? null : $exam->classSettings()->where('school_class_id', $class->id)->first()?->closes_at;

            return ExamAttempt::firstOrCreate(
                ['competitive_exam_id' => $exam->id, 'student_user_id' => $student->id],
                [
                    'started_at' => $now, 'ends_at' => $closes !== null && $closes->lessThan($ends) ? $closes : $ends,
                    'class_grade' => $class === null ? $this->access->classFor($student, $exam) : mb_substr($class->label(), 0, 20),
                    'school_class_id' => $class?->id,
                ],
            );
        });
    }

    /**
     * @param  list<int|string>  $optionIds
     *
     * @throws ValidationException
     */
    public function saveAnswer(ExamAttempt $attempt, int $questionId, array $optionIds, bool $markedForReview): void
    {
        DB::transaction(function () use ($attempt, $questionId, $optionIds, $markedForReview): void {
            // Locked so an answer cannot slip in while the paper is being marked.
            $attempt = ExamAttempt::whereKey($attempt->id)->lockForUpdate()->firstOrFail();

            if ($attempt->isSubmitted() || $attempt->isOutOfTime()) {
                throw ValidationException::withMessages(['answer' => 'Time is up, so this answer was not saved.']);
            }

            $given = $attempt->given()->where('exam_question_id', $questionId)->with('question.options')->firstOrFail();
            $question = $given->question;

            // The next question already told the student something about this answer.
            if ($attempt->adaptive && $given->isLocked()) {
                throw ValidationException::withMessages(['answer' => 'You have moved on from this question, so its answer stays.']);
            }

            $ids = array_values(array_unique(array_map('intval', $optionIds)));

            $offered = [...$question->options->pluck('id')->all(), ...($attempt->offers_none ? [ExamQuestion::NONE] : [])];

            if (array_diff($ids, $offered) !== [] || (in_array(ExamQuestion::NONE, $ids, true) && count($ids) > 1)
                || ($question->answer_type === 'one_correct' && count($ids) > 1)) {
                throw ValidationException::withMessages(['answer' => 'That is not a valid answer to this question.']);
            }

            ExamAnswer::updateOrCreate(
                ['exam_attempt_id' => $attempt->id, 'exam_question_id' => $question->id],
                ['selected_option_ids' => $ids, 'marked_for_review' => $markedForReview],
            );
        });
    }

    /**
     * The student moves on from an adaptive question. An answer is then final;
     * a question left empty can still be answered later. After the newest
     * question the engine gives another one, if there is one left.
     */
    public function moveOn(ExamAttempt $attempt, int $position): void
    {
        DB::transaction(function () use ($attempt, $position): void {
            $attempt = ExamAttempt::whereKey($attempt->id)->lockForUpdate()->firstOrFail();

            if (! $attempt->adaptive || $attempt->isSubmitted() || $attempt->isOutOfTime()) {
                return;
            }

            $given = $attempt->given()->where('position', $position)->with('question.options')->firstOrFail();

            if (! $given->isLocked()) {
                $ticked = $attempt->answers()->where('exam_question_id', $given->exam_question_id)->first()->selected_option_ids ?? [];
                $given->update(['result' => $this->marking->mark($given->question, $ticked)['result']]);
            }

            if ($position === (int) $attempt->given()->max('position')) {
                $this->engine->next($attempt);
            }
        });
    }

    /** Mark the paper. Safe to call twice: a marked paper is returned unchanged. */
    public function submit(ExamAttempt $attempt): ExamAttempt
    {
        return DB::transaction(function () use ($attempt): ExamAttempt {
            $attempt = ExamAttempt::whereKey($attempt->id)->lockForUpdate()->firstOrFail();

            if ($attempt->isSubmitted()) {
                return $attempt;
            }

            if ($attempt->adaptive) {
                $this->engine->giveUnreached($attempt);
            }

            $answers = $attempt->answers()->get()->keyBy('exam_question_id');
            $counts = array_fill_keys(array_keys(ExamAnswer::RESULTS), 0);
            $awarded = 0.0;
            $available = 0.0;
            $markedAlike = [];
            $results = [];

            foreach ($attempt->given()->with('question.options')->get() as $given) {
                $question = $given->question;
                $answer = $answers->get($question->id);
                $marked = $this->marking->mark($question, $answer->selected_option_ids ?? []);

                if ($answer) {
                    $markedAlike[$marked['result'].' '.$marked['marks']]['values'] = ['result' => $marked['result'], 'marks_awarded' => $marked['marks']];
                    $markedAlike[$marked['result'].' '.$marked['marks']]['ids'][] = $answer->id;
                }

                $results[$marked['result']][] = $given->id;
                $counts[$marked['result']]++;
                $awarded += $marked['marks'];
                $available += $marked['full_marks'];
            }

            // One statement for all the answers with the same marks, not one for each of 200.
            foreach ($markedAlike as $group) {
                ExamAnswer::whereKey($group['ids'])->update($group['values']);
            }

            foreach ($results as $result => $ids) {
                ExamAttemptQuestion::whereKey($ids)->update(['result' => $result]);
            }

            $attempt->update([
                // Late marking of an abandoned paper still records when time ran out.
                'submitted_at' => $attempt->isOutOfTime() ? $attempt->ends_at : now(),
                'marks_awarded' => $awarded,
                'marks_available' => $available,
                'correct_count' => $counts['correct'],
                'partly_correct_count' => $counts['partly_correct'],
                'incorrect_count' => $counts['incorrect'],
                'unanswered_count' => $counts['unanswered'],
                'level_reached' => $attempt->adaptive ? $this->engine->reached($attempt) : null,
            ]);

            return $attempt;
        });
    }

    /** Mark papers whose time ran out with the page closed. */
    public function submitExpired(): int
    {
        $expired = ExamAttempt::whereNull('submitted_at')->where('ends_at', '<=', now())->get();
        $expired->each(fn (ExamAttempt $attempt) => $this->submit($attempt));

        return $expired->count();
    }
}
