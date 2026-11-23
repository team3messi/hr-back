<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

/* Owner (2026-11-22): the CEO / Deputy read-only account view (exactly the accounts they may act on). */

beforeEach(function () {
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
});

it('the Deputy sees the CEO\'s account in the executive shape, and (V24) every other account read-only, its own with no action', function () {
    Sanctum::actingAs($this->w->deputy);

    $data = $this->getJson("/api/v1/users/{$this->w->ceo->id}")->assertOk()->json('data');
    // V24: the executive view also names the account and its HR record (the same shape as the list rows).
    expect(array_keys($data))->toEqualCanonicalizing(['id', 'abilities', 'view', 'name', 'email', 'is_active', 'last_login_at', 'roles', 'employee'])
        ->and($data['view'])->toBe('executive')
        ->and($data['abilities']['deactivate'])->toBeTrue()
        ->and($data['abilities']['roles'])->toBeFalse();
    // V24: every listed account opens, read-only, in the same executive view; actions stay V6 / V7.
    $ordinary = $this->getJson("/api/v1/users/{$this->w->employee->id}")->assertOk()->json('data');
    expect($ordinary['view'])->toBe('executive')
        ->and($ordinary)->not->toHaveKey('must_change_password')
        ->and($ordinary['abilities']['roles'])->toBeFalse();
    $own = $this->getJson("/api/v1/users/{$this->w->deputy->id}")->assertOk()->json('data');
    expect(in_array(true, $own['abilities'], true))->toBeFalse('the Deputy may act on its own account');
    // V24: the account list is readable (read-only).
    $this->getJson('/api/v1/users')->assertOk()->assertJsonPath('data.0.view', 'executive');
});

it('an ordinary employee gets 404 for any account; HR keeps the full view', function () {
    Sanctum::actingAs($this->w->employee);
    $this->getJson("/api/v1/users/{$this->w->colleague->id}")->assertNotFound();

    Sanctum::actingAs($this->w->hr);
    expect($this->getJson("/api/v1/users/{$this->w->employee->id}")->assertOk()->json('data'))->toHaveKeys(['name', 'employee', 'must_change_password'])->and($this->getJson("/api/v1/users/{$this->w->employee->id}")->json('data.view'))->toBe('full');
});
