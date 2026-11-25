<?php

declare(strict_types=1);

/*
 * BYPASS PROBE (re-verification, belongs in tests/Security/Workflow/). G-10 / H-04 manual punch for oneself.
 * Fix: StoreManualPunchRequest.php:26-31 → OwnRecordGuard::isOwn (Shared/Services/OwnRecordGuard.php:36-39) compares
 * $actor->employee_id === RAW input with ===. Str::isUuid and Rule::exists('employees','id') accept an UPPER-CASE uuid
 * (PostgreSQL uuid comparison is case-insensitive), so employee_id = strtoupper(own id) is "not own" → 201.
 * Safe: 403 (or 422) and no punch for the HR member.
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Identity\Enums\Role;

require_once dirname(__DIR__, 2).'/Feature/Leave/Support/helpers.php';
require_once dirname(__DIR__, 2).'/Feature/Employees/Support/helpers.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
});

it('G-10 bypass: HR cannot record a manual punch for itself by upper-casing its own employee id', function () {
    lvSetup();
    $this->travelTo('2026-11-22 10:00:00');
    $self = lvEmployee();
    Sanctum::actingAs(userWithRoles([Role::Hr], employee: $self));

    $status = $this->postJson('/api/v1/attendance/punches', ['employee_id' => strtoupper($self->id), 'punched_at' => '2026-11-22 08:00', 'reason' => 'Self'])->status();

    expect($status)->toBeIn([403, 422])
        ->and(AttendancePunch::query()->where('employee_id', $self->id)->count())->toBe(0);
});
