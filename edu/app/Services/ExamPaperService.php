<?php

namespace App\Services;

use App\Models\CompetitiveExam;
use App\Models\ExamQuestion;
use App\Models\ExamQuestionOption;
use App\Models\ExamTopic;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Writing a paper: questions, per-option marks, publishing, copying.
 *
 * A published paper cannot be edited, and it cannot go back to draft once a
 * student has started it, so nobody is marked against a paper that changed.
 */
class ExamPaperService
{
    /**
     * @param  array{subject: string, topic: ?string, answer_type: string, question_text: string, description: ?string, explanation: ?string}  $question
     * @param  list<array{text: string, is_correct: bool, marks: float|string}>  $options
     *
     * @throws ValidationException
     */
    public function saveQuestion(CompetitiveExam $exam, ?int $questionId, array $question, array $options): ExamQuestion
    {
        $this->assertOptionsAreMarkable($question['answer_type'], $options);

        return DB::transaction(function () use ($exam, $questionId, $question, $options): ExamQuestion {
            $exam = $this->lockDraft($exam);

            if ($questionId === null) {
                if ($exam->questions()->count() >= $exam->room()) {
                    throw ValidationException::withMessages([
                        'questionText' => 'This paper already has '.$exam->room().' questions.',
                    ]);
                }

                $model = new ExamQuestion([
                    'competitive_exam_id' => $exam->id,
                    'position' => (int) $exam->questions()->max('position') + 1,
                ]);
            } else {
                $model = $exam->questions()->findOrFail($questionId);
            }

            // Every question of a short paper is on its topic.
            $about = $exam->isShort() && $exam->topic ? ['subject' => $exam->topic->subject, 'topic' => $exam->topic->name] : [];
            $model->fill([...$question, ...$about])->save();
            $model->options()->delete();

            foreach (array_values($options) as $i => $option) {
                $model->options()->create([
                    'position' => $i + 1,
                    'option_text' => $option['text'],
                    'is_correct' => $option['is_correct'],
                    'marks' => $option['marks'],
                ]);
            }

            return $model->load('options');
        });
    }

    public function deleteQuestion(CompetitiveExam $exam, int $questionId): void
    {
        DB::transaction(function () use ($exam, $questionId): void {
            $question = $this->lockDraft($exam)->questions()->findOrFail($questionId);
            $position = $question->position;
            $question->delete();

            ExamQuestion::where('competitive_exam_id', $exam->id)
                ->where('position', '>', $position)->decrement('position');
        });
    }

    public function publish(CompetitiveExam $exam): void
    {
        DB::transaction(function () use ($exam): void {
            $locked = $this->lockDraft($exam);
            $count = $locked->questions()->count();

            if (! $locked->hasEnoughQuestions($count)) {
                throw ValidationException::withMessages([
                    'publish' => ($locked->isShort() ? 'A short paper needs from '.implode(' to ', CompetitiveExam::TOPIC_QUESTIONS) : 'A paper needs exactly '.CompetitiveExam::QUESTIONS_PER_EXAM)." questions. This one has {$count}.",
                ]);
            }

            if ($locked->isShort() && $locked->exam_topic_id === null) {
                throw ValidationException::withMessages(['publish' => 'The topic of this paper has been removed, so no class can get it.']);
            }

            $locked->update(['status' => 'published', 'published_at' => now()]);
        });

        $exam->refresh();

        // Classes that completed the topic while there was no paper on it.
        if ($exam->isShort()) {
            app(ClassTopicService::class)->giveToWaiting($exam->topic);
        }
    }

    /** A new short paper on a topic, empty and a draft. */
    public function startShort(ExamTopic $topic, User $setter): CompetitiveExam
    {
        return CompetitiveExam::create([
            'kind' => 'topic', 'exam_topic_id' => $topic->id, 'title' => mb_substr($topic->name.': short paper', 0, 150),
            'standard' => $topic->standard, 'duration_minutes' => 15, 'created_by_user_id' => $setter->id,
        ]);
    }

    /**
     * Adds questions on the paper's topic from the platform's other papers of
     * the same standard, for the setter to read and change.
     *
     * @return int how many were added
     */
    public function fillFromPapers(CompetitiveExam $exam, int $wanted): int
    {
        return DB::transaction(function () use ($exam, $wanted): int {
            $exam = $this->lockDraft($exam);
            abort_unless($exam->isShort() && $exam->topic !== null, 422);

            $found = ExamQuestion::where('subject', $exam->topic->subject)->where('topic', $exam->topic->name)
                ->whereNotIn('question_text', $exam->questions()->select('question_text')->reorder())
                ->whereHas('exam', fn ($q) => $q->whereNull('school_id')->where('standard', $exam->standard)->whereKeyNot($exam->id))
                ->with('options')->inRandomOrder()->limit(200)->get()->unique('question_text')
                ->take(min($wanted, $exam->room() - $exam->questions()->count()));
            $next = (int) $exam->questions()->max('position');

            foreach ($found as $question) {
                $copy = $question->replicate(['competitive_exam_id', 'position'])->fill(['competitive_exam_id' => $exam->id, 'position' => ++$next]);
                $copy->save();
                $copy->options()->createMany($question->options->map(fn (ExamQuestionOption $o): array => $o->only(['position', 'option_text', 'is_correct', 'marks']))->all());
            }

            return $found->count();
        });
    }

