<?php

namespace App\Support\StarterExam;

/** Science, English and general-knowledge questions, built from facts.php. */
class FactQuestions
{
    /** @var array{pairs: list<array>, groups: list<array>} */
    private array $facts;

    public function __construct(private readonly QuestionBuilder $build)
    {
        $this->facts = require __DIR__.'/facts.php';
    }

    /** @return list<array> */
    public function make(string $subject, int $standard, int $several, int $one): array
    {
        $suits = fn (array $row): bool => $row[0] === $subject && $standard >= $row[1] && $standard <= $row[2];
        $tables = array_values(array_filter($this->facts['pairs'], $suits));
        $groups = array_values(array_filter($this->facts['groups'], $suits));

        return [
            ...$this->severalCorrect($subject, $tables, $groups, $several),
            ...$this->oneCorrect($subject, $tables, $groups, $one),
        ];
    }

    private function severalCorrect(string $subject, array $tables, array $groups, int $wanted): array
    {
        $made = [];

        foreach ($groups as [, , , $plural, , $in, $out]) {
            $made[] = $this->build->several($subject, "Which of these are {$plural}?", $in, $out);
        }

        $made = array_slice(array_values(array_filter($made)), 0, $wanted);

        // Tables with hand-picked wrong answers have no use as matching pairs.
        $tables = $this->build->shuffle(array_values(array_filter(
            $tables,
            fn (array $t): bool => count($t[6]) >= 5 && ! is_array(reset($t[6])),
        )));

        for ($i = 0; count($made) < $wanted; $i++) {
            $made[] = $this->matchingPairs($subject, $tables[$i % count($tables)]);
        }

        return $made;
    }

    private function matchingPairs(string $subject, array $table): array
    {
        [, , , , $label, , $rows] = $table;
        $keys = $this->build->shuffle(array_map('strval', array_keys($rows)));
        $count = $this->build->pick([2, 3, 3, 4]);
        $right = $wrong = [];

        // The first few keys keep their own answer; the rest borrow the next
        // key's, so nothing is shown both rightly and wrongly matched.
        foreach (array_slice($keys, 0, 4) as $i => $key) {
            if ($i < $count) {
                $right[] = $this->pair($key, $rows[$key]);
            } elseif ($rows[$keys[$i + 1]] !== $rows[$key]) {
                $wrong[] = $this->pair($key, $rows[$keys[$i + 1]]);
            }
        }

        return $this->build->several($subject, "Which of these correctly match {$label}?", $right, $wrong)
            ?? $this->matchingPairs($subject, $table);
    }

    private function pair(string $key, string $answer): string
    {
        return mb_strtoupper(mb_substr($key, 0, 1)).mb_substr($key, 1).' – '.$answer;
    }

    private function oneCorrect(string $subject, array $tables, array $groups, int $wanted): array
    {
        $byTable = [];

        foreach ($groups as [, , , , $singular, $in, $out]) {
            $odd = $this->build->pick($out);
            $byTable[] = [$this->build->one($subject, "Which of these is NOT {$singular}?", $odd, $this->build->shuffle($in))];
        }

        foreach ($tables as [, , , $ask, , $reverse, $rows]) {
            $questions = [];

            foreach ($rows as $key => $value) {
                $key = (string) $key;

                if (is_array($value)) {
                    $questions[] = $this->build->one($subject, sprintf($ask, $key), $value[0], array_slice($value, 1));

                    continue;
                }

                // Each fact is asked one way only, so one question never answers another.
                $questions[] = $reverse !== null && $this->build->int(0, 1) === 1
                    ? $this->build->one($subject, $this->asked($reverse, $value), $this->capital($key),
                        array_map($this->capital(...), $this->build->shuffle(array_map('strval', array_keys($rows)))))
                    : $this->build->one($subject, sprintf($ask, $key), $value, $this->build->shuffle(array_values($rows)));
            }

            $byTable[] = $this->build->shuffle(array_values(array_filter($questions)));
        }

        // Deal from every table in turn, so no topic crowds the others out.
        $made = [];

        for ($round = 0; count($made) < $wanted; $round++) {
            $dealt = false;

            foreach ($byTable as $questions) {
                if (isset($questions[$round]) && count($made) < $wanted) {
                    $made[] = $questions[$round];
                    $dealt = true;
                }
            }

            if (! $dealt) {
                throw new \RuntimeException("Not enough {$subject} facts: wanted {$wanted}, made ".count($made).'.');
            }
        }

        return $made;
    }

    private function capital(string $text): string
    {
        return mb_strtoupper(mb_substr($text, 0, 1)).mb_substr($text, 1);
    }

    private function asked(string $template, string $value): string
    {
        return str_contains($template, '~%s')
            ? sprintf(str_replace('~%s', '%s', $template), mb_strtolower(mb_substr($value, 0, 1)).mb_substr($value, 1))
            : sprintf($template, $value);
    }
}
