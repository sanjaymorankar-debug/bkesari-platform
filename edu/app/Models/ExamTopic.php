<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One topic of the syllabus the paper-setting team keeps, for one standard and subject. */
#[Fillable(['standard', 'subject', 'name'])]
class ExamTopic extends Model
{
    protected function casts(): array
    {
        return ['standard' => 'integer'];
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
