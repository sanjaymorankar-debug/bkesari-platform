<?php

namespace App\Support;

/**
 * How a paper's parts add up to a total out of 100, and the grade for it.
 *
 * A rule is copied onto a paper when the paper is added, so changing a number
 * here affects new papers only. The CBSE numbers came from the original ERP
 * and must be checked against the board's own documents before real use.
 *
 * @phpstan-type Rule array{title: string, parts: list<array{key: string, label: string, max: int}>, groups: list<array{label: string, of: list<string>, best?: int, out: int}>, pass: int}
 */
final class MarksRules
{
    public const ABSENT = 'AB';

    /** Lowest total for each grade, highest first. */
    private const GRADES = [91 => 'A1', 81 => 'A2', 71 => 'B1', 61 => 'B2', 51 => 'C1', 41 => 'C2', 33 => 'D', 0 => 'E'];

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return [
            'test-100' => self::simple('One paper out of 100', [['ex', 'Marks', 100]]),
            'cbse-9-10' => [
                'title' => 'CBSE Classes 9 and 10, 80 and 20',
                'parts' => array_map(fn (array $p): array => ['key' => $p[0], 'label' => $p[1], 'max' => $p[2]], [
                    ['t1', 'Test 1', 20], ['t2', 'Test 2', 20], ['t3', 'Test 3', 20], ['ma', 'Multiple assessment', 5],
                    ['pf', 'Portfolio', 5], ['se', 'Subject enrichment', 5], ['ex', 'Final exam', 80],
                ]),
                'groups' => [
                    ['label' => 'Best two tests', 'of' => ['t1', 't2', 't3'], 'best' => 2, 'out' => 5],
                    ['label' => 'Multiple assessment', 'of' => ['ma'], 'out' => 5],
                    ['label' => 'Portfolio', 'of' => ['pf'], 'out' => 5],
                    ['label' => 'Subject enrichment', 'of' => ['se'], 'out' => 5],
                    ['label' => 'Final exam', 'of' => ['ex'], 'out' => 80],
                ],
                'pass' => 33,
            ],
            'cbse-11-12-70' => self::simple('CBSE Classes 11 and 12, theory 70 and practical 30', [['th', 'Theory', 70], ['pr', 'Practical', 30]]),
            'cbse-11-12-80' => self::simple('CBSE Classes 11 and 12, theory 80 and internal 20', [['th', 'Theory', 80], ['pr', 'Internal', 20]]),
        ];
    }

    /** "17", "17.5" or "AB", tidied; null when it is not a mark out of $max. */
    public static function clean(mixed $value, int $max): ?string
    {
        $value = strtoupper(trim(is_scalar($value) ? (string) $value : ''));

        if ($value === self::ABSENT) {
            return $value;
        }

        return preg_match('/^\d{1,3}(\.\d{1,2})?$/', $value) && (float) $value <= $max ? $value : null;
    }

    /**
     * Each group is scaled to its share, best parts first where the rule says
     * so, and only the total is rounded. Null while any part is missing.
     *
     * @param  array<string, mixed>  $rule
     * @param  array<string, string>  $scores
     * @return array{groups: list<array{label: string, marks: float, out: int}>, total: int, grade: string, passed: bool}|null
     */
    public static function calculate(array $rule, array $scores): ?array
    {
        $max = array_column($rule['parts'], 'max', 'key');

        foreach ($max as $key => $full) {
            if (self::clean($scores[$key] ?? null, $full) === null) {
                return null;
            }
        }

        $sum = 0.0;
        $groups = [];

        foreach ($rule['groups'] as $group) {
            $parts = array_map(fn (string $key): array => [$scores[$key] === self::ABSENT ? 0.0 : (float) $scores[$key], $max[$key]], $group['of']);

            if (isset($group['best'])) {
                usort($parts, fn (array $a, array $b): int => $b[0] / $b[1] <=> $a[0] / $a[1]);
                $parts = array_slice($parts, 0, $group['best']);
            }

            $marks = array_sum(array_column($parts, 0)) / array_sum(array_column($parts, 1)) * $group['out'];
            $sum += $marks;
            $groups[] = ['label' => $group['label'], 'marks' => round($marks, 2), 'out' => $group['out']];
        }

        $total = (int) round($sum + 1e-9);

        return ['groups' => $groups, 'total' => $total, 'grade' => self::grade($total), 'passed' => $total >= $rule['pass']];
    }

    public static function grade(int $total): string
    {
        foreach (self::GRADES as $from => $grade) {
            if ($total >= $from) {
                return $grade;
            }
        }

        return 'E';
    }

    /** @param list<array{string, string, int}> $parts */
    private static function simple(string $title, array $parts): array
    {
        return [
            'title' => $title,
            'parts' => array_map(fn (array $p): array => ['key' => $p[0], 'label' => $p[1], 'max' => $p[2]], $parts),
            'groups' => array_map(fn (array $p): array => ['label' => $p[1], 'of' => [$p[0]], 'out' => $p[2]], $parts),
            'pass' => 33,
        ];
    }
}
