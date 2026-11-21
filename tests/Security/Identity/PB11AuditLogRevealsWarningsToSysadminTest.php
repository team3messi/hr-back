<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC (Phase 2). P-B11 (Low-Med). V11: the system admin sees who / what / when, never private values.
 * Scenario A: HR informs an employee of a warning → the letter is archived as an EmployeeDocument (Auditable). The system
 * admin calls GET /audit-logs?subject_id=<doc> and reads new_values.document_type_id, then GET /document-types resolves
 * it to "Warning": "employee X was warned on D". Same for thank-you and contract letters.
 * Scenario B: HR submits the termination of an HR member (V19 request); the system admin reads status / terminated_at.
 * Safe: those values are "[hidden]" for viewers without the hr role. Tagged: FAIL on d2b4500.
 */

use Database\Seeders\HrContentSeeder;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Documents\Models\EmployeeDocument;
use Modules\Employees\Models\EmployeeTerminationRequest;
use Modules\Letters\Services\LetterDocuments;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
    $this->seed(HrContentSeeder::class);
});

it('P-B11 A: the system admin cannot tell from the audit log that a document is a warning letter', function () {
    $warningType = app(LetterDocuments::class)->typeId(LetterDocuments::WARNING);
    $doc = EmployeeDocument::factory()->create(['employee_id' => $this->w->employee->employee_id, 'document_type_id' => $warningType]);

    Sanctum::actingAs($this->w->sysadmin);
    $rows = collect($this->getJson("/api/v1/audit-logs?subject_id={$doc->id}")->assertOk()->json('data'));
    expect($rows)->not->toBeEmpty('setup: the document creation was not audited');

    expect(str_contains(json_encode($rows->all()) ?: '', $warningType))->toBeFalse('P-B11: the warning document type id is visible to the system admin');
});

it('P-B11 B: the system admin cannot read the status or date of a protected-account termination request', function () {
    Sanctum::actingAs($this->w->hr);
    $this->postJson("/api/v1/employees/{$this->w->admin->employee_id}/terminate", ['terminated_at' => '2026-11-22', 'termination_reason' => 'Restructuring'])
        ->assertStatus(202);
    $request = EmployeeTerminationRequest::query()->sole();

    Sanctum::actingAs($this->w->sysadmin);
    $rows = collect($this->getJson("/api/v1/audit-logs?subject_id={$request->id}")->assertOk()->json('data'));
    expect($rows)->not->toBeEmpty('setup: the termination request was not audited');

    foreach ($rows as $row) {
        foreach (['status', 'terminated_at'] as $key) {
            $value = $row['new_values'][$key] ?? null;
            expect($value === null || $value === '[hidden]')->toBeTrue("P-B11: {$key} = ".json_encode($value).' visible to the system admin');
        }
    }
});
