<?php

declare(strict_types=1);

use Database\Seeders\DatabaseSeeder;
use Modules\Calendar\Enums\AssignmentScope;
use Modules\Calendar\Models\ScheduleAssignment;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;

it('seeds the default company schedule: Saturday to Thursday, 08:00 to 16:00', function () {
    $this->seed(DatabaseSeeder::class);

    $assignment = ScheduleAssignment::query()->where('scope', AssignmentScope::Company)->sole();
    $days = $assignment->schedule->currentVersion->days;

    expect($days->pluck('weekday')->sort()->values()->all())->toBe([0, 1, 2, 3, 4, 6])
        ->and($days->every(fn ($d) => substr($d->starts_at, 0, 5) === '08:00' && substr($d->ends_at, 0, 5) === '16:00'))->toBeTrue();
});

it('creates the initial system_admin from config, usable at once (V36: no forced change)', function () {
    config(['hr.initial_admin' => ['name' => 'Admin', 'email' => 'root@company.test', 'password' => 'Initial123']]);

    $this->seed(DatabaseSeeder::class);

    $admin = User::query()->where('email', 'root@company.test')->sole();

    expect($admin->hasRole('system_admin'))->toBeTrue()
        ->and($admin->must_change_password)->toBeFalse()
        ->and($admin->employee_id)->toBeNull();
});

it('skips the initial admin when not configured', function () {
    config(['hr.initial_admin' => ['name' => 'Admin', 'email' => null, 'password' => null]]);

    $this->seed(DatabaseSeeder::class);

    expect(User::query()->count())->toBe(0);
});

it('is safe to run twice', function () {
    config(['hr.initial_admin' => ['name' => 'Admin', 'email' => 'root@company.test', 'password' => 'Initial123']]);

    $this->seed(DatabaseSeeder::class);
    $this->seed(DatabaseSeeder::class);

    expect(User::query()->count())->toBe(1)
        ->and(ScheduleAssignment::query()->count())->toBe(1);
});

it('never seeds demo data outside the local environment', function () {
    $this->seed(DatabaseSeeder::class);

    expect(Employee::query()->count())->toBe(0)
        ->and(Department::query()->count())->toBe(0);
});
