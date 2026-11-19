<?php

declare(strict_types=1);

namespace Modules\Calendar\Exceptions;

use DomainException;

/**
 * The calendar has no working day within the scanned period (every weekday is a weekend day, or
 * holidays cover every date). Raised instead of scanning forever.
 */
final class NoWorkingDayFound extends DomainException
{
    public static function allWeekend(): self
    {
        return new self('Every weekday is a weekend day: there are no working days.');
    }

    public static function afterScanning(int $days, string $lastDate): self
    {
        return new self(sprintf('No working day found in %d consecutive days (up to %s). Check the weekend setting and holidays.', $days, $lastDate));
    }
}
