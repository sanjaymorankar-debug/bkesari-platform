<?php

namespace Tests\Feature\Platform;

use App\Models\CompetitiveExam;
use App\Support\StarterExam\StarterPaper;
use Database\Seeders\CompetitiveExamSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The generated starter papers. Children are marked on these, so the answers
 * are worked out again here, from the printed question, wherever that can be done.
 */
class StarterExamPaperTest extends TestCase
{
    use RefreshDatabase;

    public static function standards(): array
    {
        return array_combine(range(4, 12), array_map(fn (int $s): array => [$s], range(4, 12)));
    }

    #[DataProvider('standards')]
    public function test_every_paper_has_200_markable_questions(int $standard): void
    {
        $questions = StarterPaper::questions($standard);
        $this->assertCount(200, $questions);

        $seen = [];
        foreach ($questions as $q) {
            $texts = array_column($q['options'], 'text');
            $correct = array_filter($q['options'], fn (array $o): bool => $o['is_correct']);

            $this->assertCount(4, array_unique(array_map('mb_strtolower', array_map('strval', $texts))), $q['question_text']);
            $q['answer_type'] === 'one_correct'
                ? $this->assertCount(1, $correct, $q['question_text'])
                : $this->assertGreaterThanOrEqual(2, count($correct), $q['question_text']);

            foreach ($q['options'] as $o) {
                $o['is_correct'] ? $this->assertGreaterThan(0, $o['marks']) : $this->assertEquals(0, $o['marks']);
            }

            sort($texts);
            $seen[] = $q['question_text'].'|'.implode('|', $texts);
        }

        $this->assertCount(200, array_unique($seen));
        $this->assertSame($questions, StarterPaper::questions($standard), 'The same standard must always give the same paper.');
    }

    #[DataProvider('standards')]
    public function test_the_marked_answers_are_right(int $standard): void
    {
        $checked = 0;

        foreach (StarterPaper::questions($standard) as $q) {
            $isRight = $this->solver($q['question_text'], array_column($q['options'], 'text'));

            if ($isRight === null) {
                continue;
            }

            foreach ($q['options'] as $o) {
                $this->assertSame($o['is_correct'], $isRight((string) $o['text']), $q['question_text'].' -> '.$o['text']);
            }
            $checked++;
        }

        $this->assertGreaterThan(15, $checked);
    }

    public function test_no_true_source_of_leather_is_marked_wrong(): void
    {
        // Leather is also made from sheepskin, so "Sheep" cannot be a wrong answer to it.
        foreach (range(4, 6) as $standard) {
            foreach (StarterPaper::questions($standard) as $q) {
                foreach ($q['options'] as $o) {
                    $claim = str_contains($q['question_text'], 'leather') ? 'Leather – '.$o['text'] : $o['text'];
                    $this->assertFalse($claim === 'Leather – Sheep' && ! $o['is_correct'], $q['question_text']);
                }
            }
        }
    }

    public function test_the_seeder_adds_one_draft_per_standard_and_leaves_them_alone_after(): void
    {
        $this->seed(CompetitiveExamSeeder::class);
        CompetitiveExam::where('standard', 4)->first()->questions()->first()->delete();
        $this->seed(CompetitiveExamSeeder::class);

        $papers = CompetitiveExam::withCount('questions')->orderBy('standard')->get();
        $this->assertSame(range(4, 12), $papers->pluck('standard')->all());
        $this->assertSame(['draft'], $papers->pluck('status')->unique()->all());
        $this->assertSame([199, 200], $papers->pluck('questions_count')->unique()->sort()->values()->all());
    }

