<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\CompetitiveExam;
use App\Models\ExamAttemptQuestion;
use App\Models\ExamQuestion;
use App\Models\ExamTopic;
use App\Models\TeacherSchoolRelationship;
use App\Models\User;
use App\Notifications\ExamNews;
use App\Support\Aadhaar;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The question bank: objective questions by chapter, each with a level and marks.
 *
 * Teachers and the paper-setting team write them. A teacher's question reaches
 * a student only after the team has approved it, so teachers still set no
 * papers. A teacher sees their own questions and no others: the rest of the
 * bank is what their class may be asked tomorrow.
 *
 * A question that a student has been given never changes; it can be taken out.
 */
class QuestionBankService
{
    public const STATUSES = [
        'waiting' => 'Waiting for approval',
        'approved' => 'Approved',
        'returned' => 'Returned to the teacher',
        'retired' => 'Taken out',
    ];

    public const OPTIONS = [2, 6];

    /** Marks a whole question can carry, beside 1 mark for each right option. */
    public const MARKS = ['1', '2', '3', '4', '5'];

    /** A chapter with this many approved questions gives a class its paper without anyone writing one. */
    public const ENOUGH_FOR_A_PAPER = 5;

    public const ASKED = 10;

    public const MAX_ROWS = 300;

    /** The columns of the template file. */
    public const COLUMNS = ['chapter', 'level', 'question', 'option_a', 'option_b', 'option_c', 'option_d', 'option_e', 'option_f',
        'correct', 'marks', 'wrong_tick', 'part_of_chapter', 'how_to_answer', 'explanation'];

    public function __construct(private readonly ExamAccessService $access) {}

    public function canWrite(User $user): bool
    {
        return $this->access->canSet($user) || ($user->hasRole('teacher')
            && TeacherSchoolRelationship::where('user_id', $user->id)->where('status', 'verified')->exists());
    }

    /** The bank questions this person may read. @return Builder<ExamQuestion> */
    public function visibleTo(User $user): Builder
    {
        abort_unless($this->canWrite($user), 403, 'The question bank is for teachers of a verified school and the paper-setting team.');

        return ExamQuestion::query()->whereNotNull('bank_status')
            ->when(! $this->access->canSet($user), fn (Builder $q) => $q->where('created_by_user_id', $user->id));
    }

    /**
     * @param  array{exam_topic_id: int|string, level: int|string, question: string, options: list<array{text: string, is_correct: bool}>, none_correct: bool, marks: string, wrong_cancels: bool, point?: ?string, description?: ?string, explanation?: ?string}  $data
     *
     * @throws ValidationException
     */
    public function save(User $user, ?int $questionId, array $data): ExamQuestion
    {
        abort_unless($this->canWrite($user), 403);
        $data = $this->validated($data);
        $team = $this->access->canSet($user);

        return DB::transaction(function () use ($user, $questionId, $data, $team): ExamQuestion {
            $question = $questionId === null ? new ExamQuestion(['created_by_user_id' => $user->id])
                : $this->visibleTo($user)->lockForUpdate()->findOrFail($questionId);

            if ($question->exists) {
                $this->assertUnused($question);

                if (! $team && $question->bank_status === 'approved') {
                    throw ValidationException::withMessages(['question' => 'The team has approved this question. Ask the team to change it, or write a new one.']);
                }
            }

            $this->assertNew($data, $question->id);
            $this->write($question, $data, $team ? ($question->exists && $question->bank_status !== 'retired' ? $question->bank_status : 'approved') : 'waiting', $team ? $user : null);

            return $question->load('options');
        });
    }

    public function approve(User $setter, ExamQuestion $question): void
    {
        $this->decide($setter, $question, 'approved');
        $this->fillWaiting($question->chapter);
    }

