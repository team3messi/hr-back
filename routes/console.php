<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Modules\Identity\Models\RefreshToken;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Auth housekeeping: refresh tokens unused for 30 days, and expired 15-minute access tokens.
Schedule::command('model:prune', ['--model' => [RefreshToken::class]])->daily();
Schedule::command('sanctum:prune-expired --hours=24')->daily();

// Phase 2: approval reminders/escalations (R17, D11) and rerouting away from absent managers (R19).
Schedule::command('workflow:process-deadlines')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('workflow:reroute-absent')->dailyAt('00:05')->withoutOverlapping();

// Phase 2 leave jobs (R5, R7, E10). All idempotent and catch up missed runs.
Schedule::command('leave:accrue-monthly')->monthlyOn(1, '00:10')->withoutOverlapping();
Schedule::command('leave:grant-yearly')->dailyAt('00:20')->withoutOverlapping();
Schedule::command('leave:carry-over')->yearlyOn(1, 1, '00:30')->withoutOverlapping();
Schedule::command('leave:complete')->dailyAt('00:40')->withoutOverlapping();

// Phase 3 attendance (T2, T4, T9): hourly, finalize the last 3 days whose punch window has CLOSED (night shifts
// included) and send absence / incomplete-day notices once. Catches up missed runs.
Schedule::command('attendance:finalize-days')->hourlyAt(50)->withoutOverlapping();

// Phase 4: inventory counts (open due counts, daily reminders, overdue → Administration).
Schedule::command('custody:process-counts')->dailyAt('07:00')->withoutOverlapping();

// Phase 5: overdue complaints (N/CF → the Admin & HR director, never the CEO; VC/OW → a reminder).
Schedule::command('complaints:process-overdue')->hourly()->withoutOverlapping();
