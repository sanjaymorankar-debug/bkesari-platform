<?php

namespace App\Services;

use App\Models\AttendanceMark;
use App\Models\AttendanceSheet;
use App\Models\AuditLog;
use App\Models\ClassEnrolment;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\StudentLeaveRequest;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Daily attendance. A teacher marks today only; an earlier day is the school
 * management's to enter or correct, with a reason that stays in the audit log.
 */
class AttendanceService
{
    public function __construct(private readonly SchoolErpAccess $access) {}

    /** Why no attendance is taken on a day, or null when the school is open. */
    public function closedReason(School $school, string $day): ?string
    {
        if ($day > SchoolErpAccess::today()) {
            return 'This date is in the future';
        }

        $holiday = $school->holidays()->whereDate('day', $day)->value('name');

        if ($holiday !== null) {
            return "Holiday: {$holiday}";
        }

        $date = Carbon::parse($day);

        return in_array($date->isoWeekday(), $school->workingDays(), true) ? null : $date->format('l').' is not a working day';
    }

    /** @return Collection<int, ClassEnrolment> who was in the class on that day, by roll number */
    public function roster(SchoolClass $class, string $day): Collection
    {
        return $class->enrolments()->with('student:id,name')->whereDate('started_on', '<=', $day)
            ->where(fn ($q) => $q->whereNull('ended_on')->orWhereDate('ended_on', '>', $day))
            ->orderBy('roll_no')->get()->unique('student_user_id')->values();
    }

    public function sheet(SchoolClass $class, string $day): ?AttendanceSheet
    {
        return AttendanceSheet::where('school_class_id', $class->id)->whereDate('day', $day)->first();
    }

    /** @return list<int> students of the school on approved leave that day */
    public function onLeave(int $schoolId, string $day): array
    {
        return StudentLeaveRequest::where('school_id', $schoolId)->where('status', 'approved')
            ->whereDate('from_day', '<=', $day)->whereDate('to_day', '>=', $day)->pluck('student_user_id')->all();
    }

    public function canMark(User $user, SchoolClass $class, string $day): bool
    {
        return $this->access->manages($user, $class->school_id)
            || ($day === SchoolErpAccess::today() && $this->access->teaches($user, $class));
    }

    /**
     * @param  array<int|string, string>  $marks  student id => mark, one for everybody in the class
     *
     * @throws ValidationException
     */
    public function save(User $user, SchoolClass $class, string $day, array $marks, string $reason = ''): AttendanceSheet
    {
        abort_unless($this->canMark($user, $class, $day), 403, 'You can mark only today’s attendance, for a class you teach.');

        if ($closed = $this->closedReason($class->school, $day)) {
            throw ValidationException::withMessages(['day' => "{$closed}. No attendance is taken."]);
        }

        $students = $this->roster($class, $day)->pluck('student_user_id');

        if ($students->isEmpty() || $students->contains(fn (int $id): bool => ! isset(AttendanceMark::MARKS[$marks[$id] ?? '']))) {
            throw ValidationException::withMessages(['marks' => 'Mark every student before saving.']);
        }

        $reason = trim($reason);

        if ($day !== SchoolErpAccess::today() && mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => 'Write the reason for changing an earlier day.']);
        }

        return DB::transaction(function () use ($user, $class, $day, $marks, $reason, $students): AttendanceSheet {
            // The class row is the lock: two people saving the same day queue up here.
            SchoolClass::whereKey($class->id)->lockForUpdate()->firstOrFail();

            $sheet = $this->sheet($class, $day);
            $was = $sheet?->marks()->pluck('mark', 'student_user_id')->all() ?? [];
            $sheet ??= AttendanceSheet::create(['school_class_id' => $class->id, 'day' => $day, 'taken_by_user_id' => $user->id]);
            $changes = [];

            foreach ($students as $id) {
                if (($was[$id] ?? null) === $marks[$id]) {
                    continue;
                }

                AttendanceMark::updateOrCreate(['attendance_sheet_id' => $sheet->id, 'student_user_id' => $id], ['mark' => $marks[$id]]);

                if (isset($was[$id])) {
                    $changes[] = ['student_user_id' => $id, 'from' => $was[$id], 'to' => $marks[$id]];
                }
            }

            AuditLog::record($was === [] ? 'attendance.taken' : 'attendance.corrected', $user->id, $sheet, array_filter([
                'school_class_id' => $class->id, 'day' => $day, 'reason' => $reason, 'changes' => $changes,
            ]));

            return $sheet;
        });
    }

    /**
     * This year at this school. Late counts as attended; approved leave does
     * not, as in the school's own register.
     *
     * @return array{attended: int, total: int, percent: int|null}
     */
    public function summary(int $studentUserId, int $schoolId, ?int $yearId = null): array
    {
        $marks = $this->marksOf($studentUserId, $schoolId, $yearId)->pluck('attendance_marks.mark');
        $attended = $marks->filter(fn (string $m): bool => in_array($m, ['present', 'late'], true))->count();

        return ['attended' => $attended, 'total' => $marks->count(), 'percent' => $marks->isEmpty() ? null : (int) round($attended * 100 / $marks->count())];
    }

    /** A student's marks in the school's current year, or another one, newest first. */
    public function marksOf(int $studentUserId, int $schoolId, ?int $yearId = null)
    {
        return AttendanceMark::query()->where('attendance_marks.student_user_id', $studentUserId)
            ->join('attendance_sheets', 'attendance_sheets.id', '=', 'attendance_marks.attendance_sheet_id')
            ->join('school_classes', 'school_classes.id', '=', 'attendance_sheets.school_class_id')
            ->join('school_years', 'school_years.id', '=', 'school_classes.school_year_id')
            ->where('school_classes.school_id', $schoolId)
            ->when($yearId === null, fn ($q) => $q->where('school_years.is_current', true), fn ($q) => $q->where('school_years.id', $yearId))
            ->orderByDesc('attendance_sheets.day')->select('attendance_marks.*', 'attendance_sheets.day as day');
    }
}
