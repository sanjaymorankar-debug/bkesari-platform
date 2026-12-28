<?php

namespace App\Services;

use App\Models\ExamQuestion;
use App\Models\ExamQuestionOption;

/**
 * Turns the options a student ticked into marks.
 *
 * Marks belong to options and are set by the question setter. With the default
 * of 1 mark for each correct option, a question with four correct options pays
 * 1, 2, 3 or 4 marks for 25%, 50%, 75% or 100% of them, and a question with two
 * correct options is worth 2.
 *
 * A wrong option adds whatever the setter gave it: nothing by default, or a
 * negative number to discourage ticking everything. A question never pays less
 * than zero, so a bad answer cannot eat into another question's marks.
 *
 * Where the setter says no option is right, ticking "None of these is correct"
 * earns the question's marks and any other tick earns nothing.
 */
class ExamMarkingService
{
    /**
     * @param  list<int>  $selectedOptionIds
     * @return array{result: string, marks: float, full_marks: float, percent: int}
     */
    public function mark(ExamQuestion $question, array $selectedOptionIds): array
    {
        $fullMarks = $question->fullMarks();

        if (in_array(ExamQuestion::NONE, $selectedOptionIds, true)) {
            $right = $question->none_correct;

            return ['result' => $right ? 'correct' : 'incorrect', 'marks' => $right ? $fullMarks : 0.0, 'full_marks' => $fullMarks, 'percent' => $right ? 100 : 0];
        }

        $ticked = $question->options->whereIn('id', $selectedOptionIds);

        if ($ticked->isEmpty()) {
            return ['result' => 'unanswered', 'marks' => 0.0, 'full_marks' => $fullMarks, 'percent' => 0];
        }

        $marks = round(max(0.0, (float) $ticked->sum(fn (ExamQuestionOption $o): float => (float) $o->marks)), 2);
        $correct = $question->options->where('is_correct', true);
        $exact = $ticked->pluck('id')->sort()->values()->all() === $correct->pluck('id')->sort()->values()->all();

        return [
            'result' => match (true) {
                $exact => 'correct',
                $marks > 0 => 'partly_correct',
                default => 'incorrect',
            },
            'marks' => $marks,
            'full_marks' => $fullMarks,
            'percent' => $fullMarks > 0 ? (int) round($marks / $fullMarks * 100) : 0,
        ];
    }
}
