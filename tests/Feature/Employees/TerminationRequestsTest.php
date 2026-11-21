<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Actions\DecideTerminationRequest;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\EmployeeTerminationRequest;
use Modules\Identity\Events\ProtectedRolesChanged;
use Modules\Identity\Models\RefreshToken;
use Modules\Identity\Models\User;
use Modules\Identity\Services\AuthTokens;
use Modules\Shared\Models\AuditLog;

/*
| V19 (owner decision): HR submits the termination of a protected account holder (hr, system_admin, ceo, deputy_ceo)
| as a pending request; the CEO / Deputy CEO decides it (AccountAuthority); approval revokes every session.
*/

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->travelTo('2026-11-21 10:00:00');
    $this->hr = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']);
    $this->ceo = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'ceo']);
    $this->deputy = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'deputy_ceo']);
});

function trAccount(string ...$roles): User
{
    return tap(User::factory()->forEmployee()->create())->assignRole(['employee', ...$roles]);
}

function trSubmit(User $hr, User $target): string
{
    Sanctum::actingAs($hr);

    return test()->postJson("/api/v1/employees/{$target->employee_id}/terminate", ['terminated_at' => '2026-11-20', 'termination_reason' => 'SECRET REASON'])
        ->assertStatus(202)->assertJsonPath('data.status', 'pending')->json('data.id');
}

it('terminates ordinary employees directly, but only REQUESTS a protected one (202, nothing changes yet)', function () {
    $staff = trAccount();
    Sanctum::actingAs($this->hr);
    $this->postJson("/api/v1/employees/{$staff->employee_id}/terminate", ['terminated_at' => '2026-11-20', 'termination_reason' => 'x'])
        ->assertOk()->assertJsonPath('data.status', 'terminated');

    $hr2 = trAccount('hr');
    $id = trSubmit($this->hr, $hr2);

    expect($hr2->refresh()->is_active)->toBeTrue()
        ->and($hr2->employee()->firstOrFail()->status)->toBe(EmployeeStatus::Active)
        ->and(EmployeeTerminationRequest::query()->findOrFail($id)->requested_by_user_id)->toBe($this->hr->id);

    // One pending request per employee.
    $this->postJson("/api/v1/employees/{$hr2->employee_id}/terminate", ['terminated_at' => '2026-11-20', 'termination_reason' => 'x'])
        ->assertUnprocessable()->assertJsonPath('errors.employee.0', __('employees.termination_request_pending'));
});

it('notifies the CEO and the Deputy on submission (never the subject), the requester on the decision; no reason text', function () {
    $admin = trAccount('system_admin');
    $id = trSubmit($this->hr, $admin);

    expect($this->ceo->notifications()->where('type', 'employees.termination_requested')->count())->toBe(1)
        ->and($this->deputy->notifications()->where('type', 'employees.termination_requested')->count())->toBe(1)
        ->and($admin->notifications()->count())->toBe(0);

    Sanctum::actingAs($this->deputy);
    $this->postJson("/api/v1/termination-requests/{$id}/reject", ['note' => 'لا'])->assertOk()->assertJsonPath('data.status', 'rejected');

    expect($this->hr->notifications()->where('type', 'employees.termination_decided')->count())->toBe(1)
        ->and(json_encode(DB::table('notifications')->get()))->not->toContain('SECRET REASON');
});

it('approves a protected termination: the real termination runs and EVERY session is revoked', function () {
    $hr2 = trAccount('hr');
    $hr2->createToken('web');
    app(AuthTokens::class)->issue($hr2, null, null, null);
    DB::table('sessions')->insert(['id' => 'sess-1', 'user_id' => $hr2->id, 'payload' => 'x', 'last_activity' => now()->timestamp]);
    $id = trSubmit($this->hr, $hr2);

    Sanctum::actingAs($this->ceo);
    $this->postJson("/api/v1/termination-requests/{$id}/approve")->assertOk()
        ->assertJsonPath('data.status', 'approved')->assertJsonPath('data.decided_by_user_id', $this->ceo->id);

    $hr2->refresh();
    expect($hr2->is_active)->toBeFalse()
        ->and($hr2->employee()->firstOrFail()->status)->toBe(EmployeeStatus::Terminated)
        ->and($hr2->tokens()->count())->toBe(0)
        ->and(RefreshToken::query()->where('user_id', $hr2->id)->whereNull('revoked_at')->count())->toBe(0)
        ->and(DB::table('sessions')->where('user_id', $hr2->id)->count())->toBe(0);
});

