<?php

declare(strict_types=1);

namespace Modules\Clearance\Listeners;

use Modules\Clearance\Services\ClearanceItems;
use Modules\Employees\Events\EmployeeTerminated;

/**
 * EmployeeTerminated (after commit; a protected termination only once the CEO / the Deputy approved it, V19) →
 * the clearance opens with a pending item per open personal custody.
 */
final readonly class ClearanceTerminationListener
{
    public function __construct(private ClearanceItems $items) {}

    public function handle(EmployeeTerminated $event): void
    {
        $this->items->open($event->employeeId);
    }
}
