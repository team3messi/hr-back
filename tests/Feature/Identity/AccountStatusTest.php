<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Identity\Events\AccountStatusChanged;
use Modules\Identity\Models\RefreshToken;
use Modules\Identity\Models\User;
use Modules\Identity\Services\AuthTokens;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;

/*
| GET users/{user}, POST users/{user}/deactivate | activate.
*/

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->admin = tap(User::factory()->create())->assignRole('system_admin');
    $this->hr = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']);
    $this->ceo = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'ceo']);
    $this->deputy = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'deputy_ceo']);
    $this->staff = tap(User::factory()->forEmployee()->create())->assignRole('employee');
});

function asUser(User $user): void
{
    Sanctum::actingAs($user);
}

it('shows one account to roles.manage and accounts.manage holders only', function () {
    asUser($this->hr);
    $this->getJson("/api/v1/users/{$this->staff->id}")->assertOk()
        ->assertJsonPath('data.id', $this->staff->id)->assertJsonPath('data.roles', ['employee']);

    asUser($this->admin);
    $this->getJson("/api/v1/users/{$this->admin->id}")->assertOk()->assertJsonPath('data.employee', null);

    asUser($this->staff);
    // An account one may not view answers like an unknown one (owner, 2026-11-22: its existence is not confirmed).
    $this->getJson("/api/v1/users/{$this->hr->id}")->assertNotFound();
    $this->getJson('/api/v1/users/01a1f3cc-0000-7000-8000-000000000000')->assertNotFound();
});

