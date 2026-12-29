<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A topic a teacher has completed with a class, and the short paper that gave the class. */
#[Fillable(['school_class_id', 'school_subject_id', 'exam_topic_id', 'completed_on', 'completed_by_user_id', 'exam_class_setting_id', 'revisit', 'revisit_note'])]
class ClassTopic extends Model
{
    protected function casts(): array
    {
        return ['completed_on' => 'date:Y-m-d', 'revisit' => 'boolean'];
    }

    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    public function topic(): BelongsTo
    {
        return $this->belongsTo(ExamTopic::class, 'exam_topic_id');
    }

    public function setting(): BelongsTo
    {
        return $this->belongsTo(ExamClassSetting::class, 'exam_class_setting_id');
    }

    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by_user_id');
    }
}
