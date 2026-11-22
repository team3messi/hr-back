<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

/* Owner (2026-11-22): the CEO / Deputy read-only account view (exactly the accounts they may act on). */

beforeEach(function () {
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
});

it('the Deputy sees the CEO\'s account in the reduced shape, and 404 for an ordinary one and for itself', function () {
    Sanctum::actingAs($this->w->deputy);

    $data = $this->getJson("/api/v1/users/{$this->w->ceo->id}")->assertOk()->json('data');
    expect(array_keys($data))->toEqualCanonicalizing(['id', 'abilities', 'view', 'email', 'is_active', 'last_login_at', 'roles'])
        ->and($data['view'])->toBe('executive')
        ->and($data['abilities']['deactivate'])->toBeTrue()
        ->and($data['abilities']['roles'])->toBeFalse();
    $this->getJson("/api/v1/users/{$this->w->employee->id}")->assertNotFound();
    $this->getJson("/api/v1/users/{$this->w->deputy->id}")->assertNotFound();
    $this->getJson('/api/v1/users')->assertForbidden();
});

it('an ordinary employee gets 404 for any account; HR keeps the full view', function () {
    Sanctum::actingAs($this->w->employee);
    $this->getJson("/api/v1/users/{$this->w->colleague->id}")->assertNotFound();

    Sanctum::actingAs($this->w->hr);
    expect($this->getJson("/api/v1/users/{$this->w->employee->id}")->assertOk()->json('data'))->toHaveKeys(['name', 'employee', 'must_change_password'])->and($this->getJson("/api/v1/users/{$this->w->employee->id}")->json('data.view'))->toBe('full');
});
