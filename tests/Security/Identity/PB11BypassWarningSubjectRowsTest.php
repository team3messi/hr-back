<?php

declare(strict_types=1);

/*
 * BYPASS PROBE (re-verification of P-B11). Asserts the SAFE behaviour: FAILS while the bypass works.
 *
 * Scenario A: the fix hides document_type_id on EmployeeDocument rows, but the Warning model is itself Auditable
 * (Letters/Models/Warning.php:71, morph alias "warning"). The system admin calls GET /audit-logs?subject_type=warning
 * (or subject_id=<warning>) and reads new_values.employee_id (Created row) and status: "approved" / number "WR-…"
 * (Updated rows): "employee X was warned", the very fact P-B11 hides. Only 'level' / 'decision' / free text are redacted.
 * Scenario B: on a protected-account termination request the fix hides status / terminated_at / decided_at, but
 * new_values.employee_id of the Created row still names who is being let go.
 *
 * Why the fix misses it: Shared/Http/Resources/AuditLogResource.php:96-133 adds system document types and a
 * termination-request key list (status, terminated_at, decided_at) only; employee_id and the warning subject type
 * are untouched, and ListAuditLogs (Shared/Actions/ListAuditLogs.php:24-27) lets the system admin filter any
 * non-complaint subject_type.
 * Safe: for viewers without hr, these rows do not reveal which employee the warning / termination concerns, nor the
 * warning's outcome.
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\EmployeeTerminationRequest;
use Modules\Letters\Enums\WarningSource;
use Modules\Letters\Enums\WarningStatus;
use Modules\Letters\Models\Warning;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
});

it('P-B11 bypass A: the system admin cannot learn from warning audit rows which employee was warned', function () {
    $employeeId = $this->w->employee->employee_id;
    $warning = Warning::query()->create([
        'employee_id' => $employeeId,
        'source' => WarningSource::Hr,
        'created_by_user_id' => $this->w->hr->id,
        'incident_date' => '2026-11-20',
        'description' => 'Repeated lateness',
        'status' => WarningStatus::Recommended,
    ]);
    $warning->update(['status' => WarningStatus::Approved, 'number' => 'WR-2026-0001']);

    Sanctum::actingAs($this->w->sysadmin);
    $rows = collect($this->getJson('/api/v1/audit-logs?subject_type=warning')->assertOk()->json('data'))
        ->where('subject_id', $warning->id);
    expect($rows)->not->toBeEmpty('setup: the warning was not audited');

    $json = json_encode($rows->values()->all()) ?: '';
    expect(str_contains($json, $employeeId))->toBeFalse('P-B11: the warned employee id is visible to the system admin')
        ->and(str_contains($json, '"approved"'))->toBeFalse('P-B11: the warning outcome (status approved) is visible to the system admin');
});

it('P-B11 bypass B: the system admin cannot tell whose termination is requested', function () {
    Sanctum::actingAs($this->w->hr);
    $this->postJson("/api/v1/employees/{$this->w->admin->employee_id}/terminate", ['terminated_at' => '2026-11-22', 'termination_reason' => 'Restructuring'])
        ->assertStatus(202);
    $request = EmployeeTerminationRequest::query()->sole();

    Sanctum::actingAs($this->w->sysadmin);
    $rows = collect($this->getJson("/api/v1/audit-logs?subject_id={$request->id}")->assertOk()->json('data'));
    expect($rows)->not->toBeEmpty('setup: the termination request was not audited');

    expect(str_contains(json_encode($rows->all()) ?: '', (string) $this->w->admin->employee_id))
        ->toBeFalse('P-B11: the employee being terminated is identifiable by the system admin');
});
