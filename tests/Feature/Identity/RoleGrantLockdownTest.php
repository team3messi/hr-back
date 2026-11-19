<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Events\ProtectedRolesChanged;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->admin = tap(User::factory()->create())->assignRole('system_admin');
    $this->owner = tap(User::factory()->create())->assignRole('owner');
});

function rolesOf(User $user): array
{
    return $user->fresh()->getRoleNames()->sort()->values()->all();
}

it('lets only the owner grant or remove the ceo and owner roles', function (string $role) {
    $target = tap(User::factory()->forEmployee()->create())->assignRole('employee');

    Sanctum::actingAs($this->admin);
    $this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['employee', $role]])
        ->assertUnprocessable()->assertJsonPath('errors.roles.0', __('identity.owner_only_roles'));
    $this->postJson('/api/v1/users', ['name' => 'X', 'email' => 'x@x.test', 'roles' => [$role]])
        ->assertUnprocessable()->assertJsonPath('errors.roles.0', __('identity.owner_only_roles'));
    expect(rolesOf($target))->toBe(['employee']);

    Sanctum::actingAs($this->owner);
    $this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['employee', $role]])->assertOk();
    expect(rolesOf($target))->toBe(collect(['employee', $role])->sort()->values()->all());

    // Removal is owner-only too.
    Sanctum::actingAs($this->admin);
    $this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['employee']])
        ->assertUnprocessable()->assertJsonPath('errors.roles.0', __('identity.owner_only_roles'));
})->with(['ceo', 'owner']);

it('never lets anyone give themselves a protected role', function (string $role) {
    Sanctum::actingAs($this->admin);

    $this->putJson("/api/v1/users/{$this->admin->id}/roles", ['roles' => ['system_admin', $role]])
        ->assertUnprocessable()->assertJsonPath('errors.roles.0', __('identity.no_self_protected_roles'));

    expect(rolesOf($this->admin))->toBe(['system_admin']);
})->with(['hr', 'administration', 'deputy_ceo']);

it('still lets system_admin grant hr, administration and deputy_ceo to OTHER users', function () {
    Sanctum::actingAs($this->admin);
    $target = tap(User::factory()->forEmployee()->create())->assignRole('employee');

    $this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['employee', 'hr', 'administration', 'deputy_ceo']])->assertOk();

    expect(rolesOf($target))->toBe(['administration', 'deputy_ceo', 'employee', 'hr']);
});

it('lets the owner change only ceo and owner', function () {
    Sanctum::actingAs($this->owner);
    $target = tap(User::factory()->forEmployee()->create())->assignRole('employee');

    $this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['employee', 'hr']])
        ->assertUnprocessable()->assertJsonPath('errors.roles.0', __('identity.roles_outside_your_right'));
});

it('lets Administration grant and remove ONLY the storekeeper role (K11)', function () {
    $administration = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'administration']);
    $target = tap(User::factory()->forEmployee()->create())->assignRole('employee');
    Sanctum::actingAs($administration);

    $this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['employee', 'storekeeper']])->assertOk();
    expect(rolesOf($target))->toBe(['employee', 'storekeeper']);

    $this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['employee']])->assertOk();
    expect(rolesOf($target))->toBe(['employee']);

    $this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['employee', 'storekeeper', 'auditor']])
        ->assertUnprocessable()->assertJsonPath('errors.roles.0', __('identity.roles_outside_your_right'));
    $this->postJson('/api/v1/users', ['name' => 'X', 'email' => 'x@x.test', 'roles' => ['auditor']])->assertForbidden();
});

it('refuses the role endpoint to users without any role right', function () {
    Sanctum::actingAs(tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']));
    $target = tap(User::factory()->forEmployee()->create())->assignRole('employee');

    $this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['employee', 'storekeeper']])->assertForbidden();
});

it('announces every protected role change to the owners and the CEO, and nothing else', function () {
    $ceo = tap(User::factory()->create())->assignRole('ceo');
    $target = tap(User::factory()->forEmployee()->create())->assignRole('employee');
    Sanctum::actingAs($this->admin);

    $this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['employee', 'hr', 'auditor']])->assertOk();

    expect($this->owner->notifications()->count())->toBe(1)
        ->and($ceo->notifications()->count())->toBe(1);
    expect($this->admin->notifications()->count())->toBe(0)
        ->and($target->notifications()->count())->toBe(0);

    // A non-protected change only is not announced.
    $this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['employee', 'hr']])->assertOk();
    expect($this->owner->notifications()->count())->toBe(1);
});

it('dispatches the event with the added and removed protected roles only', function () {
    Event::fake([ProtectedRolesChanged::class]);
    $target = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'administration']);
    Sanctum::actingAs($this->admin);

    $this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['employee', 'hr', 'storekeeper']])->assertOk();

    Event::assertDispatched(ProtectedRolesChanged::class, fn (ProtectedRolesChanged $e): bool => $e->userId === $target->id
        && $e->added === ['hr'] && $e->removed === ['administration'] && $e->actorUserId === $this->admin->id);
});

it('grants the first owner from the server console, audited', function () {
    Event::fake([ProtectedRolesChanged::class]);
    $user = User::factory()->create(['email' => 'boss@x.test']);

    $this->artisan('identity:grant-role', ['email' => 'boss@x.test', 'role' => 'owner'])->assertSuccessful();
    $this->artisan('identity:grant-role', ['email' => 'nobody@x.test', 'role' => 'owner'])->assertFailed();
    $this->artisan('identity:grant-role', ['email' => 'boss@x.test', 'role' => 'king'])->assertFailed();

    expect($user->fresh()->hasRole('owner'))->toBeTrue()
        ->and(AuditLog::query()->where('action', AuditAction::RolesChanged)->where('subject_id', $user->id)->sole()->meta)->toBe(['via' => 'console']);
    Event::assertDispatched(ProtectedRolesChanged::class);
});
