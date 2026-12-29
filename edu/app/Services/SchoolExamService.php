<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\ClassEnrolment;
use App\Models\SchoolClass;
use App\Models\SchoolExam;
use App\Models\SchoolExamMark;
use App\Models\SchoolExamPaper;
use App\Models\SchoolExamRemark;
use App\Models\SchoolMarkCorrection;
use App\Models\SchoolReportCard;
use App\Models\SchoolSubject;
use App\Models\User;
use App\Support\MarksRules;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A school's own exams, from marks to report card.
 *
 * Two people stand behind every published mark: the subject's teacher enters
 * it, and somebody who entered none of the marks publishes. In between, the
 * class teacher compares names with marks. After that a mark
 * changes only through a correction one person asks for and another approves,
 * and the family's earlier report card is kept.
 */
class SchoolExamService
{
    public function __construct(
        private readonly SchoolErpAccess $access,
        private readonly AttendanceService $attendance,
    ) {}

    public function add(User $manager, SchoolClass $class, string $name): SchoolExam
    {
        $this->assertManages($manager, $class);

        if (SchoolExam::where('school_class_id', $class->id)->where('name', $name)->exists()) {
            throw ValidationException::withMessages(['examName' => 'This class already has an exam with this name.']);
        }

        return SchoolExam::create(['school_class_id' => $class->id, 'name' => $name, 'created_by_user_id' => $manager->id]);
    }

    public function addPaper(User $manager, SchoolExam $exam, int $subjectId, string $rule, ?string $day): SchoolExamPaper
    {
        $class = $exam->schoolClass;
        $this->assertManages($manager, $class);
        $this->assertDraft($exam);
        SchoolSubject::where('school_id', $class->school_id)->findOrFail($subjectId);

        if (! isset(MarksRules::all()[$rule])) {
            throw ValidationException::withMessages(['rule' => 'Choose a marks rule from the list.']);
        }

        if ($exam->papers()->where('school_subject_id', $subjectId)->exists()) {
            throw ValidationException::withMessages(['subject' => 'This subject is already in the exam.']);
        }

        // A subject added after the check was not part of it.
        $exam->forceFill(['checked_by_user_id' => null, 'checked_at' => null])->save();

        return $exam->papers()->create(['school_subject_id' => $subjectId, 'rule' => MarksRules::all()[$rule], 'day' => $day ?: null]);
    }

    public function removePaper(User $manager, SchoolExamPaper $paper): void
    {
        $this->assertManages($manager, $paper->exam->schoolClass);
        $this->assertDraft($paper->exam);

        if ($paper->marks()->exists()) {
            throw ValidationException::withMessages(['paper' => 'Marks are already entered for this subject, so it cannot be removed.']);
        }

        $paper->delete();
    }

    /** @return Collection<int, ClassEnrolment> */
    public function students(SchoolClass $class): Collection
    {
        return $class->enrolments()->with('student:id,name')->whereNull('ended_on')->orderBy('roll_no')->get();
    }

    /**
     * Whom an exam is about. Once it is published that is also everyone with a
     * report card from it, wherever they have moved since.
     *
     * @return Collection<int, ClassEnrolment>
     */
    public function roster(SchoolExam $exam): Collection
    {
        return ! $exam->isPublished() ? $this->students($exam->schoolClass)
            : $exam->schoolClass->enrolments()->with('student:id,name')
                ->where(fn ($q) => $q->whereNull('ended_on')->orWhereIn('student_user_id', $exam->reportCards()->select('student_user_id')))
                ->orderByDesc('id')->get()->unique('student_user_id')->sortBy('roll_no')->values();
    }

    public function canEnter(User $user, SchoolExamPaper $paper): bool
    {
        return $this->access->teachesSubject($user, $paper->exam->schoolClass, $paper->school_subject_id);
    }

