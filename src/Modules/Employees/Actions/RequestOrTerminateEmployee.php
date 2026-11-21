<?php

declare(strict_types=1);

namespace Modules\Employees\Actions;

use Modules\Employees\Models\Employee;
use Modules\Employees\Models\EmployeeTerminationRequest;
use Modules\Identity\Models\User;
use Modules\Identity\Services\AccountAuthority;

/**
 * V19: POST employees/{id}/terminate. An employee whose account holds a protected role (hr, system_admin, ceo,
 * deputy_ceo) gets a PENDING request for the CEO / Deputy CEO; ordinary employees are terminated directly as before.
 */
final readonly class RequestOrTerminateEmployee
{
    public function __construct(private TerminateEmployee $terminate, private SubmitTerminationRequest $submit) {}

    public function handle(Employee $employee, string $terminatedAt, string $reason, User $actor): Employee|EmployeeTerminationRequest
    {
        $account = $employee->user;

        if ($account instanceof User && AccountAuthority::sensitiveRequirement($account) !== null) {
            return $this->submit->handle($employee, $terminatedAt, $reason, $actor);
        }

        return $this->terminate->handle($employee, $terminatedAt, $reason, $actor);
    }
}
