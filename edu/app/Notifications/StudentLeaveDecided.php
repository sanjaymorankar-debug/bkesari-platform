<?php

namespace App\Notifications;

use App\Models\StudentLeaveRequest;
use Illuminate\Notifications\Notification;

class StudentLeaveDecided extends Notification
{
    public function __construct(public StudentLeaveRequest $leave) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $days = $this->leave->from_day->format('j M').($this->leave->to_day->equalTo($this->leave->from_day) ? '' : ' to '.$this->leave->to_day->format('j M'));

        return [
            'type' => 'student_leave_decided',
            'leave_id' => $this->leave->id,
            'message' => "Leave for {$this->leave->student->name}, {$days}, was {$this->leave->status}.",
        ];
    }
}
