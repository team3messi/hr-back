<?php

declare(strict_types=1);

namespace Modules\Employees\Actions;

use Modules\Employees\Models\Employee;

/** W-4: an employee updates their own phone / address (audited by the Employee model; values hidden from non-HR, V11). */
final readonly class UpdateMyProfile
{
    /** @param  array{phone?: string|null, address?: string|null}  $changes */
    public function handle(Employee $employee, array $changes): Employee
    {
        if ($changes !== []) {
            $employee->update($changes);
        }

        return $employee;
    }
}