    public function returnToDraft(CompetitiveExam $exam): void
    {
        DB::transaction(function () use ($exam): void {
            $locked = CompetitiveExam::whereKey($exam->id)->lockForUpdate()->firstOrFail();

            if ($locked->isFromBank()) {
                throw ValidationException::withMessages(['publish' => 'This paper has no questions of its own. Change its questions in the question bank.']);
            }

            if ($locked->isShort() && $locked->classSettings()->exists()) {
                throw ValidationException::withMessages(['publish' => 'A class has already been given this paper, so it can no longer be changed. Write another one on the topic.']);
            }

            if ($locked->attempts()->exists()) {
                throw ValidationException::withMessages([
                    'publish' => 'Students have already started this paper, so it can no longer be changed. Copy it to make a new version.',
                ]);
            }

            $locked->update(['status' => 'draft', 'published_at' => null]);
        });

        $exam->refresh();
    }

    public function deleteDraft(CompetitiveExam $exam): void
    {
        DB::transaction(fn () => $this->lockDraft($exam)->delete());
    }

    /** An editable copy, questions and marks included, as a new draft. */
    public function copy(CompetitiveExam $source, ?int $schoolId, User $setter): CompetitiveExam
    {
        return DB::transaction(function () use ($source, $schoolId, $setter): CompetitiveExam {
            $copy = CompetitiveExam::create([
                'school_id' => $schoolId,
                'kind' => $source->kind,
                'exam_topic_id' => $source->exam_topic_id,
                'title' => mb_substr($source->title, 0, 143).' (copy)',
                'standard' => $source->standard,
                'duration_minutes' => $source->duration_minutes,
                'instructions' => $source->instructions,
                'created_by_user_id' => $setter->id,
            ]);

            $this->insertQuestions($copy, $source->questions()->with('options')->get()
                ->map(fn (ExamQuestion $q): array => [
                    'subject' => $q->subject,
                    'topic' => $q->topic,
                    'description' => $q->description,
                    'answer_type' => $q->answer_type,
                    'question_text' => $q->question_text,
                    'explanation' => $q->explanation,
                    'difficulty' => $q->difficulty,
                    'options' => $q->options->map(fn (ExamQuestionOption $o): array => [
                        'text' => $o->option_text,
                        'is_correct' => $o->is_correct,
                        'marks' => $o->marks,
                    ])->all(),
                ])->all());

            return $copy;
        });
    }

    /**
     * Insert a whole paper in a few statements rather than a thousand.
     *
     * @param  list<array<string, mixed>>  $questions
     */
    public function insertQuestions(CompetitiveExam $exam, array $questions): void
    {
        $now = now()->toDateTimeString();
        $questions = array_values($questions);

        foreach (array_chunk($questions, 100, true) as $chunk) {
            ExamQuestion::insert(array_map(fn (array $q, int $i): array => [
                'competitive_exam_id' => $exam->id,
                'position' => $i + 1,
                'subject' => $q['subject'],
                'topic' => $q['topic'] ?? null,
                'description' => $q['description'] ?? null,
                'answer_type' => $q['answer_type'],
                'question_text' => $q['question_text'],
                'explanation' => $q['explanation'] ?? null,
                'difficulty' => $q['difficulty'] ?? DifficultyEngine::START,
                'created_at' => $now,
                'updated_at' => $now,
            ], $chunk, array_keys($chunk)));
        }

        $ids = ExamQuestion::where('competitive_exam_id', $exam->id)->pluck('id', 'position');
        $rows = [];

        foreach ($questions as $i => $question) {
            foreach (array_values($question['options']) as $j => $option) {
                $rows[] = [
                    'exam_question_id' => $ids[$i + 1],
                    'position' => $j + 1,
                    'option_text' => $option['text'],
                    'is_correct' => $option['is_correct'],
                    'marks' => $option['marks'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        foreach (array_chunk($rows, 100) as $chunk) {
            ExamQuestionOption::insert($chunk);
        }
    }

    /** @throws ValidationException */
    private function assertOptionsAreMarkable(string $answerType, array $options): void
    {
        $correct = array_filter($options, fn (array $o): bool => $o['is_correct']);
        $texts = array_map(fn (array $o): string => mb_strtolower(trim($o['text'])), $options);

        $error = match (true) {
            count($options) !== ExamQuestion::OPTIONS_PER_QUESTION => 'Give exactly '.ExamQuestion::OPTIONS_PER_QUESTION.' options.',
            count(array_unique($texts)) !== count($texts) => 'Two options say the same thing.',
            $answerType === 'one_correct' && count($correct) !== 1 => 'Tick exactly one correct option for this answer type.',
            $answerType === 'multiple_correct' && count($correct) < 2 => 'Tick at least two correct options, or change the answer type.',
            default => null,
        };

        foreach ($options as $option) {
            if ($option['is_correct'] && (float) $option['marks'] <= 0) {
                $error ??= 'Every correct option needs marks above 0.';
            }
            if (! $option['is_correct'] && (float) $option['marks'] > 0) {
                $error ??= 'A wrong option can carry 0 or minus marks, not plus marks.';
            }
        }

        if ($error !== null) {
            throw ValidationException::withMessages(['options' => $error]);
        }
    }

    private function lockDraft(CompetitiveExam $exam): CompetitiveExam
    {
        $locked = CompetitiveExam::whereKey($exam->id)->lockForUpdate()->firstOrFail();

        if ($locked->isPublished()) {
            throw ValidationException::withMessages(['publish' => 'This paper is published. Return it to draft before changing it.']);
        }

        return $locked;
    }
}
