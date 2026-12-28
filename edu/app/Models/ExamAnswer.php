<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'exam_attempt_id', 'exam_question_id', 'selected_option_ids',
    'marked_for_review', 'result', 'marks_awarded',
])]
class ExamAnswer extends Model
{
    public const RESULTS = [
        'correct' => 'Correct',
        'partly_correct' => 'Partly correct',
        'incorrect' => 'Incorrect',
        'unanswered' => 'Not answered',
    ];

    protected function casts(): array
    {
        return [
            'selected_option_ids' => 'array',
            'marked_for_review' => 'boolean',
            'marks_awarded' => 'decimal:2',
        ];
    }

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(ExamAttempt::class, 'exam_attempt_id');
    }

    public function question(): BelongsTo
    {
        return $this->belongsTo(ExamQuestion::class, 'exam_question_id');
    }
}
