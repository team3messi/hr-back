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
| GET users/{user}, POST users/{user}/deactivate | activate (worker 2).
*/

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->admin = tap(User::factory()->create())->assignRole('system_admin');
    $this->hr = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']);
    $this->owner = tap(User::factory()->create())->assignRole('owner');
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
    $this->getJson("/api/v1/users/{$this->owner->id}")->assertOk()->assertJsonPath('data.employee', null);

    asUser($this->staff);
    $this->getJson("/api/v1/users/{$this->hr->id}")->assertForbidden();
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

it('splits the right: employee accounts by accounts.manage, accounts without an employee by roles.manage', function () {
    $loneAdmin = tap(User::factory()->create())->assignRole('auditor');

    asUser($this->admin);   // system admin: no accounts.manage
    $this->postJson("/api/v1/users/{$this->staff->id}/deactivate")->assertForbidden();
    $this->postJson("/api/v1/users/{$loneAdmin->id}/deactivate")->assertOk();

    asUser($this->hr);
    $this->postJson("/api/v1/users/{$loneAdmin->id}/activate")->assertForbidden();

    asUser($this->staff);
    $this->postJson("/api/v1/users/{$this->hr->id}/deactivate")->assertForbidden();
});

it('leaves ceo and owner accounts to an active owner only', function () {
    $ceo = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'ceo']);
    $secondOwner = tap(User::factory()->create())->assignRole('owner');

    asUser($this->hr);
    $this->postJson("/api/v1/users/{$ceo->id}/deactivate")->assertForbidden();
    asUser($this->admin);
    $this->postJson("/api/v1/users/{$secondOwner->id}/deactivate")->assertForbidden();

    asUser($this->owner);
    $this->postJson("/api/v1/users/{$ceo->id}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);
    $this->postJson("/api/v1/users/{$secondOwner->id}/deactivate")->assertOk();
    $this->postJson("/api/v1/users/{$ceo->id}/activate")->assertOk();
});

it('never lets anyone change their own account', function () {
    foreach ([$this->hr, $this->admin, $this->owner] as $user) {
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

    // Two active system admins: one may deactivate the other.
    asUser($this->admin);
    $this->postJson("/api/v1/users/{$second->id}/deactivate")->assertOk();

    // $this->admin is now the last active one: another roles.manage holder gets 422.
    $manager = tap(User::factory()->create())->givePermissionTo('roles.manage');
    asUser($manager);
    $this->postJson("/api/v1/users/{$this->admin->id}/deactivate")->assertUnprocessable()->assertJsonValidationErrors('user');
    expect($this->admin->fresh()->is_active)->toBeTrue();

    // Once a second admin is active again, it is allowed.
    $this->postJson("/api/v1/users/{$second->id}/activate")->assertOk();
    $this->postJson("/api/v1/users/{$this->admin->id}/deactivate")->assertOk();
});

it('notifies owners and the CEO when an account with a protected role changes status, not otherwise', function () {
    Event::fake([AccountStatusChanged::class]);
    $deputy = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'deputy_ceo', 'hr']);

    asUser($this->hr);
    $this->postJson("/api/v1/users/{$this->staff->id}/deactivate")->assertOk();
    Event::assertNotDispatched(AccountStatusChanged::class);

    $this->postJson("/api/v1/users/{$deputy->id}/deactivate")->assertOk();
    Event::assertDispatched(AccountStatusChanged::class, fn (AccountStatusChanged $e) => $e->userId === $deputy->id
        && ! $e->active && $e->actorUserId === $this->hr->id && collect($e->protectedRoles)->sort()->values()->all() === ['deputy_ceo', 'hr']);
});

it('delivers the protected-account notice to active owners and CEOs', function () {
    $ceo = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'ceo']);
    $hr2 = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']);

    asUser($this->hr);
    $this->postJson("/api/v1/users/{$hr2->id}/deactivate")->assertOk();

    expect($this->owner->notifications()->where('type', 'identity.account_deactivated')->count())->toBe(1)
        ->and($ceo->notifications()->where('type', 'identity.account_deactivated')->count())->toBe(1)
        ->and($this->hr->notifications()->count())->toBe(0);
});
