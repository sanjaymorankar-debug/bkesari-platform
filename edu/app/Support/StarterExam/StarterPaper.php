<?php

namespace App\Support\StarterExam;

use App\Models\CompetitiveExam;

/**
 * A complete 200-question starter paper for one standard, Std 4 to 12.
 *
 * It is a starting point for question setters, not a vetted examination: a
 * subject teacher should read a paper before students are marked on it.
 */
class StarterPaper
{
    /** subject => [questions with several correct answers, questions with one] */
    public const MIX = [
        'Mathematics' => [15, 45],
        'Reasoning' => [10, 30],
        'Science' => [15, 35],
        'English' => [8, 17],
        'General knowledge' => [8, 17],
    ];

    /** @return list<array{subject: string, answer_type: string, question_text: string, explanation: ?string, options: list<array{text: string, is_correct: bool, marks: int}>}> */
    public static function questions(int $standard): array
    {
        if (! in_array($standard, CompetitiveExam::standards(), true)) {
            throw new \InvalidArgumentException("There is no starter paper for Std {$standard}.");
        }

        $build = new QuestionBuilder(2026_00 + $standard);
        $facts = new FactQuestions($build);
        $paper = [];

        foreach (self::MIX as $subject => [$several, $one]) {
            $paper = [...$paper, ...$build->shuffle(match ($subject) {
                'Mathematics' => (new MathsQuestions($build))->make($standard, $several, $one),
                'Reasoning' => (new ReasoningQuestions($build))->make($standard, $several, $one),
                default => $facts->make($subject, $standard, $several, $one),
            })];
        }

        return $paper;
    }
}
