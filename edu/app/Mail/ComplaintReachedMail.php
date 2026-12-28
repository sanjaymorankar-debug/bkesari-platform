<?php

namespace App\Mail;

use App\Models\Complaint;
use App\Services\ComplaintLadder;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Tells an officer a complaint is theirs, or the vigilance team that one has
 * been made. It carries the case and no person: not even the pseudonym, and not
 * the complaint's own words, which are read after signing in.
 */
class ComplaintReachedMail extends Mailable
{
    public function __construct(public Complaint $complaint, public bool $copy) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: ($this->copy ? 'Copy for review: complaint ' : 'Action needed: complaint ').$this->complaint->complaint_number);
    }

    public function content(): Content
    {
        $this->complaint->loadMissing(['school:id,name', 'district:id,name', 'state:id,name', 'category:id,name']);

        return new Content(view: 'emails.complaint-reached', text: 'emails.complaint-reached-text', with: [
            'authority' => ComplaintLadder::name($this->complaint->level),
            'due' => $this->complaint->level_due_at->timezone('Asia/Kolkata')->format('j F Y'),
            'url' => route('complaints.show', $this->complaint),
        ]);
    }
}
