<?php

namespace App\Support\StarterExam;

/** Logical reasoning, Std 4 to 12. Answers are worked out, not typed in. */
class ReasoningQuestions
{
    private const S = 'Reasoning';

    private const NAMES = ['Asha', 'Bilal', 'Chitra', 'Dev', 'Esha', 'Farhan', 'Gita', 'Harish', 'Isha', 'John'];

    private const ONE = [
        'steadySeries' => [4, 7], 'doublingSeries' => [4, 9], 'growingSeries' => [6, 12], 'squareSeries' => [7, 12], 'mixedSeries' => [9, 12],
        'letterSeries' => [4, 12], 'code' => [4, 12], 'numberCode' => [5, 12], 'turns' => [4, 8], 'walk' => [7, 12], 'rank' => [4, 12],
        'weekday' => [4, 12], 'family' => [5, 12], 'analogy' => [4, 12], 'oddNumber' => [4, 12], 'clockAngle' => [7, 12], 'age' => [6, 12],
    ];

    private const SEVERAL = ['orderFacts' => [4, 12], 'ruleNumbers' => [4, 12], 'mustBeTrue' => [6, 12], 'sameCode' => [4, 12]];

    /** topic => methods that make its questions */
    private const TOPICS = [
        'Number and letter series' => ['steadySeries', 'doublingSeries', 'growingSeries', 'squareSeries', 'mixedSeries', 'letterSeries', 'ruleNumbers'],
        'Coding and decoding' => ['code', 'numberCode', 'sameCode'],
        'Directions' => ['turns', 'walk'],
        'Order and ranking' => ['rank', 'orderFacts', 'mustBeTrue'],
        'Calendar, clock and age' => ['weekday', 'clockAngle', 'age'],
        'Family relations' => ['family'],
        'Analogy and odd one out' => ['analogy', 'oddNumber'],
    ];

    public function __construct(private readonly QuestionBuilder $b) {}

    /** @return list<array> */
    public function make(int $standard, int $several, int $one): array
    {
        return [...$this->deal(self::SEVERAL, $standard, $several), ...$this->deal(self::ONE, $standard, $one)];
    }

    private function topicOf(string $method): string
    {
        return (string) array_key_first(array_filter(self::TOPICS, fn (array $methods): bool => in_array($method, $methods, true)));
    }

    private function deal(array $makers, int $standard, int $wanted): array
    {
        $names = array_keys(array_filter($makers, fn (array $r): bool => $standard >= $r[0] && $standard <= $r[1]));
        $made = [];

        for ($try = 0; count($made) < $wanted; $try++) {
            if ($try > 5000) {
                throw new \RuntimeException("Could not make {$wanted} different reasoning questions for Std {$standard}.");
            }

            $name = $names[$try % count($names)];
            $question = $this->{$name}($standard);

            if ($question !== null) {
                $made[$question['question_text']] ??= [...$question, 'topic' => $this->topicOf($name)];
            }
        }

        return array_values($made);
    }

    // ---- One correct answer ---------------------------------------------

    /** @param list<int> $terms the last one is the answer */
    private function series(array $terms, array $mistakes, string $why): ?array
    {
        $answer = array_pop($terms);

        return $this->b->number(self::S, 'What comes next? '.implode(', ', $terms).', …', $answer, $mistakes, $why);
    }

    private function steadySeries(int $s): ?array
    {
        [$a, $d] = [$this->b->int(2, 40), $this->b->int(3, 12)];
        $t = array_map(fn (int $i): int => $a + $i * $d, range(0, 5));

        return $this->series($t, [$t[5] + $d, $t[5] - 1, $t[5] + 2], "Add {$d} each time.");
    }

    private function doublingSeries(int $s): ?array
    {
        [$a, $r] = [$this->b->int(2, 9), $this->b->int(2, 3)];
        $t = array_map(fn (int $i): int => $a * $r ** $i, range(0, 5));

        return $this->series($t, [$t[4] + $t[3], $t[5] + $a, $t[4] * ($r + 1)], "Multiply by {$r} each time.");
    }

    private function growingSeries(int $s): ?array
    {
        [$n, $step] = [$this->b->int(2, 30), $this->b->int(2, 5)];
        $t = [$n];

        foreach (range(1, 5) as $i) {
            $t[] = $n += $i * $step;
        }

        return $this->series($t, [$t[5] - $step, $t[5] + $step, 2 * $t[4] - $t[3]], 'The amount added grows by '.$step.' each time.');
    }

