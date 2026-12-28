<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['school_id', 'title', 'body', 'audience', 'school_class_id', 'show_from', 'written_by_user_id'])]
class SchoolNotice extends Model
{
    public const AUDIENCES = ['all' => 'Everyone', 'staff' => 'Staff', 'families' => 'Students and parents', 'class' => 'One class'];

    protected function casts(): array
    {
        return ['show_from' => 'date:Y-m-d', 'withdrawn_at' => 'datetime'];
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    public function writtenBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'written_by_user_id');
    }

    public function reads(): HasMany
    {
        return $this->hasMany(SchoolNoticeRead::class);
    }
}
