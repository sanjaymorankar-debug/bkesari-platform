<?php

namespace App\Console\Commands;

use App\Services\ExamAttemptService;
use App\Services\ExamReportCardService;
use Illuminate\Console\Command;

/** Marks papers whose time ran out with the page closed, then emails report cards still owed. */
class FinishExams extends Command
{
    protected $signature = 'exams:finish';

    protected $description = 'Mark exam papers that ran out of time and email report cards to guardians';

    public function handle(ExamAttemptService $attempts, ExamReportCardService $reports): int
    {
        $marked = $attempts->submitExpired();
        $sent = $reports->sendDue();

        $this->info("Marked {$marked}, emailed {$sent}.");

        return self::SUCCESS;
    }
}
