<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Modules\Identity\Enums\Role;

require_once dirname(__DIR__).'/Leave/Support/helpers.php';

/*
 * G-10 / H-04: a refusal because the record is the caller's own still answers 403, now with the reason and the code
 * own_record (in the request language), so HR knows someone else has to do it. Other refusals keep the generic text.
 */
beforeEach(function () {
    lvSetup();
    $this->travelTo('2026-11-19 10:00:00');
});

it('says why when HR adjusts its own leave balance', function () {
    $self = lvEmployee();
    Sanctum::actingAs(userWithRoles([Role::Hr], employee: $self));

    $this->withHeader('Accept-Language', 'ar')
        ->postJson("/api/v1/employees/{$self->id}/leave-balances/adjustments", [
            'leave_type_id' => lvType('annual')->id, 'amount' => 30, 'reason' => 'Self-grant',
        ])
        ->assertForbidden()
        ->assertJsonPath('code', 'own_record')
        ->assertJsonPath('message', __('http.own_record', [], 'ar'));
});

it('says why when HR records a manual punch for itself, in English too', function () {
    $self = lvEmployee();
    Sanctum::actingAs(userWithRoles([Role::Hr], employee: $self));

    $this->withHeader('Accept-Language', 'en')
        ->postJson('/api/v1/attendance/punches', ['employee_id' => $self->id, 'punched_at' => '2026-11-19 08:00', 'reason' => 'Self'])
        ->assertForbidden()
        ->assertJsonPath('code', 'own_record')
        ->assertJsonPath('message', __('http.own_record', [], 'en'));
});

it('keeps the generic refusal when it is not about the caller own record', function () {
    $other = lvEmployee();
    Sanctum::actingAs(userWithRoles([Role::Ceo], employee: lvEmployee())); // sees the record, may not adjust it

    $this->postJson("/api/v1/employees/{$other->id}/leave-balances/adjustments", [
        'leave_type_id' => lvType('annual')->id, 'amount' => 3, 'reason' => 'x',
    ])
        ->assertForbidden()
        ->assertJsonMissingPath('code');
});

it('lets HR adjust someone else as before', function () {
    $other = lvEmployee();
    Sanctum::actingAs(userWithRoles([Role::Hr], employee: lvEmployee()));

    $this->postJson("/api/v1/employees/{$other->id}/leave-balances/adjustments", [
        'leave_type_id' => lvType('annual')->id, 'amount' => 3, 'reason' => 'Correction',
    ])->assertCreated();
});