    /**
     * Works out, from the words alone, which options answer a question.
     *
     * @param  list<string>  $options
     * @return (callable(string): bool)|null
     */
    private function solver(string $text, array $options): ?callable
    {
        $number = fn (string $s): float => (float) preg_replace('/[^\d.\-]/', '', str_replace('−', '-', $s));
        $is = fn (float $answer): callable => fn (string $o): bool => abs($number($o) - $answer) < 1e-9;
        $all = fn (callable $test): callable => fn (string $o): bool => $test((int) $number($o));
        $prime = fn (int $n): bool => $n > 1 && array_filter(range(2, max(2, (int) sqrt($n))), fn (int $d): bool => $d < $n && $n % $d === 0) === [];
        $gcd = function (int $a, int $b) use (&$gcd): int {
            return $b === 0 ? $a : $gcd($b, $a % $b);
        };
        $m = [];
        $at = function (string $pattern) use ($text, &$m): bool {
            return preg_match($pattern, $text, $m) === 1;
        };

        return match (true) {
            $at('/^What is (\d+) \+ (\d+)\?$/') => $is($m[1] + $m[2]),
            $at('/^What is (\d+) − (\d+)\?$/u') => $is($m[1] - $m[2]),
            $at('/^What is (\d+) × (\d+)\?$/u') => $is($m[1] * $m[2]),
            $at('/^What is \(−(\d+)\) × (\d+) \+ (\d+)\?$/u') => $is(-$m[1] * $m[2] + $m[3]),
            $at('/^What is (\d+)% of (\d+)\?$/') => $is($m[1] * $m[2] / 100),
            $at('/remainder when (\d+) is divided by (\d+)\?/') => $is($m[1] % $m[2]),
            $at('/exactly divisible by (\d+)\?/') => $all(fn (int $n): bool => $n % $m[1] === 0),
            $at('/are factors of (\d+)\?/') => $all(fn (int $n): bool => $m[1] % $n === 0),
            $at('/leave a remainder of (\d+) when divided by (\d+)\?/') => $all(fn (int $n): bool => $n % $m[2] === (int) $m[1]),
            $at('/are prime\?$/') => $all($prime),
            $at('/are perfect squares\?/') => $all(fn (int $n): bool => ((int) round(sqrt($n))) ** 2 === $n),
            $at('/^What is the HCF of (\d+) and (\d+)\?/') => $is($gcd((int) $m[1], (int) $m[2])),
            $at('/^What is the LCM of (\d+) and (\d+)\?/') => $is($m[1] * $m[2] / $gcd((int) $m[1], (int) $m[2])),
            $at('/^What is the average of ([\d, ]+)\?/') => $is(array_sum($n = array_map('intval', explode(', ', $m[1]))) / count($n)),
            $at('/simple interest on ₹(\d+) at (\d+)% a year for (\d+) years/u') => $is($m[1] * $m[2] * $m[3] / 100),
            $at('/^₹(\d+) is invested for 2 years at (\d+)%/u') => $is($m[1] * ((1 + $m[2] / 100) ** 2 - 1)),
            $at('/^If (\d+)x \+ (\d+) = (\d+), what is x\?/') => $is(($m[3] - $m[2]) / $m[1]),
            $at('/number (\d+) from the left and number (\d+) from the right/') => $is($m[1] + $m[2] - 1),
            $at('/hands of a clock at (\d+):(\d+)\?/') => $is(min($a = abs(30 * ($m[1] % 12) + $m[2] / 2 - 6 * $m[2]), 360 - $a)),
            $at('/^If today is (\w+), what day will it be after (\d+) days\?/') => fn (string $o): bool => $o === date('l', strtotime("{$m[1]} +{$m[2]} days")),
            $at('/numbers are terms of the AP (\d+), (\d+), \d+, …\?/u') => $all(fn (int $n): bool => $n >= $m[1] && ($n - $m[1]) % ($m[2] - $m[1]) === 0),
            $at('/sum of the first (\d+) terms of the AP (\d+), (\d+),/') => $is($m[1] / 2 * (2 * $m[2] + ($m[1] - 1) * ($m[3] - $m[2]))),
            $at('/term number (\d+) of the GP (\d+), (\d+),/') => $is($m[2] * ($m[3] / $m[2]) ** ($m[1] - 1)),
            $at('/dot product of the vectors \((\d+), (\d+), (\d+)\) and \((\d+), (\d+), (\d+)\)/') => $is($m[1] * $m[4] + $m[2] * $m[5] + $m[3] * $m[6]),
            $at('/matrix with rows \((\d+), (\d+)\) and \((\d+), (\d+)\)/') => $is($m[1] * $m[4] - $m[2] * $m[3]),
            $at('/discriminant of (\d*)x² \+ (\d+)x \+ (\d+) = 0/u') => $is($m[2] ** 2 - 4 * (int) ($m[1] ?: 1) * $m[3]),
            $at('/sum of the roots of x² − (\d+)x \+ \d+ = 0/u') => $is($m[1]),
            $at('/product of the roots of x² − \d+x \+ (\d+) = 0/u') => $is($m[1]),
            $at('/Set A has (\d+) elements, set B has (\d+), and (\d+) are in both/') => $is($m[1] + $m[2] - $m[3]),
            $at('/logarithm of (\d+) to the base (\d+)/') => $is(round(log($m[1], $m[2]), 9)),
            $at('/integral of (\d+)x² from x = 0 to x = (\d+)/u') => $is($m[1] * $m[2] ** 3 / 3),
            $at('/ways can (\d+) different prizes go to \d+ different students out of (\d+)/') => $is(array_product(range($m[2] - $m[1] + 1, $m[2]))),
            $at('/ways can (\d+) students be chosen from (\d+)/') => $is(array_product(range($m[2] - $m[1] + 1, $m[2])) / array_product(range(1, $m[1]))),
            $at('/sides of a right-angled triangle\?/') => function (string $o): bool {
                [$a, $b, $c] = array_map('intval', explode(', ', $o));

                return $a ** 2 + $b ** 2 === $c ** 2;
            },
            $at('/odd one out: ([\d, ]+)\?/') => function (string $o) use ($options, $gcd): bool {
                $others = array_map('intval', array_values(array_diff($options, [$o])));

                return $gcd($gcd($others[0], $others[1]), $others[2]) > 1;
            },
            default => null,
        };
    }
}
