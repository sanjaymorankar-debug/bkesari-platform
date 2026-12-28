<?php

namespace App\Services;

use App\Models\ClassEnrolment;
use App\Models\ExamAttempt;
use App\Models\SchoolReportCard;
use App\Models\SchoolYear;
use App\Models\StudentSchoolRelationship;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * One student's whole path: every year, school and class, with the exams of
 * each, from the first class to the last. It opens nothing new: the student and
 * a verified guardian see what the school record shows them, and staff see
 * their own school's part.
 */
class StudentHistoryService
{
    public function __construct(
        private readonly SchoolErpAccess $erp,
        private readonly ExamAccessService $exams,
        private readonly ConsentService $consent,
    ) {}

    public function maySee(User $viewer, User $student): bool
    {
        return ($viewer->id === $student->id && $student->hasRole('student'))
            || $this->consent->isVerifiedGuardian($viewer, $student->id)
            || $this->schoolIds($viewer, $student) !== []
            || $this->attempts($viewer, $student)->exists();
    }

    /**
     * Newest year first. A year is known by the calendar year it starts in, so
     * two schools' names for the same year fall together.
     *
     * @return Collection<int, array{key: int, name: string, places: Collection, cards: Collection, full: Collection<int, int>, short: Collection<int, int>}>
     */
    public function years(User $viewer, User $student): Collection
    {
        $schools = $this->schoolIds($viewer, $student);
        $places = ClassEnrolment::where('student_user_id', $student->id)->whereIn('school_id', $schools)
            ->with(['schoolClass.year', 'schoolClass.school:id,name'])->orderBy('started_on')->orderBy('id')->get()->toBase();
        $cards = SchoolReportCard::where('student_user_id', $student->id)->whereHas('exam.schoolClass', fn (Builder $q) => $q->whereIn('school_id', $schools))
            ->with('exam.schoolClass.year')->orderByDesc('version')->get()->toBase()->unique('school_exam_id')->sortByDesc('exam.published_at')->values();
        // Ids alone: a year can hold hundreds of chapter papers.
        $sat = $this->attempts($viewer, $student)->join('competitive_exams', 'competitive_exams.id', '=', 'exam_attempts.competitive_exam_id')
            ->orderByDesc('exam_attempts.submitted_at')->orderByDesc('exam_attempts.id')->toBase()
            ->get(['exam_attempts.id', 'exam_attempts.school_class_id', 'exam_attempts.submitted_at', 'competitive_exams.kind']);
        $classYears = SchoolYear::join('school_classes', 'school_classes.school_year_id', '=', 'school_years.id')
            ->whereIn('school_classes.id', $sat->pluck('school_class_id')->filter()->unique())->toBase()->pluck('school_years.starts_on', 'school_classes.id');

        $places = $places->groupBy(fn (ClassEnrolment $e): int => $e->schoolClass->year->starts_on->year);
        $cards = $cards->groupBy(fn (SchoolReportCard $c): int => $c->exam->schoolClass->year->starts_on->year);
        $sat = $sat->groupBy(fn (object $a): int => isset($classYears[$a->school_class_id])
            ? (int) substr((string) $classYears[$a->school_class_id], 0, 4) : self::yearOf($a->submitted_at));

        return $places->keys()->concat($cards->keys())->concat($sat->keys())->unique()->sortDesc()->values()->map(fn (int $y): array => [
            'key' => $y,
            'name' => $y.'-'.substr((string) ($y + 1), 2),
            'places' => $places->get($y, collect()),
            'cards' => $cards->get($y, collect()),
            'full' => $sat->get($y, collect())->where('kind', 'full')->pluck('id'),
            'short' => $sat->get($y, collect())->where('kind', 'topic')->pluck('id'),
        ]);
    }

    /**
     * Whether any school still has this student. A school with classes here says
     * so by the class they are in. At one without, a verified student counts
     * until the year they would finish Std 12, so nobody is kept for ever.
     */
    public function isStudying(int $studentUserId): bool
    {
        if (ClassEnrolment::where('student_user_id', $studentUserId)->whereNull('ended_on')->exists()) {
            return true;
        }

        return StudentSchoolRelationship::where('user_id', $studentUserId)->where('status', 'verified')
            ->whereNotIn('school_id', ClassEnrolment::where('student_user_id', $studentUserId)->select('school_id'))->get()
            ->contains(fn (StudentSchoolRelationship $link): bool => Carbon::parse($link->verified_at ?? $link->created_at)
                ->addYears(13 - min(12, ExamAccessService::standardFrom($link->class_grade) ?? 1))->isFuture());
    }

    /** Marked papers this person may see. */
    private function attempts(User $viewer, User $student): Builder
    {
        $family = $viewer->id === $student->id || $this->consent->isVerifiedGuardian($viewer, $student->id);

        return ($family ? ExamAttempt::query() : $this->exams->attemptsVisibleToStaff($viewer))
            ->where('exam_attempts.student_user_id', $student->id)->whereNotNull('exam_attempts.submitted_at');
    }

    /** @return list<int> schools whose record of this student the viewer may open */
    private function schoolIds(User $viewer, User $student): array
    {
        return ClassEnrolment::where('student_user_id', $student->id)->distinct()->pluck('school_id')
            ->filter(fn (int $id): bool => $this->erp->canViewStudent($viewer, $student->id, $id))->values()->all();
    }

    /** India's school year of a paper written outside any class. */
    private static function yearOf(string $utc): int
    {
        $day = Carbon::parse($utc, 'UTC')->timezone('Asia/Kolkata');

        return $day->month >= 4 ? $day->year : $day->year - 1;
    }
}
