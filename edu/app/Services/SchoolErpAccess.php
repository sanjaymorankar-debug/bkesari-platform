<?php

namespace App\Services;

use App\Models\ClassEnrolment;
use App\Models\ParentSchoolRelationship;
use App\Models\SchoolClass;
use App\Models\SchoolStaff;
use App\Models\TeacherSchoolRelationship;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who may see and do what in the school ERP.
 *
 * Everything hangs on standing somebody else approved (EDU-CR-25): a school
 * admin's staff row, a teacher's verified link, a guardian's verified link to
 * the child at that school. There is no officer branch and no system admin
 * branch: running the platform is not a reason to read a child's attendance.
 */
class SchoolErpAccess
{
    public static function today(): string
    {
        return now('Asia/Kolkata')->toDateString();
    }

    public function manages(User $user, int $schoolId): bool
    {
        return $user->hasRole('school_admin')
            && SchoolStaff::where('user_id', $user->id)->where('school_id', $schoolId)->exists();
    }

    /** A verified teacher at the school. Verified is not enough to see a class: see teaches(). */
    public function isTeacherAt(User $user, int $schoolId): bool
    {
        return $user->hasRole('teacher')
            && TeacherSchoolRelationship::where('user_id', $user->id)->where('school_id', $schoolId)->where('status', 'verified')->exists();
    }

    public function leads(User $user, SchoolClass $class): bool
    {
        return $class->class_teacher_user_id === $user->id && $this->isTeacherAt($user, $class->school_id);
    }

    /** The class teacher, or a teacher of any subject in the class. */
    public function teaches(User $user, SchoolClass $class): bool
    {
        return $this->isTeacherAt($user, $class->school_id)
            && ($class->class_teacher_user_id === $user->id || $class->teachings()->where('teacher_user_id', $user->id)->exists());
    }

    public function teachesSubject(User $user, SchoolClass $class, int $subjectId): bool
    {
        return $this->isTeacherAt($user, $class->school_id)
            && $class->teachings()->where('teacher_user_id', $user->id)->where('school_subject_id', $subjectId)->exists();
    }

    /** This year's classes: all of them for a manager, their own for a teacher. */
    public function classesFor(User $user, int $schoolId): Builder
    {
        $query = SchoolClass::where('school_id', $schoolId)->whereHas('year', fn (Builder $q) => $q->where('is_current', true));

        if ($this->manages($user, $schoolId)) {
            return $query;
        }

        if (! $this->isTeacherAt($user, $schoolId)) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(fn (Builder $q) => $q->where('class_teacher_user_id', $user->id)
            ->orWhereHas('teachings', fn (Builder $t) => $t->where('teacher_user_id', $user->id)));
    }

    public function currentClass(int $studentUserId, int $schoolId): ?SchoolClass
    {
        return ClassEnrolment::where('student_user_id', $studentUserId)->where('school_id', $schoolId)
            ->whereNull('ended_on')->first()?->schoolClass;
    }

    public function isGuardianAt(User $user, int $studentUserId, int $schoolId): bool
    {
        return ParentSchoolRelationship::where('user_id', $user->id)->where('student_user_id', $studentUserId)
            ->where('school_id', $schoolId)->where('status', 'verified')->exists();
    }

    /** Attendance, leave and report cards of one child at one school. */
    public function canViewStudent(User $viewer, int $studentUserId, int $schoolId): bool
    {
        if (! ClassEnrolment::where('student_user_id', $studentUserId)->where('school_id', $schoolId)->exists()) {
            return false;
        }

        if ($viewer->id === $studentUserId || $this->isGuardianAt($viewer, $studentUserId, $schoolId) || $this->manages($viewer, $schoolId)) {
            return true;
        }

        $class = $this->currentClass($studentUserId, $schoolId);

        return $class !== null && $this->teaches($viewer, $class);
    }
}
