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
