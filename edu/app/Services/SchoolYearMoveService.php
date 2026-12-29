<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\ClassEnrolment;
use App\Models\ClassTeaching;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\SchoolExam;
use App\Models\SchoolYear;
use App\Models\SchoolYearMove;
use App\Models\StudentSchoolRelationship;
use App\Models\TimetableLesson;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Moving a whole school to its next year: copy the classes, plan where each
 * student goes, then start the year in one step. Until that step nothing
 * changes for teachers and families.
 */
class SchoolYearMoveService
{
    public function __construct(
        private readonly SchoolErpAccess $access,
        private readonly SchoolClassService $classes,
    ) {}

    public function current(School $school): ?SchoolYear
    {
        return $school->years()->where('is_current', true)->first();
    }

    public function next(School $school): ?SchoolYear
    {
        $current = $this->current($school);

        return $current ? $school->years()->whereDate('starts_on', '>', $current->starts_on)->orderBy('starts_on')->first() : null;
    }

    /** Same classes, seats, class teachers and subject teachers, where the teacher is still at the school. */
    public function copyClasses(User $manager, School $school): void
    {
        [$current, $next] = $this->years($manager, $school);
        $teachers = $this->classes->teachers($school->id)->modelKeys();

        DB::transaction(function () use ($current, $next, $teachers): void {
            foreach ($current->classes()->with('teachings')->get() as $old) {
                $new = SchoolClass::firstOrCreate(
                    ['school_year_id' => $next->id, 'name' => $old->name, 'division' => $old->division],
                    ['school_id' => $old->school_id, 'seats' => $old->seats,
                        'class_teacher_user_id' => in_array($old->class_teacher_user_id, $teachers, true) ? $old->class_teacher_user_id : null],
                );

                foreach ($old->teachings->whereIn('teacher_user_id', $teachers) as $t) {
                    ClassTeaching::firstOrCreate(['school_class_id' => $new->id, 'school_subject_id' => $t->school_subject_id], ['teacher_user_id' => $t->teacher_user_id]);
                }
            }
        });
    }

    /** Class 9 A goes to 10 A. Nothing is suggested when there is no clear next class. */
    public static function suggest(SchoolClass $class, Collection $nextClasses): ?int
    {
        $up = preg_replace_callback('/\d+(?!.*\d)/', fn (array $m): string => (string) ((int) $m[0] + 1), $class->name);

        if ($up === $class->name) {
            return null;
        }

        $same = $nextClasses->filter(fn (SchoolClass $c): bool => mb_strtolower($c->name) === mb_strtolower($up));

        return ($same->firstWhere('division', $class->division) ?? ($same->count() === 1 ? $same->first() : null))?->id;
    }

    /**
     * @param  array<int|string, string|int|null>  $plan  student id => class id, 'leave', or empty for not decided
     */
    public function plan(User $manager, SchoolClass $class, array $plan): void
    {
        [, $next] = $this->years($manager, $class->school);
        $students = $class->enrolments()->whereNull('ended_on')->pluck('student_user_id');
        $allowed = $next->classes()->pluck('id');

        DB::transaction(function () use ($class, $plan, $students, $allowed): void {
            foreach ($students as $id) {
                $to = (string) ($plan[$id] ?? '');
                $key = ['school_id' => $class->school_id, 'student_user_id' => $id];

                if ($to === '') {
                    SchoolYearMove::where($key)->delete();

                    continue;
                }

                if ($to !== 'leave' && ! $allowed->contains((int) $to)) {
                    throw ValidationException::withMessages(['plan' => 'Choose a class of the new year.']);
                }

                SchoolYearMove::updateOrCreate($key, ['to_class_id' => $to === 'leave' ? null : (int) $to]);
            }
        });
    }

    /** What must be put right before the year can start. @return list<string> */
    public function problems(School $school): array
    {
        $current = $this->current($school);
        $next = $this->next($school);

        if (! $current || ! $next) {
            return ['Add the next year first.'];
        }

        $moves = SchoolYearMove::where('school_id', $school->id)->get()->keyBy('student_user_id');
        $classes = $current->classes()->with(['enrolments' => fn ($q) => $q->whereNull('ended_on')])->orderBy('id')->get();
        $nextClasses = $next->classes()->get()->keyBy('id');
        $problems = [];
        $going = [];

        foreach ($classes as $class) {
            $undecided = 0;

            foreach ($class->enrolments as $e) {
                $move = $moves->get($e->student_user_id);
                $move === null || ($move->to_class_id !== null && ! $nextClasses->has($move->to_class_id)) ? $undecided++ : $going[] = $move->to_class_id;
            }

            if ($undecided > 0) {
                $problems[] = "{$class->label()}: {$undecided} ".($undecided === 1 ? 'student is' : 'students are').' not planned.';
            }
        }

        foreach (array_count_values(array_filter($going)) as $id => $count) {
            if ($count > $nextClasses[$id]->seats) {
                $problems[] = "{$nextClasses[$id]->label()} in the new year: {$count} students planned, but only {$nextClasses[$id]->seats} seats.";
            }
        }

        // Once its students have moved on, a draft exam could never be published.
        foreach (SchoolExam::whereIn('school_class_id', $classes->modelKeys())->where('status', 'draft')->has('papers')->with('schoolClass')->get() as $exam) {
            $problems[] = "{$exam->schoolClass->label()}: the results of {$exam->name} are not published yet.";
        }

        return $problems;
    }

