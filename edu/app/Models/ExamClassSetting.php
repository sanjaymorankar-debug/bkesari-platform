<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One online paper set for one class of the school, between two times. */
#[Fillable(['competitive_exam_id', 'school_class_id', 'opens_at', 'closes_at', 'set_by_user_id', 'shared_at'])]
class ExamClassSetting extends Model
{
    protected function casts(): array
    {
        return ['opens_at' => 'datetime', 'closes_at' => 'datetime', 'shared_at' => 'datetime'];
    }

    public function exam(): BelongsTo
    {
        return $this->belongsTo(CompetitiveExam::class, 'competitive_exam_id');
    }

    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    public function scopeOpenNow(Builder $query): void
    {
        $query->where('opens_at', '<=', now())->where('closes_at', '>', now());
    }

    public function isClosed(): bool
    {
        return $this->closes_at->lessThanOrEqualTo(now());
    }

    /** "5 Jan, 10:00 am to 6 Jan, 5:00 pm" in Indian time. */
    public function when(): string
    {
        return self::at($this->opens_at).' to '.self::at($this->closes_at);
    }

    public static function at(\DateTimeInterface $time): string
    {
        return $time->copy()->timezone('Asia/Kolkata')->format('j M, g:i a');
    }
}
