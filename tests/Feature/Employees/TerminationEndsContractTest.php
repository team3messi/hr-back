<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Modules\Employees\Actions\TerminateEmployee;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Models\Contract;
use Modules\Employees\Models\Employee;

/*
 * V51: ending an employee's service ends the contract in force on the termination date (open-ended or ending later);
 * a contract that already ended, or one starting after that date, is left as it is.
 */
it('ends the contracts in force on the termination date and leaves the others alone', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->travelTo('2026-11-25 10:00:00');
    $employee = Employee::factory()->create(['hire_date' => '2024-01-01']);
    $open = Contract::factory()->create(['employee_id' => $employee->id, 'type' => EmploymentType::permanent(), 'starts_on' => '2025-01-01', 'ends_on' => null]);
    $later = Contract::factory()->create(['employee_id' => $employee->id, 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
    $past = Contract::factory()->create(['employee_id' => $employee->id, 'starts_on' => '2024-01-01', 'ends_on' => '2024-12-31']);
    $future = Contract::factory()->create(['employee_id' => $employee->id, 'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31']);

    app(TerminateEmployee::class)->handle($employee, '2026-11-20', 'Resigned');

    expect($open->fresh()->ends_on->toDateString())->toBe('2026-11-20')
        ->and($later->fresh()->ends_on->toDateString())->toBe('2026-11-20')
        ->and($past->fresh()->ends_on->toDateString())->toBe('2024-12-31')
        ->and($future->fresh()->ends_on->toDateString())->toBe('2027-12-31');
});
