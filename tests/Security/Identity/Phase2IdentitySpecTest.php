<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC (Phase 2), Identity: G-15, G-22, H-20. Tagged tests FAIL on d2b4500.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Modules\Notifications\Notifications\EmailNotification;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
});

/*
 * G-15 (Med-Low). Scenario: the CEO calls POST /users/{deputy}/deactivate (or the Deputy disables the CEO). V9: every
 * sensitive account change notifies the CEO and the Deputy CEO; today the recipients are computed after the change
 * from ACTIVE seat holders, so only the actor is told and the person who lost the account never learns why.
 * Safe: the subject of the change receives the notice by email (even though the account is now disabled).
 */
it('G-15: the Deputy CEO is told by email when the CEO disables their account', function () {
    Notification::fake();
    Sanctum::actingAs($this->w->ceo);
    $this->postJson("/api/v1/users/{$this->w->deputy->id}/deactivate")->assertOk();

    expect(Notification::sent($this->w->deputy->fresh(), EmailNotification::class))->not->toBeEmpty('G-15: the disabled Deputy got no email notice');
});

it('G-15: the CEO is told by email when the Deputy CEO disables their account', function () {
    Notification::fake();
    Sanctum::actingAs($this->w->deputy);
    $this->postJson("/api/v1/users/{$this->w->ceo->id}/deactivate")->assertOk();

    expect(Notification::sent($this->w->ceo->fresh(), EmailNotification::class))->not->toBeEmpty('G-15: the disabled CEO got no email notice');
});

/*
 * G-22 (Low-Med). Scenario: an ordinary account is already in someone else's hands (G-03 / G-41: HR set its password);
 * the CEO then grants it hr (PUT /users/{id}/roles). Its existing tokens keep working with the new HR rights.
 * Safe: granting a sensitive role (ceo, deputy_ceo, hr, system_admin) revokes every token and refresh token of the
 * account, so the real owner must sign in again (via the emailed reset link).
 */
it('G-22: granting a sensitive role revokes the account\'s existing tokens', function () {
    $target = $this->w->opsWorker;
    $target->createToken('stolen-session');
    expect($target->tokens()->count())->toBe(1);

    Sanctum::actingAs($this->w->ceo);
    $this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['employee', 'hr']])->assertOk();

    expect($target->fresh()->tokens()->count())->toBe(0, 'G-22: the pre-existing session survived the hr grant');
});

/*
 * H-20 (decided: "Yes, as recommended"). G-41 B used deputy_ceo + system_admin on one account.
 * Safe: an executive seat role (ceo, deputy_ceo) can never be combined with system_admin → 422.
 */
it('H-20: the CEO cannot give the Deputy CEO the system_admin role', function () {
    Sanctum::actingAs($this->w->ceo);
    $this->putJson("/api/v1/users/{$this->w->deputy->id}/roles", ['roles' => ['employee', 'deputy_ceo', 'system_admin']])
        ->assertUnprocessable();
    expect($this->w->deputy->fresh()->hasRole('system_admin'))->toBeFalse();
});

it('H-20: a system admin cannot be given an executive seat', function () {
    $this->artisan('identity:revoke-role', ['email' => $this->w->deputy->email, 'role' => 'deputy_ceo'])->assertSuccessful();
    $sa = CoreWorld::user($this->w->ops, ['system_admin']);
    Sanctum::actingAs($this->w->ceo);

    $status = $this->putJson("/api/v1/users/{$sa->id}/roles", ['roles' => ['employee', 'system_admin', 'deputy_ceo']])->status();
    expect($status)->toBeIn([403, 422]);
});

/*
 * L-01 (lead decision): every account needs an email. Scenario: HR clears an employee's email (PATCH {email: null}),
 * which would push the account onto the weaker no-email reset path and then allow a "first email" of HR's choosing.
 * Safe: 422 with the validation key identity.account_email_required.
 */
it('L-01: clearing an account\'s email through PATCH /employees is refused', function () {
    Sanctum::actingAs($this->w->hr);
    $this->patchJson("/api/v1/employees/{$this->w->employee->employee_id}", ['email' => null])
        ->assertUnprocessable()->assertJsonValidationErrors('email');
    expect($this->w->employee->fresh()->email)->not->toBeNull();
});
