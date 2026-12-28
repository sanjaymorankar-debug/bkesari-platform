<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

// Hidden so a question serialised to a browser never carries its explanation,
// which gives the answer away during an exam.
#[Fillable(['competitive_exam_id', 'position', 'subject', 'topic', 'answer_type', 'question_text', 'description', 'explanation'])]
#[Hidden(['topic', 'explanation'])]
class ExamQuestion extends Model
{
    public const ANSWER_TYPES = [
        'one_correct' => 'One correct answer',
        'multiple_correct' => 'Two or more correct answers',
    ];

    public const OPTIONS_PER_QUESTION = 4;

    protected function casts(): array
    {
        return ['position' => 'integer'];
    }

    public function exam(): BelongsTo
    {
        return $this->belongsTo(CompetitiveExam::class, 'competitive_exam_id');
    }

    public function options(): HasMany
    {
        return $this->hasMany(ExamQuestionOption::class)->orderBy('position');
    }

    /** What the analysis groups by: the topic, or the subject where the setter gave none. */
    public function topicName(): string
    {
        return $this->topic ?? $this->subject;
    }

    /** Full marks: every correct option ticked and nothing else. */
    public function fullMarks(): float
    {
        return (float) $this->options->where('is_correct', true)->sum(fn (ExamQuestionOption $o): float => (float) $o->marks);
    }
}
