<?php

namespace App\Mail;

use App\Models\ExamAttempt;
use App\Models\User;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Collection;

/** The day's chapter papers of one child, in one email to a verified guardian. */
class DailyPapersMail extends Mailable
{
    /** @param Collection<int, ExamAttempt> $attempts */
    public function __construct(public User $student, public Collection $attempts) {}

    public function envelope(): Envelope
    {
        // No marks and no name here: subjects show on locked phones.
        return new Envelope(subject: 'Report card: today’s chapter papers');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.daily-papers', text: 'emails.daily-papers-text', with: ['url' => route('competitive-exams.index')]);
    }
}
