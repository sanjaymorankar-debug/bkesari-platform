<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One report card to one guardian, so nobody is sent the same one twice. */
#[Fillable(['exam_attempt_id', 'guardian_user_id', 'tries', 'sent_at'])]
class ExamReportEmail extends Model
{
    protected function casts(): array
    {
        return ['sent_at' => 'datetime', 'tries' => 'integer'];
    }

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(ExamAttempt::class, 'exam_attempt_id');
    }

    public function guardian(): BelongsTo
    {
        return $this->belongsTo(User::class, 'guardian_user_id');
    }
}
