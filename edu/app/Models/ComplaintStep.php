<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One thing that happened to a complaint on its way through the four authorities. */
#[Fillable(['complaint_id', 'level', 'kind', 'officer_user_id', 'note'])]
class ComplaintStep extends Model
{
    public $timestamps = false;

    public const KINDS = [
        'sent' => 'Sent to',
        'investigating' => 'Looking into it',
        'action' => 'Action taken by',
        'answered' => 'Answer of the person who complained',
        'escalated' => 'Moved up to',
        'overdue' => 'No action in time',
        'review' => 'Reviewed by',
    ];

    /** Set here, in UTC: the column's own default is in the database's time zone. */
    protected static function booted(): void
    {
        static::creating(function (self $row): void {
            $row->created_at ??= now();
        });
    }

    protected function casts(): array
    {
        return ['created_at' => 'datetime', 'level' => 'integer'];
    }

    public function complaint(): BelongsTo
    {
        return $this->belongsTo(Complaint::class);
    }
}
