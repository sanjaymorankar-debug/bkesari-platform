<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['school_exam_id', 'student_user_id', 'version', 'body'])]
class SchoolReportCard extends Model
{
    protected function casts(): array
    {
        return ['version' => 'integer', 'body' => 'array'];
    }

    public function exam(): BelongsTo
    {
        return $this->belongsTo(SchoolExam::class, 'school_exam_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_user_id');
    }
}
