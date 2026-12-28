<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\ClassTeaching;
use App\Models\ClassTopic;
use App\Models\CompetitiveExam;
use App\Models\ExamAttempt;
use App\Models\ExamClassSetting;
use App\Models\ExamTopic;
use App\Models\SchoolClass;
use App\Models\SchoolSubject;
use App\Models\TimetableLesson;
use App\Models\User;
use App\Notifications\ExamNews;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * The daily round: a teacher marks a topic completed, the class gets a short
 * paper on it at once, and the exam module reports back to the teachers
 * (ExamClassService::shareDue).
 *
 * The teacher does not choose or see the paper beforehand: the paper-setting
 * team wrote it. With no paper on the topic yet, the class waits for one.
 */
class ClassTopicService
{
    /** A class that waited longer than this has moved on. */
    private const WAIT_DAYS = 14;

    public function __construct(private readonly SchoolErpAccess $access, private readonly ExamClassService $classes) {}

    /**
     * The syllabus of a class's subject, in teaching order. The team's subjects and the school's are
     * matched by name, or by a usual other name for it.
     *
     * @return Collection<int, ExamTopic>
     */
    public function syllabus(SchoolClass $class, SchoolSubject $subject): Collection
    {
        return ExamTopic::where('standard', ExamAccessService::standardFrom($class->name) ?? 0)->orderBy('position')->orderBy('id')->get()
            ->filter(fn (ExamTopic $t): bool => self::subjectKey($t->subject) === self::subjectKey($subject->name))->values();
    }

    /** Has the team confirmed the teaching order? Until then a teacher completes any chapter, and nothing is planned. */
    public function inOrder(Collection $syllabus): bool
    {
        return $syllabus->isNotEmpty() && $syllabus->every(fn (ExamTopic $t): bool => $t->in_order);
    }

    /** Schools write one subject in several ways. */
    private const SAME_SUBJECT = [
        'mathematics' => ['maths', 'math', 'गणित'],
        'science' => ['general science', 'science and technology', 'विज्ञान', 'सामान्य विज्ञान'],
        'social science' => ['social studies', 'सामाजिक विज्ञान', 'सामाजिक शास्त्र'],
        'english' => ['english language', 'इंग्रजी', 'अंग्रेज़ी', 'अंग्रेजी'],
        'general knowledge' => ['gk', 'g.k.', 'सामान्य ज्ञान'],
        'reasoning' => ['logical reasoning', 'mental ability', 'बुद्धिमत्ता'],
        'computer science' => ['computer', 'computers', 'ict', 'संगणक', 'कंप्यूटर'],
    ];

