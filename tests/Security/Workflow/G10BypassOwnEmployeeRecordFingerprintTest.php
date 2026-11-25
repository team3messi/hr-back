<?php

declare(strict_types=1);

/*
 * BYPASS PROBE (re-verification, belongs in tests/Security/Workflow/). G-10 "edit its own employee record" is NOT fixed:
 * UpdateEmployeeRequest.php authorize only blocks sensitive EMAIL changes (diff), EmployeePolicy is unchanged. Worse,
 * setting one's own fingerprint_id fires the T8 auto-assign (Attendance/Providers/Registrars/ImportRegistrar.php:21-35):
 * every unmatched punch under that PIN becomes the HR member's own → a second route around the link / manual-punch block.
 * Safe: 403 (H-04: another HR member edits an HR member's record); the unmatched punch stays unmatched.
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

it('G-10 bypass: HR cannot edit its own employee record to adopt a PIN with unmatched punches', function () {
    lvSetup();
    $this->travelTo('2026-11-22 10:00:00');
    $self = lvEmployee();
    $self->update(['fingerprint_id' => null]);
    $punch = AttendancePunch::factory()->unmatched('777')->at('2026-11-22 07:55:00')->create();
    Sanctum::actingAs(userWithRoles([Role::Hr], employee: $self));

    $status = $this->patchJson("/api/v1/employees/{$self->id}", ['fingerprint_id' => '777'])->status();

    expect($status)->toBeIn([403, 422])
        ->and($punch->fresh()->employee_id)->toBeNull();
});
