<?php

namespace App\Support\StarterExam;

/**
 * Mathematics, Std 4 to 12. Every answer is computed from the numbers in the
 * question, never typed in, so a question and its answer cannot drift apart.
 */
class MathsQuestions
{
    private const S = 'Mathematics';

    /** method => [first standard, last standard] */
    private const ONE = [
        'addition' => [4, 5], 'subtraction' => [4, 5], 'multiplication' => [4, 6], 'remainder' => [4, 6], 'placeValue' => [4, 6],
        'rounding' => [4, 6], 'likeFractions' => [4, 5], 'perimeter' => [4, 7], 'area' => [4, 7], 'shopping' => [4, 6], 'minutes' => [4, 6],
        'unlikeFractions' => [6, 7], 'hcf' => [5, 8], 'lcm' => [5, 8], 'percentOf' => [5, 9], 'average' => [5, 9], 'ratioShare' => [6, 9],
        'integers' => [6, 8], 'equation' => [6, 9], 'speed' => [6, 9], 'simpleInterest' => [7, 9], 'profit' => [7, 10], 'powers' => [7, 9],
        'triangleAngle' => [7, 9], 'pythagoras' => [7, 10], 'cubeRoot' => [8, 10], 'work' => [8, 12], 'compoundInterest' => [8, 11],
        'identity' => [8, 10], 'dice' => [8, 12], 'polynomialValue' => [9, 11], 'distance' => [9, 11], 'apTerm' => [10, 11], 'apSum' => [10, 12],
        'quadraticSum' => [10, 12], 'trigValue' => [10, 12], 'discriminant' => [10, 12], 'combinations' => [11, 12], 'permutations' => [11, 12],
        'gpTerm' => [11, 12], 'logarithm' => [11, 12], 'derivative' => [11, 12], 'limit' => [11, 12], 'unionCount' => [11, 12],
        'integral' => [12, 12], 'determinant' => [12, 12], 'dotProduct' => [12, 12],
    ];

    private const SEVERAL = [
        'multiplesOf' => [4, 8], 'factorsOf' => [4, 9], 'sameValue' => [4, 7], 'equalFractions' => [4, 8], 'primes' => [5, 9],
        'squares' => [7, 10], 'triplets' => [8, 12], 'irrationals' => [9, 12], 'inSequence' => [10, 12], 'evenFunctions' => [11, 12],
    ];

