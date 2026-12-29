<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['school_id', 'day', 'name'])]
class SchoolHoliday extends Model
{
    protected function casts(): array
    {
        return ['day' => 'date:Y-m-d'];
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }
}