    /**
     * Approves at once the waiting questions of one chapter that the team has in
     * front of it. Only those named: one added since is not approved unread.
     *
     * @param  list<int>  $ids
     * @return int how many were approved
     */
    public function approveShown(User $setter, ExamTopic $chapter, array $ids): int
    {
        abort_unless($this->access->canSet($setter), 403, 'Only the paper-setting team decides about questions.');

        $count = DB::transaction(function () use ($setter, $chapter, $ids): int {
            $questions = ExamQuestion::where('exam_topic_id', $chapter->id)->where('bank_status', 'waiting')->whereKey($ids)->lockForUpdate()->get();
            $questions->each(fn (ExamQuestion $q) => $this->decide($setter, $q, 'approved'));

            return $questions->count();
        });

        if ($count > 0) {
            $this->fillWaiting($chapter);
        }

        return $count;
    }

    /** Back to its writer with a reason. */
    public function sendBack(User $setter, ExamQuestion $question, string $note): void
    {
        if (trim($note) === '') {
            throw ValidationException::withMessages(['note' => 'Say what has to change.']);
        }

        $this->assertUnused($question);
        $this->decide($setter, $question, 'returned', mb_substr(trim($note), 0, 300));

        if ($question->created_by_user_id !== null && $question->created_by_user_id !== $setter->id) {
            Notification::send(User::whereKey($question->created_by_user_id)->get(), new ExamNews(null,
                "The paper-setting team sent back your question on {$question->topic}: {$question->review_note}", route('competitive-exams.bank', ['status' => 'returned'])));
        }
    }

    /** No student is given it any more; the papers it was in keep it. */
    public function retire(User $setter, ExamQuestion $question): void
    {
        $this->decide($setter, $question, 'retired');
    }

    public function delete(User $user, ExamQuestion $question): void
    {
        $question = $this->visibleTo($user)->findOrFail($question->id);
        abort_if(! $this->access->canSet($user) && $question->bank_status === 'approved', 403);
        $this->assertUnused($question);
        $question->delete();
    }

    private function decide(User $setter, ExamQuestion $question, string $status, ?string $note = null): void
    {
        abort_unless($this->access->canSet($setter), 403, 'Only the paper-setting team decides about questions.');
        abort_if($question->bank_status === null, 404);
        $question->update(['bank_status' => $status, 'review_note' => $note, 'reviewed_by_user_id' => $setter->id, 'reviewed_at' => now()]);
        AuditLog::record('exam.bank_question_'.$status, $setter->id, $question, ['exam_topic_id' => $question->exam_topic_id]);
    }

    /** How many approved questions a chapter has at each level. @param list<int> $topicIds @return Collection<int, array<int, int>> */
    public function counts(array $topicIds): Collection
    {
        return ExamQuestion::whereIn('exam_topic_id', $topicIds)->where('bank_status', 'approved')
            ->groupBy('exam_topic_id', 'difficulty')->selectRaw('exam_topic_id, difficulty, count(*) as questions')->toBase()->get()
            ->groupBy('exam_topic_id')->map(fn (Collection $rows): array => $rows->mapWithKeys(fn ($r): array => [(int) $r->difficulty => (int) $r->questions])->all());
    }

    /** A new short paper asked only from the bank, or null when the chapter has too few approved questions. */
    public function paperFor(ExamTopic $topic): ?CompetitiveExam
    {
        $approved = ExamQuestion::where('exam_topic_id', $topic->id)->where('bank_status', 'approved')->count();

        return $approved < self::ENOUGH_FOR_A_PAPER ? null : CompetitiveExam::create([
            'kind' => 'topic', 'exam_topic_id' => $topic->id, 'title' => mb_substr($topic->name.': short paper', 0, 150), 'standard' => $topic->standard,
            'duration_minutes' => 15, 'status' => 'published', 'published_at' => now(), 'bank_questions' => min(self::ASKED, $approved),
        ]);
    }

    /** Classes that completed the chapter while it had no paper. */
    private function fillWaiting(?ExamTopic $topic): void
    {
        if ($topic !== null && ExamQuestion::where('exam_topic_id', $topic->id)->where('bank_status', 'approved')->count() >= self::ENOUGH_FOR_A_PAPER) {
            app(ClassTopicService::class)->giveToWaiting($topic);
        }
    }

