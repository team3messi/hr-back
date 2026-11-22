<?php

declare(strict_types=1);

namespace Modules\Clearance\Events;

/** A clearance certificate was issued and the clearance is complete (dispatched after commit). */
final readonly class ClearanceCompleted
{
    public function __construct(public string $clearanceId) {}
}