    /** @return array{moved: int, left: int} */
    public function start(User $manager, School $school, int $nextYearId, bool $keepTimetable): array
    {
        abort_unless($this->access->manages($manager, $school->id), 403);

        return DB::transaction(function () use ($manager, $school, $nextYearId, $keepTimetable): array {
            // A second click waits here, then finds the year already started.
            School::whereKey($school->id)->lockForUpdate()->firstOrFail();
            $current = $this->current($school);
            $next = $this->next($school);

            if (! $current || ! $next || $next->id !== $nextYearId) {
                throw ValidationException::withMessages(['start' => 'This page is out of date. Open it again.']);
            }

            // The same rows enrol() locks: a student added meanwhile is counted.
            SchoolClass::whereIn('school_year_id', [$current->id, $next->id])->orderBy('id')->lockForUpdate()->get();

            if (($problems = $this->problems($school)) !== []) {
                throw ValidationException::withMessages(['start' => $problems]);
            }

            $today = SchoolErpAccess::today();
            $enrolled = ClassEnrolment::where('school_id', $school->id)->whereNull('ended_on')->pluck('student_user_id');
            $moves = SchoolYearMove::where('school_id', $school->id)->whereIn('student_user_id', $enrolled)->with('toClass')->get();
            $names = User::whereIn('id', $moves->pluck('student_user_id'))->pluck('name', 'id');

            SchoolYear::whereKey($current->id)->update(['is_current' => false]);
            SchoolYear::whereKey($next->id)->update(['is_current' => true]);
            ClassEnrolment::where('school_id', $school->id)->whereNull('ended_on')->update(['ended_on' => $today]);

            foreach ($moves->whereNotNull('to_class_id')->groupBy('to_class_id') as $classId => $group) {
                $rows = $group->sortBy(fn (SchoolYearMove $m): string => mb_strtolower($names[$m->student_user_id]).' '.$m->student_user_id)->values()
                    ->map(fn (SchoolYearMove $m, int $i): array => [
                        'school_id' => $school->id, 'school_class_id' => $classId, 'student_user_id' => $m->student_user_id,
                        'roll_no' => $i + 1, 'started_on' => $today, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                $rows->chunk(200)->each(fn (Collection $chunk) => ClassEnrolment::insert($chunk->values()->all()));

                // The online exams read the class from the school link.
                StudentSchoolRelationship::where('school_id', $school->id)->whereIn('user_id', $group->pluck('student_user_id'))->update(['class_grade' => $group->first()->toClass->name]);
            }

            $left = $moves->whereNull('to_class_id');
            StudentSchoolRelationship::where('school_id', $school->id)->whereIn('user_id', $left->pluck('student_user_id'))->update(['class_grade' => null]);

            if ($keepTimetable) {
                $this->copyTimetable($current, $next);
            }

            SchoolYearMove::where('school_id', $school->id)->delete();
            $result = ['moved' => $moves->count() - $left->count(), 'left' => $left->count()];
            AuditLog::record('school_year.started', $manager->id, $next, $result);

            return $result;
        });
    }

    /** A lesson is kept only where the new class has the same subject with the same teacher. */
    private function copyTimetable(SchoolYear $current, SchoolYear $next): void
    {
        $new = $next->classes()->with('teachings')->get()->keyBy(fn (SchoolClass $c): string => $c->label());

        foreach (TimetableLesson::whereIn('school_class_id', $current->classes()->select('id'))->with(['schoolClass', 'teaching'])->get() as $lesson) {
            $class = $new->get($lesson->schoolClass->label());
            $teaching = $class?->teachings->where('school_subject_id', $lesson->teaching->school_subject_id)->firstWhere('teacher_user_id', $lesson->teaching->teacher_user_id);

            if ($teaching !== null) {
                TimetableLesson::firstOrCreate(['school_class_id' => $class->id, 'weekday' => $lesson->weekday, 'period' => $lesson->period],
                    ['class_teaching_id' => $teaching->id, 'room' => $lesson->room]);
            }
        }
    }

    /** @return array{SchoolYear, SchoolYear} */
    private function years(User $manager, School $school): array
    {
        abort_unless($this->access->manages($manager, $school->id), 403, 'Only this school’s management can plan the new year.');
        $current = $this->current($school);
        $next = $this->next($school);

        if (! $current || ! $next) {
            throw ValidationException::withMessages(['plan' => 'Add the next year first.']);
        }

        return [$current, $next];
    }
}