    private function squareSeries(int $s): ?array
    {
        [$from, $c] = [$this->b->int(1, 8), $this->b->int(0, 4)];
        $t = array_map(fn (int $i): int => $i * $i + $c, range($from, $from + 5));

        return $this->series($t, [$t[5] - 2, $t[5] + 1, $t[4] + $t[1]], $c === 0 ? 'Squares of numbers in order.' : "Squares of numbers in order, plus {$c}.");
    }

    private function mixedSeries(int $s): ?array
    {
        [$n, $m, $c] = [$this->b->int(1, 6), $this->b->int(2, 3), $this->b->int(1, 5)];
        $t = [$n];

        foreach (range(1, 5) as $_) {
            $t[] = $n = $n * $m + $c;
        }

        return $this->series($t, [$t[5] - $c, $t[5] + $c, $t[4] * $m + $m * $c + 1], "Multiply by {$m}, then add {$c}.");
    }

    private function letterSeries(int $s): ?array
    {
        $step = $this->b->int(2, $s <= 6 ? 3 : 4);
        $from = $this->b->int(0, 25 - 5 * $step);
        $letters = array_map(fn (int $i): string => $this->letter($from + $i * $step), range(0, 5));
        $answer = array_pop($letters);
        $at = ord($answer) - 65;

        return $this->b->one(self::S, 'Which letter comes next? '.implode(', ', $letters).', …', $answer,
            array_map($this->letter(...), [$at + 1, $at - 1, $at + 2, $at - 2]), "Move on {$step} letters each time.");
    }

    private function code(int $s): ?array
    {
        $words = ['CAT', 'DOG', 'SUN', 'PEN', 'BOOK', 'LAMP', 'TREE', 'FISH', 'RAIN', 'MILK', 'GOLD', 'DESK', 'ROAD', 'STAR', 'BIRD'];
        [$first, $second] = array_slice($this->b->shuffle($words), 0, 2);
        $k = $this->b->int(1, $s <= 6 ? 2 : 5);

        return $this->b->one(self::S, "In a code, {$first} is written as {$this->shift($first, $k)}. How is {$second} written?", $this->shift($second, $k),
            [$this->shift($second, $k + 1), $this->shift($second, -$k), strrev($this->shift($second, $k)), $this->shift($second, $k + 2)],
            "Each letter moves on {$k} ".($k === 1 ? 'place' : 'places').' in the alphabet.');
    }

    private function numberCode(int $s): ?array
    {
        $word = $this->b->pick(['CAB', 'BAG', 'FACE', 'HEAD', 'DICE', 'BEAD', 'CAGE', 'FEED', 'HIDE', 'JADE', 'ICE', 'EGG', 'BIG', 'DIG']);
        $value = array_sum(array_map(fn (string $c): int => ord($c) - 64, str_split($word)));

        return $this->b->number(self::S, "If A = 1, B = 2, C = 3 and so on, what do the letters of {$word} add up to?", $value, [$value + 1, $value - 1, $value + strlen($word)]);
    }

    private function turns(int $s): ?array
    {
        $compass = ['North', 'East', 'South', 'West'];
        [$at, $name] = [$this->b->int(0, 3), $this->b->pick(self::NAMES)];
        $now = $at;
        $steps = [];

        foreach (range(1, $s <= 5 ? 2 : 3) as $_) {
            $right = $this->b->int(0, 1) === 1;
            $steps[] = $right ? 'right' : 'left';
            $now = ($now + ($right ? 1 : 3)) % 4;
        }

        return $this->b->one(self::S, "{$name} faces {$compass[$at]}, then turns ".implode(', then ', $steps).". Which way does {$name} face now?", $compass[$now], $compass);
    }

    private function walk(int $s): ?array
    {
        [$x, $y, $d] = $this->b->pick([[3, 4, 5], [6, 8, 10], [5, 12, 13], [8, 15, 17], [9, 12, 15], [12, 16, 20]]);
        $name = $this->b->pick(self::NAMES);
        [$first, $then] = [$this->b->pick(['north', 'south']), $this->b->pick(['east', 'west'])];

        return $this->b->number(self::S, "{$name} walks {$x} km {$first}, then {$y} km {$then}. How far is {$name} from the start in a straight line?", $d,
            [$x + $y, $y - $x, $d + 1], suffix: ' km');
    }

