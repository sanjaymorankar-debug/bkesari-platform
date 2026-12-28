<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An email to an officer about a complaint, sent by the scheduler and tried again when it fails. */
#[Fillable(['complaint_id', 'officer_user_id', 'subject', 'body', 'tries', 'sent_at'])]
class ComplaintMail extends Model
{
    public const MAX_TRIES = 5;

    protected function casts(): array
    {
        return ['sent_at' => 'datetime'];
    }

    public function officer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'officer_user_id');
    }
}
