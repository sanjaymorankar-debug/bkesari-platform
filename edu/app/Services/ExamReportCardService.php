<?php

namespace App\Services;

use App\Mail\DailyPapersMail;
use App\Mail\ExamReportCardMail;
use App\Models\ExamAttempt;
use App\Models\ExamReportEmail;
use App\Models\ParentSchoolRelationship;
use App\Models\User;
use App\Support\BuiltinAdmins;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Emails a child's report card to their verified guardians.
 *
 * Only to an address its owner has confirmed: a mistyped address would send a
 * child's marks to a stranger. The same report is always on screen, so a
 * failed email loses nothing.
 */
class ExamReportCardService
{
    /** After this many failures the report waits for the guardian to ask for it. */
    public const MAX_TRIES = 5;

    /** The day's chapter papers go out from this hour, Indian time. */
    public const DAILY_FROM_HOUR = 19;

    /** Reports older than this are not sent by themselves, e.g. after mail was off for a month. */
    private const DUE_DAYS = 7;

    /** @return Collection<int, User> */
    public function guardiansOf(int $studentUserId): Collection
    {
        return User::whereIn('id', ParentSchoolRelationship::where('student_user_id', $studentUserId)
            ->where('status', 'verified')->select('user_id'))->get()
            ->filter(fn (User $user): bool => $this->canEmail($user))->values();
    }

    public function canEmail(User $guardian): bool
    {
        return $guardian->hasVerifiedEmail() && ! BuiltinAdmins::isReservedEmail($guardian->email);
    }

    /** Send to every guardian who has not had it yet. Returns how many were sent. */
    public function sendFor(ExamAttempt $attempt): int
    {
        // Short papers go in one email a day (sendDaily), not one each.
        if (! $attempt->refresh()->isSubmitted() || $attempt->exam->isShort()) {
            return 0;
        }

        return $this->guardiansOf($attempt->student_user_id)
            ->filter(fn (User $guardian): bool => $this->send($attempt, $guardian))->count();
    }

    /** A guardian asked for it again. The caller has checked they may see this attempt. */
    public function resend(ExamAttempt $attempt, User $guardian): bool
    {
        if (! $attempt->isSubmitted() || ! $this->canEmail($guardian)) {
            return false;
        }

        $row = ExamReportEmail::createOrFirst(['exam_attempt_id' => $attempt->id, 'guardian_user_id' => $guardian->id]);
        // Counted like any other try, so the sweep does not send it as well meanwhile.
        $row->increment('tries');

        return $this->deliver($row, $attempt, $guardian);
    }

    /** The scheduler's sweep: papers marked without their student present, and earlier failures. */
    public function sendDue(int $limit = 50): int
    {
        $sent = 0;

        $attempts = ExamAttempt::whereNotNull('submitted_at')->where('submitted_at', '>=', now()->subDays(self::DUE_DAYS))
            ->whereHas('exam', fn ($q) => $q->where('kind', 'full'))
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('parent_school_relationships as p')
                ->join('users', 'users.id', '=', 'p.user_id')
                ->whereColumn('p.student_user_id', 'exam_attempts.student_user_id')
                ->where('p.status', 'verified')->whereNotNull('users.email_verified_at')
                ->whereNotExists(fn ($done) => $done->selectRaw('1')->from('exam_report_emails as e')
                    ->whereColumn('e.exam_attempt_id', 'exam_attempts.id')->whereColumn('e.guardian_user_id', 'p.user_id')
                    ->where(fn ($q) => $q->whereNotNull('e.sent_at')->orWhere('e.tries', '>=', self::MAX_TRIES))))
            ->oldest('submitted_at')->oldest('id')->limit($limit)->get();

        foreach ($attempts as $attempt) {
            $sent += $this->sendFor($attempt);
        }

        return $sent;
    }

    /**
     * From seven in the evening: the chapter papers a child has answered since
     * the last such email, all in one. An unsent one is tried again next time.
     */
    public function sendDaily(int $limit = 200): int
    {
        if (now('Asia/Kolkata')->hour < self::DAILY_FROM_HOUR) {
            return 0;
        }

        $sent = 0;
        $byStudent = ExamAttempt::whereNotNull('submitted_at')->where('submitted_at', '>=', now()->subDays(3))
            ->whereHas('exam', fn ($q) => $q->where('kind', 'topic'))
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('parent_school_relationships as p')->join('users', 'users.id', '=', 'p.user_id')
                ->whereColumn('p.student_user_id', 'exam_attempts.student_user_id')->where('p.status', 'verified')->whereNotNull('users.email_verified_at')
                ->whereNotExists(fn ($done) => $done->selectRaw('1')->from('exam_report_emails as e')
                    ->whereColumn('e.exam_attempt_id', 'exam_attempts.id')->whereColumn('e.guardian_user_id', 'p.user_id')
                    ->where(fn ($q) => $q->whereNotNull('e.sent_at')->orWhere('e.tries', '>=', self::MAX_TRIES))))
            ->with(['exam.topic', 'student:id,name'])->oldest('submitted_at')->oldest('id')->limit($limit)->get()->toBase()->groupBy('student_user_id');

        foreach ($byStudent as $studentId => $attempts) {
            foreach ($this->guardiansOf((int) $studentId) as $guardian) {
                $mine = $attempts->map(fn (ExamAttempt $a): array => ['attempt' => $a, 'row' => $this->claim($a, $guardian)])->filter(fn (array $m): bool => $m['row'] !== null);

                if ($mine->isEmpty()) {
                    continue;
                }

                try {
                    Mail::to($guardian->email)->send(new DailyPapersMail($attempts->first()->student, $mine->pluck('attempt')->values()));
                } catch (\Throwable $e) {
                    Log::warning('Daily papers not sent', ['guardian_user_id' => $guardian->id, 'error' => $e::class]);

                    continue;
                }

                ExamReportEmail::whereKey($mine->pluck('row.id')->all())->update(['sent_at' => now()]);
                $sent++;
            }
        }

        return $sent;
    }

    private function send(ExamAttempt $attempt, User $guardian): bool
    {
        $row = $this->claim($attempt, $guardian);

        return $row !== null && $this->deliver($row, $attempt, $guardian);
    }

    /** This report to this guardian is ours to send now, or null when it is not. */
    private function claim(ExamAttempt $attempt, User $guardian): ?ExamReportEmail
    {
        $row = ExamReportEmail::createOrFirst(['exam_attempt_id' => $attempt->id, 'guardian_user_id' => $guardian->id])->refresh();

        // One try at a time: whoever moves the counter sends. A try under way
        // looks like a failed one, so it is left alone for a few minutes.
        $claimed = ExamReportEmail::whereKey($row->id)->whereNull('sent_at')
            ->where('tries', $row->tries)->where('tries', '<', self::MAX_TRIES)
            ->where(fn ($q) => $q->where('tries', 0)->orWhere('updated_at', '<=', now()->subMinutes(4)))
            ->update(['tries' => $row->tries + 1]);

        return $claimed === 1 ? $row : null;
    }

    private function deliver(ExamReportEmail $row, ExamAttempt $attempt, User $guardian): bool
    {
        try {
            Mail::to($guardian->email)->send(new ExamReportCardMail($attempt));
        } catch (\Throwable $e) {
            // No address and no name: a log is not the place for whose child this is.
            Log::warning('Exam report card not sent', ['exam_attempt_id' => $attempt->id, 'guardian_user_id' => $guardian->id, 'error' => $e::class]);

            return false;
        }

        $row->update(['sent_at' => now()]);

        return true;
    }
}