    private function rank(int $s): ?array
    {
        [$front, $back, $name] = [$this->b->int(5, 25), $this->b->int(5, 25), $this->b->pick(self::NAMES)];

        return $this->b->number(self::S, "In a row of children, {$name} is number {$front} from the left and number {$back} from the right. How many children are in the row?",
            $front + $back - 1, [$front + $back, $front + $back + 1, $front + $back - 2], "{$name} is counted from both ends, so subtract 1.");
    }

    private function weekday(int $s): ?array
    {
        $days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
        [$from, $n] = [$this->b->int(0, 6), $this->b->int(8, $s <= 6 ? 30 : 100)];
        $answer = $days[($from + $n) % 7];

        return $this->b->one(self::S, "If today is {$days[$from]}, what day will it be after {$n} days?", $answer, $this->b->shuffle($days), "{$n} days is ".intdiv($n, 7).' weeks and '.$n % 7 .' days.');
    }

    private function family(int $s): ?array
    {
        [$a, $b] = $this->b->pick([['mother\'s brother', 'Uncle'], ['father\'s sister', 'Aunt'], ['father\'s father', 'Grandfather'],
            ['mother\'s mother', 'Grandmother'], ['sister\'s son', 'Nephew'], ['brother\'s daughter', 'Niece'], ['uncle\'s daughter', 'Cousin'],
            ['wife\'s father', 'Father-in-law'], ['husband\'s mother', 'Mother-in-law'], ['son\'s daughter', 'Granddaughter'], ['daughter\'s son', 'Grandson']]);

        return $this->b->one(self::S, "What relation to you is your {$a}?", $b, $this->b->shuffle(['Uncle', 'Aunt', 'Grandfather', 'Grandmother', 'Nephew', 'Niece', 'Cousin', 'Father-in-law']));
    }

    private function analogy(int $s): ?array
    {
        $sets = [
            ['Bird : Fly', 'Fish', 'Swim'], ['Pen : Write', 'Knife', 'Cut'], ['Doctor : Hospital', 'Teacher', 'School'], ['Eye : See', 'Ear', 'Hear'],
            ['Day : Night', 'Summer', 'Winter'], ['Hand : Glove', 'Foot', 'Sock'], ['Finger : Hand', 'Toe', 'Foot'], ['Author : Book', 'Sculptor', 'Statue'],
            ['Hour : Minute', 'Minute', 'Second'], ['Farmer : Field', 'Sailor', 'Ship'], ['Triangle : 3', 'Hexagon', '6'], ['Square : 4', 'Pentagon', '5'],
        ];
        [$like, $of, $answer] = $this->b->pick($sets);
        $wrong = array_filter(array_column($sets, 2), fn (string $w): bool => is_numeric($w) === is_numeric($answer));

        return $this->b->one(self::S, "Complete the pair: {$like} :: {$of} : ?", $answer, $this->b->shuffle(is_numeric($answer) ? ['3', '4', '5', '6', '7', '8'] : $wrong));
    }

    private function oddNumber(int $s): ?array
    {
        $d = $this->b->int(3, 9);
        $fits = array_slice($this->b->shuffle(array_map(fn (int $n): int => $n * $d, range(4, 25))), 0, 3);
        $odd = $this->b->int(4, 24) * $d + $this->b->int(1, $d - 1);
        $all = $this->b->shuffle([...$fits, $odd]);

        // The odd one must share nothing with any two of the others, or a second
        // set of three (or all four) would share a factor as well.
        foreach (range(2, max($all)) as $factor) {
            if ($odd % $factor === 0 && count(array_filter($fits, fn (int $n): bool => $n % $factor === 0)) > 1) {
                return null;
            }
        }

        return $this->b->one(self::S, 'Three of these numbers share a common factor greater than 1. Which one is the odd one out: '.implode(', ', $all).'?', $odd, $fits, "The others are multiples of {$d}.");
    }

