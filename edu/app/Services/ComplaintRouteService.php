<?php

namespace App\Services;

use App\Mail\ComplaintOfficerMail;
use App\Models\AnonymousIdentity;
use App\Models\AuditLog;
use App\Models\Complaint;
use App\Models\ComplaintMail;
use App\Models\ComplaintStep;
use App\Models\OfficerJurisdiction;
use App\Models\ParentSchoolRelationship;
use App\Models\SchoolStaff;
use App\Models\TeacherSchoolRelationship;
use App\Models\User;
use App\Notifications\ComplaintStatusChanged;
use App\Support\BuiltinAdmins;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * A complaint's way through four authorities, so that no single one can sit on
 * it: two of the state, then two of the centre.
 *
 *   1 district education officer   2 state education officer
 *   3 central education officer    4 central vigilance officer
 *
 * The first officer is emailed when it is made, and vigilance gets a copy of
 * it and of everything done about it. An authority that has not acted in time,
 * or whose action did not solve it, loses it to the next one. Only the person
 * who complained can say it is solved.
 *
 * Nobody here learns who that is: an officer sees "a verified parent of this
 * school". These are the platform's own offices, held by the people the system
 * admin appoints (admin/officers); nothing is filed with a government body.
 */
class ComplaintRouteService
{
    public const LEVELS = [
        1 => 'District education officer',
        2 => 'State education officer',
        3 => 'Central education officer',
        4 => 'Central vigilance officer',
    ];

    public const ROLES = [1 => 'district_officer', 2 => 'state_officer', 3 => 'national_admin', 4 => 'vigilance_officer'];

    /** Days an authority has, by how serious it is. A child's safety is always critical. */
    public const DAYS = ['critical' => 2, 'high' => 4, 'medium' => 7, 'low' => 10];

    public const FINISHED = ['resolved', 'closed'];

    /** @return list<int> the levels this person holds */
    public static function levelsOf(User $user): array
    {
        return array_keys(array_filter(self::ROLES, fn (string $role): bool => $user->hasRole($role)));
    }

    /**
     * The officers of one level for this complaint. Someone who works at the
     * school, or who made the complaint, is never one of them.
     *
     * @return Collection<int, User>
     */
    public function officers(Complaint $complaint, int $level): Collection
    {
        $role = self::ROLES[$level];
        $atSchool = SchoolStaff::where('school_id', $complaint->school_id)->pluck('user_id')
            ->merge(TeacherSchoolRelationship::where('school_id', $complaint->school_id)->where('status', 'verified')->pluck('user_id'));

        return User::whereHas('roles', fn ($q) => $q->where('name', $role))
            ->when($level === 1, fn ($q) => $q->whereIn('id', OfficerJurisdiction::where('level', 'district')->where('district_id', $complaint->district_id)->select('user_id')))
            ->when($level === 2, fn ($q) => $q->whereIn('id', OfficerJurisdiction::where('level', 'state')->where('state_id', $complaint->state_id)->select('user_id')))
            ->whereNotIn('id', $atSchool)->get()
            ->reject(fn (User $u): bool => $complaint->isSubmitter($u->id))->values();
    }

    /** The complaint has just been made. */
    public function open(Complaint $complaint): void
    {
        $this->sendTo($complaint, $this->nextWithOfficer($complaint, 1) ?? 1, 'sent', 'New complaint');
    }

    /** May this person act on it now? The authority that has it, or one above. */
    public function mayAct(User $user, Complaint $complaint): bool
    {
        return ! in_array($complaint->status, self::FINISHED, true) && $this->actingLevel($user, $complaint) !== null;
    }

    private function actingLevel(User $user, Complaint $complaint): ?int
    {
        foreach (self::levelsOf($user) as $level) {
            if ($level >= $complaint->level && $this->officers($complaint, $level)->contains('id', $user->id)) {
                return $level;
            }
        }

        return null;
    }

