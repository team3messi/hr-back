<?php

declare(strict_types=1);

use Database\Seeders\LeaveSetupSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;

require_once __DIR__.'/../Employees/Support/helpers.php';

/*
| Phase 9: list endpoints must not fail (500) for an account without an employee record (e.g. the system admin).
*/

beforeEach(function () {
    $this->seed([RolesAndPermissionsSeeder::class, LeaveSetupSeeder::class]);
});

it('lists handovers and leave requests for an account without an employee (empty, never a 500)', function () {
    // V20b: only the system admin may exist without an employee record.
    Sanctum::actingAs(tap(User::factory()->create())->assignRole(Role::SystemAdmin->value));

    $this->getJson('/api/v1/handovers')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/leave-requests')->assertOk()->assertJsonCount(0, 'data');
});
