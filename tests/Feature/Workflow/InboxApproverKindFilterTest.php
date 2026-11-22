<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Tests\Feature\Workflow\Support\World;

beforeEach(function () {
    $this->travelTo('2026-11-19 10:00:00');
    $this->w = World::build();
    $this->instance = World::submit($this->w->employee); // manager step (a person), then the HR step (a role)
});

function inboxIds(string $query = ''): array
{
    return collect((array) test()->getJson('/api/v1/approvals/inbox'.$query)->assertOk()->json('data'))->pluck('step.id')->all();
}

it('narrows the inbox to person-assigned steps or to one role', function () {
    $managerStep = $this->instance->steps()->orderBy('position')->firstOrFail();
    Sanctum::actingAs(World::user($this->w->manager));
    expect(inboxIds('?approver_kind=person'))->toBe([$managerStep->id])
        ->and(inboxIds('?approver_kind=role:hr'))->toBe([]);

    World::engine()->approve($managerStep, World::user($this->w->manager));
    $hrStep = $this->instance->refresh()->steps()->where('status', 'pending')->firstOrFail();
    Sanctum::actingAs($this->w->hr);
    expect(inboxIds())->toBe([$hrStep->id])
        ->and(inboxIds('?approver_kind=role:hr'))->toBe([$hrStep->id])
        ->and(inboxIds('?approver_kind=role:ceo'))->toBe([])
        ->and(inboxIds('?approver_kind=person'))->toBe([]);
});

it('never widens the inbox: another role\'s steps stay hidden', function () {
    Sanctum::actingAs($this->w->ceo);

    expect(inboxIds('?approver_kind=role:hr'))->toBe([]);
});

it('refuses an unknown approver kind (422)', function () {
    Sanctum::actingAs($this->w->hr);

    $this->getJson('/api/v1/approvals/inbox?approver_kind=role:nobody')->assertUnprocessable();
    $this->getJson('/api/v1/approvals/inbox?approver_kind=anyone')->assertUnprocessable();
});
