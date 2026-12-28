<?php

namespace App\Mail;

use App\Models\ComplaintMail;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Plain text on purpose: what a complaint says is somebody else's writing. */
class ComplaintOfficerMail extends Mailable
{
    public function __construct(public ComplaintMail $row) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->row->subject);
    }

    public function content(): Content
    {
        return new Content(text: 'emails.complaint-officer-text');
    }
}
