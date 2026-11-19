<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Calendar\Exceptions\NoWorkingDayFound;

it('renders NoWorkingDayFound as a 422 business error instead of a crash', function () {
    Route::middleware('api')->get('/api/v1/__no-working-day', fn () => throw NoWorkingDayFound::allWeekend());

    $this->getJson('/api/v1/__no-working-day', ['Accept-Language' => 'en'])
        ->assertStatus(422)
        ->assertJsonPath('code', 'no_working_day');
});
