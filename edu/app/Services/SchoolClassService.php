<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\ClassEnrolment;
use App\Models\ClassTeaching;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\SchoolSubject;
use App\Models\SchoolYear;
use App\Models\StudentSchoolRelationship;
use App\Models\TeacherSchoolRelationship;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Setting up years and classes, and who teaches and studies in them. */
class SchoolClassService
{
    public function __construct(private readonly SchoolErpAccess $access) {}

    /** The first year of a school is its current one. */
    public function addYear(User $manager, School $school, string $name, string $startsOn, string $endsOn): SchoolYear
    {
        $this->authorize($manager, $school->id);

        if ($endsOn <= $startsOn) {
            throw ValidationException::withMessages(['yearEnds' => 'The year must end after it starts.']);
        }

        if ($school->years()->where('name', $name)->exists()) {
            throw ValidationException::withMessages(['yearName' => 'This year is already added.']);
        }

        return SchoolYear::create([
            'school_id' => $school->id, 'name' => $name, 'starts_on' => $startsOn, 'ends_on' => $endsOn,
            'is_current' => ! $school->years()->where('is_current', true)->exists(),
        ]);
    }

    public function addClass(User $manager, SchoolYear $year, string $name, string $division, int $seats): SchoolClass
    {
        $this->authorize($manager, $year->school_id);

        if ($year->classes()->where('name', $name)->where('division', $division)->exists()) {
            throw ValidationException::withMessages(['className' => 'This class and division is already added.']);
        }

        return SchoolClass::create(['school_id' => $year->school_id, 'school_year_id' => $year->id, 'name' => $name, 'division' => $division, 'seats' => $seats]);
    }

    /** @return Collection<int, User> verified teachers at the school */
    public function teachers(int $schoolId): Collection
    {
        return User::whereIn('id', TeacherSchoolRelationship::where('school_id', $schoolId)->where('status', 'verified')->select('user_id'))
            ->orderBy('name')->get(['id', 'name']);
    }

    public function setClassTeacher(User $manager, SchoolClass $class, ?int $teacherId): void
    {
        $this->authorize($manager, $class->school_id);
        $this->assertTeacher($class->school_id, $teacherId, 'classTeacher');

        $class->update(['class_teacher_user_id' => $teacherId]);
        AuditLog::record('school_class.teacher_set', $manager->id, $class, ['teacher_user_id' => $teacherId]);
    }

    /** Null takes the subject away from the class. */
    public function setTeaching(User $manager, SchoolClass $class, int $subjectId, ?int $teacherId): void
    {
        $this->authorize($manager, $class->school_id);
        SchoolSubject::where('school_id', $class->school_id)->findOrFail($subjectId);
        $this->assertTeacher($class->school_id, $teacherId, 'teacher');

        $key = ['school_class_id' => $class->id, 'school_subject_id' => $subjectId];

        if ($teacherId !== null && ($existing = ClassTeaching::where($key)->first()) !== null
            && app(TimetableService::class)->clashesFor($existing, $teacherId) > 0) {
            throw ValidationException::withMessages(['teacher' => 'This teacher already has another class at the time of one of these lessons. Change the timetable first.']);
        }

        $teacherId === null
            ? ClassTeaching::where($key)->delete()
            : ClassTeaching::updateOrCreate($key, ['teacher_user_id' => $teacherId]);

        AuditLog::record('school_class.subject_teacher_set', $manager->id, $class, ['subject_id' => $subjectId, 'teacher_user_id' => $teacherId]);
    }

    /** @return Collection<int, User> students the school verified who are in no class now */
    public function withoutClass(int $schoolId): Collection
    {
        return User::whereIn('id', StudentSchoolRelationship::where('school_id', $schoolId)->where('status', 'verified')->select('user_id'))
            ->whereNotIn('id', ClassEnrolment::where('school_id', $schoolId)->whereNull('ended_on')->select('student_user_id'))
            ->orderBy('name')->get(['id', 'name']);
    }

    /** Put a verified student in a class, moving them out of the one they were in. */
    public function enrol(User $manager, SchoolClass $class, int $studentUserId, ?int $rollNo = null): ClassEnrolment
    {
        $this->authorize($manager, $class->school_id);

        return DB::transaction(function () use ($manager, $class, $studentUserId, $rollNo): ClassEnrolment {
            // Locked so two people cannot both take the last seat or one roll number.
            $class = SchoolClass::whereKey($class->id)->lockForUpdate()->firstOrFail();
            $link = StudentSchoolRelationship::where('school_id', $class->school_id)->where('user_id', $studentUserId)
                ->where('status', 'verified')->first();

            if ($link === null) {
                throw ValidationException::withMessages(['student' => 'Only a student the school has approved can join a class.']);
            }

            if (! $class->year->is_current) {
                throw ValidationException::withMessages(['student' => 'Students can join only a class of the current year.']);
            }

            $current = ClassEnrolment::where('school_id', $class->school_id)->where('student_user_id', $studentUserId)->whereNull('ended_on')->first();
            $taken = $class->enrolments()->whereNull('ended_on')->pluck('roll_no');

            if ($current?->school_class_id === $class->id) {
                throw ValidationException::withMessages(['student' => 'This student is already in the class.']);
            }

            if ($taken->count() >= $class->seats) {
                throw ValidationException::withMessages(['student' => "This class is full: all {$class->seats} seats are taken."]);
            }

            if ($rollNo !== null && $taken->contains($rollNo)) {
                throw ValidationException::withMessages(['rollNo' => 'This roll number is already used in the class.']);
            }

            $today = SchoolErpAccess::today();
            $current?->update(['ended_on' => $today]);
            $enrolment = ClassEnrolment::create([
                'school_id' => $class->school_id, 'school_class_id' => $class->id, 'student_user_id' => $studentUserId,
                'roll_no' => $rollNo ?? (int) $taken->max() + 1, 'started_on' => $today,
            ]);

            // The online exams and the fee estimate read the class from here.
            $link->update(['class_grade' => $class->name]);

            AuditLog::record('school_class.enrolled', $manager->id, $class, [
                'student_user_id' => $studentUserId, 'from_class_id' => $current?->school_class_id,
            ]);

            return $enrolment;
        });
    }

    public function remove(User $manager, ClassEnrolment $enrolment): void
    {
        $this->authorize($manager, $enrolment->school_id);

        $enrolment->update(['ended_on' => $enrolment->ended_on ?? SchoolErpAccess::today()]);
        AuditLog::record('school_class.left', $manager->id, $enrolment->schoolClass, ['student_user_id' => $enrolment->student_user_id]);
    }

    private function assertTeacher(int $schoolId, ?int $teacherId, string $field): void
    {
        if ($teacherId !== null && ! $this->teachers($schoolId)->contains('id', $teacherId)) {
            throw ValidationException::withMessages([$field => 'Choose a teacher the school has approved.']);
        }
    }

    private function authorize(User $user, int $schoolId): void
    {
        abort_unless($this->access->manages($user, $schoolId), 403, 'Only this school’s management can do this.');
    }
}
