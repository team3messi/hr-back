<?php

declare(strict_types=1);

namespace Modules\Clearance\Events;

/** A clearance was opened (dispatched after commit). Carries only the id. */
final readonly class ClearanceOpened
{
    public function __construct(public string $clearanceId) {}
}
