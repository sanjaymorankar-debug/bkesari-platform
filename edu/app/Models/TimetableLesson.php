<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['school_class_id', 'class_teaching_id', 'weekday', 'period', 'room'])]
class TimetableLesson extends Model
{
    protected function casts(): array
    {
        return ['weekday' => 'integer', 'period' => 'integer'];
    }

    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    public function teaching(): BelongsTo
    {
        return $this->belongsTo(ClassTeaching::class, 'class_teaching_id');
    }
}
