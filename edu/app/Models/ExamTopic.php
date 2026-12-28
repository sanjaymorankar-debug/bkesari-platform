<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One topic of the syllabus the paper-setting team keeps, for one standard and subject. */
#[Fillable(['standard', 'subject', 'name', 'position', 'days', 'in_order'])]
class ExamTopic extends Model
{
    protected function casts(): array
    {
        return ['standard' => 'integer', 'position' => 'integer', 'days' => 'integer', 'in_order' => 'boolean'];
    }

    protected static function booted(): void
    {
        // A new chapter goes to the end of its subject, whose order stays confirmed or not.
        static::creating(function (ExamTopic $topic): void {
            $last = static::where('standard', $topic->standard)->where('subject', $topic->subject)->orderByDesc('position')->orderByDesc('id')->first();
            $topic->position ??= ($last->position ?? 0) + 1;
            $topic->in_order ??= $last->in_order ?? false;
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
