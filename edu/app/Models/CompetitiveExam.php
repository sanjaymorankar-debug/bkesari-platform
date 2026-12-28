<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'school_id', 'title', 'standard', 'duration_minutes', 'instructions',
    'status', 'published_at', 'created_by_user_id',
])]
class CompetitiveExam extends Model
{
    /** Every paper has exactly this many questions; publishing insists on it. */
    public const QUESTIONS_PER_EXAM = 200;

    public const FIRST_STANDARD = 4;

    public const LAST_STANDARD = 12;

    protected $attributes = ['status' => 'draft', 'duration_minutes' => 180];

    protected function casts(): array
    {
        return [
            'standard' => 'integer',
            'duration_minutes' => 'integer',
            'published_at' => 'datetime',
        ];
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function questions(): HasMany
    {
        return $this->hasMany(ExamQuestion::class)->orderBy('position')->orderBy('id');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(ExamAttempt::class);
    }

    public function isPublished(): bool
    {
        return $this->status === 'published';
    }

    /** @return list<int> */
    public static function standards(): array
    {
        return range(self::FIRST_STANDARD, self::LAST_STANDARD);
    }
}
