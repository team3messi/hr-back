<?php

declare(strict_types=1);

use HR\Shared\Domain\Ports\Clock;
use HR\Shared\Infrastructure\Clock\SystemClock;

it('binds the Clock port to the SystemClock adapter as a singleton', function () {
    expect(app(Clock::class))
        ->toBeInstanceOf(SystemClock::class)
        ->toBe(app(Clock::class));
});

it('reports time in the company timezone', function () {
    expect(app(Clock::class)->now()->getTimezone()->getName())->toBe('Asia/Baghdad');
});

it('can be frozen by feature tests', function () {
    $this->travelTo('2026-03-15 09:30:00');

    expect(app(Clock::class)->now()->format('Y-m-d H:i:s'))->toBe('2026-03-15 09:30:00');
});
