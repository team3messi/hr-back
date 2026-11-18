<?php

declare(strict_types=1);

namespace HR\Shared\Domain\Ports;

use DateTimeImmutable;

/**
 * The only source of "now" for the Domain and Application layers.
 *
 * Business rules never call time functions directly; they ask the Clock.
 * This keeps rules deterministic and lets tests freeze or move time.
 */
interface Clock
{
    public function now(): DateTimeImmutable;
}
