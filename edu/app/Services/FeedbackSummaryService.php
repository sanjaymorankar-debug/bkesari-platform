<?php

namespace App\Services;

use App\Models\SchoolFeedback;
use App\Models\TeacherFeedback;
use App\Support\FeedbackChoices;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * What people said about a teacher or a school, in a form that does not point
 * at anyone: nothing until enough different people have answered, no dates, no
 * order, and no statement that only one or two ticked.
 *
 * Only ratings given with the school allowed to read them are counted here.
 */
class FeedbackSummaryService
{
    public const ENOUGH = 5;

    private const TICKED_BY = 3;

    /** Days before somebody's rating of the same teacher or school is a new one, not a changed one. */
    public const AGAIN_AFTER_DAYS = 30;

    /**
     * Saves a rating, or changes the one this person gave in the last 30 days:
     * one person, one voice.
     *
     * @param  class-string<Model>  $model
     */
    public static function save(string $model, array $about, string $anonymousRef, array $answer): Model
    {
        $recent = $model::where($about)->where('anonymous_ref', $anonymousRef)->where('submitted_at', '>=', now()->subDays(self::AGAIN_AFTER_DAYS))->latest('id')->first();
        $values = [...$answer, 'school_may_read' => true, 'submitted_at' => now()];

        if ($recent !== null) {
            $recent->update($values);

            return $recent;
        }

        return $model::create([...$about, 'anonymous_ref' => $anonymousRef, ...$values]);
    }

    /** @return array{people: int, enough: bool, scores: Collection<string, float>, ticked: Collection<string, int>, comments: Collection<int, string>} */
    public function ofTeacher(int $teacherId, int $schoolId): array
    {
        return $this->summary(TeacherFeedback::where('teacher_user_id', $teacherId)->where('school_id', $schoolId)->where('school_may_read', true)->latest('submitted_at')->limit(1000)->get(),
            FeedbackChoices::TEACHER_BY_STUDENT + FeedbackChoices::TEACHER_BY_PARENT);
    }

    public function ofSchool(int $schoolId): array
    {
        return $this->summary(SchoolFeedback::where('school_id', $schoolId)->where('school_may_read', true)->latest('submitted_at')->limit(1000)->get(), FeedbackChoices::SCHOOL);
    }

    /** @param array<string, string> $statements */
    private function summary(Collection $rows, array $statements): array
    {
        // Each person's latest word only, however long they have been here.
        $rows = $rows->unique('anonymous_ref')->values();
        $enough = $rows->count() >= self::ENOUGH;
        $keys = $rows->flatMap(fn (Model $r): array => array_keys($r->dimension_scores ?? []))->unique();

        return [
            'people' => $rows->count(),
            'enough' => $enough,
            'scores' => $enough ? $keys->mapWithKeys(function (string $k) use ($rows): array {
                $given = $rows->pluck('dimension_scores.'.$k)->filter();

                return [$k => $given->count() >= self::TICKED_BY ? round($given->avg(), 1) : null];
            })->filter() : collect(),
            'ticked' => $enough ? $rows->flatMap(fn (Model $r): array => $r->ticked ?? [])->countBy()->filter(fn (int $n): bool => $n >= self::TICKED_BY)
                ->mapWithKeys(fn (int $n, string $k): array => [$statements[$k] ?? $k => $n])->sortDesc() : collect(),
            'comments' => $enough ? $rows->pluck('overall_comment')->filter()->sort()->values() : collect(),
        ];
    }
}
