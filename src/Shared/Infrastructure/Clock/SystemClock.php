<?php

declare(strict_types=1);

namespace HR\Shared\Infrastructure\Clock;

use DateTimeImmutable;
use HR\Shared\Domain\Ports\Clock;
use Illuminate\Support\Facades\Date;

/**
 * Production Clock adapter.
 *
 * Goes through Laravel's Date facade so feature tests can freeze time with
 * `$this->travelTo(...)` / `Date::setTestNow(...)`. Uses the app timezone (Asia/Baghdad).
 */
final class SystemClock implements Clock
{
    public function now(): DateTimeImmutable
    {
        return Date::now()->toDateTimeImmutable();
    }
}
