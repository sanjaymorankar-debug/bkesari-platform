<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Status and publisher are outside `$fillable`: only SchoolExamService publishes. */
#[Fillable(['school_class_id', 'name', 'created_by_user_id'])]
class SchoolExam extends Model
{
    protected $attributes = ['status' => 'draft'];

    protected function casts(): array
    {
        return ['published_at' => 'datetime', 'checked_at' => 'datetime'];
    }

    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    public function checkedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by_user_id');
    }

    public function papers(): HasMany
    {
        return $this->hasMany(SchoolExamPaper::class);
    }

    public function remarks(): HasMany
    {
        return $this->hasMany(SchoolExamRemark::class);
    }

    public function reportCards(): HasMany
    {
        return $this->hasMany(SchoolReportCard::class);
    }

    public function isPublished(): bool
    {
        return $this->status === 'published';
    }
}
