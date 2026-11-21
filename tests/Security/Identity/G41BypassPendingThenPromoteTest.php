<?php

declare(strict_types=1);

/*
 * BYPASS PROBE (re-verification of G-41 / decision (e)). Asserts the SAFE behaviour: FAILS while the bypass works.
 *
 * Scenario: HR calls PATCH /employees/{x} {email: attacker box} while X is still an ORDINARY account (allowed: G-41 flow,
 * the change stays pending). The CEO then grants X a sensitive role (hr) through PUT /users/{x}/roles. HR (who controls
 * the new address) uses the confirmation link afterwards: POST /auth/confirm-email {token} → the login email of what is
 * now a SENSITIVE account changes through an API-originated request, which decision (e) forbids ("server command only").
 * 72 h later a reset link hands the new hr account to HR. Same gap: a G-44 first-email request approved after the
 * account became sensitive.
 *
 * Why the fix misses it: the sensitivity check runs only when the change is REQUESTED
 * (Employees/Http/Requests/UpdateEmployeeRequest.php:35-38, Employees/Actions/UpdateEmployee.php:328-330).
 * EmailChange::confirm (Identity/Services/EmailChange.php:82-121) never re-checks the account's roles, and a sensitive
 * grant (Identity/Actions/SyncUserRoles.php:73-77) revokes tokens but does not cancel the pending email
 * (pending_email / pending_email_token_hash survive).
 * Safe: the confirmation is refused, or the grant cleared the pending change: the login email stays the old one.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Notifications\ConfirmEmailChange;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
});

function g41bConfirmToken(): ?string
{
    foreach (Notification::sentNotifications() as $byId) {
        foreach ($byId as $byClass) {
            foreach ($byClass as $sent) {
                foreach ($sent as $entry) {
                    if (($entry['notification'] ?? null) instanceof ConfirmEmailChange) {
                        return $entry['notification']->token;
                    }
                }
            }
        }
    }

    return null;
}

it('G-41 bypass: an API email change requested while ordinary cannot be confirmed after the account becomes sensitive', function () {
    $target = $this->w->opsWorker;
    $old = $target->email;

    Notification::fake();
    Sanctum::actingAs($this->w->hr);
    $this->patchJson("/api/v1/employees/{$target->employee_id}", ['email' => 'hr-controlled@evil.test'])->assertOk();
    $token = g41bConfirmToken();
    expect($token)->toBeString('setup: no confirmation link was sent to the new address');

    Sanctum::actingAs($this->w->ceo);
    $this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['employee', 'hr']])->assertOk();

    app('auth')->forgetGuards();
    $this->postJson('/api/v1/auth/confirm-email', ['token' => $token]);

    expect($target->fresh()->email)->toBe($old, 'G-41/(e): the email of a now-sensitive (hr) account changed through an API-originated request');
});
