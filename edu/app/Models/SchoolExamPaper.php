<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['school_exam_id', 'school_subject_id', 'rule', 'day'])]
class SchoolExamPaper extends Model
{
    protected $attributes = ['status' => 'draft'];

    protected function casts(): array
    {
        return ['rule' => 'array', 'day' => 'date:Y-m-d'];
    }

    public function exam(): BelongsTo
    {
        return $this->belongsTo(SchoolExam::class, 'school_exam_id');
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(SchoolSubject::class, 'school_subject_id');
    }

    public function marks(): HasMany
    {
        return $this->hasMany(SchoolExamMark::class);
    }
}
