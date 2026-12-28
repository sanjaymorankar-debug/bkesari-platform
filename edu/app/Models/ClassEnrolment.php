<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One student's place in one class, kept after they leave it as their history. */
#[Fillable(['school_id', 'school_class_id', 'student_user_id', 'roll_no', 'started_on', 'ended_on'])]
class ClassEnrolment extends Model
{
    protected function casts(): array
    {
        return ['roll_no' => 'integer', 'started_on' => 'date:Y-m-d', 'ended_on' => 'date:Y-m-d'];
    }

    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_user_id');
    }
}