it('the CEO\'s termination is decided by the Deputy only; the Deputy\'s by the CEO only; HR never decides', function () {
    $ceoId = trSubmit($this->hr, $this->ceo);
    $deputyId = trSubmit($this->hr, $this->deputy);

    Sanctum::actingAs($this->hr);
    $this->postJson("/api/v1/termination-requests/{$ceoId}/approve")->assertForbidden();

    // Never the subject: a request about yourself is invisible (404), not listed.
    Sanctum::actingAs($this->ceo);
    $this->postJson("/api/v1/termination-requests/{$ceoId}/approve")->assertNotFound();
    expect(collect($this->getJson('/api/v1/termination-requests')->assertOk()->json('data'))->pluck('id')->all())->toBe([$deputyId]);

    Sanctum::actingAs($this->deputy);
    $this->postJson("/api/v1/termination-requests/{$deputyId}/approve")->assertNotFound();
    $this->postJson("/api/v1/termination-requests/{$ceoId}/approve")->assertOk();
    expect($this->ceo->refresh()->is_active)->toBeFalse();

    // The action refuses too (a caller that skipped the request).
    expect(fn () => app(DecideTerminationRequest::class)->approve(EmployeeTerminationRequest::query()->findOrFail($deputyId), $this->deputy->refresh(), null))
        ->toThrow(AuthorizationException::class);
});

it('V20 end to end: the Deputy terminates the CEO → sessions gone → CEO decisions wait → the seat moves on the server', function () {
    $this->ceo->createToken('web');
    $ceoId = trSubmit($this->hr, $this->ceo);
    $deputyId = trSubmit($this->hr, $this->deputy); // needs the CEO

    Sanctum::actingAs($this->deputy);
    $this->postJson("/api/v1/termination-requests/{$ceoId}/approve")->assertOk(); // no last-CEO guard any more
    expect($this->ceo->refresh()->is_active)->toBeFalse()
        ->and($this->ceo->tokens()->count())->toBe(0);

    // The seat is VACANT: nobody decides the Deputy's termination in the CEO's place (no fallback, never the subject).
    foreach ([$this->hr, $this->deputy] as $actor) {
        expect(DecideTerminationRequest::mayDecide($actor->refresh(), EmployeeTerminationRequest::query()->with('employee.user')->findOrFail($deputyId)))->toBeFalse();
    }
    expect(DecideTerminationRequest::mayDecide($this->ceo->refresh(), EmployeeTerminationRequest::query()->with('employee.user')->findOrFail($deputyId)))->toBeFalse();

    // A new CEO can't be granted while the old holder still has the seat …
    $boss = tap(User::factory()->forEmployee()->create(['email' => 'boss@x.test']))->assignRole('employee');
    $this->artisan('identity:grant-role', ['email' => 'boss@x.test', 'role' => 'ceo'])->assertFailed();
    expect($boss->fresh()->hasRole('ceo'))->toBeFalse();

    // … until it is revoked on the server (audited); then the grant works and the new holder hears what waits.
    $this->artisan('identity:revoke-role', ['email' => $this->ceo->email, 'role' => 'ceo'])->assertSuccessful();
    $this->artisan('identity:grant-role', ['email' => 'boss@x.test', 'role' => 'ceo'])->assertSuccessful();

    $backlog = fn () => $boss->notifications()->where('type', 'employees.seat_backlog_terminations')->get();
    expect($backlog())->toHaveCount(1)
        ->and($backlog()->first()->data['params']['count'])->toBe(1)
        ->and(json_encode($backlog()))->not->toContain('SECRET');

    // Idempotent: the same seat assignment never notifies twice.
    ProtectedRolesChanged::dispatch($boss->id, ['ceo'], [], null);
    expect($backlog())->toHaveCount(1);

    // G-22: the grant rotated the password; the new CEO sets their own (via the emailed link) before acting.
    expect($boss->fresh()->must_change_password)->toBeTrue();
    $boss->refresh()->forceFill(['must_change_password' => false])->save();

    Sanctum::actingAs($boss->fresh());
    $this->postJson("/api/v1/termination-requests/{$deputyId}/approve")->assertOk();
});

