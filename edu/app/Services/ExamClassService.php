<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\ClassEnrolment;
use App\Models\CompetitiveExam;
use App\Models\ExamAttempt;
use App\Models\ExamClassSetting;
use App\Models\ParentSchoolRelationship;
use App\Models\SchoolClass;
use App\Models\SchoolStaff;
use App\Models\User;
use App\Notifications\ExamNews;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Online papers on the school's own records: management sets a paper for a
 * class, staff see the whole class (who has sat it and who has not), and the
 * exam module sends the report out by itself once the paper has closed.
 *
 * Who sees a class is the school ERP's rule (SchoolErpAccess): management every
 * class, a teacher the classes they teach. Lists are by roll number, never by
 * marks.
 */
class ExamClassService
{
    public function __construct(private readonly SchoolErpAccess $access) {}

    public function maySee(User $user, SchoolClass $class): bool
    {
        return $this->access->manages($user, $class->school_id) || $this->access->teaches($user, $class);
    }

    /** @return Collection<int, SchoolClass> this year's classes of the paper's standard at the schools this user helps to run */
    public function classesFor(User $user, CompetitiveExam $exam): Collection
    {
        if (! $exam->isPublished() || $exam->isShort()) {
            return collect();
        }

        return collect(app(ExamAccessService::class)->managedSchoolIds($user))
            ->filter(fn (int $id): bool => $exam->school_id === null || $exam->school_id === $id)
            ->flatMap(fn (int $id): Collection => $this->access->classesFor($user, $id)->get())
            ->filter(fn (SchoolClass $c): bool => ExamAccessService::standardFrom($c->name) === $exam->standard)
            ->sortBy(fn (SchoolClass $c): string => $c->label(), SORT_NATURAL)->values();
    }

    /**
     * Times are Indian time, as the form's fields give them (Y-m-d\TH:i).
     *
     * @throws ValidationException
     */
    public function set(User $user, CompetitiveExam $exam, int $classId, string $opens, string $closes): ExamClassSetting
    {
        $class = $this->classesFor($user, $exam)->firstWhere('id', $classId);

        if ($class === null) {
            throw ValidationException::withMessages(['setClass' => 'Choose one of your school’s classes in Std '.$exam->standard.'.']);
        }

        $opensAt = Carbon::createFromFormat('Y-m-d\TH:i', $opens, 'Asia/Kolkata')->startOfMinute()->utc();
        $closesAt = Carbon::createFromFormat('Y-m-d\TH:i', $closes, 'Asia/Kolkata')->startOfMinute()->utc();

        if ($closesAt->lessThanOrEqualTo(now())) {
            throw ValidationException::withMessages(['closes' => 'The closing time has already passed.']);
        }

        if ($opensAt->diffInMinutes($closesAt, false) < $exam->duration_minutes) {
            throw ValidationException::withMessages(['closes' => "Leave at least {$exam->duration_minutes} minutes between opening and closing: that is how long the paper takes."]);
        }

        return DB::transaction(function () use ($user, $exam, $class, $opensAt, $closesAt): ExamClassSetting {
            CompetitiveExam::whereKey($exam->id)->lockForUpdate()->firstOrFail();
            $setting = ExamClassSetting::firstOrNew(['competitive_exam_id' => $exam->id, 'school_class_id' => $class->id]);

            if ($setting->exists && $this->started($setting)) {
                if ($closesAt->lessThan($setting->closes_at)) {
                    throw ValidationException::withMessages(['closes' => 'Students in this class have started, so the closing time can only move later.']);
                }

                $opensAt = $setting->opens_at;
            }

            $setting->fill(['opens_at' => $opensAt, 'closes_at' => $closesAt, 'set_by_user_id' => $user->id])->save();
            AuditLog::record('exam.set_for_class', $user->id, $setting, ['competitive_exam_id' => $exam->id, 'school_class_id' => $class->id]);

            return $setting;
        });
    }

    /** @throws ValidationException */
    public function takeAway(User $user, ExamClassSetting $setting): void
    {
        abort_unless($this->access->manages($user, $setting->schoolClass->school_id) && ! $setting->exam->isShort(), 403);

        DB::transaction(function () use ($user, $setting): void {
            CompetitiveExam::whereKey($setting->competitive_exam_id)->lockForUpdate()->firstOrFail();

            if ($this->started($setting)) {
                throw ValidationException::withMessages(['setClass' => 'Students in this class have started this paper, so it cannot be taken away.']);
            }

            AuditLog::record('exam.taken_from_class', $user->id, $setting, ['competitive_exam_id' => $setting->competitive_exam_id, 'school_class_id' => $setting->school_class_id]);
            $setting->delete();
        });
    }

