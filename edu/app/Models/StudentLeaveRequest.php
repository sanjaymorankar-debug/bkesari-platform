<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The decision columns are outside `$fillable`: only LeaveService sets them. */
#[Fillable(['school_id', 'student_user_id', 'from_day', 'to_day', 'reason', 'asked_by_user_id'])]
class StudentLeaveRequest extends Model
{
    protected $attributes = ['status' => 'waiting'];

    protected function casts(): array
    {
        return ['from_day' => 'date:Y-m-d', 'to_day' => 'date:Y-m-d', 'decided_at' => 'datetime'];
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_user_id');
    }

    public function askedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'asked_by_user_id');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }
}