    /**
     * Save a draft. Blank parts are left out, so a paper can be marked over days.
     *
     * @param  array<int|string, array<string, mixed>>  $scores  student id => part => mark
     */
    public function saveMarks(User $teacher, SchoolExamPaper $paper, array $scores): void
    {
        abort_unless($this->canEnter($teacher, $paper), 403, 'Only the teacher of this subject can enter these marks.');

        $clean = [];

        foreach ($this->students($paper->exam->schoolClass) as $enrolment) {
            $clean[$enrolment->student_user_id] = $this->clean($paper, $scores[$enrolment->student_user_id] ?? [], $enrolment->student->name);
        }

        DB::transaction(function () use ($teacher, $paper, $clean): void {
            $paper = $this->lockPaper($paper);

            if ($paper->status !== 'draft') {
                throw ValidationException::withMessages(['marks' => 'These marks are already sent. Take them back before changing them.']);
            }

            foreach ($clean as $studentId => $parts) {
                $key = ['school_exam_paper_id' => $paper->id, 'student_user_id' => $studentId];
                $was = SchoolExamMark::where($key)->first();

                // Untouched rows keep the name of whoever entered them.
                if ($parts !== [] || $was !== null) {
                    if ($was === null || $was->scores != $parts) {
                        SchoolExamMark::updateOrCreate($key, ['scores' => $parts, 'entered_by_user_id' => $teacher->id]);
                    }
                }
            }
        });
    }

    /** Hand the marks to the school's management. */
    public function send(User $teacher, SchoolExamPaper $paper): void
    {
        abort_unless($this->canEnter($teacher, $paper), 403);

        DB::transaction(function () use ($paper): void {
            $paper = $this->lockPaper($paper);
            $missing = $this->missing($paper);

            if ($missing !== 0) {
                throw ValidationException::withMessages(['marks' => $missing === 1 ? '1 student has missing marks.' : "{$missing} students have missing marks."]);
            }

            $paper->forceFill(['status' => 'sent'])->save();
        });
    }

    /** Back to draft: the teacher takes them back, or the management returns them. */
    public function returnToTeacher(User $user, SchoolExamPaper $paper): void
    {
        abort_unless($this->canEnter($user, $paper) || $this->access->manages($user, $paper->exam->schoolClass->school_id), 403);

        DB::transaction(function () use ($paper): void {
            $paper = $this->lockPaper($paper);
            $paper->forceFill(['status' => 'draft'])->save();
            // What the class teacher checked is about to change.
            SchoolExam::whereKey($paper->school_exam_id)->update(['checked_by_user_id' => null, 'checked_at' => null]);
        });
    }

    /** @param array<int|string, mixed> $remarks student id => text */
    public function saveRemarks(User $teacher, SchoolExam $exam, array $remarks): void
    {
        abort_unless($this->access->leads($teacher, $exam->schoolClass), 403, 'Only the class teacher writes remarks.');
        $this->assertDraft($exam);

        foreach ($this->students($exam->schoolClass) as $enrolment) {
            $key = ['school_exam_id' => $exam->id, 'student_user_id' => $enrolment->student_user_id];
            $text = mb_substr(trim((string) ($remarks[$enrolment->student_user_id] ?? '')), 0, 400);
            $text === '' ? SchoolExamRemark::where($key)->delete() : SchoolExamRemark::updateOrCreate($key, ['remark' => $text]);
        }
    }

    /** The class teacher has compared every name with its marks. */
    public function check(User $teacher, SchoolExam $exam): void
    {
        abort_unless($this->access->leads($teacher, $exam->schoolClass), 403, 'Only the class teacher checks the results.');

        DB::transaction(function () use ($teacher, $exam): void {
            $locked = SchoolExam::whereKey($exam->id)->lockForUpdate()->firstOrFail();
            $this->assertDraft($locked);

            if ($locked->papers()->doesntExist() || $locked->papers()->where('status', 'draft')->exists()) {
                throw ValidationException::withMessages(['publish' => 'Some subjects are not sent by their teacher yet.']);
            }

            $locked->forceFill(['checked_by_user_id' => $teacher->id, 'checked_at' => now()])->save();
            AuditLog::record('school_exam.checked', $teacher->id, $locked);
        });

        $exam->refresh();
    }

