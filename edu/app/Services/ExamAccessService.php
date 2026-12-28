<?php

namespace App\Services;

use App\Models\CompetitiveExam;
use App\Models\ExamAttempt;
use App\Models\SchoolStaff;
use App\Models\StudentSchoolRelationship;
use App\Models\TeacherSchoolRelationship;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who may set, sit and see competitive exams.
 *
 * A child's marks are visible to the child, their verified guardian, and the
 * setters at the school they are enrolled in. There is deliberately no officer
 * branch: government roles see no individual child's marks, as elsewhere on
 * this platform. Marks are also never copied into the growth modules, which
 * carry no score by design (STUDENT_GROWTH_FRAMEWORK.md, rules 1 and 9).
 */
class ExamAccessService
{
    public function __construct(private readonly ConsentService $consent) {}

    /**
     * Schools this user sets papers for: verified teachers and school admins.
     *
     * @return list<int>
     */
    public function setterSchoolIds(User $user): array
    {
        $ids = collect($this->managedSchoolIds($user));

        if ($user->hasRole('teacher')) {
            $ids = $ids->merge(TeacherSchoolRelationship::where('user_id', $user->id)
                ->where('status', 'verified')->pluck('school_id'));
        }

        return $ids->unique()->values()->all();
    }

    /**
     * Schools this user helps to run, for the school-wide results.
     *
     * @return list<int>
     */
    public function managedSchoolIds(User $user): array
    {
        return $user->hasRole('school_admin')
            ? SchoolStaff::where('user_id', $user->id)->pluck('school_id')->unique()->values()->all()
            : [];
    }

    public function isSetter(User $user): bool
    {
        return $user->hasRole('system_admin') || $this->setterSchoolIds($user) !== [];
    }

    /** Platform papers belong to the system admin; a school's papers to its own setters. */
    public function canManage(User $user, CompetitiveExam $exam): bool
    {
        if ($exam->school_id === null) {
            return $user->hasRole('system_admin');
        }

        return $user->hasRole('system_admin')
            || in_array($exam->school_id, $this->setterSchoolIds($user), true);
    }

    /**
     * Published papers for a standard the student is verified in: their own
     * school's, and the platform's.
     */
    public function papersFor(User $student): Builder
    {
        $enrolments = $student->hasRole('student')
            ? StudentSchoolRelationship::where('user_id', $student->id)->where('status', 'verified')->get()
            : collect();

        return CompetitiveExam::query()
            ->where('status', 'published')
            ->where(function (Builder $query) use ($enrolments): void {
                $query->whereRaw('1 = 0');

                foreach ($enrolments as $enrolment) {
                    $standard = self::standardFrom($enrolment->class_grade);

                    if ($standard === null) {
                        continue;
                    }

                    $query->orWhere(fn (Builder $q) => $q->where('standard', $standard)
                        ->where(fn (Builder $s) => $s->whereNull('school_id')->orWhere('school_id', $enrolment->school_id)));
                }
            });
    }

    public function canSit(User $user, CompetitiveExam $exam): bool
    {
        return $this->papersFor($user)->whereKey($exam->id)->exists();
    }

    /** The student's class at the enrolment that opens this paper to them. */
    public function classFor(User $student, CompetitiveExam $exam): ?string
    {
        return StudentSchoolRelationship::where('user_id', $student->id)->where('status', 'verified')
            ->when($exam->school_id, fn (Builder $q) => $q->where('school_id', $exam->school_id))
            ->orderBy('id')->pluck('class_grade')
            ->first(fn (?string $class): bool => self::standardFrom($class) === $exam->standard);
    }

    public function canViewAttempt(User $viewer, ExamAttempt $attempt): bool
    {
        return $viewer->id === $attempt->student_user_id
            || $this->consent->isVerifiedGuardian($viewer, $attempt->student_user_id)
            || $this->attemptsVisibleToSetter($viewer)->whereKey($attempt->id)->exists();
    }

    /**
     * Attempts a setter may see: only by students enrolled at a school they set
     * papers for, and never another school's paper.
     */
    public function attemptsVisibleToSetter(User $setter): Builder
    {
        return $this->attemptsInSchools($this->setterSchoolIds($setter));
    }

    /**
     * Callers must pass only schools the viewer belongs to.
     *
     * @param  list<int>  $schoolIds
     */
    public function attemptsInSchools(array $schoolIds): Builder
    {
        return ExamAttempt::query()
            ->whereIn('student_user_id', StudentSchoolRelationship::query()
                ->whereIn('school_id', $schoolIds)->where('status', 'verified')->select('user_id'))
            ->whereHas('exam', fn (Builder $q) => $q->whereNull('school_id')->orWhereIn('school_id', $schoolIds));
    }

    /** "8", "Class 8", "8th B" and "VIII" all mean Std 8. Null when it names no class. */
    public static function standardFrom(?string $classGrade): ?int
    {
        $text = strtoupper(trim((string) $classGrade));

        if (preg_match('/\d+/', $text, $match)) {
            return (int) $match[0];
        }

        $roman = ['I' => 1, 'II' => 2, 'III' => 3, 'IV' => 4, 'V' => 5, 'VI' => 6,
            'VII' => 7, 'VIII' => 8, 'IX' => 9, 'X' => 10, 'XI' => 11, 'XII' => 12];

        foreach (preg_split('/[^A-Z]+/', $text) ?: [] as $word) {
            if (isset($roman[$word])) {
                return $roman[$word];
            }
        }

        return null;
    }
}
