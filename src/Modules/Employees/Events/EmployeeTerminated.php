<?php

declare(strict_types=1);

namespace Modules\Employees\Events;

/** An employee was terminated (dispatched after commit). Leave cancels their pending / future leave (E6). */
final readonly class EmployeeTerminated
{
    public function __construct(
        public string $employeeId,
        /** Y-m-d */
        public string $terminatedAt,
    ) {}
}
