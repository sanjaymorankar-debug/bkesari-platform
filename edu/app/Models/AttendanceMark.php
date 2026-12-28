<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['attendance_sheet_id', 'student_user_id', 'mark'])]
class AttendanceMark extends Model
{
    public const MARKS = ['present' => 'Present', 'late' => 'Late', 'absent' => 'Absent', 'leave' => 'On leave'];

    public function sheet(): BelongsTo
    {
        return $this->belongsTo(AttendanceSheet::class, 'attendance_sheet_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_user_id');
    }
}
