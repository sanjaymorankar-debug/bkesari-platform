<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['school_notice_id', 'user_id'])]
class SchoolNoticeRead extends Model
{
    public function notice(): BelongsTo
    {
        return $this->belongsTo(SchoolNotice::class, 'school_notice_id');
    }
}