    /** topic => methods that make its questions */
    private const TOPICS = [
        'Whole numbers' => ['addition', 'subtraction', 'multiplication', 'remainder', 'placeValue', 'rounding'],
        'Money and time' => ['shopping', 'minutes'],
        'Fractions' => ['likeFractions', 'unlikeFractions', 'equalFractions'],
        'Perimeter and area' => ['perimeter', 'area'],
        'Factors and multiples' => ['hcf', 'lcm', 'multiplesOf', 'factorsOf', 'primes'],
        'Percentage and interest' => ['percentOf', 'simpleInterest', 'profit', 'compoundInterest'],
        'Averages, ratio and rates' => ['average', 'ratioShare', 'speed', 'work'],
        'Integers and powers' => ['integers', 'powers', 'cubeRoot', 'squares', 'sameValue', 'logarithm'],
        'Algebra' => ['equation', 'identity', 'polynomialValue', 'quadraticSum', 'discriminant'],
        'Geometry' => ['triangleAngle', 'pythagoras', 'triplets', 'distance'],
        'Probability and counting' => ['dice', 'combinations', 'permutations'],
        'Sequences' => ['apTerm', 'apSum', 'gpTerm', 'inSequence'],
        'Trigonometry' => ['trigValue'],
        'Calculus and functions' => ['derivative', 'limit', 'integral', 'evenFunctions'],
        'Sets and real numbers' => ['unionCount', 'irrationals'],
        'Matrices and vectors' => ['determinant', 'dotProduct'],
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
                throw new \RuntimeException("Could not make {$wanted} different maths questions for Std {$standard}.");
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

    private function addition(int $s): ?array
    {
        [$a, $b] = [$this->b->int(1000, 9999), $this->b->int(1000, 9999)];

        return $this->b->number(self::S, "What is {$a} + {$b}?", $a + $b, [$a + $b - 10, $a + $b + 100, $a + $b - 100]);
    }

    private function subtraction(int $s): ?array
    {
        $b = $this->b->int(1000, 4999);
        $a = $b + $this->b->int(500, 4999);

        return $this->b->number(self::S, "What is {$a} − {$b}?", $a - $b, [$a - $b + 10, $a - $b - 100, $a - $b + 100]);
    }

    private function multiplication(int $s): ?array
    {
        [$a, $b] = [$this->b->int(12, 99), $this->b->int($s === 4 ? 3 : 11, $s === 4 ? 9 : 49)];

        return $this->b->number(self::S, "What is {$a} × {$b}?", $a * $b, [$a * $b + $a, $a * $b - $b, $a * $b + 10]);
    }

    private function remainder(int $s): ?array
    {
        $d = $this->b->int(6, 9);
        $n = $this->b->int(100, 999);
        $r = $n % $d;

        return $this->b->number(self::S, "What is the remainder when {$n} is divided by {$d}?", $r, $this->b->shuffle(array_diff(range(0, $d - 1), [$r])),
            "{$n} = {$d} × ".intdiv($n, $d)." + {$r}");
    }

    private function placeValue(int $s): ?array
    {
        $digits = $this->b->shuffle(range(1, 9));
        $n = (int) implode('', array_slice($digits, 0, 5));
        $i = $this->b->int(0, 3);
        $value = $digits[$i] * 10 ** (4 - $i);

        return $this->b->one(self::S, "What is the place value of {$digits[$i]} in {$n}?", $value, [$digits[$i], intdiv($value, 10), $value * 10, $value + 1]);
    }

    private function rounding(int $s): ?array
    {
        $n = $this->b->int(1000, 9999);
        $to = $this->b->pick([10, 100]);
        $answer = intdiv($n + intdiv($to, 2), $to) * $to;

        return $this->b->number(self::S, "Round {$n} to the nearest {$to}.", $answer, [$answer - $to, $answer + $to, $answer + 2 * $to]);
    }

    private function likeFractions(int $s): ?array
    {
        $d = $this->b->pick([7, 9, 11, 13]);
        $a = $this->b->int(1, $d - 3);
        $b = $this->b->int(1, $d - 1 - $a);
        $n = $a + $b;

        return $this->b->one(self::S, "What is {$a}/{$d} + {$b}/{$d}?", $this->fraction($n, $d),
            [$n.'/'.(2 * $d), $this->fraction($n + 1, $d), $this->fraction(max(1, $n - 1), $d), $this->fraction($n + 2, $d)]);
    }

    private function perimeter(int $s): ?array
    {
        [$l, $w] = [$this->b->int(11, 40), $this->b->int(3, 10)];

        return $this->b->number(self::S, "A rectangle is {$l} cm long and {$w} cm wide. What is its perimeter?", 2 * ($l + $w),
            [$l + $w, $l * $w, 2 * $l + $w], '2 × (length + width)', suffix: ' cm');
    }

    private function area(int $s): ?array
    {
        [$l, $w] = [$this->b->int(11, 30), $this->b->int(3, 10)];

        return $this->b->number(self::S, "A rectangle is {$l} m long and {$w} m wide. What is its area?", $l * $w,
            [2 * ($l + $w), $l + $w, $l * $w + $l], 'length × width', suffix: ' m²');
    }

    private function shopping(int $s): ?array
    {
        [$n, $price] = [$this->b->int(3, 9), $this->b->int(12, 48)];
        $note = $n * $price <= 200 ? 200 : 500;

        return $this->b->number(self::S, "Meera buys {$n} notebooks at ₹{$price} each and pays with a ₹{$note} note. How much change does she get?",
            $note - $n * $price, [$n * $price, $note - $price, $note - $n * $price + 10], prefix: '₹');
    }

    private function minutes(int $s): ?array
    {
        [$h, $m] = [$this->b->int(2, 9), $this->b->int(1, 11) * 5];

        return $this->b->number(self::S, "How many minutes are there in {$h} hours {$m} minutes?", $h * 60 + $m, [$h * 100 + $m, $h * 60, ($h + 1) * 60 + $m]);
    }

    private function unlikeFractions(int $s): ?array
    {
        [$p, $q] = $this->b->pick([[2, 3], [3, 4], [2, 5], [4, 5], [3, 5], [5, 6], [3, 7]]);
        [$a, $b] = [$this->b->int(1, $p - 1), $this->b->int(1, $q - 1)];
        $n = $a * $q + $b * $p;

        return $this->b->one(self::S, "What is {$a}/{$p} + {$b}/{$q}?", $this->fraction($n, $p * $q),
            [$this->fraction($a + $b, $p + $q), $this->fraction($n + 1, $p * $q), $this->fraction($a + $b, $p * $q), $this->fraction($n + 2, $p * $q)]);
    }

    private function hcf(int $s): ?array
    {
        $g = $this->b->int(3, 15);
        [$x, $y] = $this->b->pick([[2, 3], [3, 4], [3, 5], [4, 5], [2, 5], [5, 7]]);

        return $this->b->number(self::S, 'What is the HCF of '.$g * $x.' and '.$g * $y.'?', $g, [$g * 2, $g * $x * $y, $g * $x]);
    }

    private function lcm(int $s): ?array
    {
        [$a, $b] = [$this->b->int(4, 20), $this->b->int(4, 20)];

        if ($a === $b) {
            return null;
        }

        $lcm = intdiv($a * $b, $this->gcd($a, $b));

        return $this->b->number(self::S, "What is the LCM of {$a} and {$b}?", $lcm, [$a * $b, $this->gcd($a, $b), $lcm * 2]);
    }

    private function percentOf(int $s): ?array
    {
        [$p, $n] = [$this->b->pick([5, 10, 15, 20, 25, 30, 40, 60, 75]), $this->b->int(2, 40) * 20];
        $answer = intdiv($p * $n, 100);

        return $this->b->number(self::S, "What is {$p}% of {$n}?", $answer, [$n - $answer, $answer * 2, $answer + 10]);
    }

    private function average(int $s): ?array
    {
        $mean = $this->b->int(20, 80);
        [$x, $y] = [$this->b->int(1, 9), $this->b->int(10, 18)];
        $set = $this->b->shuffle([$mean - $x, $mean + $x, $mean - $y, $mean + $y, $mean]);

        return $this->b->number(self::S, 'What is the average of '.implode(', ', $set).'?', $mean, [$mean + 2, $mean - 1, $mean * 5]);
    }

    private function ratioShare(int $s): ?array
    {
        [$a, $b] = $this->b->pick([[2, 3], [3, 5], [1, 4], [3, 4], [4, 5], [2, 7]]);
        $unit = $this->b->int(5, 40) * 10;
        $total = ($a + $b) * $unit;

        return $this->b->number(self::S, "₹{$total} is shared between Asha and Ravi in the ratio {$a} : {$b}. How much does Ravi get?", $b * $unit,
            [$a * $unit, $unit, intdiv($total, 2)], prefix: '₹');
    }

    private function integers(int $s): ?array
    {
        [$a, $b, $c] = [$this->b->int(2, 12), $this->b->int(2, 9), $this->b->int(5, 30)];
        $answer = -$a * $b + $c;

        return $this->b->number(self::S, "What is (−{$a}) × {$b} + {$c}?", $answer, [$a * $b + $c, -$a * $b - $c, -$answer]);
    }

    private function equation(int $s): ?array
    {
        [$a, $x, $b] = [$this->b->int(2, 9), $this->b->int(2, 15), $this->b->int(1, 20)];

        return $this->b->number(self::S, "If {$a}x + {$b} = ".($a * $x + $b).', what is x?', $x, [$x + 1, $x - 1, $x + $b], "{$a}x = ".$a * $x);
    }

    private function speed(int $s): ?array
    {
        [$v, $t] = [$this->b->int(6, 18) * 5, $this->b->int(2, 8)];

        return $this->b->number(self::S, 'A bus travels '.$v * $t." km in {$t} hours at a steady speed. What is its speed?", $v, [$v + 5, $v - 10, $v * 2],
            'distance ÷ time', suffix: ' km/h');
    }

    private function simpleInterest(int $s): ?array
    {
        [$p, $r, $t] = [$this->b->int(10, 90) * 100, $this->b->int(4, 12), $this->b->int(2, 5)];
        $i = intdiv($p * $r * $t, 100);

        return $this->b->number(self::S, "What is the simple interest on ₹{$p} at {$r}% a year for {$t} years?", $i,
            [intdiv($p * $r, 100), $p + $i, $i + 100], '(P × R × T) ÷ 100', '₹');
    }

    private function profit(int $s): ?array
    {
        [$cost, $rate] = [$this->b->int(4, 40) * 20, $this->b->pick([5, 10, 15, 20, 25, 30, 40])];
        $sell = $cost + intdiv($cost * $rate, 100);

        return $this->b->number(self::S, "A shopkeeper buys an item for ₹{$cost} and sells it for ₹{$sell}. What is the profit per cent?", $rate,
            [$rate + 5, $sell - $cost, $rate + 10], 'profit ÷ cost price × 100', suffix: '%');
    }

    private function powers(int $s): ?array
    {
        [$n, $a, $b] = [$this->b->int(2, 9), $this->b->int(5, 9), $this->b->int(2, 4)];

        return $this->b->one(self::S, 'Simplify '.$n.$this->sup($a).' × '.$n.$this->sup($b).'.', $n.$this->sup($a + $b),
            [$n.$this->sup($a * $b), $n.$this->sup($a - $b), ($n * $n).$this->sup($a + $b), $n.$this->sup($a + $b + 1)], 'Add the powers when the base is the same.');
    }

    private function triangleAngle(int $s): ?array
    {
        [$a, $b] = [$this->b->int(25, 80), $this->b->int(25, 80)];

        return $this->b->number(self::S, "Two angles of a triangle are {$a}° and {$b}°. What is the third angle?", 180 - $a - $b,
            [$a + $b, abs(90 - $a), 190 - $a - $b], 'The angles add up to 180°.', suffix: '°');
    }

    private function pythagoras(int $s): ?array
    {
        $k = $this->b->int(1, 6);
        [$a, $b, $c] = array_map(fn (int $n): int => $n * $k, $this->b->pick([[3, 4, 5], [5, 12, 13], [8, 15, 17], [7, 24, 25]]));

        return $this->b->number(self::S, "The two shorter sides of a right-angled triangle are {$a} cm and {$b} cm. How long is the hypotenuse?", $c,
            [$a + $b, $c + 1, $c - 1], suffix: ' cm');
    }

    private function cubeRoot(int $s): ?array
    {
        $n = $this->b->int(3, 19);

        return $this->b->number(self::S, 'What is the cube root of '.$n ** 3 .'?', $n, [$n + 1, $n - 1, $n + 2]);
    }

    private function work(int $s): ?array
    {
        [$a, $b, $t] = $this->b->pick([[6, 3, 2], [12, 6, 4], [10, 15, 6], [20, 30, 12], [12, 24, 8], [20, 5, 4], [30, 15, 10], [18, 9, 6],
            [40, 60, 24], [36, 18, 12], [30, 20, 12], [28, 21, 12], [45, 36, 20], [60, 30, 20]]);

        return $this->b->number(self::S, "Asha can finish a job in {$a} days and Ravi in {$b} days. Working together, how many days do they take?", $t,
            [intdiv($a + $b, 2), $a + $b, $t + 1], "1/{$a} + 1/{$b} = 1/{$t}", suffix: ' days');
    }

    private function compoundInterest(int $s): ?array
    {
        [$p, $r] = [$this->b->int(2, 30) * 400, $this->b->pick([5, 10, 20])];
        $amount = intdiv($p * (100 + $r) ** 2, 10000);

        return $this->b->number(self::S, "₹{$p} is invested for 2 years at {$r}% a year, compounded yearly. What is the compound interest?", $amount - $p,
            [intdiv(2 * $p * $r, 100), $amount, $amount - $p + 100], prefix: '₹');
    }

    private function identity(int $s): ?array
    {
        [$a, $b] = [$this->b->int(2, 7), $this->b->int(2, 9)];
        [$x, $m, $c] = [$a * $a, 2 * $a * $b, $b * $b];

        return $this->b->one(self::S, "Expand ({$a}x + {$b})².", "{$x}x² + {$m}x + {$c}",
            ["{$x}x² + {$c}", "{$x}x² + ".$a * $b."x + {$c}", "{$a}x² + {$m}x + {$c}", "{$x}x² − {$m}x + {$c}"]);
    }

    private function dice(int $s): ?array
    {
        $sum = $this->b->int(2, 12);
        $ways = 6 - abs(7 - $sum);

        return $this->b->one(self::S, "Two fair dice are thrown. What is the probability that the total is {$sum}?", $this->fraction($ways, 36),
            [$this->fraction($ways + 1, 36), $this->fraction(1, 11), $this->fraction($ways + 2, 36), $this->fraction($sum, 36)], "{$ways} of the 36 equally likely outcomes.");
    }

    private function polynomialValue(int $s): ?array
    {
        [$a, $b, $c, $x] = [$this->b->int(2, 5), $this->b->int(2, 9), $this->b->int(1, 9), $this->b->int(2, 5)];
        $v = $a * $x * $x - $b * $x + $c;

        return $this->b->number(self::S, "If p(x) = {$a}x² − {$b}x + {$c}, what is p({$x})?", $v, [$a * $x * $x + $b * $x + $c, $v + $x, $v - 2]);
    }

    private function distance(int $s): ?array
    {
        [$dx, $dy, $d] = $this->b->pick([[3, 4, 5], [6, 8, 10], [5, 12, 13], [8, 15, 17], [9, 12, 15]]);
        [$x, $y] = [$this->b->int(0, 6), $this->b->int(0, 6)];

        return $this->b->number(self::S, "What is the distance between ({$x}, {$y}) and (".($x + $dx).', '.($y + $dy).')?', $d, [$dx + $dy, $d + 1, $d - 1], suffix: ' units');
    }

    private function apTerm(int $s): ?array
    {
        [$a, $d, $n] = [$this->b->int(1, 15), $this->b->int(2, 9), $this->b->int(10, 30)];

        return $this->b->number(self::S, "What is term number {$n} of the AP {$a}, ".($a + $d).', '.($a + 2 * $d).', …?', $a + ($n - 1) * $d,
            [$a + $n * $d, $a + ($n - 2) * $d, $n * $d], 'a + (n − 1)d');
    }

    private function apSum(int $s): ?array
    {
        [$a, $d, $n] = [$this->b->int(1, 9), $this->b->int(2, 6), $this->b->int(5, 15) * 2];
        $sum = intdiv($n, 2) * (2 * $a + ($n - 1) * $d);

        return $this->b->number(self::S, "What is the sum of the first {$n} terms of the AP {$a}, ".($a + $d).', '.($a + 2 * $d).', …?', $sum,
            [intdiv($n, 2) * (2 * $a + $n * $d), $sum + $d, $sum - $a], 'n/2 × (2a + (n − 1)d)');
    }

    private function quadraticSum(int $s): ?array
    {
        [$p, $q] = [$this->b->int(1, 9), $this->b->int(1, 9)];
        [$sum, $product] = [$p + $q, $p * $q];
        $askSum = $this->b->int(0, 1) === 1;

        return $this->b->number(self::S, 'What is the '.($askSum ? 'sum' : 'product')." of the roots of x² − {$sum}x + {$product} = 0?",
            $askSum ? $sum : $product, [$askSum ? $product : $sum, -($askSum ? $sum : $product), $sum + $product], 'Sum = −b/a, product = c/a');
    }

    private function trigValue(int $s): ?array
    {
        $values = ['sin 30°' => '1/2', 'cos 60°' => '1/2', 'tan 45°' => '1', 'sin 45°' => '1/√2', 'cos 30°' => '√3/2', 'tan 60°' => '√3',
            'tan 30°' => '1/√3', 'sin 90°' => '1', 'cos 90°' => '0', 'sec 60°' => '2', 'cosec 30°' => '2', 'cot 45°' => '1', 'sin 60°' => '√3/2'];
        $of = $this->b->pick(array_keys($values));

        return $this->b->one(self::S, "What is the value of {$of}?", $values[$of], $this->b->shuffle(['1/2', '1', '√3/2', '√3', '1/√3', '0', '2', '1/√2']));
    }

    private function discriminant(int $s): ?array
    {
        [$a, $b, $c] = [$this->b->int(1, 4), $this->b->int(2, 11), $this->b->int(1, 6)];
        $ax = $a === 1 ? 'x²' : "{$a}x²";
        $d = $b * $b - 4 * $a * $c;

        return $this->b->number(self::S, "What is the discriminant of {$ax} + {$b}x + {$c} = 0?", $d, [$b * $b + 4 * $a * $c, $b - 4 * $a * $c, $d + 4], 'b² − 4ac');
    }

    private function combinations(int $s): ?array
    {
        [$n, $r] = [$this->b->int(5, 12), $this->b->int(2, 3)];
        $p = $r === 2 ? $n * ($n - 1) : $n * ($n - 1) * ($n - 2);

        return $this->b->number(self::S, "In how many ways can {$r} students be chosen from {$n}?", intdiv($p, $r === 2 ? 2 : 6), [$p, $n * $r, $n ** $r], 'Order does not matter: ⁿCᵣ');
    }

    private function permutations(int $s): ?array
    {
        [$n, $r] = [$this->b->int(5, 11), $this->b->int(2, 3)];
        $p = $r === 2 ? $n * ($n - 1) : $n * ($n - 1) * ($n - 2);

        return $this->b->number(self::S, "In how many ways can {$r} different prizes go to {$r} different students out of {$n}?", $p,
            [intdiv($p, $r === 2 ? 2 : 6), $n ** $r, $n * $r], 'Order matters: ⁿPᵣ');
    }

    private function gpTerm(int $s): ?array
    {
        [$a, $r, $n] = [$this->b->int(1, 6), $this->b->int(2, 3), $this->b->int(5, 7)];

        return $this->b->number(self::S, "What is term number {$n} of the GP {$a}, ".$a * $r.', '.$a * $r ** 2 .', …?', $a * $r ** ($n - 1),
            [$a * $r ** $n, $a * $r ** ($n - 2), $a + ($n - 1) * $r], 'arⁿ⁻¹');
    }

    private function logarithm(int $s): ?array
    {
        [$b, $p] = [$this->b->pick([2, 3, 5, 10]), $this->b->int(2, 5)];

        return $this->b->number(self::S, 'What is the logarithm of '.$b ** $p." to the base {$b}?", $p, [$p + 1, $p - 1, $b * $p], "{$b}".$this->sup($p).' = '.$b ** $p);
    }

    private function derivative(int $s): ?array
    {
        [$a, $n, $b, $c] = [$this->b->int(2, 6), $this->b->int(3, 5), $this->b->int(2, 9), $this->b->int(1, 9)];
        [$k, $m] = [$a * $n, $this->sup($n - 1)];

        return $this->b->one(self::S, "What is the derivative of {$a}x{$this->sup($n)} + {$b}x + {$c}?", "{$k}x{$m} + {$b}",
            ["{$k}x{$m} + {$b}x", "{$a}x{$m} + {$b}", "{$k}x{$this->sup($n)} + {$b}", "{$k}x{$m}"]);
    }

    private function limit(int $s): ?array
    {
        $a = $this->b->int(2, 15);

        return $this->b->number(self::S, 'What is the limit of (x² − '.$a * $a.") / (x − {$a}) as x approaches {$a}?", 2 * $a, [0, $a, $a * $a],
            "It simplifies to x + {$a}.");
    }

    private function unionCount(int $s): ?array
    {
        [$both, $a, $b] = [$this->b->int(3, 12), $this->b->int(13, 40), $this->b->int(13, 40)];

        return $this->b->number(self::S, "Set A has {$a} elements, set B has {$b}, and {$both} are in both. How many are in A ∪ B?", $a + $b - $both,
            [$a + $b, $a + $b + $both, $a + $b - 2 * $both]);
    }

    private function integral(int $s): ?array
    {
        [$k, $u] = [$this->b->int(1, 5), $this->b->int(2, 5)];

        return $this->b->number(self::S, 'What is the integral of '.(3 * $k)."x² from x = 0 to x = {$u}?", $k * $u ** 3, [3 * $k * $u ** 2, 3 * $k * $u ** 3, $k * $u ** 2],
            'The antiderivative is '.($k === 1 ? '' : $k).'x³.');
    }

    private function determinant(int $s): ?array
    {
        [$a, $b, $c, $d] = [$this->b->int(1, 9), $this->b->int(1, 9), $this->b->int(1, 9), $this->b->int(1, 9)];

        return $this->b->number(self::S, "What is the determinant of the 2 × 2 matrix with rows ({$a}, {$b}) and ({$c}, {$d})?", $a * $d - $b * $c,
            [$a * $d + $b * $c, $b * $c - $a * $d, $a * $c - $b * $d], 'ad − bc');
    }

    private function dotProduct(int $s): ?array
    {
        [$a, $b, $c, $d, $e, $f] = array_map(fn (): int => $this->b->int(1, 7), range(1, 6));
        $v = $a * $d + $b * $e + $c * $f;

        return $this->b->number(self::S, "What is the dot product of the vectors ({$a}, {$b}, {$c}) and ({$d}, {$e}, {$f})?", $v,
            [($a + $b + $c) * ($d + $e + $f), $a + $b + $c + $d + $e + $f, $v + $a]);
    }

    // ---- Several correct answers ----------------------------------------

    private function multiplesOf(int $s): ?array
    {
        $d = $this->b->pick($s <= 5 ? [3, 4, 5, 6] : [6, 7, 8, 9, 11, 12]);
        [$right, $wrong] = $this->split(range($d * 5, $d * 40), fn (int $n): bool => $n % $d === 0);

        return $this->b->several(self::S, "Which of these numbers are exactly divisible by {$d}?", $right, $wrong);
    }

    private function factorsOf(int $s): ?array
    {
        $n = $this->b->pick([24, 30, 36, 40, 42, 48, 54, 60, 72, 84, 90, 96, 108, 120]);
        [$right, $wrong] = $this->split(range(2, 30), fn (int $d): bool => $n % $d === 0);

        return $this->b->several(self::S, "Which of these numbers are factors of {$n}?", $right, $wrong);
    }

    private function sameValue(int $s): ?array
    {
        $n = $this->b->int(4, 20) * ($s <= 5 ? 6 : 12);
        $right = [$n / 2 .' × 2', $n / 3 .' × 3', $n * 2 .' ÷ 2', ($n + 7).' − 7', ($n - 15).' + 15'];
        $wrong = [$n / 2 .' + 2', $n / 3 .' × 2', $n * 3 .' ÷ 2', ($n + 7).' − 8', ($n - 15).' + 14'];

        return $this->b->several(self::S, "Which of these are equal to {$n}?", $right, $wrong);
    }

    private function equalFractions(int $s): ?array
    {
        [$a, $b] = $this->b->pick([[1, 2], [2, 3], [3, 4], [2, 5], [3, 5], [4, 5], [5, 6], [3, 7]]);
        $right = $wrong = [];

        foreach (range(2, 8) as $k) {
            $right[] = $a * $k.'/'.$b * $k;
            $wrong[] = ($a * $k + 1).'/'.$b * $k;
        }

        return $this->b->several(self::S, "Which of these fractions are equal to {$a}/{$b}?", $right, $wrong);
    }

    private function primes(int $s): ?array
    {
        $from = $this->b->int(1, 15) * 10;
        [$right, $wrong] = $this->split(range($from + 1, $from + 39, 2), $this->isPrime(...));

        return $this->b->several(self::S, 'Which of these numbers, all between '.$from.' and '.($from + 40).', are prime?', $right, $wrong);
    }

    private function squares(int $s): ?array
    {
        $from = $this->b->int(6, 25);
        $right = array_map(fn (int $n): int => $n * $n, range($from, $from + 6));
        $wrong = array_map(fn (int $n): int => $n + $this->b->pick([-2, 2, 3, 5]), $right);

        return $this->b->several(self::S, 'Which of these are perfect squares? (All are between '.($from ** 2 - 3).' and '.(($from + 6) ** 2 + 6).'.)', $right,
            array_filter($wrong, fn (int $n): bool => ((int) round(sqrt($n))) ** 2 !== $n));
    }

    private function triplets(int $s): ?array
    {
        $k = $this->b->int(1, 9);
        $right = $wrong = [];

        foreach ([[3, 4, 5], [5, 12, 13], [8, 15, 17], [7, 24, 25], [20, 21, 29]] as [$a, $b, $c]) {
            $right[] = $a * $k.', '.$b * $k.', '.$c * $k;
            $wrong[] = $a * $k.', '.$b * $k.', '.($c * $k + 1);
        }

        return $this->b->several(self::S, 'Which of these sets of lengths, in '.$this->b->pick(['cm', 'm', 'mm', 'km', 'inches']).', can be the sides of a right-angled triangle?', $right, $wrong);
    }

    private function irrationals(int $s): ?array
    {
        [$k, $m] = [$this->b->int(2, 9), $this->b->int(2, 9)];
        $ask = $this->b->pick(['are irrational', 'cannot be written as a fraction of two whole numbers', 'have decimals that never end and never repeat']);
        $right = ["{$k}√2", "{$m} + √3", 'π', "√5 − {$k}", "√7 ÷ {$m}"];
        $wrong = ['√'.$k * $k, "{$k}/".($m + 10), '√8 × √2', "0.{$k}{$m}", '√27 ÷ √3'];

        return $this->b->several(self::S, "Which of these numbers {$ask}?", $right, $wrong);
    }

    private function inSequence(int $s): ?array
    {
        [$a, $d] = [$this->b->int(1, 9), $this->b->int(4, 9)];
        [$right, $wrong] = $this->split(range($a + 5 * $d, $a + 40 * $d), fn (int $n): bool => ($n - $a) % $d === 0);

        return $this->b->several(self::S, "Which of these numbers are terms of the AP {$a}, ".($a + $d).', '.($a + 2 * $d).', …?', $right, $wrong);
    }

    private function evenFunctions(int $s): ?array
    {
        [$k, $c] = [$this->b->int(2, 6), $this->b->int(1, 9)];

        return $this->b->several(self::S, $this->b->pick(['Which of these are even functions of x?', 'Which of these functions satisfy f(−x) = f(x) for every x?', 'Which of these functions have graphs symmetric about the y-axis?']),
            ["{$k}x² + {$c}", "cos {$k}x", "x⁴ − {$k}x²", "|{$k}x|"], ["{$k}x³", "sin {$k}x", "x² + {$k}x", "{$k}x + {$c}"]);
    }

    // ---- Helpers --------------------------------------------------------

    /** @param list<int> $numbers @return array{list<int>, list<int>} */
    private function split(array $numbers, callable $test): array
    {
        return [array_values(array_filter($numbers, $test)), array_values(array_filter($numbers, fn (int $n): bool => ! $test($n)))];
    }

    private function isPrime(int $n): bool
    {
        for ($d = 2; $d * $d <= $n; $d++) {
            if ($n % $d === 0) {
                return false;
            }
        }

        return $n > 1;
    }

    private function gcd(int $a, int $b): int
    {
        return $b === 0 ? $a : $this->gcd($b, $a % $b);
    }

    private function fraction(int $n, int $d): string
    {
        $g = $this->gcd($n, $d);

        return $d === $g ? (string) intdiv($n, $g) : intdiv($n, $g).'/'.intdiv($d, $g);
    }

    private function sup(int $n): string
    {
        return strtr((string) $n, ['0' => '⁰', '1' => '¹', '2' => '²', '3' => '³', '4' => '⁴', '5' => '⁵', '6' => '⁶', '7' => '⁷', '8' => '⁸', '9' => '⁹']);
    }
}
