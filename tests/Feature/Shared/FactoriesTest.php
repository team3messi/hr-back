<?php

declare(strict_types=1);

use Modules\Calendar\Models\Holiday;
use Modules\Calendar\Models\ScheduleAssignment;
use Modules\Calendar\Models\ScheduleOverride;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Documents\Models\EmployeeDocument;
use Modules\Employees\Models\Contract;
use Modules\Employees\Models\Employee;
use Modules\Employees\Models\EmployeeJobHistory;
use Modules\Identity\Models\User;

it('creates valid records with every factory (UUID v7 keys)', function (string $model) {
    $record = $model::factory()->create();

    expect($record->getKey())->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/');
})->with([
    User::class, Employee::class, EmployeeJobHistory::class, Contract::class, EmployeeDocument::class,
    WorkSchedule::class, ScheduleAssignment::class, ScheduleOverride::class, Holiday::class,
]);

it('creates an employee with only the required fields', function () {
    expect(Employee::factory()->minimal()->create()->exists)->toBeTrue();
});

it('links a user account to an employee with the same email', function () {
    $user = User::factory()->forEmployee()->create();

    expect($user->employee)->not->toBeNull()
        ->and($user->email)->toBe($user->employee->email);
});

it('creates a schedule with hours on the given weekdays', function () {
    $schedule = WorkSchedule::factory()->withHours('22:00', '06:00', [0, 1], crossesMidnight: true)->create();

    expect($schedule->versions->sole()->days)->toHaveCount(2)
        ->and($schedule->versions->sole()->days->every->crosses_midnight)->toBeTrue();
});