    /** The template with two worked examples, to fill in with Excel or Google Sheets. */
    public function template(?string $chapter = null): string
    {
        $chapter = $chapter ?: 'Fractions';
        $rows = [
            self::COLUMNS,
            [$chapter, 'easy', 'Example, delete this row: which of these are even numbers?', '2', '3', '4', '9', '', '', 'A,C', 'each', 'cancels', 'Even and odd', 'Tick every right answer.', '2 and 4 divide by 2 with nothing left.'],
            [$chapter, 'hard', 'Example, delete this row: which of these is a prime number?', '21', '27', '33', '39', '', '', 'none', '4', 'nothing', 'Prime numbers', '', 'Each one divides by 3.'],
        ];
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, "\xEF\xBB\xBF");
        array_walk($rows, fn (array $row) => fputcsv($stream, $row, ',', '"', '', "\r\n"));
        rewind($stream);

        return (string) stream_get_contents($stream);
    }

    /**
     * Reads a filled-in template and says what is wrong with each row. Nothing is saved.
     *
     * @return array{errors: list<array{row: int, name: string, problem: string}>, rows: list<array<string, mixed>>}
     */
    public function readFile(User $user, int $standard, string $subject, string $csv): array
    {
        abort_unless($this->canWrite($user), 403);
        $lines = self::csv($csv);
        $head = array_map(fn ($h): string => str_replace(' ', '_', mb_strtolower(trim((string) $h))), $lines[0] ?? []);
        $missing = array_diff(['chapter', 'level', 'question', 'option_a', 'option_b', 'correct', 'marks'], $head);

        $error = match (true) {
            count($lines) < 2 => 'No rows were found. The first row must have the column names.',
            $missing !== [] => 'These columns are missing: '.implode(', ', $missing).'.',
            count($lines) - 1 > self::MAX_ROWS => 'Upload up to '.self::MAX_ROWS.' questions at a time.',
            default => null,
        };

        if ($error !== null) {
            throw ValidationException::withMessages(['file' => $error]);
        }

        $chapters = ExamTopic::where('standard', $standard)->where('subject', $subject)->get()->keyBy(fn (ExamTopic $t): string => mb_strtolower($t->name));
        $errors = $rows = $seen = [];

        foreach (array_slice($lines, 1, null, true) as $i => $line) {
            $cell = fn (string $column): string => ($at = array_search($column, $head, true)) === false ? '' : trim((string) ($line[$at] ?? ''));

            if (str_starts_with(mb_strtolower($cell('question')), 'example, delete this row')) {
                continue;
            }

            try {
                $data = $this->validated($this->fromRow($cell, $chapters));
                $this->assertNew($data, null);
                $same = $data['exam_topic_id'].'|'.mb_strtolower($data['question']);

                if (isset($seen[$same])) {
                    throw ValidationException::withMessages(['question' => "The same question is in row {$seen[$same]} too."]);
                }

                $seen[$same] = $i + 1;
                $rows[] = $data;
            } catch (ValidationException $e) {
                $errors[] = ['row' => $i + 1, 'name' => mb_substr($cell('question'), 0, 80), 'problem' => implode(' ', array_unique(array_merge(...array_values($e->errors()))))];
            }
        }

        if ($errors === [] && $rows === []) {
            throw ValidationException::withMessages(['file' => 'Only the example rows were found. Add your own questions under them.']);
        }

        return ['errors' => $errors, 'rows' => $rows];
    }

    /** All rows or none. @return int how many questions were added */
    public function import(User $user, int $standard, string $subject, string $csv): int
    {
        $read = $this->readFile($user, $standard, $subject, $csv);

        if ($read['errors'] !== []) {
            throw ValidationException::withMessages(['file' => 'Some rows are not right any more. Check the file again.']);
        }

        $team = $this->access->canSet($user);
        DB::transaction(fn () => array_walk($read['rows'], fn (array $data) => $this->write(new ExamQuestion(['created_by_user_id' => $user->id]), $data, $team ? 'approved' : 'waiting', $team ? $user : null)));

        if ($team) {
            ExamTopic::whereKey(array_unique(array_column($read['rows'], 'exam_topic_id')))->get()->each(fn (ExamTopic $t) => $this->fillWaiting($t));
        }

        return count($read['rows']);
    }

    /** @return array<string, mixed> */
    private function fromRow(\Closure $cell, Collection $chapters): array
    {
        $chapter = $chapters->get(mb_strtolower($cell('chapter')));

        if ($chapter === null) {
            throw ValidationException::withMessages(['chapter' => 'The chapter “'.mb_substr($cell('chapter'), 0, 60).'” is not in the syllabus of this standard and subject.']);
        }

        $correct = mb_strtoupper(str_replace(' ', '', $cell('correct')));
        $none = $correct === 'NONE';
        $letters = $none ? [] : array_filter(preg_split('/[,;\/+&]/', $correct) ?: []);
        $options = [];
        $gap = false;

        foreach (range('A', 'F') as $letter) {
            $text = $cell('option_'.mb_strtolower($letter));

            if ($text === '') {
                $gap = true;

                continue;
            }

            if ($gap) {
                throw ValidationException::withMessages(['options' => 'Fill the options in order, with no empty one between them.']);
            }

            $options[] = ['text' => $text, 'is_correct' => in_array($letter, $letters, true)];
        }

        if ($letters !== [] && array_diff($letters, array_slice(range('A', 'F'), 0, count($options))) !== [] || (! $none && $letters === [])) {
            throw ValidationException::withMessages(['correct' => 'In “correct”, write the letters of the right options, such as A or A,C. Write none if no option is right.']);
        }

        $level = array_search(mb_strtolower($cell('level')), array_map('mb_strtolower', ExamQuestion::LEVELS), true);
        $wrong = mb_strtolower($cell('wrong_tick'));

        if (! in_array($wrong, ['', 'cancels', 'nothing'], true)) {
            throw ValidationException::withMessages(['wrong_tick' => 'In “wrong_tick”, write cancels or nothing.']);
        }

        return [
            'exam_topic_id' => $chapter->id, 'level' => $level === false ? '' : $level, 'question' => $cell('question'), 'options' => $options, 'none_correct' => $none,
            'marks' => mb_strtolower($cell('marks')), 'wrong_cancels' => $wrong !== 'nothing', 'point' => $cell('part_of_chapter'),
            'description' => $cell('how_to_answer'), 'explanation' => $cell('explanation'),
        ];
    }

    /** @throws ValidationException */
    private function validated(array $data): array
    {
        $data['options'] = array_values(array_map(fn (array $o): array => ['text' => trim((string) ($o['text'] ?? '')), 'is_correct' => (bool) ($o['is_correct'] ?? false)], $data['options'] ?? []));
        $data['question'] = trim((string) ($data['question'] ?? ''));

        foreach (['point', 'description', 'explanation'] as $key) {
            $data[$key] = trim((string) ($data[$key] ?? '')) ?: null;
        }

        $data = Validator::make($data, [
            'exam_topic_id' => ['required', 'integer', 'exists:exam_topics,id'],
            'level' => ['required', 'in:'.implode(',', array_keys(ExamQuestion::LEVELS))],
            'question' => ['required', 'string', 'max:2000'],
            'options' => ['required', 'array', 'between:'.implode(',', self::OPTIONS)],
            'options.*.text' => ['required', 'string', 'max:500'],
            'options.*.is_correct' => ['boolean'],
            'none_correct' => ['required', 'boolean'],
            'marks' => ['required', 'in:each,'.implode(',', self::MARKS)],
            'wrong_cancels' => ['required', 'boolean'],
            'point' => ['nullable', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:1000'],
            'explanation' => ['nullable', 'string', 'max:2000'],
        ], [
            'level.*' => 'Choose a level: easy, medium or hard.',
            'marks.*' => 'Choose the marks: 1 for each right option, or '.implode(', ', self::MARKS).' for the whole question.',
            'options.between' => 'Give from 2 to 6 options.',
            'options.*.text.required' => 'Every option needs text.',
        ], ['exam_topic_id' => 'chapter'])->validate();

        $texts = array_map(fn (array $o): string => mb_strtolower($o['text']), $data['options']);
        $right = count(array_filter($data['options'], fn (array $o): bool => $o['is_correct']));
        $error = match (true) {
            count(array_unique($texts)) !== count($texts) => 'Two options say the same thing.',
            preg_grep('/^\s*none( of (these|the above|them)( is correct)?)?\W*$/iu', $texts) !== [] => 'Do not write “None of these” as an option. Students are always offered it where it is needed; choose “No option is right” if it is the answer.',
            $data['none_correct'] && $right > 0 => 'You chose “No option is right”, but an option is ticked as right.',
            ! $data['none_correct'] && $right === 0 => 'Tick the right option or options, or choose “No option is right”.',
            Aadhaar::appearsIn($data['question']."\n".implode("\n", $texts)) => 'A number here looks like an Aadhaar number. Use another number.',
            default => null,
        };

        if ($error !== null) {
            throw ValidationException::withMessages(['options' => $error]);
        }

        return $data;
    }

    private function write(ExamQuestion $question, array $data, string $status, ?User $reviewer): void
    {
        $chapter = ExamTopic::findOrFail((int) $data['exam_topic_id']);
        $right = count(array_filter($data['options'], fn (array $o): bool => $o['is_correct']));
        // "each" gives every right option 1 mark; otherwise the right options share the question's marks.
        $full = $data['marks'] === 'each' ? (float) max(1, $right) : (float) $data['marks'];
        $shares = self::shares($full, $right);

        $question->fill([
            'position' => 0, 'subject' => $chapter->subject, 'topic' => $chapter->name, 'exam_topic_id' => $chapter->id, 'point' => $data['point'],
            'difficulty' => (int) $data['level'], 'none_correct' => $data['none_correct'], 'marks' => $full, 'answer_type' => $right > 1 ? 'multiple_correct' : 'one_correct',
            'question_text' => $data['question'], 'description' => $data['description'], 'explanation' => $data['explanation'],
            'bank_status' => $status, 'review_note' => null, 'reviewed_by_user_id' => $reviewer?->id, 'reviewed_at' => $reviewer ? now() : null,
        ])->save();
        $question->options()->delete();
        // Only where several answers are right can ticking everything pay.
        $wrong = $right > 1 && $data['wrong_cancels'] ? -$shares[0] : 0;

        foreach ($data['options'] as $i => $option) {
            $question->options()->create(['position' => $i + 1, 'option_text' => $option['text'], 'is_correct' => $option['is_correct'],
                'marks' => $option['is_correct'] ? array_shift($shares) : $wrong]);
        }
    }

    /** Equal shares to two decimals that add up exactly: 1 over 3 is 0.34, 0.33 and 0.33. @return list<float> */
    private static function shares(float $marks, int $among): array
    {
        if ($among === 0) {
            return [];
        }

        $cents = (int) round($marks * 100);

        return array_map(fn (int $i): float => (intdiv($cents, $among) + ($i < $cents % $among ? 1 : 0)) / 100, range(0, $among - 1));
    }

    /** @throws ValidationException */
    private function assertNew(array $data, ?int $except): void
    {
        $same = ExamQuestion::where('exam_topic_id', (int) $data['exam_topic_id'])->whereIn('bank_status', ['waiting', 'approved', 'returned'])
            ->whereRaw('lower(question_text) = ?', [mb_strtolower($data['question'])])->when($except !== null, fn (Builder $q) => $q->whereKeyNot($except))->exists();

        if ($same) {
            throw ValidationException::withMessages(['question' => 'This question is already in the bank for this chapter.']);
        }
    }

    /** @throws ValidationException */
    private function assertUnused(ExamQuestion $question): void
    {
        if (ExamAttemptQuestion::where('exam_question_id', $question->id)->exists()) {
            throw ValidationException::withMessages(['question' => 'Students have already been given this question, so it cannot change. The team can take it out, and a new one can be written.']);
        }
    }

    /** @return list<list<?string>> */
    private static function csv(string $text): array
    {
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, (string) preg_replace('/^\xEF\xBB\xBF/', '', $text));
        rewind($stream);
        $rows = [];

        while (($row = fgetcsv($stream, null, ',', '"', '')) !== false) {
            if (array_filter($row, fn ($cell): bool => trim((string) $cell) !== '') !== []) {
                $rows[] = $row;
            }
        }

        fclose($stream);

        return $rows;
    }
}