    /** Lock the results and give every family a report card. */
    public function publish(User $manager, SchoolExam $exam): void
    {
        $this->assertManages($manager, $exam->schoolClass);

        DB::transaction(function () use ($manager, $exam): void {
            $locked = SchoolExam::whereKey($exam->id)->lockForUpdate()->firstOrFail();
            $papers = $locked->papers()->lockForUpdate()->with('subject')->get()->sortBy('subject.name')->values();
            $students = $this->students($locked->schoolClass);
            $marks = SchoolExamMark::whereIn('school_exam_paper_id', $papers->modelKeys())->get();

            $error = match (true) {
                $locked->isPublished() => 'These results are already published.',
                $papers->isEmpty() || $students->isEmpty() => 'Add subjects and students first.',
                $papers->contains('status', 'draft') => 'Some subjects are not sent by their teacher yet.',
                $papers->contains(fn (SchoolExamPaper $p): bool => $this->missing($p) !== 0) => 'A student who joined the class later has no marks. Return the subject to its teacher.',
                $locked->checked_at === null => 'The class teacher has not compared the names and marks yet.',
                $marks->contains('entered_by_user_id', $manager->id) => 'You entered marks in this exam, so another person must publish it.',
                default => null,
            };

            if ($error !== null) {
                throw ValidationException::withMessages(['publish' => $error]);
            }

            $remarks = $locked->remarks()->pluck('remark', 'student_user_id');

            foreach ($students as $enrolment) {
                $id = $enrolment->student_user_id;
                SchoolReportCard::create(['school_exam_id' => $locked->id, 'student_user_id' => $id, 'body' => [
                    'student' => $enrolment->student->name,
                    'school' => $locked->schoolClass->school->name,
                    'class' => $locked->schoolClass->label(),
                    'year' => $locked->schoolClass->year->name,
                    'exam' => $locked->name,
                    'roll_no' => $enrolment->roll_no,
                    'attendance' => $this->attendance->summary($id, $enrolment->school_id),
                    'lines' => $papers->map(fn (SchoolExamPaper $p): array => $this->line($p, $marks->where('school_exam_paper_id', $p->id)->firstWhere('student_user_id', $id)->scores))->all(),
                    'remark' => $remarks[$id] ?? null,
                    'corrected' => null,
                ]]);
            }

            $locked->forceFill(['status' => 'published', 'published_by_user_id' => $manager->id, 'published_at' => now()])->save();
            AuditLog::record('school_exam.published', $manager->id, $locked, ['students' => $students->count()]);
        });

        $exam->refresh();
    }

    /** @param array<string, mixed> $scores */
    public function askCorrection(User $teacher, SchoolExamPaper $paper, int $studentUserId, array $scores, string $reason): SchoolMarkCorrection
    {
        abort_unless($this->canEnter($teacher, $paper), 403);
        $mark = $paper->marks()->where('student_user_id', $studentUserId)->firstOrFail();
        $scores = $this->clean($paper, $scores, $mark->student->name);

        $error = match (true) {
            ! $paper->exam->isPublished() => 'Only published marks need a correction request.',
            MarksRules::calculate($paper->rule, $scores) === null => 'Fill every part, or write AB for absent.',
            $scores == $mark->scores => 'Nothing is different from the published marks.',
            SchoolMarkCorrection::where('school_exam_paper_id', $paper->id)->where('student_user_id', $studentUserId)->where('status', 'waiting')->exists() => 'A correction for this student is already waiting.',
            default => null,
        };

        if ($error !== null) {
            throw ValidationException::withMessages(['correction' => $error]);
        }

        return SchoolMarkCorrection::create([
            'school_exam_paper_id' => $paper->id, 'student_user_id' => $studentUserId, 'scores' => $scores,
            'reason' => $reason, 'asked_by_user_id' => $teacher->id,
        ]);
    }

