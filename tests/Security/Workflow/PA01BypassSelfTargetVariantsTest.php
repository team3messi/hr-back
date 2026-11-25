<?php

declare(strict_types=1);

/*
 * BYPASS PROBE (re-verification, belongs in tests/Security/Workflow/). P-A01 / H-04 self-target on a schedule override.
 * Fix: SaveOverrideRequest.php:24-30 refuses only in_array($user->employee_id, RAW employee_ids, true).
 * (a) employee_ids = [strtoupper(own id)]: 'uuid' + Rule::exists accept it (case-insensitive), the strict in_array misses.
 * (b) department_ids = [own department]: targets the whole department, the HR member included; not checked at all.
 * Safe: 403/422 for both. ((b) is an interpretation of "nobody targets themselves"; the parent department / subtree
 * and applies_to_everyone=true are wider forms of the same thing, owner to rule.)
 */

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Modules\Calendar\Models\ScheduleOverride;
use Modules\Identity\Enums\Role;
use Modules\Organization\Models\Department;

require_once dirname(__DIR__, 2).'/Feature/Calendar/helpers.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->override = ScheduleOverride::factory()->create(['applies_to_everyone' => false]);
});

it('P-A01 bypass (a): an HR member cannot add themselves with an upper-cased employee id', function () {
    $hr = actingAsUser(userWithRoleList(Role::Hr));

    $status = $this->patchJson("/api/v1/schedule-overrides/{$this->override->id}", ['employee_ids' => [strtoupper((string) $hr->employee_id)]])->status();
    expect($status)->toBeIn([403, 422]);
});

it('P-A01 bypass (b): an HR member cannot target their own department', function () {
    $hr = userWithRoleList(Role::Hr);
    $department = Department::factory()->create();
    $hr->employee->update(['department_id' => $department->id]);
    actingAsUser($hr->refresh());

    $status = $this->patchJson("/api/v1/schedule-overrides/{$this->override->id}", ['department_ids' => [$department->id]])->status();
    expect($status)->toBeIn([403, 422]);
});
