<?php

declare(strict_types=1);

namespace Modules\Workflow\Services;

use Modules\Employees\Models\Employee;

/** Result of approver resolution: a manager (with the department they were found in) or a role. */
final readonly class Assignment
{
    private function __construct(
        public ?Employee $employee,
        public ?string $departmentId,
        public ?string $role,
        public ?string $reason,
    ) {}

    public static function manager(Employee $employee, string $departmentId): self
    {
        return new self($employee, $departmentId, null, null);
    }

    /** @param  string|null  $reason  why the step went to this role instead of its own (e.g. no_eligible_approver) */
    public static function role(string $role, ?string $reason = null): self
    {
        return new self(null, null, $role, $reason);
    }
}
