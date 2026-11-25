<?php

declare(strict_types=1);

/*
 * Re-verification probes for the developer F6 / M-6 / proposed_salary fix (security review, 2026-11-22).
 * (a) notifications: the renewal "recommended" notice to the decider must not carry the proposed salary;
 * (b) the developer extension, pinned at the decided request: termination_reason and the approve/reject note refuse the
 * employee's salary figure (guard: passes today);
 * (Detector evasion — a zero-width space, a hyphen or words inside the figure — is accepted by the detector; reported
 * to the owner with the 7-format question, §9.7; not a test.)
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Contracts\Actions\ProcessContractRenewals;
use Modules\Contracts\Models\ContractRenewalCase;
use Modules\Identity\Enums\Role;

require_once dirname(__DIR__, 2).'/Feature/Requests/needs_helpers.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-12-01 06:00:00');
    $this->w = needsWorld();
    $this->ceo = moveUserToDepartment(userWithRoleList(Role::Ceo), $this->w->ops);
    Sanctum::actingAs($this->w->admin);
    $this->postJson("/api/v1/employees/{$this->w->employee->employee_id}/contracts", ['type' => 'fixed_term', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'salary' => '1500000.00'])->assertCreated();
    app(ProcessContractRenewals::class)->handle();
    $this->case = ContractRenewalCase::query()->firstOrFail();
    $this->url = "/api/v1/contract-renewals/{$this->case->id}";
});

it('F6 re-verify (a): no notification carries the proposed or current salary', function () {
    Sanctum::actingAs($this->w->hr);
    $this->postJson($this->url.'/recommend', ['recommendation' => 'renew', 'notes' => 'Good year', 'proposed_salary' => '1650000.00'])->assertOk();
    Sanctum::actingAs($this->w->deputy);
    $this->getJson($this->url)->assertOk();
    $this->postJson($this->url.'/decide', ['decision' => 'renew'])->assertOk();

    $all = DB::table('notifications')->get()->toJson().DB::table('jobs')->get()->toJson();
    expect(str_contains($all, '1650000'))->toBeFalse('the proposed salary reached a notification')
        ->and(str_contains($all, '1500000'))->toBeFalse('the current salary reached a notification');
});

it('F6 re-verify (b) guard: termination_reason refuses the employee\'s salary figure', function () {
    Sanctum::actingAs($this->w->hr);
    $this->postJson("/api/v1/employees/{$this->w->admin->employee_id}/contracts", ['type' => 'permanent', 'starts_on' => '2026-01-01', 'salary' => '2200000.00'])->assertCreated();
    $this->postJson("/api/v1/employees/{$this->w->admin->employee_id}/terminate", ['terminated_at' => '2026-12-01', 'termination_reason' => 'Paid 2,200,000 a month'])
        ->assertUnprocessable()->assertJsonValidationErrors('termination_reason');
});
