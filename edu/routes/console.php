<?php

use App\Services\ComplaintRouteService;
use App\Services\ProgressReportService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('analytics:recalculate')->hourly();
// Inside this process, not as a command of its own: the live host's PHP has no
// proc_open (DEPLOYMENT.md), so a scheduled command could not start there.
Schedule::call(fn () => app(ProgressReportService::class)->sendWeekly())->name('reports:weekly')->weeklyOn(6, '17:00')->timezone('Asia/Kolkata');
Schedule::call(fn () => app(ComplaintRouteService::class)->sweep())->name('complaints:route')->everyFiveMinutes()->withoutOverlapping(10);
Schedule::call(fn () => Artisan::call('exams:finish'))->name('exams:finish')->everyFiveMinutes()->withoutOverlapping(10);
