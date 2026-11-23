<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Modules\Contracts\Actions\ProcessContractRenewals;
use Modules\Contracts\Models\ContractRenewalCase;
use Modules\Shared\Enums\AuditAction;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

require_once dirname(__DIR__).'/Requests/w3_needs_helpers.php';

/* M-6 on renewal cases: proposed_salary for HR / the waiting decider; notes never carry a salary figure. */

beforeEach(function () {
    $this->travelTo('2026-12-01 06:00:00');
    $this->w = w3NeedsWorld();
    Sanctum::actingAs($this->w->admin);
    $this->postJson("/api/v1/employees/{$this->w->employee->employee_id}/contracts", [
        'type' => 'fixed_term', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'salary' => '1500000.00',
    ])->assertCreated();
    app(ProcessContractRenewals::class)->handle();
    $this->url = '/api/v1/contract-renewals/'.ContractRenewalCase::query()->firstOrFail()->id;
});

it('refuses the proposed figure in the notes and in a later decision note', function () {
    Sanctum::actingAs($this->w->hr);
    $this->postJson($this->url.'/recommend', ['recommendation' => 'renew', 'proposed_salary' => '1650000', 'notes' => 'Raise to 1,650,000'])
        ->assertUnprocessable()->assertJsonValidationErrors('notes');
    $this->postJson($this->url.'/recommend', ['recommendation' => 'renew', 'proposed_salary' => '1650000', 'notes' => 'Good year'])
        ->assertOk()->assertJsonPath('data.proposed_salary', '1650000.00')->assertJsonMissingPath('data.current_salary');

    Sanctum::actingAs($this->w->deputy);
    $this->postJson($this->url.'/decide', ['decision' => 'renew', 'note' => 'OK at 1650000'])->assertUnprocessable()->assertJsonValidationErrors('note');
});

it('audits each salary view by the decider and (RN-1) by HR with view_financial, without the value', function () {
    Sanctum::actingAs($this->w->hr);
    $this->postJson($this->url.'/recommend', ['recommendation' => 'renew', 'proposed_salary' => '1650000'])->assertOk()
        ->assertJsonMissingPath('data.current_salary'); // the recommend answer never carries it
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.current_salary', '1500000.00');

    Sanctum::actingAs($this->w->deputy);
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.current_salary', '1500000.00');
    $this->getJson($this->url)->assertOk();

    $rows = DB::table('audit_logs')->where('action', AuditAction::SalaryViewed->value)->get();
    expect($rows)->toHaveCount(3)
        ->and($rows->pluck('actor_user_id')->unique()->sort()->values()->all())->toBe(collect([$this->w->hr->id, $this->w->deputy->id])->sort()->values()->all())
        ->and(json_encode($rows->all()))->not->toContain('1500000');
});

it('RN-1: a renewals preparer without view_financial never gets the current salary', function () {
    Role::findByName('hr', 'web')->revokePermissionTo('employees.view_financial');
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Sanctum::actingAs($this->w->hr->fresh());

    $this->getJson($this->url)->assertOk()->assertJsonMissingPath('data.current_salary');
    expect(DB::table('audit_logs')->where('action', AuditAction::SalaryViewed->value)->count())->toBe(0);
});
