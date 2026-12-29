<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['school_id', 'school_year_id', 'name', 'division', 'seats', 'class_teacher_user_id'])]
class SchoolClass extends Model
{
    protected function casts(): array
    {
        return ['seats' => 'integer'];
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function year(): BelongsTo
    {
        return $this->belongsTo(SchoolYear::class, 'school_year_id');
    }

    public function classTeacher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'class_teacher_user_id');
    }

    public function teachings(): HasMany
    {
        return $this->hasMany(ClassTeaching::class);
    }

    public function enrolments(): HasMany
    {
        return $this->hasMany(ClassEnrolment::class);
    }

    /** "8 A", or "Nursery B". */
    public function label(): string
    {
        return $this->name.' '.$this->division;
    }
}
