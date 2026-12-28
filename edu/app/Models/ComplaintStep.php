<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One authority's turn with a complaint: when it arrived, what was done, why it moved on. */
#[Fillable(['complaint_id', 'level', 'officers', 'reached_at', 'due_at', 'action', 'acted_by_user_id', 'acted_at', 'left_because', 'left_at', 'review', 'review_note', 'reviewed_by_user_id', 'reviewed_at'])]
class ComplaintStep extends Model
{
    protected function casts(): array
    {
        return ['level' => 'integer', 'officers' => 'integer', 'reached_at' => 'datetime', 'due_at' => 'datetime', 'acted_at' => 'datetime', 'left_at' => 'datetime', 'reviewed_at' => 'datetime'];
    }

    public function complaint(): BelongsTo
    {
        return $this->belongsTo(Complaint::class);
    }
}
