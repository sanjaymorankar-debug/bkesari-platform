<?php

namespace App\Services;

use App\Mail\SchoolReportCardMail;
use App\Models\SchoolExam;
use App\Models\SchoolReportCard;
use App\Models\SchoolReportEmail;
use App\Models\User;
use App\Support\BuiltinAdmins;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Emails a published school report card to the child's guardians verified at
 * that school, at an address they have confirmed. A correction is a new
 * version, so it is emailed again. The sweep sends; publishing never waits for
 * the mail server, and the card is on screen whether or not the email arrives.
 */
class SchoolReportCardEmailService
{
    /** Minutes to wait before try 2, 3, 4 and 5: long enough to outlast a day's mail limit. */
    private const WAIT = [1 => 5, 2 => 60, 3 => 360, 4 => 1440];

    /** A card older than this is sent only when the guardian asks, e.g. one who registers much later. */
    private const DUE_DAYS = 30;

    /** The mail server is taken to be down after this many failures in a row. */
    private const GIVE_UP_AFTER = 3;

    public function __construct(private readonly ExamReportCardService $online) {}

    /** The sweep. Returns how many were sent. */
    public function sendDue(int $limit = 50): int
    {
        $sent = 0;
        $failed = 0;

        $due = $this->owed()
            ->where('c.created_at', '>=', now()->subDays(self::DUE_DAYS))
            // Only the newest version: a corrected card replaces the one not yet sent.
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('school_report_cards as newer')
                ->whereColumn('newer.school_exam_id', 'c.school_exam_id')
                ->whereColumn('newer.student_user_id', 'c.student_user_id')
                ->whereColumn('newer.version', '>', 'c.version'))
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('school_report_emails as e')
                ->whereColumn('e.school_report_card_id', 'c.id')
                ->whereColumn('e.guardian_user_id', 'p.user_id')
                ->where(function (Builder $done): void {
                    $done->whereNotNull('e.sent_at')->orWhere('e.tries', '>', count(self::WAIT));

                    foreach (self::WAIT as $tries => $minutes) {
                        $done->orWhere(fn (Builder $early) => $early->where('e.tries', $tries)->where('e.updated_at', '>', now()->subMinutes($minutes)));
                    }
                }))
            ->orderBy('c.id')->orderBy('p.user_id')->limit($limit)
            ->get(['c.id as card', 'p.user_id as guardian']);

        foreach ($due as $pair) {
            $row = SchoolReportEmail::createOrFirst(['school_report_card_id' => $pair->card, 'guardian_user_id' => $pair->guardian])->refresh();
            // One try at a time: whoever moves the counter sends.
            $claimed = SchoolReportEmail::whereKey($row->id)->whereNull('sent_at')->where('tries', $row->tries)
                ->update(['tries' => $row->tries + 1]);

            if ($claimed !== 1) {
                continue;
            }

            if ($this->deliver($row, SchoolReportCard::findOrFail($pair->card), User::findOrFail($pair->guardian))) {
                $sent++;
                $failed = 0;
            } elseif (++$failed === self::GIVE_UP_AFTER) {
                break;
            }
        }

        return $sent;
    }

    public function isGuardianOf(User $user, SchoolReportCard $card): bool
    {
        return $this->owed()->where('c.id', $card->id)->where('p.user_id', $user->id)->exists();
    }

    /** A guardian asked for this card at their own address, and only there. */
    public function resend(SchoolReportCard $card, User $guardian): bool
    {
        if (! $this->isGuardianOf($guardian, $card)) {
            return false;
        }

        $row = SchoolReportEmail::createOrFirst(['school_report_card_id' => $card->id, 'guardian_user_id' => $guardian->id]);
        // Counted like any other try, so the sweep does not send it as well meanwhile.
        $row->increment('tries');

        return $this->deliver($row, $card, $guardian);
    }

    /**
     * For the school's screen: how many of the class can be emailed, and how
     * many of them have been.
     *
     * @param  array<int, int>  $studentIds
     * @return array{students: int, reachable: int, emailed: int}
     */
    public function reach(SchoolExam $exam, array $studentIds): array
    {
        $reachable = DB::table('parent_school_relationships as p')->join('users as u', 'u.id', '=', 'p.user_id')
            ->where('p.school_id', $exam->schoolClass->school_id)->where('p.status', 'verified')
            ->whereNotNull('u.email_verified_at')->whereIn('p.student_user_id', $studentIds)
            ->distinct()->count('p.student_user_id');

        $emailed = DB::table('school_report_emails as e')->join('school_report_cards as c', 'c.id', '=', 'e.school_report_card_id')
            ->where('c.school_exam_id', $exam->id)->whereNotNull('e.sent_at')->whereIn('c.student_user_id', $studentIds)
            ->distinct()->count('c.student_user_id');

        return ['students' => count($studentIds), 'reachable' => $reachable, 'emailed' => $emailed];
    }

    /** Each report card with each guardian who may have it by email. */
    private function owed(): Builder
    {
        return DB::table('school_report_cards as c')
            ->join('school_exams as x', 'x.id', '=', 'c.school_exam_id')
            ->join('school_classes as k', 'k.id', '=', 'x.school_class_id')
            ->join('parent_school_relationships as p', fn ($join) => $join
                ->on('p.student_user_id', '=', 'c.student_user_id')->on('p.school_id', '=', 'k.school_id'))
            ->join('users as u', 'u.id', '=', 'p.user_id')
            ->where('p.status', 'verified')->whereNotNull('u.email_verified_at')
            ->whereRaw('lower(u.email) not like ?', ['%@'.BuiltinAdmins::EMAIL_DOMAIN]);
    }

    private function deliver(SchoolReportEmail $row, SchoolReportCard $card, User $guardian): bool
    {
        if (! $this->online->canEmail($guardian)) {
            return false;
        }

        try {
            Mail::to($guardian->email)->send(new SchoolReportCardMail($card));
        } catch (\Throwable $e) {
            // No address and no name: a log is not the place for whose child this is.
            Log::warning('School report card not sent', ['school_report_card_id' => $card->id, 'guardian_user_id' => $guardian->id, 'error' => $e::class]);

            return false;
        }

        $row->update(['sent_at' => now()]);

        return true;
    }
}