    /** An officer says what they are doing, or have done. @param 'investigating'|'action' $kind */
    public function act(User $officer, Complaint $complaint, string $kind, string $note): void
    {
        DB::transaction(function () use ($officer, $complaint, $kind, $note): void {
            $complaint = Complaint::whereKey($complaint->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->mayAct($officer, $complaint) && in_array($kind, ['investigating', 'action'], true), 403, 'This complaint is not with you.');
            $level = $this->actingLevel($officer, $complaint);
            $complaint->level = $level;

            if ($kind === 'action') {
                $complaint->level_due_at = null;
                $complaint->resolution()->updateOrCreate([], ['resolution_summary' => $note, 'confirmed_by_submitter' => 'pending', 'confirmed_at' => null]);
            }

            // "Looking into it" does not stop the clock: it could be said for ever.
            $complaint->recordStatusChange($kind === 'action' ? 'action_taken' : 'investigating', $officer->id, self::LEVELS[$level].($kind === 'action' ? ' took action.' : ' is looking into it.'));
            $this->step($complaint, $level, $kind, $officer->id, $note);
        });

        $complaint->refresh();
        AuditLog::record('complaint.officer_'.$kind, $officer->id, $complaint, ['level' => $complaint->level]);
        $this->copyToVigilance($complaint, self::LEVELS[$complaint->level].($kind === 'action' ? ' took action' : ' is looking into it'), $note, $officer);
        $this->tellSubmitter($complaint, $kind === 'action' ? "The authority took action on complaint {$complaint->complaint_number}. Please say whether it is solved." : "The authority is looking into complaint {$complaint->complaint_number}.");
    }

    /** The person who complained answered "Is it solved?". */
    public function answered(Complaint $complaint, string $answer): void
    {
        $officerActed = $complaint->level_due_at === null && $complaint->steps()->where('kind', 'action')->where('level', $complaint->level)->exists();
        $this->step($complaint, $complaint->level, 'answered', null, ['yes' => 'Solved.', 'partially' => 'Solved in part.', 'no' => 'Not solved.'][$answer]);

        if ($answer === 'yes') {
            $complaint->forceFill(['level_due_at' => null, 'resolved_at' => now()])->save();
            $this->copyToVigilance($complaint, 'The person who complained says it is solved', '');
        } elseif ($officerActed) {
            $this->moveUp($complaint, 'The action taken did not solve it.');
        } else {
            // Only the school had answered, and the officer still has it.
            $this->mailOfficers($complaint, $complaint->level, 'Not solved by the school', 'The person who complained says the school has not solved it.');
        }
    }

    /** Vigilance looked at what an authority did. */
    public function review(User $officer, Complaint $complaint, bool $enough, string $note): void
    {
        abort_unless($officer->hasRole('vigilance_officer') && $this->officers($complaint, 4)->contains('id', $officer->id), 403);
        abort_if(in_array($complaint->status, self::FINISHED, true), 422, 'This complaint is finished.');
        $this->step($complaint, 4, 'review', $officer->id, ($enough ? 'The action is enough. ' : 'The action is not enough. ').$note);
        AuditLog::record('complaint.vigilance_review', $officer->id, $complaint, ['enough' => $enough, 'level' => $complaint->level]);

        if (! $enough) {
            $this->moveUp($complaint, 'Vigilance found the action not enough.');
        }
    }

    private function moveUp(Complaint $complaint, string $why): void
    {
        $from = $complaint->level;
        $next = $from < 4 ? $this->nextWithOfficer($complaint, $from + 1) : null;

        if ($next === null) {
            // The last authority there is keeps it, and is told again.
            $this->step($complaint, $from, 'overdue', null, $why);
            $complaint->forceFill(['level_due_at' => $this->due($complaint)])->save();
            $this->mailOfficers($complaint, $from, 'Still not solved', $why);

            return;
        }

        $complaint->recordStatusChange('escalated', null, $why.' Moved up to the '.lcfirst(self::LEVELS[$next]).'.');
        $this->mailOfficers($complaint, $from, 'Moved up', $why.' It is now with the '.lcfirst(self::LEVELS[$next]).'.');
        $this->sendTo($complaint, $next, 'escalated', 'Complaint moved up to you', $why);
        $this->tellSubmitter($complaint, "Complaint {$complaint->complaint_number} has moved up to the ".lcfirst(self::LEVELS[$next]).'.');
    }

