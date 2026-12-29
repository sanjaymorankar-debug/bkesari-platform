<?php

namespace App\Console\Commands;

use App\Services\ExamAttemptService;
use App\Services\ExamClassService;
use App\Services\ExamReportCardService;
use App\Services\SchoolReportCardEmailService;
use Illuminate\Console\Command;

/** Marks papers whose time ran out with the page closed, emails report cards still owed, and sends class reports to teachers. */
class FinishExams extends Command
{
    protected $signature = 'exams:finish';

    protected $description = 'Mark exam papers that ran out of time and email report cards to guardians';

    public function handle(ExamAttemptService $attempts, ExamReportCardService $reports, ExamClassService $classes, SchoolReportCardEmailService $schoolReports): int
    {
        $marked = $attempts->submitExpired();
        $sent = $reports->sendDue() + $schoolReports->sendDue();

        $shared = $classes->shareDue();

        $this->info("Marked {$marked}, emailed {$sent}, class reports {$shared}.");

        return self::SUCCESS;
    }
}
