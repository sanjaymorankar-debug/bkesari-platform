<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['school_exam_paper_id', 'student_user_id', 'scores', 'reason', 'asked_by_user_id'])]
class SchoolMarkCorrection extends Model
{
    protected $attributes = ['status' => 'waiting'];

    protected function casts(): array
    {
        return ['scores' => 'array', 'decided_at' => 'datetime'];
    }

    public function paper(): BelongsTo
    {
        return $this->belongsTo(SchoolExamPaper::class, 'school_exam_paper_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_user_id');
    }

    public function askedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'asked_by_user_id');
    }
}
