<?php

namespace App\Notifications;

use App\Models\ExamClassSetting;
use Illuminate\Notifications\Notification;

/** News from the exam module: a paper to answer, or a report that is ready. No marks here: the page checks who is looking. */
class ExamNews extends Notification
{
    public function __construct(public ?ExamClassSetting $setting, public string $message, public string $url) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'exam_news',
            'competitive_exam_id' => $this->setting?->competitive_exam_id,
            'school_class_id' => $this->setting?->school_class_id,
            'message' => $this->message,
            'url' => $this->url,
        ];
    }
}
