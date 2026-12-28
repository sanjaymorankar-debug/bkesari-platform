<?php

namespace App\Support\StarterExam;

use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Turns an answer and some wrong answers into a question with four options.
 *
 * Seeded, so the same standard always produces the same paper.
 *
 * Starter marks: 4 for the one correct option, or 1 for each correct option
 * when there are several. Wrong options carry 0. A setter can change any of
 * these on a copy of the paper.
 */
class QuestionBuilder
{
    public const ONE_CORRECT_MARKS = 4;

    public const EACH_CORRECT_MARKS = 1;

    private Randomizer $random;

    public function __construct(int $seed)
    {
        $this->random = new Randomizer(new Mt19937($seed));
    }

    public function int(int $min, int $max): int
    {
        return $this->random->getInt($min, $max);
    }

    /** @template T @param list<T> $items @return T */
    public function pick(array $items): mixed
    {
        return $items[$this->int(0, count($items) - 1)];
    }

    /** @template T @param list<T> $items @return list<T> */
    public function shuffle(array $items): array
    {
        return $this->random->shuffleArray(array_values($items));
    }

    /**
     * One correct answer. Returns null when four different options cannot be
     * made, so the caller simply tries again.
     *
     * @param  list<string|int>  $wrong  in order of preference
     */
    public function one(string $subject, string $text, string|int $answer, array $wrong, ?string $explanation = null): ?array
    {
        $answer = (string) $answer;
        $wrong = array_values(array_diff(array_unique(array_map('strval', $wrong)), [$answer]));

        if (count($wrong) < 3) {
            return null;
        }

        $options = [['text' => $answer, 'is_correct' => true, 'marks' => self::ONE_CORRECT_MARKS]];

        foreach (array_slice($wrong, 0, 3) as $text2) {
            $options[] = ['text' => $text2, 'is_correct' => false, 'marks' => 0];
        }

        return $this->question($subject, 'one_correct', $text, $options, $explanation);
    }

    /** One correct whole number, topped up with nearby wrong ones. */
    public function number(string $subject, string $text, int $answer, array $likelyMistakes = [], ?string $explanation = null, string $prefix = '', string $suffix = ''): ?array
    {
        $wrong = array_values(array_unique(array_filter(
            $likelyMistakes,
            fn ($n): bool => is_int($n) && $n !== $answer && ($n >= 0 || $answer < 0),
        )));
        $spread = max(3, intdiv(abs($answer), 10));

        while (count($wrong) < 3) {
            $near = $answer + $this->int(1, $spread) * $this->pick([-1, 1]);

            if (($near >= 0 || $answer < 0) && ! in_array($near, $wrong, true)) {
                $wrong[] = $near;
            }
        }

        $format = fn (int $n): string => ($n < 0 ? '−' : '').$prefix.abs($n).$suffix;

        return $this->one($subject, $text, $format($answer), array_map($format, $wrong), $explanation);
    }

    /**
     * Two to four correct answers out of four.
     *
     * @param  list<string|int>  $right
     * @param  list<string|int>  $wrong
     */
    public function several(string $subject, string $text, array $right, array $wrong, ?string $explanation = null): ?array
    {
        $right = $this->shuffle(array_values(array_unique(array_map('strval', $right))));
        $wrong = $this->shuffle(array_values(array_diff(array_unique(array_map('strval', $wrong)), $right)));
        $count = min($this->pick([2, 2, 3, 3, 3, 4, 4]), count($right));

        if ($count < 2 || count($wrong) < 4 - $count) {
            return null;
        }

        $options = [
            ...array_map(fn (string $t): array => ['text' => $t, 'is_correct' => true, 'marks' => self::EACH_CORRECT_MARKS], array_slice($right, 0, $count)),
            ...array_map(fn (string $t): array => ['text' => $t, 'is_correct' => false, 'marks' => 0], array_slice($wrong, 0, 4 - $count)),
        ];

        return $this->question($subject, 'multiple_correct', $text, $options, $explanation);
    }

    private function question(string $subject, string $type, string $text, array $options, ?string $explanation): array
    {
        return [
            'subject' => $subject,
            'answer_type' => $type,
            'question_text' => $text,
            'explanation' => $explanation,
            'options' => $this->shuffle($options),
        ];
    }
}
