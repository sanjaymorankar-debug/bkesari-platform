<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** One version of a school report card to one guardian. */
#[Fillable(['school_report_card_id', 'guardian_user_id', 'tries', 'sent_at'])]
class SchoolReportEmail extends Model
{
    protected function casts(): array
    {
        return ['sent_at' => 'datetime', 'tries' => 'integer'];
    }
}