    private function sendTo(Complaint $complaint, int $level, string $kind, string $title, string $why = ''): void
    {
        $complaint->forceFill(['level' => $level, 'level_due_at' => $this->due($complaint)])->save();
        $this->step($complaint, $level, $kind, null, $why ?: null);
        $this->mailOfficers($complaint, $level, $title, $why);

        if ($level !== 4) {
            $this->copyToVigilance($complaint, $title === 'New complaint' ? 'Copy of a new complaint' : 'Moved up to the '.lcfirst(self::LEVELS[$level]), $why);
        }
    }

    /** The first level from this one up that has an officer. */
    private function nextWithOfficer(Complaint $complaint, int $from): ?int
    {
        foreach (range($from, 4) as $level) {
            if ($this->officers($complaint, $level)->isNotEmpty()) {
                return $level;
            }
        }

        return null;
    }

    private function due(Complaint $complaint): \DateTimeInterface
    {
        return now()->addDays(self::DAYS[$complaint->is_child_safety_flag ? 'critical' : $complaint->severity] ?? 7);
    }

    /**
     * The scheduler's sweep: what is overdue moves up, then emails go out.
     *
     * @return array{moved: int, sent: int}
     */
    public function sweep(int $limit = 100): array
    {
        $moved = 0;

        foreach (Complaint::whereNotNull('level_due_at')->where('level_due_at', '<=', now())->whereNotIn('status', self::FINISHED)->orderBy('level_due_at')->limit($limit)->pluck('id') as $id) {
            $moved += DB::transaction(function () use ($id): int {
                $complaint = Complaint::whereKey($id)->lockForUpdate()->first();

                if ($complaint?->level_due_at === null || $complaint->level_due_at->isFuture()) {
                    return 0;
                }

                $this->moveUp($complaint, 'The '.lcfirst(self::LEVELS[$complaint->level]).' did not act in time.');

                return 1;
            });
        }

        return ['moved' => $moved, 'sent' => $this->sendMails($limit)];
    }

    private function sendMails(int $limit): int
    {
        $sent = 0;

        foreach (ComplaintMail::whereNull('sent_at')->where('tries', '<', ComplaintMail::MAX_TRIES)->where('created_at', '>=', now()->subDays(7))->with('officer')->orderBy('id')->limit($limit)->get() as $row) {
            // One try at a time: whoever moves the counter sends.
            if (ComplaintMail::whereKey($row->id)->whereNull('sent_at')->where('tries', $row->tries)->update(['tries' => $row->tries + 1]) !== 1) {
                continue;
            }

            // An address nobody confirmed could be anybody's.
            if (! $row->officer->hasVerifiedEmail() || BuiltinAdmins::isReservedEmail($row->officer->email)) {
                continue;
            }

            try {
                Mail::to($row->officer->email)->send(new ComplaintOfficerMail($row));
                $row->update(['sent_at' => now()]);
                $sent++;
            } catch (\Throwable $e) {
                Log::warning('Complaint email not sent', ['complaint_mail_id' => $row->id, 'error' => $e::class]);
            }
        }

        return $sent;
    }

    private function step(Complaint $complaint, int $level, string $kind, ?int $officerId, ?string $note): void
    {
        ComplaintStep::create(['complaint_id' => $complaint->id, 'level' => $level, 'kind' => $kind, 'officer_user_id' => $complaint->isSubmitter($officerId) ? null : $officerId, 'note' => $note]);
    }