    private function clockAngle(int $s): ?array
    {
        [$h, $m] = [$this->b->int(1, 12), $this->b->pick([0, 10, 20, 30, 40, 50])];
        $angle = abs(30 * ($h % 12) + intdiv($m, 2) - 6 * $m);
        $angle = min($angle, 360 - $angle);

        return $this->b->number(self::S, 'What is the smaller angle between the hands of a clock at '.$h.':'.str_pad((string) $m, 2, '0', STR_PAD_LEFT).'?', $angle,
            [$angle + 15, $angle + 30, abs($angle - 10)], 'The hour hand moves ½° a minute, the minute hand 6°.', suffix: '°');
    }

    private function age(int $s): ?array
    {
        [$x, $times, $years] = [$this->b->int(6, 15), $this->b->int(2, 4), $this->b->int(3, 10)];
        [$young, $old] = array_slice($this->b->shuffle(self::NAMES), 0, 2);

        return $this->b->number(self::S, "{$old} is {$times} times as old as {$young}. Their ages add up to ".($x * ($times + 1)).". How old will {$young} be in {$years} years?",
            $x + $years, [$x, $times * $x, $times * $x + $years], "{$young} is {$x} now.");
    }

    // ---- Several correct answers ----------------------------------------

    private function orderFacts(int $s): ?array
    {
        [$a, $b, $c, $d] = array_slice($this->b->shuffle(self::NAMES), 0, 4);
        [$more, $less] = $this->b->pick([['taller', 'shorter'], ['older', 'younger'], ['heavier', 'lighter'], ['faster', 'slower']]);

        return $this->b->several(self::S, "{$a} is {$more} than {$b}. {$b} is {$more} than {$c}. {$d} is {$less} than {$c}. Which of these must be true?",
            ["{$a} is {$more} than {$c}", "{$b} is {$more} than {$d}", "{$d} is {$less} than {$a}", "{$c} is {$less} than {$a}"],
            ["{$c} is {$more} than {$a}", "{$d} is {$more} than {$b}", "{$c} is {$less} than {$d}", "{$b} is {$less} than {$d}"], "The order is {$a}, {$b}, {$c}, {$d}.");
    }

    private function ruleNumbers(int $s): ?array
    {
        [$d, $r] = [$this->b->int(4, $s <= 6 ? 6 : 11), $this->b->int(1, 3)];
        $numbers = range($d * 3, $d * 25);
        $fits = fn (int $n): bool => $n % $d === $r;

        return $this->b->several(self::S, "Which of these numbers leave a remainder of {$r} when divided by {$d}?",
            array_filter($numbers, $fits), array_filter($numbers, fn (int $n): bool => ! $fits($n)));
    }

    private function mustBeTrue(int $s): ?array
    {
        [$x, $y, $z] = $this->b->pick([['roses', 'flowers', 'plants'], ['sparrows', 'birds', 'animals'], ['squares', 'rectangles', 'polygons'],
            ['violins', 'string instruments', 'instruments'], ['teachers here', 'graduates', 'adults'], ['cars', 'vehicles', 'machines']]);

        return $this->b->several(self::S, "All {$x} are {$y}. All {$y} are {$z}. There is at least one of each. Which statements must be true?",
            ["All {$x} are {$z}", "Some {$z} are {$x}", "Some {$y} are {$x}", "Some {$z} are {$y}"],
            ["All {$z} are {$x}", "No {$x} are {$z}", "All {$y} are {$x}", "No {$y} are {$z}"]);
    }

    private function sameCode(int $s): ?array
    {
        $words = ['CAT', 'DOG', 'SUN', 'PEN', 'CUP', 'HEN', 'BOX', 'MAP', 'KEY', 'BUS', 'JAR', 'FAN'];
        $k = $this->b->int(1, $s <= 6 ? 3 : 6);
        $right = array_map(fn (string $w): string => "{$w} → {$this->shift($w, $k)}", $words);
        $wrong = array_map(fn (string $w): string => "{$w} → {$this->shift($w, $k + 1)}", $words);
        $split = $this->b->int(4, 7);

        return $this->b->several(self::S, "In a code, every letter moves forward {$k} ".($k === 1 ? 'place' : 'places').' in the alphabet (after Z comes A). Which words are coded correctly?',
            array_slice($right, 0, $split), array_slice($wrong, $split));
    }

    private function letter(int $i): string
    {
        return chr(65 + (($i % 26) + 26) % 26);
    }

    private function shift(string $word, int $by): string
    {
        return implode('', array_map(fn (string $c): string => $this->letter(ord($c) - 65 + $by), str_split($word)));
    }
}
