<?php

namespace App\Services;

use App\Models\ClassEnrolment;
use App\Models\ParentSchoolRelationship;
use App\Models\SchoolClass;
use App\Models\SchoolNotice;
use App\Models\SchoolNoticeRead;
use App\Models\SchoolStaff;
use App\Models\StudentSchoolRelationship;
use App\Models\TeacherSchoolRelationship;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Notices from a school to its staff and families. */
class SchoolNoticeService
{
    public function __construct(private readonly SchoolErpAccess $access) {}

    /** A teacher writes only to a class they teach; the management to anyone in the school. */
    public function write(User $user, int $schoolId, string $title, string $body, string $audience, ?SchoolClass $class, string $showFrom): SchoolNotice
    {
        $allowed = $this->access->manages($user, $schoolId) || ($audience === 'class' && $class !== null && $this->access->teaches($user, $class));
        abort_unless($allowed && isset(SchoolNotice::AUDIENCES[$audience]) && ($audience === 'class') === ($class !== null) && ($class === null || $class->school_id === $schoolId), 403, 'You can write only to a class you teach.');

        return SchoolNotice::create([
            'school_id' => $schoolId, 'title' => $title, 'body' => $body, 'audience' => $audience,
            'school_class_id' => $class?->id, 'show_from' => $showFrom, 'written_by_user_id' => $user->id,
        ]);
    }

    public function canWithdraw(User $user, SchoolNotice $notice): bool
    {
        return $this->access->manages($user, $notice->school_id)
            || ($notice->written_by_user_id === $user->id && $this->access->isTeacherAt($user, $notice->school_id));
    }

    public function withdraw(User $user, SchoolNotice $notice): void
    {
        abort_unless($this->canWithdraw($user, $notice), 403);
        $notice->forceFill(['withdrawn_at' => $notice->withdrawn_at ?? now()])->save();
    }

    /** Schools whose notices this person can get at all. @return list<int> */
    public function schoolIds(User $user): array
    {
        $links = [TeacherSchoolRelationship::class, StudentSchoolRelationship::class, ParentSchoolRelationship::class];

        return collect($links)->flatMap(fn (string $link) => $link::where('user_id', $user->id)->where('status', 'verified')->pluck('school_id'))
            ->merge(SchoolStaff::where('user_id', $user->id)->pluck('school_id'))->unique()->values()->all();
    }

    /** Notices this person may read now. The management also sees the ones waiting for their day. */
    public function visibleTo(User $user, int $schoolId): Builder
    {
        $query = SchoolNotice::where('school_id', $schoolId)->whereNull('withdrawn_at');

        if ($this->access->manages($user, $schoolId)) {
            return $query;
        }

        $children = ParentSchoolRelationship::where('user_id', $user->id)->where('school_id', $schoolId)->where('status', 'verified')->pluck('student_user_id');
        $isStudent = StudentSchoolRelationship::where('user_id', $user->id)->where('school_id', $schoolId)->where('status', 'verified')->exists();
        $isFamily = $isStudent || $children->isNotEmpty();
        $isStaff = $this->access->isTeacherAt($user, $schoolId) || SchoolStaff::where('user_id', $user->id)->where('school_id', $schoolId)->exists();
        $family = $children->filter()->when($isStudent, fn (Collection $c) => $c->push($user->id));

        $classIds = ClassEnrolment::where('school_id', $schoolId)->whereNull('ended_on')->whereIn('student_user_id', $family)->pluck('school_class_id')
            ->merge($this->access->classesFor($user, $schoolId)->pluck('id'));

        return $query->where(fn (Builder $q) => $q->where('written_by_user_id', $user->id)
            ->orWhere(fn (Builder $shown) => $shown->whereDate('show_from', '<=', SchoolErpAccess::today())
                ->where(fn (Builder $to) => $to->where(fn (Builder $c) => $c->where('audience', 'class')->whereIn('school_class_id', $classIds))
                    ->when($isStaff || $isFamily, fn (Builder $w) => $w->orWhere('audience', 'all'))
                    ->when($isStaff, fn (Builder $w) => $w->orWhere('audience', 'staff'))
                    ->when($isFamily, fn (Builder $w) => $w->orWhere('audience', 'families')))));
    }

    /** @return Collection<int, SchoolNotice> not opened yet, newest first, for the dashboards */
    public function unread(User $user, int $limit = 5): Collection
    {
        return collect($this->schoolIds($user))->flatMap(fn (int $id): Collection => $this->visibleTo($user, $id)
            ->whereDate('show_from', '<=', SchoolErpAccess::today())
            ->where(fn (Builder $q) => $q->whereNull('written_by_user_id')->orWhere('written_by_user_id', '!=', $user->id))
            ->whereDoesntHave('reads', fn (Builder $q) => $q->where('user_id', $user->id))
            ->with('school:id,name')->latest('show_from')->limit($limit)->get())->sortByDesc('show_from')->take($limit)->values();
    }

    public function markRead(User $user, SchoolNotice $notice): void
    {
        SchoolNoticeRead::createOrFirst(['school_notice_id' => $notice->id, 'user_id' => $user->id]);
    }
}