    public function decideCorrection(User $manager, SchoolMarkCorrection $correction, bool $approve): void
    {
        $exam = $correction->paper->exam;
        $this->assertManages($manager, $exam->schoolClass);
        abort_if($correction->asked_by_user_id === $manager->id, 403, 'You asked for this, so another person must decide it.');

        DB::transaction(function () use ($manager, $correction, $approve, $exam): void {
            $done = SchoolMarkCorrection::whereKey($correction->id)->where('status', 'waiting')
                ->update(['status' => $approve ? 'approved' : 'refused', 'decided_by_user_id' => $manager->id, 'decided_at' => now()]);

            if (! $done) {
                throw ValidationException::withMessages(['correction' => 'This request is already decided.']);
            }

            $paper = $correction->paper;
            $studentId = $correction->student_user_id;
            $mark = $paper->marks()->where('student_user_id', $studentId)->firstOrFail();

            AuditLog::record('school_exam.correction_decided', $manager->id, $correction, [
                'approved' => $approve, 'student_user_id' => $studentId, 'from' => $mark->scores, 'to' => $correction->scores,
            ]);

            if (! $approve) {
                return;
            }

            $mark->update(['scores' => $correction->scores]);
            $card = SchoolReportCard::where('school_exam_id', $exam->id)->where('student_user_id', $studentId)->orderByDesc('version')->lockForUpdate()->firstOrFail();
            $body = $card->body;
            $body['lines'] = array_map(fn (array $line): array => $line['paper_id'] === $paper->id
                ? [...$this->line($paper, $correction->scores), 'subject' => $line['subject']] : $line, $body['lines']);
            $body['corrected'] = $paper->subject->name.' corrected on '.now('Asia/Kolkata')->format('j M Y');

            SchoolReportCard::create(['school_exam_id' => $exam->id, 'student_user_id' => $studentId, 'version' => $card->version + 1, 'body' => $body]);
        });
    }

    /** The newest version of each of a student's report cards at a school. */
    public function cardsOf(int $studentUserId, int $schoolId): Collection
    {
        return SchoolReportCard::where('student_user_id', $studentUserId)
            ->whereHas('exam.schoolClass', fn ($q) => $q->where('school_id', $schoolId))
            ->with('exam:id,name,school_class_id,published_at')->orderByDesc('version')->get()->unique('school_exam_id')->sortByDesc('id')->values();
    }

    /** How many students in the class have a part missing in this paper. */
    public function missing(SchoolExamPaper $paper): int
    {
        $marks = $paper->marks()->get()->keyBy('student_user_id');

        return $this->students($paper->exam->schoolClass)
            ->filter(fn (ClassEnrolment $e): bool => MarksRules::calculate($paper->rule, $marks->get($e->student_user_id)->scores ?? []) === null)->count();
    }

    /** @param array<string, string> $scores */
    private function line(SchoolExamPaper $paper, array $scores): array
    {
        return [
            'paper_id' => $paper->id, 'subject' => $paper->subject->name, 'rule' => $paper->rule['title'], 'pass' => $paper->rule['pass'],
            ...MarksRules::calculate($paper->rule, $scores),
        ];
    }

    /** @return array<string, string> */
    private function clean(SchoolExamPaper $paper, array $scores, string $student): array
    {
        $clean = [];

        foreach ($paper->rule['parts'] as $part) {
            $value = $scores[$part['key']] ?? '';

            if (trim(is_scalar($value) ? (string) $value : '') === '') {
                continue;
            }

            $clean[$part['key']] = MarksRules::clean($value, $part['max'])
                ?? throw ValidationException::withMessages(['marks' => "{$student}, {$part['label']}: write a number from 0 to {$part['max']}, or AB for absent."]);
        }

        return $clean;
    }

    /** The exam row is locked first, everywhere, so publishing cannot pass a teacher mid-save. */
    private function lockPaper(SchoolExamPaper $paper): SchoolExamPaper
    {
        $this->assertDraft(SchoolExam::whereKey($paper->school_exam_id)->lockForUpdate()->firstOrFail());

        return SchoolExamPaper::whereKey($paper->id)->lockForUpdate()->firstOrFail();
    }

    private function assertDraft(SchoolExam $exam): void
    {
        if ($exam->isPublished()) {
            throw ValidationException::withMessages(['marks' => 'These results are published. Ask for a correction instead.']);
        }
    }

    private function assertManages(User $user, SchoolClass $class): void
    {
        abort_unless($this->access->manages($user, $class->school_id), 403, 'Only this school’s management can do this.');
    }
}
