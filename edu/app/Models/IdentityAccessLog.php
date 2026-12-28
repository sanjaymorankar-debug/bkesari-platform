<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['officer_user_id', 'anonymous_ref', 'action', 'reason'])]
class IdentityAccessLog extends Model
{
    public $timestamps = false;

    /** Set here, in UTC: the column's own default is in the database's time zone. */
    protected static function booted(): void
    {
        static::creating(function (self $row): void {
            $row->created_at ??= now();
        });
    }

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function officer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'officer_user_id');
    }
}
