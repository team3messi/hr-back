<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC (Info residual, docs/security/audit-2026-11.md §8.3 #7 / §6.6 P-B11 row). Target:
 * tests/Security/Identity/. P-B11 redacted the subject keys of terminations, warnings and thank-you letters for viewers
 * without the hr role, but not those of `contract_renewal_case` rows: the system admin reads `employee_id` (whose
 * contract is being reviewed) and `new_contract_id` (it was renewed) in GET /audit-logs?subject_id=<case>.
 * SAFE behaviour: on contract_renewal_case audit rows, a viewer without the hr role sees `employee_id` and
 * `new_contract_id` as "[hidden]" (or absent), in old_values and new_values; HR sees them (guard).
 * Contract note: only these two keys are pinned (recommendation / decision are already hidden by the `recommendation` /
 * `decision` fragments; `status` is not pinned).
 * Tagged test FAILS today: both ids are returned verbatim to the system admin.
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Contracts\Enums\RenewalStatus;
use Modules\Contracts\Models\ContractRenewalCase;
use Modules\Employees\Models\Contract;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();

    $employeeId = $this->w->employee->employee_id;
    $contract = Contract::factory()->create(['employee_id' => $employeeId, 'starts_on' => '2025-12-01', 'ends_on' => '2026-11-30']);
    $this->case = ContractRenewalCase::query()->create([
        'contract_id' => $contract->id, 'employee_id' => $employeeId, 'ends_on' => '2026-11-30',
        'alerted_at' => now(), 'decision_due_on' => '2026-11-29', 'status' => RenewalStatus::AwaitingRecommendation,
    ]);
    $this->renewed = Contract::factory()->create(['employee_id' => $employeeId, 'starts_on' => '2026-12-01', 'ends_on' => '2027-11-30']);
    $this->case->update(['new_contract_id' => $this->renewed->id]);
});

function info83Rows($test, $viewer): array
{
    Sanctum::actingAs($viewer);
    $rows = $test->getJson("/api/v1/audit-logs?subject_id={$test->case->id}")->assertOk()->json('data');
    expect($rows)->not->toBeEmpty('setup: the renewal case was not audited');

    return $rows;
}

it('Info §8.3 #7: the system admin cannot read whose contract a renewal case is about, or its new contract', function () {
    $json = json_encode(info83Rows($this, $this->w->sysadmin)) ?: '';

    expect(str_contains($json, $this->w->employee->employee_id))->toBeFalse('renewal case employee_id visible to the system admin')
        ->and(str_contains($json, $this->renewed->id))->toBeFalse('renewal case new_contract_id visible to the system admin');
});

it('Info §8.3 #7 guard: HR still reads the renewal case ids', function () {
    $json = json_encode(info83Rows($this, $this->w->hr)) ?: '';

    expect(str_contains($json, $this->w->employee->employee_id))->toBeTrue()
        ->and(str_contains($json, $this->renewed->id))->toBeTrue();
});