it('lets HR deactivate an employee account: logged out everywhere, audited; activating restores access', function () {
    $this->staff->createToken('web');
    app(AuthTokens::class)->issue($this->staff, null, null, null);

    asUser($this->hr);
    $this->postJson("/api/v1/users/{$this->staff->id}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);

    expect($this->staff->tokens()->count())->toBe(0)
        ->and(RefreshToken::query()->where('user_id', $this->staff->id)->whereNull('revoked_at')->count())->toBe(0);

    $audit = AuditLog::query()->where('action', AuditAction::Updated)->where('subject_id', $this->staff->id)->latest('id')->firstOrFail();
    expect($audit->old_values)->toMatchArray(['is_active' => true])
        ->and($audit->new_values)->toMatchArray(['is_active' => false])
        ->and($audit->actor_user_id)->toBe($this->hr->id);

    // Repeating changes nothing.
    $this->postJson("/api/v1/users/{$this->staff->id}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);

    $this->postJson("/api/v1/users/{$this->staff->id}/activate")->assertOk()->assertJsonPath('data.is_active', true);
    expect($this->staff->fresh()->is_active)->toBeTrue();
});

it('splits the right for ordinary accounts: employee accounts by accounts.manage, others by roles.manage', function () {
    $plain = tap(User::factory()->create())->assignRole('storekeeper');

    asUser($this->admin);   // system admin: no accounts.manage
    $this->postJson("/api/v1/users/{$this->staff->id}/deactivate")->assertForbidden();
    $this->postJson("/api/v1/users/{$plain->id}/deactivate")->assertOk();

    asUser($this->hr);
    $this->postJson("/api/v1/users/{$plain->id}/activate")->assertForbidden();

    asUser($this->staff);
    $this->postJson("/api/v1/users/{$this->hr->id}/deactivate")->assertForbidden();
});

it('follows V7 for sensitive accounts: CEO ← Deputy, Deputy ← CEO, hr / system admin ← CEO or Deputy', function () {
    $hr2 = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']);
    $admin2 = tap(User::factory()->create())->assignRole('system_admin');

    // The CEO's account: only the Deputy CEO.
    foreach ([$this->hr, $this->admin] as $actor) {
        asUser($actor);
        $this->postJson("/api/v1/users/{$this->ceo->id}/deactivate")->assertForbidden();
    }
    asUser($this->deputy);
    $this->postJson("/api/v1/users/{$this->ceo->id}/deactivate")->assertOk(); // V20: no last-CEO guard (the seat is vacant)
    $this->postJson("/api/v1/users/{$this->ceo->id}/activate")->assertOk();

    // The Deputy CEO's account: only the CEO (not HR, not the system admin).
    foreach ([$this->hr, $this->admin] as $actor) {
        asUser($actor);
        $this->postJson("/api/v1/users/{$this->deputy->id}/deactivate")->assertForbidden();
    }
    asUser($this->ceo);
    $this->postJson("/api/v1/users/{$this->deputy->id}/deactivate")->assertOk();
    $this->postJson("/api/v1/users/{$this->deputy->id}/activate")->assertOk();

    // HR and system admin accounts: the CEO, the Deputy CEO or the system admin (V48), never HR.
    asUser($this->hr);
    $this->postJson("/api/v1/users/{$hr2->id}/deactivate")->assertForbidden();
    asUser($this->admin); // V48: the system admin may act on HR and system admin accounts too
    $this->postJson("/api/v1/users/{$admin2->id}/deactivate")->assertOk();
    $this->postJson("/api/v1/users/{$admin2->id}/activate")->assertOk();
    asUser($this->deputy);
    $this->postJson("/api/v1/users/{$hr2->id}/deactivate")->assertOk();
    asUser($this->ceo);
    $this->postJson("/api/v1/users/{$admin2->id}/deactivate")->assertOk();
});

it('never lets anyone change their own account', function () {
    foreach ([$this->hr, $this->admin, $this->ceo, $this->deputy] as $user) {
        asUser($user);
        $this->postJson("/api/v1/users/{$user->id}/deactivate")->assertForbidden();
        $this->postJson("/api/v1/users/{$user->id}/activate")->assertForbidden();
    }
});

it('refuses to activate the account of a terminated employee', function () {
    $this->staff->update(['is_active' => false]);
    $this->staff->employee?->forceFill(['status' => EmployeeStatus::Terminated, 'terminated_at' => now()->toDateString()])->save();

    asUser($this->hr);
    $this->postJson("/api/v1/users/{$this->staff->id}/activate")->assertUnprocessable()->assertJsonValidationErrors('user');
    expect($this->staff->fresh()->is_active)->toBeFalse();
});

it('keeps the last active system admin', function () {
    $second = tap(User::factory()->create())->assignRole('system_admin');

    asUser($this->ceo);
    $this->postJson("/api/v1/users/{$second->id}/deactivate")->assertOk();
    $this->postJson("/api/v1/users/{$this->admin->id}/deactivate")->assertUnprocessable()->assertJsonValidationErrors('user');
    expect($this->admin->fresh()->is_active)->toBeTrue();

    $this->postJson("/api/v1/users/{$second->id}/activate")->assertOk();
    $this->postJson("/api/v1/users/{$this->admin->id}/deactivate")->assertOk();
});

it('announces every status change; the CEO / Deputy notice only for sensitive accounts (V9)', function () {
    Event::fake([AccountStatusChanged::class]);
    $hr2 = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']);

    asUser($this->hr);
    $this->postJson("/api/v1/users/{$this->staff->id}/deactivate")->assertOk();
    Event::assertDispatched(AccountStatusChanged::class, fn (AccountStatusChanged $e) => $e->userId === $this->staff->id && $e->protectedRoles === []);

    asUser($this->ceo);
    $this->postJson("/api/v1/users/{$hr2->id}/deactivate")->assertOk();
    Event::assertDispatched(AccountStatusChanged::class, fn (AccountStatusChanged $e) => $e->userId === $hr2->id
        && ! $e->active && $e->actorUserId === $this->ceo->id && $e->protectedRoles === ['hr']);
});

it('delivers the sensitive-account notice to the active CEO and Deputy CEO only', function () {
    $hr2 = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']);

    asUser($this->deputy);
    $this->postJson("/api/v1/users/{$hr2->id}/deactivate")->assertOk();
    asUser($this->hr);
    $this->postJson("/api/v1/users/{$this->staff->id}/deactivate")->assertOk(); // ordinary: no notice

    expect($this->ceo->notifications()->where('type', 'identity.account_deactivated')->count())->toBe(1)
        ->and($this->deputy->notifications()->where('type', 'identity.account_deactivated')->count())->toBe(1)
        ->and($this->hr->notifications()->count())->toBe(0);
});
