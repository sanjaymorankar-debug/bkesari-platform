<?php

namespace App\Services;

use App\Models\ClassEnrolment;
use App\Models\CompetitiveExam;
use App\Models\ExamAttempt;
use App\Models\ExamClassSetting;
use App\Models\SchoolClass;
use App\Models\SchoolStaff;
use App\Models\StudentSchoolRelationship;
use App\Models\TeacherSchoolRelationship;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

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
    public function __construct(private readonly ConsentService $consent, private readonly SchoolErpAccess $erp) {}

    /**
     * Schools where this user sees students' results: verified teachers and school management.
     *
     * @return list<int>
     */
    public function staffSchoolIds(User $user): array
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

    /**
     * Papers are written by the paper-setting team alone (and the system
     * admin). Teachers and school management never write them, so someone who
     * works at a school cannot, whatever other role they hold.
     */
    public function canSet(User $user): bool
    {
        return $user->hasRole('system_admin') || ($user->hasRole('paper_setter') && $this->staffSchoolIds($user) === []);
    }

    /** A school's own papers from before the team existed are the team's too. */
    public function canManage(User $user, CompetitiveExam $exam): bool
    {
        return $this->canSet($user);
    }

    /**
     * Published papers for a standard the student is verified in: their own
     * school's, and the platform's. A paper set for the student's class is open
     * only between its times. A short paper on a topic opens in no other way.
     */
    public function papersFor(User $student): Builder
    {
        $classIds = $this->classIds($student);

        $enrolments = $student->hasRole('student')
            ? StudentSchoolRelationship::where('user_id', $student->id)->where('status', 'verified')->get()
            : collect();

        return CompetitiveExam::query()
            ->where('status', 'published')
            ->where(function (Builder $query) use ($enrolments, $classIds): void {
                $query->whereRaw('1 = 0');

                foreach ($enrolments as $enrolment) {
                    $standard = self::standardFrom($enrolment->class_grade);

                    if ($standard === null) {
                        continue;
                    }

                    $mine = fn (Builder $set): Builder => $set->whereIn('school_class_id', $classIds);

                    $query->orWhere(fn (Builder $q) => $q->where('standard', $standard)
                        ->where(fn (Builder $s) => $s->whereNull('school_id')->orWhere('school_id', $enrolment->school_id))
                        ->where(fn (Builder $open) => $open
                            ->whereHas('classSettings', fn (Builder $set) => $mine($set)->openNow())
                            // Set for nobody in their class: a full paper is there to practise with.
                            ->orWhere(fn (Builder $free) => $free->where('kind', 'full')->whereDoesntHave('classSettings', $mine)
                                ->where(fn (Builder $own) => $own->whereNull('school_id')->orWhereDoesntHave('classSettings')))));
                }
            });
    }

    public function canSit(User $user, CompetitiveExam $exam): bool
    {
        return $this->papersFor($user)->whereKey($exam->id)->exists();
    }

    /** @return Collection<int, ExamClassSetting> papers set for the student's class that open later, soonest first */
    public function comingUpFor(User $student): Collection
    {
        return ExamClassSetting::whereIn('school_class_id', $this->classIds($student))->where('opens_at', '>', now())
            ->whereHas('exam', fn (Builder $q) => $q->where('status', 'published'))->with('exam')->orderBy('opens_at')->get();
    }

    /**
     * @param  list<int>  $examIds
     * @return Collection<int, Carbon> paper id => when it closes for this student's class
     */
    public function closingTimes(User $student, array $examIds): Collection
    {
        return ExamClassSetting::whereIn('competitive_exam_id', $examIds)->whereIn('school_class_id', $this->classIds($student))->pluck('closes_at', 'competitive_exam_id');
    }

    /** @return list<int> the classes this student is in now */
    private function classIds(User $student): array
    {
        return ClassEnrolment::where('student_user_id', $student->id)->whereNull('ended_on')->pluck('school_class_id')->all();
    }

    /** The ERP class the student sits this paper in, or null at a school that has not set up classes. */
    public function schoolClassFor(User $student, CompetitiveExam $exam): ?SchoolClass
    {
        return SchoolClass::whereKey($this->classIds($student))
            ->when($exam->school_id, fn (Builder $q) => $q->where('school_id', $exam->school_id))->orderBy('id')->get()
            ->first(fn (SchoolClass $c): bool => self::standardFrom($c->name) === $exam->standard);
    }

    /**
     * When the right answers may be shown, or null when they already may. A
     * student who finishes early could otherwise pass them on to classmates
     * who are still to write.
     */
    public function answersHeldUntil(User $viewer, ExamAttempt $attempt): ?Carbon
    {
        $class = $attempt->school_class_id === null ? null : SchoolClass::find($attempt->school_class_id);
        $settings = ExamClassSetting::where('competitive_exam_id', $attempt->competitive_exam_id);

        if ($class === null || ! (clone $settings)->where('school_class_id', $class->id)->exists()) {
            return null;
        }

        // Another division may write the same paper later than this one.
        $last = $settings->whereHas('schoolClass', fn (Builder $q) => $q->where('school_id', $class->school_id))->orderByDesc('closes_at')->first()->closes_at;

        return $last->lessThanOrEqualTo(now()) || $this->attemptsVisibleToStaff($viewer)->whereKey($attempt->id)->exists() ? null : $last;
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
            || $this->attemptsVisibleToStaff($viewer)->whereKey($attempt->id)->exists();
    }

    /**
     * Attempts a teacher or school management may see: only by students of their
     * own school, and never another school's paper. Once the school has set up
     * this year's classes, a teacher sees the classes they teach and no others,
     * as everywhere in the school ERP; management sees every class.
     */
    public function attemptsVisibleToStaff(User $staff): Builder
    {
        $managed = $this->managedSchoolIds($staff);
        $taught = array_diff($this->staffSchoolIds($staff), $managed);
        $withClasses = SchoolClass::whereIn('school_id', $taught)->whereHas('year', fn (Builder $q) => $q->where('is_current', true))
            ->distinct()->pluck('school_id')->all();

        return ExamAttempt::query()->where(function (Builder $query) use ($staff, $managed, $taught, $withClasses): void {
            $query->whereIn('exam_attempts.id', $this->attemptsInSchools([...$managed, ...array_diff($taught, $withClasses)])->select('exam_attempts.id'));

            foreach ($withClasses as $schoolId) {
                $query->orWhereIn('exam_attempts.id', $this->attemptsInSchools([$schoolId])
                    ->whereIn('student_user_id', ClassEnrolment::whereNull('ended_on')
                        ->whereIn('school_class_id', $this->erp->classesFor($staff, $schoolId)->select('id'))->select('student_user_id'))
                    ->select('exam_attempts.id'));
            }
        });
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
