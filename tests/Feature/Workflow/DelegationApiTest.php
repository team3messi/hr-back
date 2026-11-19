<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;
use Modules\Workflow\Models\Delegation;
use Tests\Feature\Workflow\Support\World;

beforeEach(function () {
    $this->travelTo('2026-11-19 10:00:00');
    $this->w = World::build();
    $this->delegate = World::employee($this->w->it);
});

function delegationPayload(string $delegateId, array $overrides = []): array
{
    return ['delegate_employee_id' => $delegateId, 'starts_on' => '2026-11-19', 'ends_on' => '2026-11-25', 'reason' => 'Travel', ...$overrides];
}

it('lets a manager delegate their approvals (audited)', function () {
    Sanctum::actingAs(World::user($this->w->manager));

    $this->postJson('/api/v1/delegations', delegationPayload($this->delegate->id))
        ->assertCreated()
        ->assertJsonPath('data.delegator.id', $this->w->manager->id)
        ->assertJsonPath('data.delegate.id', $this->delegate->id)
        ->assertJsonPath('data.starts_on', '2026-11-19')
        ->assertJsonPath('data.is_active', true)
        ->assertJsonPath('data.created_by.id', World::user($this->w->manager)->id);

    $entry = AuditLog::query()->where('action', AuditAction::DelegationCreated)->sole();
    expect($entry->subject_id)->toBe(Delegation::query()->sole()->id)
        ->and($entry->new_values)->toMatchArray(['delegate_employee_id' => $this->delegate->id, 'ends_on' => '2026-11-25']);
});

it('lets HR delegate for any manager, but not an employee for someone else', function () {
    Sanctum::actingAs($this->w->hr);
    $this->postJson('/api/v1/delegations', delegationPayload($this->delegate->id, ['delegator_employee_id' => $this->w->manager->id]))
        ->assertCreated()->assertJsonPath('data.delegator.id', $this->w->manager->id);

    Sanctum::actingAs(World::user($this->w->employee));
    $this->postJson('/api/v1/delegations', delegationPayload($this->delegate->id, ['delegator_employee_id' => $this->w->topManager->id]))
        ->assertForbidden();
});

it('refuses a delegator who manages no department', function () {
    Sanctum::actingAs(World::user($this->w->employee));

    $this->postJson('/api/v1/delegations', delegationPayload($this->delegate->id))
        ->assertUnprocessable()->assertJsonPath('errors.delegator_employee_id.0', __('workflow.delegator_not_manager'));
});

it('allows one delegation at a time (no overlapping dates)', function () {
    Sanctum::actingAs(World::user($this->w->manager));
    $this->postJson('/api/v1/delegations', delegationPayload($this->delegate->id))->assertCreated();

    $this->postJson('/api/v1/delegations', delegationPayload($this->delegate->id, ['starts_on' => '2026-11-25', 'ends_on' => '2026-11-30']))
        ->assertUnprocessable()->assertJsonPath('errors.starts_on.0', __('workflow.delegation_overlap'));

    $this->postJson('/api/v1/delegations', delegationPayload($this->delegate->id, ['starts_on' => '2026-11-26', 'ends_on' => '2026-11-30']))
        ->assertCreated();
});

it('validates the delegation', function (Closure $payload, string $error) {
    Sanctum::actingAs(World::user($this->w->manager));

    $this->postJson('/api/v1/delegations', $payload($this))->assertUnprocessable()->assertJsonValidationErrors($error);
})->with([
    'starts in the past' => [fn ($t) => delegationPayload($t->delegate->id, ['starts_on' => '2026-11-18']), 'starts_on'],
    'ends before it starts' => [fn ($t) => delegationPayload($t->delegate->id, ['ends_on' => '2026-11-18']), 'ends_on'],
    'delegate is the delegator' => [fn ($t) => delegationPayload($t->w->manager->id), 'delegate_employee_id'],
    'terminated delegate' => [fn ($t) => delegationPayload(Employee::factory()->terminated()->create()->id), 'delegate_employee_id'],
    'unknown delegate' => [fn ($t) => delegationPayload('019a0000-0000-7000-8000-000000000000'), 'delegate_employee_id'],
    'missing dates' => [fn ($t) => ['delegate_employee_id' => $t->delegate->id], 'starts_on'],
]);

it('lets the delegator or HR revoke (audited), not others; not twice nor after it ended', function () {
    $delegation = Delegation::query()->create([
        'delegator_employee_id' => $this->w->manager->id, 'delegate_employee_id' => $this->delegate->id,
        'starts_on' => '2026-11-19', 'ends_on' => '2026-11-25',
    ]);
    $uri = "/api/v1/delegations/{$delegation->id}/revoke";

    Sanctum::actingAs(World::user($this->delegate));
    $this->postJson($uri)->assertForbidden();

    Sanctum::actingAs(World::user($this->w->manager));
    $this->postJson($uri)->assertOk()->assertJsonPath('data.is_active', false)
        ->assertJsonPath('data.revoked_by.id', World::user($this->w->manager)->id);
    $this->postJson($uri)->assertUnprocessable()->assertJsonPath('errors.delegation.0', __('workflow.delegation_not_revocable'));

    expect(AuditLog::query()->where('action', AuditAction::DelegationRevoked)->sole()->subject_id)->toBe($delegation->id);

    $ended = Delegation::query()->create([
        'delegator_employee_id' => $this->w->topManager->id, 'delegate_employee_id' => $this->delegate->id,
        'starts_on' => '2026-11-10', 'ends_on' => '2026-11-18',
    ]);
    Sanctum::actingAs($this->w->hr);
    $this->postJson("/api/v1/delegations/{$ended->id}/revoke")->assertUnprocessable();
});

it('lists all delegations for HR and only their own for others, with filters', function () {
    $mine = Delegation::query()->create([
        'delegator_employee_id' => $this->w->manager->id, 'delegate_employee_id' => $this->delegate->id,
        'starts_on' => '2026-11-19', 'ends_on' => '2026-11-25',
    ]);
    $other = Delegation::query()->create([
        'delegator_employee_id' => $this->w->topManager->id, 'delegate_employee_id' => $this->w->employee->id,
        'starts_on' => '2026-12-01', 'ends_on' => '2026-12-05',
    ]);
    Delegation::query()->create([
        'delegator_employee_id' => $this->w->topManager->id, 'delegate_employee_id' => $this->w->employee->id,
        'starts_on' => '2026-11-20', 'ends_on' => '2026-11-21', 'revoked_at' => now(),
    ]);

    Sanctum::actingAs($this->w->hr);
    $this->getJson('/api/v1/delegations')->assertOk()->assertJsonCount(2, 'data');
    $this->getJson('/api/v1/delegations?include_revoked=1')->assertOk()->assertJsonCount(3, 'data');
    $this->getJson('/api/v1/delegations?active_on=2026-12-02')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $other->id);
    $this->getJson("/api/v1/delegations?delegator_employee_id={$this->w->manager->id}")->assertOk()->assertJsonPath('data.0.id', $mine->id);

    Sanctum::actingAs(World::user($this->delegate)); // delegate of $mine only
    $this->getJson('/api/v1/delegations')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $mine->id);

    Sanctum::actingAs(World::user($this->w->manager)); // delegator of $mine only
    $this->getJson('/api/v1/delegations')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $mine->id);
});
