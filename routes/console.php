<?php

use Carbon\CarbonImmutable;
use Database\Seeders\Demo\DemoAttendance;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;
use Modules\Identity\Models\RefreshToken;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Locks expire (minutes) just above each job's worst run time, so a crashed run never blocks a job for a day (go-live M1).

// Scheduler heartbeat for the /up health check (HEALTH_SCHEDULER_MAX_MINUTES) and queue housekeeping (go-live M2/M3).
Schedule::call(fn () => Cache::forever('scheduler:last_run', now()->getTimestamp()))->everyMinute()->name('scheduler-heartbeat');
Schedule::command('queue:prune-failed --hours=720')->daily();

// Auth housekeeping: refresh tokens unused for 30 days, and expired 15-minute access tokens.
Schedule::command('model:prune', ['--model' => [RefreshToken::class]])->daily();
Schedule::command('sanctum:prune-expired --hours=24')->daily();

// Approval reminders/escalations (R17, D11). V12: no rerouting away from managers on leave.
Schedule::command('workflow:process-deadlines')->everyFifteenMinutes()->withoutOverlapping(10);

// Leave jobs (R5, R7, E10). All idempotent and catch up missed runs.
Schedule::command('leave:accrue-monthly')->monthlyOn(1, '00:10')->withoutOverlapping(120);
Schedule::command('leave:grant-yearly')->dailyAt('00:20')->withoutOverlapping(120);
Schedule::command('leave:carry-over')->yearlyOn(1, 1, '00:30')->withoutOverlapping(120);
// V53: choose carry-over or payout; the last reminder only to those who have not chosen.
Schedule::command('leave:year-end-reminder')->yearlyOn(12, 1, '09:00')->withoutOverlapping(30);
Schedule::command('leave:year-end-reminder --final')->yearlyOn(12, 24, '09:00')->withoutOverlapping(30);
Schedule::command('leave:complete')->dailyAt('00:40')->withoutOverlapping(120);

// Attendance (T2, T4, T9): hourly, finalize the last 3 days whose punch window has CLOSED (night shifts
// included) and send absence / incomplete-day notices once. Catches up missed runs.
Schedule::command('attendance:finalize-days')->hourlyAt(50)->withoutOverlapping(50);

// Inventory counts (open due counts, daily reminders, overdue → Administration).
Schedule::command('custody:process-counts')->dailyAt('07:00')->withoutOverlapping(120);

// Overdue complaints (N/CF → the Admin & HR director, never the CEO; VC/OW → a reminder).
Schedule::command('complaints:process-overdue')->hourly()->withoutOverlapping(50);

// Monthly evaluations and department reports (each idempotent).
Schedule::command('performance:month-end-alert')->everyFifteenMinutes()->withoutOverlapping(10); // acts once, last working day, from the alert time
Schedule::command('performance:open-cycle')->dailyAt('00:30')->withoutOverlapping(120);           // opens last month's cycle on the 1st; catches up
Schedule::command('performance:remind')->everyFifteenMinutes()->withoutOverlapping(10);   // working days, from performance_reminder_time (V14): incomplete departments + acknowledgments
Schedule::command('performance:escalate')->everyFifteenMinutes()->withoutOverlapping(10); // day 4 from performance_escalation_time (V14): one escalation + Late flag
Schedule::command('performance:year-end-summary')->dailyAt('02:00')->withoutOverlapping(120);     // January, after December's escalation day

// Contract renewal alerts (30 days; reminders) and circular acknowledgment reminders.
Schedule::command('contracts:renewal-alerts')->dailyAt('06:00')->withoutOverlapping(120);
Schedule::command('circulars:ack-reminders')->dailyAt('08:00')->withoutOverlapping(120);
Schedule::command('warnings:response-deadlines')->dailyAt('00:45')->withoutOverlapping(120); // closes 3-working-day response windows
Schedule::command('exports:expire')->everyFifteenMinutes()->withoutOverlapping(10); // Deletes export files past 24 h (row kept as expired)
Schedule::command('clearance:remind')->dailyAt('08:15')->withoutOverlapping(60);
Schedule::command('store:imports-prune')->everyFiveMinutes()->withoutOverlapping(10);
Schedule::command('hr:imports-prune')->everyFiveMinutes()->withoutOverlapping(10); // HR go-live imports: expired previews, their files and rows
Schedule::command('store:handover-reminders')->dailyAt('09:00')->withoutOverlapping(60); // K2: receivers of handovers unacknowledged after 2 days (once a day each)
Schedule::command('correspondence:remind')->dailyAt('08:30')->withoutOverlapping(60);
Schedule::command('recruitment:purge')->dailyAt('03:30')->withoutOverlapping(60); // R7: purges the personal data of candidates rejected more than 6 months ago

// Demo data only (never in production): the demo employees punch in and out as the day goes, so attendance looks
// live. Catches up from the last demo punch; does nothing without demo employees (DemoDataSeeder).
Artisan::command('demo:attendance {--from= : First day (Y-m-d); default the day of the last demo punch} {--to= : Last day (Y-m-d); default today}', function (DemoAttendance $demo) {
    if (app()->isProduction()) {
        $this->error('Demo attendance is never written in production.');

        return 1;
    }

    $from = is_string($this->option('from')) ? CarbonImmutable::parse($this->option('from')) : $demo->resumeFrom();
    $to = is_string($this->option('to')) ? CarbonImmutable::parse($this->option('to')) : CarbonImmutable::today();
    $result = $demo->fill($from, $to);
    $this->info("Demo attendance {$from->toDateString()} → {$to->toDateString()}: {$result['punches']} punches for {$result['employees']} employees, {$result['days']} days calculated.");

    return 0;
})->purpose('Add the demo employees\' punches up to now (local demo data only)');

if (! app()->isProduction()) {
    Schedule::command('demo:attendance')->everyThirtyMinutes()->withoutOverlapping(10);
}
