<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['school_class_id', 'day', 'taken_by_user_id'])]
class AttendanceSheet extends Model
{
    protected function casts(): array
    {
        return ['day' => 'date:Y-m-d'];
    }

    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    public function takenBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'taken_by_user_id');
    }

    public function marks(): HasMany
    {
        return $this->hasMany(AttendanceMark::class);
    }
}
