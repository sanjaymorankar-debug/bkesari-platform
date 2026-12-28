<?php

namespace App\Services;

use App\Models\AttendanceMark;
use App\Models\AuditLog;
use App\Models\ClassEnrolment;
use App\Models\StudentLeaveRequest;
use App\Models\User;
use App\Notifications\StudentLeaveDecided;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** A guardian asks, the class teacher or the school's management decides. */
class StudentLeaveService
{
    public function __construct(private readonly SchoolErpAccess $access) {}

    public function ask(User $guardian, int $studentUserId, int $schoolId, string $from, string $to, string $reason): StudentLeaveRequest
    {
        abort_unless($this->access->isGuardianAt($guardian, $studentUserId, $schoolId), 403, 'Only the child’s approved guardian can ask for leave.');

        $error = match (true) {
            $this->access->currentClass($studentUserId, $schoolId) === null => 'This student is not in a class now.',
            $to < $from => 'The last day must not be before the first day.',
            $from < Carbon::parse(SchoolErpAccess::today())->subDays(15)->toDateString() => 'Leave can be asked for up to 15 days back.',
            $to > Carbon::parse($from)->addDays(90)->toDateString() => 'One request can cover up to 90 days.',
            default => null,
        };

        if ($error !== null) {
            throw ValidationException::withMessages(['leaveFrom' => $error]);
        }

        return DB::transaction(function () use ($guardian, $studentUserId, $schoolId, $from, $to, $reason): StudentLeaveRequest {
            User::whereKey($studentUserId)->lockForUpdate()->first();

            $overlaps = StudentLeaveRequest::where('student_user_id', $studentUserId)->where('school_id', $schoolId)
                ->whereIn('status', ['waiting', 'approved'])->whereDate('from_day', '<=', $to)->whereDate('to_day', '>=', $from)->exists();

            if ($overlaps) {
                throw ValidationException::withMessages(['leaveFrom' => 'There is already a leave request for these days.']);
            }

            return StudentLeaveRequest::create([
                'school_id' => $schoolId, 'student_user_id' => $studentUserId, 'from_day' => $from, 'to_day' => $to,
                'reason' => $reason, 'asked_by_user_id' => $guardian->id,
            ]);
        });
    }

    public function cancel(User $user, StudentLeaveRequest $leave): void
    {
        abort_unless($leave->asked_by_user_id === $user->id, 403);

        $done = StudentLeaveRequest::whereKey($leave->id)->where('status', 'waiting')->update(['status' => 'cancelled']);

        if (! $done) {
            throw ValidationException::withMessages(['leave' => 'This leave is already decided.']);
        }
    }

    /** Not your own child's leave: like a school link, a colleague decides it (EDU-CR-25). */
    public function canDecide(User $user, StudentLeaveRequest $leave): bool
    {
        if ($leave->asked_by_user_id === $user->id || $this->access->isGuardianAt($user, $leave->student_user_id, $leave->school_id)) {
            return false;
        }

        if ($this->access->manages($user, $leave->school_id)) {
            return true;
        }

        $class = $this->access->currentClass($leave->student_user_id, $leave->school_id);

        return $class !== null && $this->access->leads($user, $class);
    }

    /** What a manager, or a class teacher for their own class, may read. */
    public function visibleTo(User $user, int $schoolId): Builder
    {
        $query = StudentLeaveRequest::where('school_id', $schoolId);

        return $this->access->manages($user, $schoolId) ? $query : $query->whereIn('student_user_id',
            ClassEnrolment::whereNull('ended_on')->whereIn('school_class_id',
                $this->access->classesFor($user, $schoolId)->where('class_teacher_user_id', $user->id)->select('id'))->select('student_user_id'));
    }

    public function decide(User $user, StudentLeaveRequest $leave, bool $approve, ?string $note = null): void
    {
        abort_unless($this->canDecide($user, $leave), 403, 'You cannot decide this leave.');

        DB::transaction(function () use ($user, $leave, $approve, $note): void {
            // Only a waiting request can be decided, so two people cannot both do it.
            $done = StudentLeaveRequest::whereKey($leave->id)->where('status', 'waiting')->update([
                'status' => $approve ? 'approved' : 'refused', 'decided_by_user_id' => $user->id,
                'decided_at' => now(), 'decision_note' => $note ?: null,
            ]);

            if (! $done) {
                throw ValidationException::withMessages(['leave' => 'This leave is already decided.']);
            }

            if ($approve) {
                AttendanceMark::where('student_user_id', $leave->student_user_id)->where('mark', 'absent')
                    ->whereHas('sheet', fn (Builder $q) => $q->whereDate('day', '>=', $leave->from_day)->whereDate('day', '<=', $leave->to_day)
                        ->whereHas('schoolClass', fn (Builder $c) => $c->where('school_id', $leave->school_id)))
                    ->update(['mark' => 'leave']);
            }

            AuditLog::record('student_leave.decided', $user->id, $leave, ['approved' => $approve]);
        });

        $leave->refresh()->askedBy?->notify(new StudentLeaveDecided($leave));
    }
}