    public function started(ExamClassSetting $setting): bool
    {
        return ExamAttempt::where('competitive_exam_id', $setting->competitive_exam_id)->where('school_class_id', $setting->school_class_id)->exists();
    }

    /**
     * Everyone in the class now, by roll number, with their sitting if any;
     * then anyone who sat it here and has left the class since.
     *
     * @return Collection<int, array{roll: ?int, student: User, attempt: ?ExamAttempt, status: string}>
     */
    public function roster(ExamClassSetting $setting): Collection
    {
        $attempts = ExamAttempt::where('competitive_exam_id', $setting->competitive_exam_id)
            ->where(fn ($q) => $q->where('school_class_id', $setting->school_class_id)->orWhereIn('student_user_id', $this->enrolled($setting)->select('student_user_id')))
            ->with('student:id,name')->get()->toBase()->keyBy('student_user_id');

        $row = fn (?int $roll, User $student, ?ExamAttempt $a): array => ['roll' => $roll, 'student' => $student, 'attempt' => $a, 'status' => match (true) {
            $a?->isSubmitted() => 'Submitted',
            $a !== null => 'Writing now',
            $setting->isClosed() => 'Did not sit it',
            default => 'Not started',
        }];

        $now = $this->enrolled($setting)->with('student:id,name')->orderBy('roll_no')->get();

        return $now->map(fn (ClassEnrolment $e): array => $row($e->roll_no, $e->student, $attempts->get($e->student_user_id)))
            ->concat($attempts->except($now->pluck('student_user_id')->all())->sortBy('student.name')->map(fn (ExamAttempt $a): array => $row(null, $a->student, $a))->values());
    }

    private function enrolled(ExamClassSetting $setting)
    {
        return ClassEnrolment::where('school_class_id', $setting->school_class_id)->whereNull('ended_on');
    }

    /**
     * The scheduler's sweep: sends each class's report once, as soon as nobody
     * in the class can still be writing. Papers that closed over a week ago are
     * left alone, e.g. after the scheduler was off.
     */
    public function shareDue(): int
    {
        return ExamClassSetting::whereNull('shared_at')->where('opens_at', '<=', now())->where('closes_at', '>=', now()->subDays(7))
            ->with(['exam', 'schoolClass'])->orderBy('closes_at')->limit(500)->get()
            ->filter(fn (ExamClassSetting $setting): bool => $this->share($setting))->count();
    }

    /** @return Collection<int, User> the class's teachers, and the school's management too if asked */
    public function staffOf(SchoolClass $class, bool $management): Collection
    {
        return User::whereIn('id', $class->teachings()->pluck('teacher_user_id')->push($class->class_teacher_user_id)->filter()
            ->merge($management ? SchoolStaff::where('school_id', $class->school_id)->pluck('user_id') : [])->unique())->get()
            ->filter(fn (User $u): bool => $this->maySee($u, $class));
    }

    private function share(ExamClassSetting $setting): bool
    {
        $roster = $this->roster($setting);
        $done = $roster->isNotEmpty() && ! $roster->contains(fn (array $r): bool => $r['status'] === 'Writing now')
            && ($setting->isClosed() || $roster->every(fn (array $r): bool => $r['status'] === 'Submitted'));

        // Whoever moves shared_at sends, so two sweeps at once send one report.
        if (! $done || ExamClassSetting::whereKey($setting->id)->whereNull('shared_at')->update(['shared_at' => now()]) !== 1) {
            return false;
        }

        $class = $setting->schoolClass;
        $title = $setting->exam->title;
        $sat = $roster->where('status', 'Submitted');

        // Every report card is emailed to the guardians (ExamReportCardService).
        // A short paper comes almost every day, so it is not announced here too.
        foreach ($setting->exam->isShort() ? [] : $sat as $row) {
            $url = route('competitive-exams.result', $row['attempt']);
            $guardians = User::whereIn('id', ParentSchoolRelationship::where('student_user_id', $row['student']->id)
                ->where('school_id', $class->school_id)->where('status', 'verified')->select('user_id'))->get();

            Notification::send($row['student'], new ExamNews($setting, "Your report for {$title} is ready.", $url));
            Notification::send($guardians, new ExamNews($setting, "{$row['student']->name}'s report for {$title} is ready.", $url));
        }

        // Management gets short papers in Saturday's summary (ProgressReportService).
        Notification::send($this->staffOf($class, ! $setting->exam->isShort()), new ExamNews($setting, "{$title}, class {$class->label()}: {$sat->count()} of {$roster->count()} students answered. The report is ready.",
            route('competitive-exams.class', [$setting->competitive_exam_id, $class->id])));

        return true;
    }
}
