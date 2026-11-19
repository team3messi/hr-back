<?php

declare(strict_types=1);

namespace Modules\Workflow\Services;

use Modules\Employees\Models\Employee;

/**
 * People who may not take a step of one request (E1, D3): earlier approvers of the instance (the user who
 * decided and the manager they acted for), the manager whose step was skipped by an on-behalf submission.
 * The requester is always excluded separately.
 */
final readonly class Exclusions
{
    /**
     * @param  list<string>  $userIds
     * @param  list<string>  $employeeIds
     */
    public function __construct(
        public array $userIds = [],
        public array $employeeIds = [],
    ) {}

    public function with(?string $userId, ?string $employeeId): self
    {
        return new self(
            array_values(array_unique(array_filter([...$this->userIds, $userId], is_string(...)))),
            array_values(array_unique(array_filter([...$this->employeeIds, $employeeId], is_string(...)))),
        );
    }

    public function excludesEmployee(Employee $employee): bool
    {
        return in_array($employee->id, $this->employeeIds, true)
            || ($employee->user !== null && in_array($employee->user->id, $this->userIds, true));
    }

    public function excludesUser(string $userId, ?string $employeeId): bool
    {
        return in_array($userId, $this->userIds, true)
            || ($employeeId !== null && in_array($employeeId, $this->employeeIds, true));
    }
}
