<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'class_grade', 'school_class_id', 'competitive_exam_id', 'student_user_id', 'started_at', 'ends_at', 'submitted_at',
    'marks_awarded', 'marks_available', 'correct_count', 'partly_correct_count',
    'incorrect_count', 'unanswered_count',
])]
class ExamAttempt extends Model
{
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ends_at' => 'datetime',
            'submitted_at' => 'datetime',
            'marks_awarded' => 'decimal:2',
            'marks_available' => 'decimal:2',
        ];
    }

    public function exam(): BelongsTo
    {
        return $this->belongsTo(CompetitiveExam::class, 'competitive_exam_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_user_id');
    }

    public function answers(): HasMany
    {
        return $this->hasMany(ExamAnswer::class);
    }

    public function reportEmails(): HasMany
    {
        return $this->hasMany(ExamReportEmail::class);
    }

    public function isSubmitted(): bool
    {
        return $this->submitted_at !== null;
    }

    public function isOutOfTime(): bool
    {
        return now()->greaterThanOrEqualTo($this->ends_at);
    }

    public function percentage(): float
    {
        $available = (float) $this->marks_available;

        return $available > 0 ? round((float) $this->marks_awarded / $available * 100, 1) : 0.0;
    }
}
