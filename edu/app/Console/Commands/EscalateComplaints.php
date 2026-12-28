<?php

namespace App\Console\Commands;

use App\Services\ComplaintLadder;
use Illuminate\Console\Command;

/** Moves complaints whose last date has passed to the next authority. */
class EscalateComplaints extends Command
{
    protected $signature = 'complaints:escalate';

    protected $description = 'Move complaints an officer did not finish in time to the next authority';

    public function handle(ComplaintLadder $ladder): int
    {
        $this->info('Given to new officers '.$ladder->pickUpWaiting().', moved up '.$ladder->moveOverdue().'.');

        return self::SUCCESS;
    }
}