it('rejects (note required) and lets only the requester cancel a pending request', function () {
    $hr2 = trAccount('hr');
    $hr3 = trAccount('hr');
    $id = trSubmit($this->hr, $hr2);

    Sanctum::actingAs($this->ceo);
    $this->postJson("/api/v1/termination-requests/{$id}/reject")->assertUnprocessable()->assertJsonValidationErrors('note');
    $this->postJson("/api/v1/termination-requests/{$id}/cancel")->assertForbidden();

    Sanctum::actingAs($hr3);
    $this->postJson("/api/v1/termination-requests/{$id}/cancel")->assertForbidden();

    Sanctum::actingAs($this->hr);
    $this->postJson("/api/v1/termination-requests/{$id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
    $this->postJson("/api/v1/termination-requests/{$id}/cancel")->assertUnprocessable();

    Sanctum::actingAs($this->ceo);
    $this->postJson("/api/v1/termination-requests/{$id}/approve")->assertUnprocessable()->assertJsonValidationErrors('request');
    expect($hr2->refresh()->is_active)->toBeTrue();

    // A new request is possible once the old one is closed.
    trSubmit($this->hr, $hr2);
});

it('serializes a double approval: the second decider finds it already decided', function () {
    $hr2 = trAccount('hr');
    $id = trSubmit($this->hr, $hr2);
    $stale = EmployeeTerminationRequest::query()->findOrFail($id); // both deciders loaded it while pending

    app(DecideTerminationRequest::class)->approve($stale, $this->ceo, null);
    expect(fn () => app(DecideTerminationRequest::class)->approve($stale, $this->deputy, null))->toThrow(ValidationException::class);
    expect(fn () => app(DecideTerminationRequest::class)->reject($stale, $this->deputy, 'x'))->toThrow(ValidationException::class);

    expect(EmployeeTerminationRequest::query()->findOrFail($id)->decided_by_user_id)->toBe($this->ceo->id);
});

it('lists requests to HR, the CEO and the Deputy only; audits every step without the texts', function () {
    $hr2 = trAccount('hr');
    $id = trSubmit($this->hr, $hr2);

    foreach ([trAccount(), trAccount('storekeeper'), tap(User::factory()->create())->assignRole('system_admin')] as $outsider) {
        Sanctum::actingAs($outsider);
        $this->getJson('/api/v1/termination-requests')->assertForbidden();
        $this->postJson("/api/v1/termination-requests/{$id}/approve")->assertNotFound();
    }

    Sanctum::actingAs($this->hr);
    $this->getJson('/api/v1/termination-requests?status=pending')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.employee.id', $hr2->employee_id)->assertJsonPath('data.0.requested_by.id', $this->hr->id);
    $this->getJson('/api/v1/termination-requests?status=approved')->assertOk()->assertJsonCount(0, 'data');

    Sanctum::actingAs($this->deputy);
    $this->postJson("/api/v1/termination-requests/{$id}/approve", ['note' => 'SECRET NOTE'])->assertOk();

    $entries = AuditLog::query()->where('subject_id', $id)->orderBy('occurred_at')->orderBy('id')->get();
    expect($entries->pluck('action')->map(fn ($a) => $a->value)->all())->toBe(['created', 'updated'])
        ->and($entries[0]->actor_user_id)->toBe($this->hr->id)
        ->and($entries[1]->actor_user_id)->toBe($this->deputy->id)
        ->and($entries[1]->new_values['status'] ?? null)->toBe('approved')
        ->and(json_encode($entries))->not->toContain('SECRET');
});
