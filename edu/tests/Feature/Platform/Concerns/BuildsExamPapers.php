<?php

namespace Tests\Feature\Platform\Concerns;

use App\Models\CompetitiveExam;
use App\Models\ExamAttempt;
use App\Models\School;
use App\Models\StudentSchoolRelationship;
use App\Models\User;
use App\Services\ExamAttemptService;
use App\Services\ExamPaperService;
use Spatie\Permission\Models\Role;

/** Small papers, and students who have sat them. Needs SetsUpPlatformData. */
trait BuildsExamPapers
{
    /** Someone on the paper-setting team: works at no school. */
    private function paperSetter(): User
    {
        Role::findOrCreate('paper_setter');

        return User::factory()->create()->assignRole('paper_setter');
    }

    /** @param list<array{bool, float|int}> $options */
    private function question(string $type, array $options, string $text = 'Pick', array $more = []): array
    {
        return [
            'subject' => 'Mathematics',
            'answer_type' => $type,
            'question_text' => $text,
            'explanation' => 'Worked through.',
            'options' => array_map(fn (array $o, int $i): array => [
                'text' => "Option {$i}", 'is_correct' => $o[0], 'marks' => $o[1],
            ], $options, array_keys($options)),
            ...$more,
        ];
    }

    /** A small published paper; publishing through the service needs 200 questions. */
    private function paper(?School $school = null, int $standard = 8, ?array $questions = null, string $status = 'published'): CompetitiveExam
    {
        $exam = CompetitiveExam::create([
            'school_id' => $school?->id, 'title' => 'Test paper', 'standard' => $standard, 'duration_minutes' => 60, 'status' => $status,
            // The same questions in one order; QuestionBankTest covers the papers that adjust.
            'question_order' => 'fixed',
        ]);

        app(ExamPaperService::class)->insertQuestions($exam, $questions ?? [
            $this->question('one_correct', [[true, 4], [false, 0], [false, 0], [false, 0]], 'First question'),
            $this->question('multiple_correct', [[true, 1], [true, 1], [true, 1], [true, 1]], 'Second question'),
        ]);

        return $exam;
    }

    private function studentIn(School $school, string $class = 'Class 8'): User
    {
        $student = $this->makeVerifiedStudent($school);
        StudentSchoolRelationship::where('user_id', $student->id)->update(['class_grade' => $class]);

        return $student;
    }

    /** Option ids of question $number at the given places (0 to 3). */
    private function ids(CompetitiveExam $exam, int $number, array $places): array
    {
        $ids = $exam->questions()->with('options')->get()[$number - 1]->options->pluck('id');

        return array_map(fn (int $p): int => $ids[$p], $places);
    }

    private function submitted(User $student, CompetitiveExam $exam, array $answers = []): ExamAttempt
    {
        $service = app(ExamAttemptService::class);
        $attempt = $service->start($student, $exam);

        foreach ($answers as $number => $places) {
            $service->saveAnswer($attempt, $exam->questions()->get()[$number - 1]->id, $this->ids($exam, $number, $places), false);
        }

        return $service->submit($attempt);
    }
}
