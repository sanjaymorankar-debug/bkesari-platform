<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One topic of the syllabus the paper-setting team keeps, for one standard and subject. */
#[Fillable(['standard', 'subject', 'name', 'position', 'days'])]
class ExamTopic extends Model
{
    protected function casts(): array
    {
        return ['standard' => 'integer', 'position' => 'integer', 'days' => 'integer'];
    }

    protected static function booted(): void
    {
        // A new chapter goes to the end of its subject.
        static::creating(function (ExamTopic $topic): void {
            $topic->position ??= (int) static::where('standard', $topic->standard)->where('subject', $topic->subject)->max('position') + 1;
        });
    }

    public function papers(): HasMany
    {
        return $this->hasMany(CompetitiveExam::class)->where('kind', 'topic');
    }

    public function completions(): HasMany
    {
        return $this->hasMany(ClassTopic::class);
    }
}
