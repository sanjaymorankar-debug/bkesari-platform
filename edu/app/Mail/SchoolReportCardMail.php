<?php

namespace App\Mail;

use App\Models\SchoolReportCard;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** A school report card, for a verified guardian (App\Services\SchoolReportCardEmailService). */
class SchoolReportCardMail extends Mailable
{
    public function __construct(public SchoolReportCard $card) {}

    public function envelope(): Envelope
    {
        // No marks and no name here: subjects show on locked phones.
        return new Envelope(subject: ($this->card->version > 1 ? 'Corrected school report card: ' : 'School report card: ').$this->card->body['exam']);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.school-report-card', text: 'emails.school-report-card-text', with: [
            'body' => $this->card->body,
            'url' => route('school-erp.report-card', $this->card),
        ]);
    }
}
