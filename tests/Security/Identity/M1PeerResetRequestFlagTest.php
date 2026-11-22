<?php

declare(strict_types=1);

/*
 * SECURITY SPEC PROBE (Phase 10, F3 x M-1). Target: tests/Security/Identity/.
 *
 * Scenario: HR member A (CoreWorld::hr) asks for a temporary password for an ordinary account WITHOUT an email that
 * has logged in before -> 202, a pending two-person reset request (H-01). That request is visible only to its
 * requester and the CEO / Deputy CEO (ListPasswordResetRequests::handle, PasswordResetApproval::maySee): HR member B
 * (CoreWorld::admin, also `hr`) never sees it.
 *
 * Leak: UserAbilities::temporaryPasswordPossible() (src/Modules/Identity/Services/UserAbilities.php:57-60) turns
 * `abilities.temporary_password` false for B as soon as A's hidden request exists, and POST users/{id}/temporary-password
 * answers B with 422 `identity.reset_request_pending` (src/Modules/Identity/Actions/SubmitTwoPersonRequest.php:34-35,
 * lang/en/identity.php:48 "A reset request for this account is already waiting for the CEO or the Deputy CEO."),
 * naming the record B may not see.
 *
 * Safe behaviour (owner M-1 + general rule): EITHER the request is visible to B (then the flag may depend on it), OR
 * B's abilities are identical with and without the hidden request AND the endpoint answers 2xx / 404 / a generic 422
 * whose message does not mention a reset request.
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
    $employee = Employee::factory()->inDepartment($this->w->it)->create(['email' => null, 'employee_number' => 'NOMAIL-F3P']);
    $this->target = tap(User::factory()->forEmployee($employee)->create(['email' => null]))->assignRole('employee')->refresh();
    $this->target->forceFill(['last_login_at' => now()->subDay(), 'must_change_password' => false])->save();
});

it('F3/M-1: another HR member\'s hidden reset request does not change my temporary_password flag nor named in my refusal', function () {
    $peer = $this->w->admin; // HR member B
    Sanctum::actingAs($peer);
    $before = $this->getJson("/api/v1/users/{$this->target->id}")->assertOk()->json('data.abilities');
    expect($before['temporary_password'] ?? null)->toBeTrue('precondition: B may ask for a temporary password');

    Sanctum::actingAs($this->w->hr); // HR member A creates the two-person request
    $id = $this->postJson("/api/v1/users/{$this->target->id}/temporary-password")->assertStatus(202)->json('data.id');

    Sanctum::actingAs($peer);
    $listed = collect((array) $this->getJson('/api/v1/password-reset-requests')->assertOk()->json('data'))->pluck('id')->all();

    if (in_array($id, $listed, true)) {
        expect(true)->toBeTrue(); // the request is visible to B: the flag may depend on it

        return;
    }

    $after = $this->getJson("/api/v1/users/{$this->target->id}")->assertOk()->json('data.abilities');
    expect($after)->toBe($before, 'M-1: B\'s flags reveal a reset request B may not see');

    $response = $this->postJson("/api/v1/users/{$this->target->id}/temporary-password");
    $status = $response->status();
    expect($status === 404 || ($status >= 200 && $status < 300) || $status === 422)->toBeTrue("unexpected status {$status}");

    if ($status === 422) {
        $body = mb_strtolower((string) json_encode($response->json(), JSON_UNESCAPED_UNICODE));
        expect($body)->not->toContain('reset request')
            ->and($body)->not->toContain(mb_strtolower(__('identity.reset_request_pending')))
            ->and($body)->not->toContain(mb_strtolower(trans('identity.reset_request_pending', [], 'ar')))
            ->and($body)->not->toContain('طلب إعادة تعيين');
    }
});
