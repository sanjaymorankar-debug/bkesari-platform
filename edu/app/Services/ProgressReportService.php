<?php

namespace App\Services;

use App\Models\ClassEnrolment;
use App\Models\ClassTeaching;
use App\Models\ClassTopic;
use App\Models\ExamAttempt;
use App\Models\SchoolClass;
use App\Models\User;
use App\Notifications\ExamNews;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;

/**
 * The comprehensive reports: every class by subject, and every student by
 * subject and topic, from the short papers on the topics the teacher completed.
 *
 * A percentage is marks earned over marks on offer in the papers a student sat;
 * papers not sat are counted beside it, not as zero. Students are by roll
 * number and nobody is ranked. Callers check who may look.
 */
class ProgressReportService
{
    /** Under this, a topic is worth teaching again and a student may need help. */
    public const REVISIT_BELOW = 50;

    /**
     * The subjects of a class with their topics and papers.
     *
     * @return Collection<int, array{teaching: ClassTeaching, topics: int, done: Collection, average: ?int, revisit: Collection}>
     */
    public function subjects(SchoolClass $class): Collection
    {
        $attempts = $this->attempts($class);
        $done = ClassTopic::where('school_class_id', $class->id)->with(['topic', 'setting'])->orderBy('completed_on')->orderBy('id')->get()->groupBy('school_subject_id');

        return $class->teachings()->with(['subject', 'teacher:id,name'])->get()->sortBy('subject.name')->values()->map(function (ClassTeaching $t) use ($class, $done, $attempts): array {
            $topics = $done->get($t->school_subject_id, collect())->toBase()->map(function (ClassTopic $d) use ($attempts): array {
                $sat = $attempts->get($d->exam_topic_id, collect());

                return ['done' => $d, 'attempts' => $sat, 'average' => $sat->isEmpty() ? null : ExamAnalysisService::average($sat)];
            });
            $all = $topics->flatMap(fn (array $r): Collection => $r['attempts']);

            return [
                'teaching' => $t,
                'topics' => app(ClassTopicService::class)->syllabus($class, $t->subject)->count(),
                'done' => $topics,
                'average' => $all->isEmpty() ? null : ExamAnalysisService::average($all),
                'revisit' => $topics->filter(fn (array $r): bool => $r['average'] !== null && $r['average'] < self::REVISIT_BELOW)->values(),
            ];
        });
    }

    /**
     * Every student of the class, with their share of the marks in each subject.
     * A class of an earlier year has everyone who was in it.
     *
     * @param  Collection  $subjects  from subjects()
     * @return Collection<int, array{roll: int, student: User, until: ?string, subjects: array<int, ?int>, average: ?int, sat: int, given: int}>
     */
    public function students(SchoolClass $class, Collection $subjects): Collection
    {
        $given = $subjects->flatMap(fn (array $s): Collection => $s['done'])->filter(fn (array $r): bool => (bool) $r['done']->setting?->isClosed())->count();

        $enrolments = ClassEnrolment::where('school_class_id', $class->id)->when($class->year->is_current, fn ($q) => $q->whereNull('ended_on'))
            ->with('student:id,name')->orderByDesc('id')->get()->toBase()->unique('student_user_id')->sortBy('roll_no')->values();
        $end = $enrolments->max(fn (ClassEnrolment $e): ?string => $e->ended_on?->toDateString());

        return $enrolments
            ->map(function (ClassEnrolment $e) use ($subjects, $given, $end): array {
                $mine = fn (array $s): Collection => $s['done']->flatMap(fn (array $r): Collection => $r['attempts']->where('student_user_id', $e->student_user_id));
                $share = fn (Collection $a): ?int => $a->isEmpty() ? null : ExamAnalysisService::average($a);
                $all = $subjects->flatMap($mine);

                return [
                    'roll' => $e->roll_no, 'student' => $e->student,
                    // Left before the class ended.
                    'until' => $e->ended_on !== null && $e->ended_on->toDateString() < $end ? $e->ended_on->format('j M Y') : null,
                    'average' => $share($all), 'sat' => $all->count(), 'given' => max($given, $all->count()),
                    'subjects' => $subjects->mapWithKeys(fn (array $s): array => [$s['teaching']->id => $share($mine($s))])->all(),
                ];
            });
    }

    /**
     * Marked short papers of the class, by topic. A topic taught again has several:
     * each student's last answered one counts, so nobody's result goes missing meanwhile.
     *
     * @return Collection<int, Collection<int, ExamAttempt>>
     */
    private function attempts(SchoolClass $class): Collection
    {
        return ExamAttempt::where('school_class_id', $class->id)->whereNotNull('submitted_at')->whereHas('exam', fn ($q) => $q->where('kind', 'topic'))
            ->with('exam:id,exam_topic_id')->orderByDesc('submitted_at')->orderByDesc('id')->get()->toBase()->groupBy('exam.exam_topic_id')
            ->map(fn (Collection $topic): Collection => $topic->unique('student_user_id')->values());
    }

    /** Saturday's summary: each class with short papers this week, to its teachers and the school's management. */
    public function sendWeekly(): int
    {
        $since = now('Asia/Kolkata')->subDays(6)->toDateString();
        $classes = SchoolClass::whereIn('id', ClassTopic::where('completed_on', '>=', $since)->select('school_class_id'))->get();

        foreach ($classes as $class) {
            $count = ClassTopic::where('school_class_id', $class->id)->where('completed_on', '>=', $since)->count();
            $revisit = $this->subjects($class)->sum(fn (array $s): int => $s['revisit']->count());
            Notification::send(app(ExamClassService::class)->staffOf($class, true), new ExamNews(null,
                "Class {$class->label()} this week: {$count} ".($count === 1 ? 'topic' : 'topics')." completed, {$revisit} to go over again. See the class report by subject and student.",
                route('school-erp.class-progress', $class)));
        }

        return $classes->count();
    }
}