    private function mailOfficers(Complaint $complaint, int $level, string $title, string $why, ?User $except = null): void
    {
        $officers = $this->officers($complaint, $level)->reject(fn (User $u): bool => $u->id === $except?->id);
        $body = $this->body($complaint->loadMissing(['school.district', 'school.state', 'category']), $title, $why);

        foreach ($officers as $officer) {
            ComplaintMail::create(['complaint_id' => $complaint->id, 'officer_user_id' => $officer->id, 'subject' => mb_substr("{$title}: {$complaint->complaint_number}", 0, 200), 'body' => $body]);
        }

        Notification::send($officers, new ComplaintStatusChanged($complaint, "{$title}: {$complaint->complaint_number}, {$complaint->school->name}."));
    }

    private function copyToVigilance(Complaint $complaint, string $title, string $why, ?User $except = null): void
    {
        $this->mailOfficers($complaint, 4, $title, $why, $except);
    }

    /** What an officer reads. Never who complained. */
    private function body(Complaint $complaint, string $title, string $why): string
    {
        return implode("\n", array_filter([
            $title,
            $why === '' ? null : $why,
            '',
            "Complaint: {$complaint->complaint_number}",
            "School: {$complaint->school->name}, {$complaint->school->district?->name}, {$complaint->school->state?->name}",
            "About: {$complaint->category->name}".($complaint->is_child_safety_flag ? ' (child safety)' : ''),
            'How serious: '.ucfirst($complaint->severity),
            "From: a verified {$complaint->submitted_role} of the school. The name is protected and is not shown to any authority.",
            'With: '.self::LEVELS[$complaint->level],
            $complaint->level_due_at ? 'Action due by: '.$complaint->level_due_at->copy()->timezone('Asia/Kolkata')->format('j M Y, g:i a').' (Indian time). After that it moves up to the next authority.' : null,
            '',
            $complaint->subject,
            '',
            $complaint->description,
            '',
            'Open it and record your action (you need to sign in):',
            route('complaints.show', $complaint),
            '',
            'You get this because you hold an authority on bkesari Education. The school has not been told what you write there.',
        ], fn (?string $line): bool => $line !== null));
    }

    private function tellSubmitter(Complaint $complaint, string $message): void
    {
        AnonymousIdentity::where('anonymous_ref', $complaint->anonymous_ref)->first()?->user?->notify(new ComplaintStatusChanged($complaint, $message));
    }

    /**
     * Words in a text that would tell an officer who wrote it: the person's own
     * or their child's name, email or phone number.
     *
     * @return list<string>
     */
    public static function givesAway(User $user, string $text): array
    {
        $people = User::whereIn('id', ParentSchoolRelationship::where('user_id', $user->id)->whereNotNull('student_user_id')->pluck('student_user_id')->push($user->id))->get(['name', 'email', 'mobile']);
        $text = mb_strtolower($text);
        $digits = preg_replace('/\D/', '', $text) ?? '';
        $found = [];

        foreach ($people as $p) {
            foreach (preg_split('/\s+/u', trim($p->name)) ?: [] as $word) {
                if (mb_strlen($word) >= 4 && preg_match('/(?<![\p{L}\p{M}])'.preg_quote(mb_strtolower($word), '/').'(?![\p{L}\p{M}])/u', $text) === 1) {
                    $found[] = $word;
                }
            }

            if ($p->email && str_contains($text, mb_strtolower($p->email))) {
                $found[] = $p->email;
            }

            if ($p->mobile && str_contains($digits, substr(preg_replace('/\D/', '', $p->mobile) ?? '', -10))) {
                $found[] = $p->mobile;
            }
        }

        return array_values(array_unique($found));
    }

    /** @throws ValidationException */
    public static function refuseIfItGivesAway(User $user, string $text, string $field): void
    {
        if ($words = self::givesAway($user, $text)) {
            throw ValidationException::withMessages([$field => 'This could tell people who you are: '.implode(', ', $words).'. Take it out, or tick “Send it as it is” below.']);
        }
    }
}
