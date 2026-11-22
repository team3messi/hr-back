<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC (Phase 10, §7 Low items). Target: tests/Security/Workflow/.
 * G-27: `delegations.manage` lets HR make ITSELF any manager's delegate and then take that manager's first-stage
 * decisions (logged and sensitive, but no second person). Current code: Workflow/Policies/DelegationPolicy.php create()
 * allows any delegator for delegations.manage; StoreDelegationRequest only refuses delegate = delegator.
 * SAFE BEHAVIOUR (H-04 "nobody appoints themselves", as for G-07 manager self-appointment): a delegation created for
 * ANOTHER manager (delegator ≠ the actor) whose delegate is the actor's own employee record is refused (403 or 422),
 * also with an upper-case id (G-47). A manager naming their own delegate, and HR naming a third person, keep working.
 * Tagged tests FAIL today (201); the guard passes.
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Workflow\Models\Delegation;
use Tests\Feature\Workflow\Support\World;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-19 10:00:00');
    $this->w = World::build();
});

function g27Payload(string $delegateId, string $delegatorId): array
{
    return ['delegator_employee_id' => $delegatorId, 'delegate_employee_id' => $delegateId, 'starts_on' => '2026-11-19', 'ends_on' => '2026-11-25', 'reason' => 'Travel'];
}

it('G-27: HR cannot make itself the delegate of another manager', function (bool $upper) {
    Sanctum::actingAs($this->w->hr);
    $self = $upper ? strtoupper($this->w->hr->employee_id) : $this->w->hr->employee_id;

    $status = $this->postJson('/api/v1/delegations', g27Payload($self, $this->w->manager->id))->status();

    expect($status)->toBeIn([403, 422], "G-27: HR appointed itself the manager's delegate ({$status})")
        ->and(Delegation::query()->where('delegate_employee_id', $this->w->hr->employee_id)->exists())->toBeFalse();
})->with(['canonical id' => [false], 'upper-case id' => [true]]);

it('G-27 guard: HR still names a third person as a manager\'s delegate', function () {
    Sanctum::actingAs($this->w->hr);
    $delegate = World::employee($this->w->it);

    $this->postJson('/api/v1/delegations', g27Payload($delegate->id, $this->w->manager->id))
        ->assertCreated()->assertJsonPath('data.delegate.id', $delegate->id);
});
