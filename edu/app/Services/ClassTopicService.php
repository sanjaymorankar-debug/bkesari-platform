<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\ClassTopic;
use App\Models\CompetitiveExam;
use App\Models\ExamClassSetting;
use App\Models\ExamTopic;
use App\Models\SchoolClass;
use App\Models\SchoolSubject;
use App\Models\User;
use App\Notifications\ExamNews;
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
     * The topics of a class's subject. The team's subjects and the school's are
     * matched by name, or by a usual other name for it.
     *
     * @return Collection<int, ExamTopic>
     */
    public function syllabus(SchoolClass $class, SchoolSubject $subject): Collection
    {
        return ExamTopic::where('standard', ExamAccessService::standardFrom($class->name) ?? 0)->orderBy('name')->get()
            ->filter(fn (ExamTopic $t): bool => self::subjectKey($t->subject) === self::subjectKey($subject->name))->values();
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

    private static function subjectKey(string $name): string
    {
        $name = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? $name));

        foreach (self::SAME_SUBJECT as $key => $others) {
            if (in_array($name, $others, true)) {
                return $key;
            }
        }

        return $name;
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

        $done = ClassTopic::createOrFirst(['school_class_id' => $class->id, 'exam_topic_id' => $topic->id], [
            'school_subject_id' => $subject->id, 'completed_on' => SchoolErpAccess::today(), 'completed_by_user_id' => $teacher->id,
        ]);
        AuditLog::record('exam.topic_completed', $teacher->id, $done, ['school_class_id' => $class->id, 'exam_topic_id' => $topic->id]);
        $this->give($done);

        return $done->refresh();
    }

    /** A topic marked by mistake, until a student has started the paper. @throws ValidationException */
    public function undo(User $teacher, ClassTopic $done): void
    {
        abort_unless($this->access->teachesSubject($teacher, $done->schoolClass, $done->school_subject_id), 403);

        DB::transaction(function () use ($teacher, $done): void {
            if ($done->setting !== null) {
                CompetitiveExam::whereKey($done->setting->competitive_exam_id)->lockForUpdate()->firstOrFail();

                if ($this->classes->started($done->setting)) {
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
    private function give(ClassTopic $done): void
    {
        $setting = DB::transaction(function () use ($done): ?ExamClassSetting {
            $done = ClassTopic::whereKey($done->id)->lockForUpdate()->firstOrFail();
            $paper = $done->exam_class_setting_id !== null ? null : CompetitiveExam::where('kind', 'topic')->where('status', 'published')
                ->where('exam_topic_id', $done->exam_topic_id)->whereNull('school_id')->orderBy('id')->lockForUpdate()->first();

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
