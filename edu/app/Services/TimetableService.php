<?php

namespace App\Services;

use App\Models\ClassTeaching;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\TimetableLesson;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The week's lessons. No class, teacher or room is ever in two places at once. */
class TimetableService
{
    public function __construct(private readonly SchoolErpAccess $access) {}

    public function add(User $manager, SchoolClass $class, int $teachingId, int $weekday, int $period, ?string $room): TimetableLesson
    {
        abort_unless($this->access->manages($manager, $class->school_id), 403, 'Only this school’s management can change the timetable.');
        $teaching = $class->teachings()->findOrFail($teachingId);
        $room = trim((string) $room) ?: null;

        return DB::transaction(function () use ($class, $teaching, $weekday, $period, $room): TimetableLesson {
            // One change at a time in a school, so two cannot clash with each other.
            $school = School::whereKey($class->school_id)->lockForUpdate()->firstOrFail();

            if (! in_array($weekday, $school->workingDays(), true) || $period < 1 || $period > $school->periods_per_day) {
                throw ValidationException::withMessages(['weekday' => 'Choose a working day and a period.']);
            }

            $then = $this->currentLessons($school->id)->where('weekday', $weekday)->where('period', $period);
            $error = match (true) {
                (clone $then)->where('school_class_id', $class->id)->exists() => 'This class already has a lesson at that time.',
                (clone $then)->whereHas('teaching', fn (Builder $q) => $q->where('teacher_user_id', $teaching->teacher_user_id))->exists() => 'This teacher already has another class at that time.',
                $room !== null && (clone $then)->whereRaw('lower(room) = ?', [mb_strtolower($room)])->exists() => 'This room is already used at that time.',
                default => null,
            };

            if ($error !== null) {
                throw ValidationException::withMessages(['weekday' => $error]);
            }

            return TimetableLesson::create(['school_class_id' => $class->id, 'class_teaching_id' => $teaching->id, 'weekday' => $weekday, 'period' => $period, 'room' => $room]);
        });
    }

    public function remove(User $manager, TimetableLesson $lesson): void
    {
        abort_unless($this->access->manages($manager, $lesson->schoolClass->school_id), 403);
        $lesson->delete();
    }

    /** Lessons a new teacher of this subject could not take, because they teach elsewhere then. */
    public function clashesFor(ClassTeaching $teaching, int $teacherId): int
    {
        return TimetableLesson::where('class_teaching_id', $teaching->id)->get()->filter(fn (TimetableLesson $l): bool => $this->currentLessons($teaching->schoolClass->school_id)
            ->where('weekday', $l->weekday)->where('period', $l->period)->whereKeyNot($l->id)
            ->whereHas('teaching', fn (Builder $q) => $q->where('teacher_user_id', $teacherId))->exists())->count();
    }

    /** @return Collection<int, TimetableLesson> */
    public function forClass(SchoolClass $class): Collection
    {
        return TimetableLesson::where('school_class_id', $class->id)->with(['teaching.subject:id,name', 'teaching.teacher:id,name', 'schoolClass'])->get();
    }

    /** @return Collection<int, TimetableLesson> */
    public function forTeacher(User $teacher, int $schoolId): Collection
    {
        return $this->currentLessons($schoolId)->whereHas('teaching', fn (Builder $q) => $q->where('teacher_user_id', $teacher->id))
            ->with(['teaching.subject:id,name', 'teaching.teacher:id,name', 'schoolClass'])->get();
    }

    private function currentLessons(int $schoolId): Builder
    {
        return TimetableLesson::query()->whereHas('schoolClass', fn (Builder $q) => $q->where('school_id', $schoolId)
            ->whereHas('year', fn (Builder $y) => $y->where('is_current', true)));
    }
}
