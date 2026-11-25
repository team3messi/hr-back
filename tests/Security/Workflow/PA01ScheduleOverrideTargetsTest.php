<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC: P-A01 (Low-Med). Scenario: an HR member (schedules.manage) adds their own employee id
 * to a lenient schedule override (PATCH /schedule-overrides/{id} {employee_ids: [own id]}): their lateness and absences
 * for the period disappear (they feed lateness warnings). Targets are bulk-deleted and re-created and
 * ScheduleOverrideTarget is not Auditable, so no audit_logs row records who was added or removed.
 * Safe: (1) every target change writes an audit row naming the added / removed targets; (2) H-04: nobody targets
 * themselves (403/422). Tagged: FAIL on d2b4500.
 */

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Modules\Calendar\Models\ScheduleOverride;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Shared\Models\AuditLog;

require_once dirname(__DIR__, 2).'/Feature/Calendar/helpers.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->override = ScheduleOverride::factory()->create(['applies_to_everyone' => false]);
});

it('P-A01: changing a schedule override\'s targets is audited (who was added)', function () {
    $other = Employee::factory()->create();
    actingAsUser(userWithRoleList(Role::Hr));
    $before = AuditLog::query()->pluck('id')->all();

    $this->patchJson("/api/v1/schedule-overrides/{$this->override->id}", ['employee_ids' => [$other->id]])->assertOk();

    $rows = AuditLog::query()->whereNotIn('id', $before)->get();
    expect($rows->contains(fn (AuditLog $row): bool => str_contains(json_encode([$row->old_values, $row->new_values, $row->meta]) ?: '', $other->id)))
        ->toBeTrue('P-A01: no audit row names the employee added to the override');
});

it('P-A01 / H-04: an HR member cannot add themselves to a schedule override', function () {
    $hr = userWithRoleList(Role::Hr);
    actingAsUser($hr);

    $status = $this->patchJson("/api/v1/schedule-overrides/{$this->override->id}", ['employee_ids' => [$hr->employee_id]])->status();
    expect($status)->toBeIn([403, 422]);
});
