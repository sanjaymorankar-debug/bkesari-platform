<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

// Hidden so a question serialised to a browser never carries its explanation,
// which gives the answer away during an exam.
#[Fillable(['competitive_exam_id', 'position', 'subject', 'topic', 'answer_type', 'question_text', 'description', 'explanation',
    'exam_topic_id', 'point', 'difficulty', 'none_correct', 'marks', 'bank_status', 'created_by_user_id', 'reviewed_by_user_id', 'reviewed_at', 'review_note'])]
#[Hidden(['topic', 'explanation', 'point', 'difficulty', 'none_correct', 'marks', 'review_note'])]
class ExamQuestion extends Model
{
    public const ANSWER_TYPES = [
        'one_correct' => 'One correct answer',
        'multiple_correct' => 'Two or more correct answers',
    ];

    public const OPTIONS_PER_QUESTION = 4;

    public const LEVELS = [1 => 'Easy', 2 => 'Medium', 3 => 'Hard'];

    /** What a student ticks when no option is right. Options have ids from 1. */
    public const NONE = 0;

    protected $attributes = ['difficulty' => 2, 'none_correct' => false];

    protected function casts(): array
    {
        return ['position' => 'integer', 'difficulty' => 'integer', 'none_correct' => 'boolean', 'marks' => 'decimal:2', 'reviewed_at' => 'datetime'];
    }

    public function exam(): BelongsTo
    {
        return $this->belongsTo(CompetitiveExam::class, 'competitive_exam_id');
    }

    /** The sittings it was given in. */
    public function given(): HasMany
    {
        return $this->hasMany(ExamAttemptQuestion::class);
    }

    /** The chapter of a bank question. */
    public function chapter(): BelongsTo
    {
        return $this->belongsTo(ExamTopic::class, 'exam_topic_id');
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
        if ($this->none_correct) {
            return (float) $this->marks;
        }

        return (float) $this->options->where('is_correct', true)->sum(fn (ExamQuestionOption $o): float => (float) $o->marks);
    }
}
