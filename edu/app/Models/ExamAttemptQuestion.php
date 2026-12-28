<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One question a student was given in one sitting. */
#[Fillable(['exam_attempt_id', 'exam_question_id', 'position', 'option_order', 'reason', 'result'])]
class ExamAttemptQuestion extends Model
{
    protected function casts(): array
    {
        return ['position' => 'integer', 'option_order' => 'array'];
    }

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(ExamAttempt::class, 'exam_attempt_id');
    }

    public function question(): BelongsTo
    {
        return $this->belongsTo(ExamQuestion::class, 'exam_question_id');
    }

    /** The question with its options lettered as this student saw them. */
    public function asSeen(): ExamQuestion
    {
        $question = $this->question;

        if ($this->option_order !== null) {
            $at = array_flip($this->option_order);
            $question->options->each(fn (ExamQuestionOption $o) => $o->position = ($at[$o->id] ?? count($at)) + 1);
            $question->setRelation('options', $question->options->sortBy('position')->values());
        }

        return $question;
    }

    /** An adaptive answer the student has moved on from can no longer change. */
    public function isLocked(): bool
    {
        return $this->result !== null && $this->result !== 'unanswered';
    }
}
