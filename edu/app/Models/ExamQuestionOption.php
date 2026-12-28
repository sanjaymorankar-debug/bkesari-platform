<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// Hidden so an option serialised to a browser can never carry the answer.
#[Fillable(['exam_question_id', 'position', 'option_text', 'is_correct', 'marks'])]
#[Hidden(['is_correct', 'marks'])]
class ExamQuestionOption extends Model
{
    protected function casts(): array
    {
        return ['position' => 'integer', 'is_correct' => 'boolean', 'marks' => 'decimal:2'];
    }

    public function question(): BelongsTo
    {
        return $this->belongsTo(ExamQuestion::class, 'exam_question_id');
    }

    public function letter(): string
    {
        return chr(64 + $this->position);
    }
}
