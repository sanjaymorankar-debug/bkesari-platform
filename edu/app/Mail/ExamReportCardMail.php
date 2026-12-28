<?php

namespace App\Mail;

use App\Models\ExamAttempt;
use App\Services\ExamAnalysisService;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** A child's report card, for a verified guardian (App\Services\ExamReportCardService). */
class ExamReportCardMail extends Mailable
{
    public function __construct(public ExamAttempt $attempt) {}

    public function envelope(): Envelope
    {
        // No marks and no name here: subjects show on locked phones.
        return new Envelope(subject: 'Exam report card: '.$this->attempt->exam->title);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.exam-report-card', text: 'emails.exam-report-card-text', with: [
            'subjects' => app(ExamAnalysisService::class)->paper($this->attempt)['subjects'],
            'url' => route('competitive-exams.result', $this->attempt),
        ]);
    }
}
