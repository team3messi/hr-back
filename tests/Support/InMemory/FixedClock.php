<?php

declare(strict_types=1);

namespace Tests\Support\InMemory;

use DateTimeImmutable;
use DateTimeZone;
use HR\Shared\Domain\Ports\Clock;

/**
 * In-memory Clock for unit tests: time stands still until the test moves it.
 */
final class FixedClock implements Clock
{
    private DateTimeImmutable $now;

    public function __construct(string $at = '2026-01-04 08:00:00', string $timezone = 'Asia/Baghdad')
    {
        $this->now = new DateTimeImmutable($at, new DateTimeZone($timezone));
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    public function setTo(string $at): void
    {
        $this->now = new DateTimeImmutable($at, $this->now->getTimezone());
    }

    public function advance(string $interval): void
    {
        $this->now = $this->now->modify($interval);
    }
}
