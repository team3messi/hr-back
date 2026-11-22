<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Modules\Contracts\Actions\ProcessContractRenewals;
use Modules\Contracts\Models\ContractRenewalCase;
use Modules\Shared\Enums\AuditAction;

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

it('audits each salary view by the decider, without the value, and never for HR', function () {
    Sanctum::actingAs($this->w->hr);
    $this->postJson($this->url.'/recommend', ['recommendation' => 'renew', 'proposed_salary' => '1650000'])->assertOk();
    $this->getJson($this->url)->assertOk()->assertJsonMissingPath('data.current_salary');

    Sanctum::actingAs($this->w->deputy);
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.current_salary', '1500000.00');
    $this->getJson($this->url)->assertOk();

    $rows = DB::table('audit_logs')->where('action', AuditAction::SalaryViewed->value)->get();
    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('actor_user_id')->unique()->all())->toBe([$this->w->deputy->id])
        ->and(json_encode($rows->all()))->not->toContain('1500000');
});
