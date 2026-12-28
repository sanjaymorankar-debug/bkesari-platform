<?php

namespace App\Services;

use App\Mail\ComplaintReachedMail;
use App\Models\AnonymousIdentity;
use App\Models\AuditLog;
use App\Models\Complaint;
use App\Models\ComplaintStep;
use App\Models\SchoolStaff;
use App\Models\TeacherSchoolRelationship;
use App\Models\User;
use App\Notifications\ComplaintStatusChanged;
use App\Rules\NotReservedEmail;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * The four authorities a complaint climbs: two of the state, two of the centre
 * (owner's decision, 28 Dec 2026). A complaint goes straight to the first one,
 * with a copy to the central vigilance team, which reads what every officer
 * does and can send the complaint up. It also climbs by itself when an officer
 * lets the last date pass, and when the person who complained says it is not
 * solved. A level nobody is appointed to is passed over, and that is recorded.
 *
 * Officers and the vigilance team see "Anonymous verified parent": the case,
 * never the person (ComplaintPolicy, PersonalDetails).
 */
class ComplaintLadder
{
    /** level => role, who that is, whose authority, name in complaint_responses.responder_type */
    public const LEVELS = [
        1 => ['role' => 'district_officer', 'name' => 'District education officer', 'of' => 'State', 'type' => 'district'],
        2 => ['role' => 'state_officer', 'name' => 'State education officer', 'of' => 'State', 'type' => 'state'],
        3 => ['role' => 'national_admin', 'name' => 'Central education officer', 'of' => 'Centre', 'type' => 'central'],
        4 => ['role' => 'central_vigilance', 'name' => 'Central vigilance team', 'of' => 'Centre', 'type' => 'vigilance'],
    ];

    public const TOP = 4;

    /** Days an authority has, by how serious the complaint is. */
    public const DAYS = ['critical' => 3, 'high' => 7, 'medium' => 15, 'low' => 15];

    /** Statuses in which nobody owes the submitter anything. */
    public const DONE = ['resolved', 'closed'];

    public static function name(int $level): string
    {
        return self::LEVELS[$level]['name'].' ('.self::LEVELS[$level]['of'].')';
    }

    /**
     * Who decides at a level. Not the person who complained, and not anyone who
     * works at the school complained about.
     *
     * @return Collection<int, User>
     */
    public function officersFor(Complaint $complaint, int $level): Collection
    {
        $atSchool = SchoolStaff::where('school_id', $complaint->school_id)->pluck('user_id')
            ->merge(TeacherSchoolRelationship::where('school_id', $complaint->school_id)->pluck('user_id'));

        return User::whereHas('roles', fn ($q) => $q->where('name', self::LEVELS[$level]['role']))
            ->when($level === 1, fn ($q) => $q->whereHas('officerJurisdictions', fn ($j) => $j->where('level', 'district')->where('district_id', $complaint->district_id)))
            ->when($level === 2, fn ($q) => $q->whereHas('officerJurisdictions', fn ($j) => $j->where('level', 'state')->where('state_id', $complaint->state_id)))
            ->whereNotIn('id', $atSchool)
            ->whereNotIn('id', AnonymousIdentity::where('anonymous_ref', $complaint->anonymous_ref)->select('user_id'))
            ->get();
    }

    /** May this person act on it now, for the authority that has it? */
    public function canAct(User $user, Complaint $complaint): bool
    {
        return ! in_array($complaint->status, self::DONE, true) && $this->officersFor($complaint, $complaint->level)->contains('id', $user->id);
    }

    public function canReview(User $user, Complaint $complaint): bool
    {
        return $this->officersFor($complaint, self::TOP)->contains('id', $user->id);
    }

    /** A new complaint: to the first authority that has an officer. */
    public function start(Complaint $complaint): void
    {
        $this->sendTo($complaint, 1);
    }

    /**
     * @param  string  $why  time, submitter or vigilance
     */
    public function moveUp(Complaint $complaint, string $why): void
    {
        $from = $complaint->level;
        $this->step($complaint)?->update(['left_because' => $why, 'left_at' => now()]);

        // At the top there is nobody above: it opens again there, with a new last date.
        $this->sendTo($complaint, min($from + 1, self::TOP));
        $complaint->recordStatusChange('escalated', null, match ($why) {
            'time' => self::name($from).' did not finish by the last date.',
            'vigilance' => 'The central vigilance team was not satisfied with '.self::name($from).'.',
            default => 'The person who complained says it is not solved.',
        }.' Now with: '.self::name($complaint->level).'.');
        $this->tellSubmitter($complaint, "Your complaint {$complaint->complaint_number} is now with the ".self::name($complaint->level).'.');
    }

    private function sendTo(Complaint $complaint, int $level): void
    {
        $officers = $this->officersFor($complaint, $level);
        $anyone = $officers->isNotEmpty() || collect(range($level, self::TOP))->contains(fn (int $l): bool => $this->officersFor($complaint, $l)->isNotEmpty());

        // With nobody appointed anywhere it waits where it is (pickUpWaiting).
        while ($anyone && $officers->isEmpty() && $level < self::TOP) {
            $complaint->steps()->create(['level' => $level, 'officers' => 0, 'reached_at' => now(), 'left_because' => 'nobody', 'left_at' => now()]);
            $officers = $this->officersFor($complaint, ++$level);
        }

        $due = now()->addDays(self::DAYS[$complaint->severity] ?? 15);
        $complaint->steps()->create(['level' => $level, 'officers' => $officers->count(), 'reached_at' => now(), 'due_at' => $due]);
        $complaint->forceFill(['level' => $level, 'level_due_at' => $due])->save();

        $this->tell($officers, $complaint, false);
        // The vigilance team has a copy from the first day, whoever is dealing with it.
        $this->tell($level === self::TOP ? collect() : $this->officersFor($complaint, self::TOP), $complaint, true);

        if ($officers->isEmpty()) {
            $admins = User::whereHas('roles', fn ($q) => $q->where('name', 'system_admin'))->get();
            Notification::send($admins, new ComplaintStatusChanged($complaint, "Complaint {$complaint->complaint_number} has nobody to go to: no officer is appointed at any level."));
        }
    }

    /**
     * What the authority that has it did. `$finished` asks the submitter whether
     * it is solved; without it the case stays open and the last date stands.
     *
     * @throws ValidationException
     */
    public function act(User $officer, Complaint $complaint, string $action, bool $finished): void
    {
        DB::transaction(function () use ($officer, $complaint, $action, $finished): void {
            $complaint->setRawAttributes(Complaint::whereKey($complaint->id)->lockForUpdate()->firstOrFail()->getAttributes(), true);
            abort_unless($this->canAct($officer, $complaint), 403, 'This complaint is with another authority now.');

            $complaint->responses()->create(['responder_type' => self::LEVELS[$complaint->level]['type'], 'responder_user_id' => $officer->id, 'message' => $action]);
            $this->step($complaint)?->update(['action' => $action, 'acted_by_user_id' => $officer->id, 'acted_at' => now(), 'review' => null, 'review_note' => null, 'reviewed_by_user_id' => null, 'reviewed_at' => null]);

            if ($finished) {
                $complaint->resolution()->updateOrCreate([], ['resolution_summary' => $action, 'confirmed_by_submitter' => 'pending']);
            }

            $complaint->recordStatusChange($finished ? 'action_taken' : 'investigating', $officer->id, self::name($complaint->level).($finished ? ' says action is taken.' : ' is working on it.'));
            AuditLog::record('complaint.officer_action', $officer->id, $complaint, ['level' => $complaint->level, 'finished' => $finished]);
        });

        $this->tellSubmitter($complaint, 'The '.self::name($complaint->level)." answered your complaint {$complaint->complaint_number}.".($finished ? ' Please say whether it is solved.' : ''));
        $this->notify($complaint->level === self::TOP ? collect() : $this->officersFor($complaint, self::TOP), $complaint, self::name($complaint->level)." wrote what they did about {$complaint->complaint_number}. Please review it.");
    }

    /** The officer wants the school's side of it. Until then the school does not know. */
    public function askSchool(User $officer, Complaint $complaint): void
    {
        abort_unless($this->canAct($officer, $complaint), 403);

        if ($complaint->school_can_see) {
            return;
        }

        $complaint->forceFill(['school_can_see' => true])->save();
        $complaint->recordStatusChange('under_review', $officer->id, self::name($complaint->level).' asked the school to answer.');
        AuditLog::record('complaint.school_asked', $officer->id, $complaint, ['level' => $complaint->level]);
        $this->notify(User::whereIn('id', SchoolStaff::where('school_id', $complaint->school_id)->select('user_id'))->get()->reject(fn (User $u): bool => $complaint->isSubmitter($u->id)),
            $complaint, "Please answer complaint {$complaint->complaint_number}.");
        $this->tellSubmitter($complaint, 'The '.self::name($complaint->level)." asked the school to answer your complaint {$complaint->complaint_number}. The school sees the complaint, not who wrote it.");
    }

    /** The vigilance team reads what an officer did, and sends it up when that is not enough. */
    public function review(User $reviewer, ComplaintStep $step, bool $enough, string $note): void
    {
        $complaint = $step->complaint;
        abort_unless($this->canReview($reviewer, $complaint) && $step->level < self::TOP && $step->officers > 0, 403);

        $step->update(['review' => $enough ? 'enough' : 'not_enough', 'review_note' => $note, 'reviewed_by_user_id' => $reviewer->id, 'reviewed_at' => now()]);
        AuditLog::record('complaint.reviewed', $reviewer->id, $complaint, ['level' => $step->level, 'enough' => $enough]);

        if (! $enough && $step->left_at === null && $step->level === $complaint->level && ! in_array($complaint->status, self::DONE, true)) {
            $this->moveUp($complaint, 'vigilance');
        }
    }

    /**
     * Complaints that found nobody to go to, once an officer is appointed.
     */
    public function pickUpWaiting(): int
    {
        $waiting = Complaint::whereNotIn('status', self::DONE)
            ->whereHas('steps', fn ($q) => $q->whereNull('left_at')->where('officers', 0))->orderBy('id')->limit(200)->get()
            ->filter(fn (Complaint $c): bool => collect(range($c->level, self::TOP))->contains(fn (int $l): bool => $this->officersFor($c, $l)->isNotEmpty()));

        foreach ($waiting as $complaint) {
            $this->step($complaint)?->update(['left_because' => 'nobody', 'left_at' => now()]);
            $this->sendTo($complaint, $complaint->level);
        }

        return $waiting->count();
    }

    /** The scheduler's sweep: whoever let the last date pass loses the case to the next authority. */
    public function moveOverdue(): int
    {
        $moved = 0;

        foreach (Complaint::where('level_due_at', '<=', now())->whereNotIn('status', [...self::DONE, 'action_taken'])->orderBy('id')->limit(200)->pluck('id') as $id) {
            $moved += DB::transaction(function () use ($id): int {
                // Locked and looked at again, so an answer given this second counts.
                $complaint = Complaint::whereKey($id)->lockForUpdate()->firstOrFail();

                if ($complaint->level_due_at?->isFuture() !== false || in_array($complaint->status, [...self::DONE, 'action_taken'], true)) {
                    return 0;
                }

                // Nobody has had it, so nobody has let the date pass.
                if ($this->step($complaint)?->officers === 0) {
                    return 0;
                }

                $this->moveUp($complaint, 'time');

                return 1;
            });
        }

        return $moved;
    }

    public function step(Complaint $complaint): ?ComplaintStep
    {
        return $complaint->steps()->whereNull('left_at')->reorder()->latest('id')->first();
    }

    private function tell(Collection $people, Complaint $complaint, bool $copy): void
    {
        $this->notify($people, $complaint, $copy
            ? "Copy for review: complaint {$complaint->complaint_number} is with the ".self::name($complaint->level).'.'
            : "Complaint {$complaint->complaint_number} needs your action by {$complaint->level_due_at->timezone('Asia/Kolkata')->format('j M Y')}.");

        foreach ($people->filter(fn (User $u): bool => $u->hasVerifiedEmail() && ! NotReservedEmail::isReserved($u->email)) as $person) {
            try {
                Mail::to($person->email)->send(new ComplaintReachedMail($complaint, $copy));
            } catch (\Throwable $e) {
                // It is on their screen all the same, and the last date runs.
                Log::warning('Complaint email not sent', ['complaint_id' => $complaint->id, 'user_id' => $person->id, 'error' => $e::class]);
            }
        }
    }

    public function tellVigilance(Complaint $complaint, string $message): void
    {
        $this->notify($this->officersFor($complaint, self::TOP), $complaint, $message);
    }

    private function notify(Collection $people, Complaint $complaint, string $message): void
    {
        Notification::send($people, new ComplaintStatusChanged($complaint, $message));
    }

    private function tellSubmitter(Complaint $complaint, string $message): void
    {
        AnonymousIdentity::where('anonymous_ref', $complaint->anonymous_ref)->first()?->user?->notify(new ComplaintStatusChanged($complaint, $message));
    }
}
