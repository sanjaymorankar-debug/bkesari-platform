<?php

namespace App\Support\StarterExam;

/** Science, English and general-knowledge questions, built from facts.php. */
class FactQuestions
{
    /** topic => the tables and groups in facts.php that belong to it, by their label */
    private const TOPICS = [
        'Animals' => [
            'an animal and its young one',
            'an animal and its home',
            'an animal and its phylum',
            'mammals',
            'plant-eating animals (herbivores)',
        ],
        'Human body and health' => [
            'a body part and its main job',
            'a nutrient and the condition its lack causes',
            'a disease and how it usually spreads',
            'a disease and the organism that causes it',
            'a gland and a hormone it makes',
            'diseases caused by a virus',
        ],
        'Plants and cells' => [
            'a plant part and its main job',
            'a cell part and its main job',
        ],
        'Space and scientists' => [
            'a description and a planet',
            'a discovery and the scientist known for it',
        ],
        'Materials and changes' => [
            'a material and its source',
            'a change of state and its name',
            'an alloy and its main metals',
            'a metal and its ore',
            'attracted by a magnet',
            'good conductors of electricity',
            'chemical changes',
        ],
        'Elements and compounds' => [
            'a source and the acid found in it',
            'an element and its symbol',
            'a substance and its formula',
            'an element and its atomic number',
            'a common name and an IUPAC name',
            'non-metals',
            'noble gases',
            's-block elements',
        ],
        'Physics and measurement' => [
            'a quantity and the instrument that measures it',
            'a quantity and its SI unit',
            'a quantity and its formula',
            'a quantity and its dimensional formula',
            'renewable sources of energy',
            'vector quantities',
        ],
        'Vocabulary' => [
            'a word and its opposite',
            'a word and its synonym',
            'a word and its meaning',
            'things and the word for a group of them',
            'a meaning and its one-word substitute',
            'spelt correctly',
        ],
        'Grammar' => [
            'a singular and its plural',
            'a verb and its past tense',
            'a word and its part of speech',
            'a sentence and the word that fills it',
            'a sentence and the words that fill it',
            'verbs',
            'adjectives',
            'abstract nouns',
            'adverbs',
        ],
        'Idioms and figures of speech' => [
            'an idiom and its meaning',
            'an example and its figure of speech',
        ],
        'Geography' => [
            'a state and its capital',
            'a country and its capital',
            'a country and its currency',
            'oceans',
            'continents',
            'union territories of India',
            'Indian states with a sea coast',
            'mainly kharif crops in India',
            'rivers that flow into the Arabian Sea',
        ],
        'Indian culture and symbols' => [
            'a national symbol of India and its name',
            'a monument and its city',
            'a dance and its state',
            'a day and its date',
        ],
        'History, books and civics' => [
            'a first and the person',
            'a book and its author',
            'an event and its year',
            'a subject and its Article',
            'permanent members of the UN Security Council',
        ],
    ];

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
            $made[] = $this->about($plural, $this->build->several($subject, "Which of these are {$plural}?", $in, $out));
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

        return $this->about($label, $this->build->several($subject, "Which of these correctly match {$label}?", $right, $wrong))
            ?? $this->matchingPairs($subject, $table);
    }

    private function pair(string $key, string $answer): string
    {
        return mb_strtoupper(mb_substr($key, 0, 1)).mb_substr($key, 1).' – '.$answer;
    }

    private function oneCorrect(string $subject, array $tables, array $groups, int $wanted): array
    {
        $byTable = [];

        foreach ($groups as [, , , $plural, $singular, $in, $out]) {
            $odd = $this->build->pick($out);
            $byTable[] = [$this->about($plural, $this->build->one($subject, "Which of these is NOT {$singular}?", $odd, $this->build->shuffle($in)))];
        }

        foreach ($tables as [, , , $ask, $label, $reverse, $rows]) {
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

            $byTable[] = array_map(fn (array $q): array => $this->about($label, $q), $this->build->shuffle(array_values(array_filter($questions))));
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

    /** The question with its topic. A table nobody gave a topic is a mistake, not a blank. */
    private function about(string $label, ?array $question): ?array
    {
        $topic = array_key_first(array_filter(self::TOPICS, fn (array $labels): bool => in_array($label, $labels, true)))
            ?? throw new \LogicException("No topic for the facts about {$label}.");

        return $question === null ? null : [...$question, 'topic' => $topic];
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
