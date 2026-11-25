<?php

declare(strict_types=1);

/*
 * BYPASS PROBE (re-verification, belongs in tests/Security/Workflow/). G-10 / H-04 linking unmatched punches to oneself.
 * Fix: LinkUnmatchedPunchesRequest.php:19-29 → OwnRecordGuard::isOwn compares the RAW employee_id with ===. The rule
 * ['uuid', Rule::exists('employees','id')] accepts strtoupper(own id); LinkUnmatchedPunches.php:37 finds the employee
 * (whereKey on uuid is case-insensitive), sets the HR member's own fingerprint_id and assigns the punches.
 * Chain: a back-dated/unmatched punch under a spare PIN (e.g. released from quarantine as "unmatched", which needs no
 * own-check, QuarantineRequest.php:33-35) → HR links that PIN to itself.
 * Safe: 403 (or 422); the punch stays unmatched and the HR member's fingerprint_id is unchanged.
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

it('G-10 bypass: HR cannot link unmatched punches to itself by upper-casing its own employee id', function () {
    lvSetup();
    $this->travelTo('2026-11-22 10:00:00');
    $self = lvEmployee();
    $self->update(['fingerprint_id' => null]);
    $punch = AttendancePunch::factory()->unmatched('555')->at('2026-11-22 07:55:00')->create();
    Sanctum::actingAs(userWithRoles([Role::Hr], employee: $self));

    $status = $this->postJson('/api/v1/attendance/unmatched-punches/link', ['fingerprint_id' => '555', 'employee_id' => strtoupper($self->id)])->status();

    expect($status)->toBeIn([403, 422])
        ->and($punch->fresh()->employee_id)->toBeNull()
        ->and($self->fresh()->fingerprint_id)->toBeNull();
});