    public static function subjectKey(string $name): string
    {
        $name = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? $name));

        foreach (self::SAME_SUBJECT as $key => $others) {
            if (in_array($name, $others, true)) {
                return $key;
            }
        }

        return $name;
    }

    /**
     * The days each chapter is planned for. The plan starts with the school year,
     * or on the day the subject got its teacher if that was later. It uses the days the
     * timetable gives the subject, else every working day, without holidays.
     *
     * @return array<int, array{from: string, to: string}> by chapter; none while the order is not confirmed
     */
    public function plan(ClassTeaching $t): array
    {
        $class = $t->schoolClass;
        $school = $class->school;
        $weekdays = TimetableLesson::where('class_teaching_id', $t->id)->distinct()->pluck('weekday')->map(fn ($d): int => (int) $d)->intersect($school->workingDays())->whenEmpty(fn () => collect($school->workingDays()));
        $holidays = $school->holidays()->pluck('day')->map(fn ($d): string => Carbon::parse($d)->toDateString())->flip();
        $day = Carbon::parse(max($class->year->starts_on->toDateString(), $t->created_at?->timezone('Asia/Kolkata')->toDateString() ?? ''));
        $last = $class->year->ends_on->copy();
        $plan = [];
        $syllabus = $this->syllabus($class, $t->subject);

        foreach ($this->inOrder($syllabus) ? $syllabus : [] as $topic) {
            $days = [];

            while (count($days) < max(1, $topic->days) && $day <= $last) {
                if ($weekdays->contains($day->isoWeekday()) && ! $holidays->has($day->toDateString())) {
                    $days[] = $day->toDateString();
                }

                $day = $day->copy()->addDay();
            }

            if ($days === []) {
                break; // more chapters than days left in the year
            }

            $plan[$topic->id] = ['from' => $days[0], 'to' => end($days)];
        }

        return $plan;
    }

    /** @return array{done: int, total: int, expected: int} chapters done, in all, and planned to be done before today */
    public function progress(ClassTeaching $t): array
    {
        $syllabus = $this->syllabus($t->schoolClass, $t->subject);

        return [
            'done' => ClassTopic::where('school_class_id', $t->school_class_id)->whereIn('exam_topic_id', $syllabus->modelKeys())->count(),
            'total' => $syllabus->count(),
            'expected' => collect($this->plan($t))->filter(fn (array $p): bool => $p['to'] < SchoolErpAccess::today())->count(),
        ];
    }

    /** The chapter to teach now: the first one of a confirmed syllabus not completed yet. */
    public function next(SchoolClass $class, SchoolSubject $subject): ?ExamTopic
    {
        $done = ClassTopic::where('school_class_id', $class->id)->pluck('exam_topic_id');

        $syllabus = $this->syllabus($class, $subject);

        return ! $this->inOrder($syllabus) ? null : $syllabus->first(fn (ExamTopic $t): bool => ! $done->contains($t->id));
    }

    /** The teacher will teach a completed chapter again, or has decided not to. */
    public function planAgain(User $teacher, ClassTopic $done, bool $again, string $note = ''): void
    {
        abort_unless($this->access->teachesSubject($teacher, $done->schoolClass, $done->school_subject_id), 403);
        $done->update(['revisit' => $again, 'revisit_note' => $again && trim($note) !== '' ? mb_substr(trim($note), 0, 300) : null]);
    }

    /** Taught again: the class gets another paper on it, if the team has written one it has not had. */
    public function taughtAgain(User $teacher, ClassTopic $done): bool
    {
        abort_unless($this->access->teachesSubject($teacher, $done->schoolClass, $done->school_subject_id) && $done->revisit, 403);
        $before = $done->exam_class_setting_id;
        $done->update(['revisit' => false, 'revisit_note' => null]);
        AuditLog::record('exam.topic_taught_again', $teacher->id, $done, ['school_class_id' => $done->school_class_id, 'exam_topic_id' => $done->exam_topic_id]);
        $this->give($done, again: true);

        return $done->refresh()->exam_class_setting_id !== $before;
    }

    /** @throws ValidationException */
    public function complete(User $teacher, SchoolClass $class, SchoolSubject $subject, int $topicId): ClassTopic
    {
        abort_unless($this->access->teachesSubject($teacher, $class, $subject->id), 403, 'Only the teacher of this subject can mark its topics.');
        abort_unless($class->year->is_current, 422, 'That school year has ended.');
        $topic = $this->syllabus($class, $subject)->firstWhere('id', $topicId);

        if ($topic === null) {
            throw ValidationException::withMessages(['topic' => 'Choose a topic from the list.']);
        }

        $next = $this->next($class, $subject);

        // The class follows the syllabus: a later chapter waits for the ones before it.
        if ($next !== null && $next->id !== $topic->id && ! ClassTopic::where('school_class_id', $class->id)->where('exam_topic_id', $topic->id)->exists()) {
            throw ValidationException::withMessages(['topic' => "The syllabus has {$next->name} first. Complete that chapter before {$topic->name}."]);
        }

        $done = ClassTopic::createOrFirst(['school_class_id' => $class->id, 'exam_topic_id' => $topic->id], [
            'school_subject_id' => $subject->id, 'completed_on' => SchoolErpAccess::today(), 'completed_by_user_id' => $teacher->id,
        ]);
        AuditLog::record('exam.topic_completed', $teacher->id, $done, ['school_class_id' => $class->id, 'exam_topic_id' => $topic->id]);
        $this->give($done);

        return $done->refresh();
    }

    /** Has a student of the class started any paper on it, the one before it was taught again included? */
    public function answered(ClassTopic $done): bool
    {
        return ExamAttempt::where('school_class_id', $done->school_class_id)->whereHas('exam', fn ($q) => $q->where('kind', 'topic')->where('exam_topic_id', $done->exam_topic_id))->exists();
    }

    /** A topic marked by mistake, until a student has started a paper on it. @throws ValidationException */
    public function undo(User $teacher, ClassTopic $done): void
    {
        abort_unless($this->access->teachesSubject($teacher, $done->schoolClass, $done->school_subject_id), 403);

        DB::transaction(function () use ($teacher, $done): void {
            if ($done->setting !== null) {
                CompetitiveExam::whereKey($done->setting->competitive_exam_id)->lockForUpdate()->firstOrFail();

                if ($this->answered($done)) {
                    throw ValidationException::withMessages(['topic' => 'Students have started the paper on this topic, so it stays completed.']);
                }

                $done->setting->delete();
            }

            AuditLog::record('exam.topic_reopened', $teacher->id, $done, ['school_class_id' => $done->school_class_id, 'exam_topic_id' => $done->exam_topic_id]);
            $done->delete();
        });
    }

    /** Called when a short paper on the topic is published. */
    public function giveToWaiting(ExamTopic $topic): void
    {
        $topic->completions()->whereNull('exam_class_setting_id')->where('completed_on', '>=', now('Asia/Kolkata')->subDays(self::WAIT_DAYS)->toDateString())
            ->whereHas('schoolClass.year', fn ($q) => $q->where('is_current', true))->get()->each(fn (ClassTopic $done) => $this->give($done));
    }

    /** Gives the class the oldest paper on the topic, open from now to the end of tomorrow. */
    private function give(ClassTopic $done, bool $again = false): void
    {
        $setting = DB::transaction(function () use ($done, $again): ?ExamClassSetting {
            $done = ClassTopic::whereKey($done->id)->lockForUpdate()->firstOrFail();
            $paper = $done->exam_class_setting_id !== null && ! $again ? null : CompetitiveExam::where('kind', 'topic')->where('status', 'published')
                ->where('exam_topic_id', $done->exam_topic_id)->whereNull('school_id')
                ->whereDoesntHave('classSettings', fn ($q) => $q->where('school_class_id', $done->school_class_id))->orderBy('id')->lockForUpdate()->first();

            // None written for it: the chapter's approved questions make one.
            if ($paper === null && ($done->exam_class_setting_id === null || $again)) {
                $paper = app(QuestionBankService::class)->paperFor($done->topic);
            }

            if ($paper === null) {
                return null;
            }

            $setting = ExamClassSetting::firstOrCreate(['competitive_exam_id' => $paper->id, 'school_class_id' => $done->school_class_id], [
                'opens_at' => now()->startOfSecond(), 'closes_at' => now('Asia/Kolkata')->addDay()->endOfDay()->startOfSecond()->utc(), 'set_by_user_id' => $done->completed_by_user_id,
            ]);
            $done->update(['exam_class_setting_id' => $setting->id]);

            return $setting;
        });

        if ($setting !== null) {
            $students = User::whereIn('id', $setting->schoolClass->enrolments()->whereNull('ended_on')->select('student_user_id'))->get();
            Notification::send($students, new ExamNews($setting, "New short paper: {$done->topic->name}. Answer it by ".ExamClassSetting::at($setting->closes_at).'.', route('competitive-exams.index')));
        }
    }
}
