<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC: H-04 remainder (owner: "Block. An HR member's own records are changed by another HR
 * member; if there is none, by the CEO or Deputy."). Written from docs/security/audit-2026-11.md §4 / §6.3 only.
 * Scenarios (d2b4500): an HR member (contracts.manage / employees.manage / custody.write_off) extends their OWN
 * contract, edits their own job / department / hire date, or writes off the custody they hold.
 * Safe: 403 for their own records; another active HR member may; with no other active HR member, the CEO or Deputy may.
 * Tagged tests FAIL on d2b4500; untagged guards pass.
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Contract;
use Modules\Organization\Models\Department;
use Modules\Organization\Models\JobTitle;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

require_once dirname(__DIR__, 2).'/Feature/Custody/CustodyFixtures.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build(); // hr and admin both hold the hr role
    $this->contract = Contract::factory()->create(['employee_id' => $this->w->hr->employee_id]);
});

it('H-04: an HR member cannot add, change or delete their own contract', function () {
    Sanctum::actingAs($this->w->hr);

    $this->postJson("/api/v1/employees/{$this->w->hr->employee_id}/contracts", ['type' => 'permanent', 'starts_on' => '2026-12-01'])->assertForbidden();
    $this->patchJson("/api/v1/contracts/{$this->contract->id}", ['ends_on' => '2036-12-31'])->assertForbidden();
    $this->deleteJson("/api/v1/contracts/{$this->contract->id}")->assertForbidden();
    expect(Contract::query()->whereKey($this->contract->id)->exists())->toBeTrue();
});

it('H-04: an HR member cannot change their own job, department or hire date', function (string $field) {
    $value = match ($field) {
        'job_title_id' => JobTitle::factory()->create()->id,
        'department_id' => Department::factory()->create()->id,
        'hire_date' => '2015-01-01',
    };
    Sanctum::actingAs($this->w->hr);

    $this->patchJson("/api/v1/employees/{$this->w->hr->employee_id}", [$field => $value])->assertForbidden();
})->with(['job_title_id', 'department_id', 'hire_date']);

it('H-04: an HR member cannot write off custody they hold', function () {
    $record = makeCustody($this->w->hr->employee, '2');
    Sanctum::actingAs($this->w->hr);

    $this->postJson("/api/v1/custody/{$record->id}/write-off", ['quantity' => '1', 'reason' => 'lost'])->assertForbidden();
});

it('H-04: with no other active HR member, the CEO may change an HR member\'s contract', function () {
    $this->w->admin->update(['is_active' => false]); // the only other HR member
    Sanctum::actingAs($this->w->ceo);

    $this->patchJson("/api/v1/contracts/{$this->contract->id}", ['notes' => 'Renewed by the CEO'])->assertOk();
});

it('H-04 guard: another HR member may change an HR member\'s contract', function () {
    Sanctum::actingAs($this->w->admin);

    $this->patchJson("/api/v1/contracts/{$this->contract->id}", ['notes' => 'Checked'])->assertOk();
});
