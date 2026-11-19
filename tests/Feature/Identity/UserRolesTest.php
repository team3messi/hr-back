<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->admin = tap(User::factory()->create())->assignRole('system_admin');
});

it('replaces the roles of a user and audit-logs the change', function () {
    Sanctum::actingAs($this->admin);
    $target = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'auditor']);

    $this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['employee', 'hr']])
        ->assertOk()
        ->assertJsonPath('data.id', $target->id);

    expect($target->fresh()->getRoleNames()->sort()->values()->all())->toBe(['employee', 'hr']);

    $entry = AuditLog::query()->where('action', AuditAction::RolesChanged)->sole();
    expect($entry->old_values)->toBe(['roles' => ['auditor', 'employee']])
        ->and($entry->new_values)->toBe(['roles' => ['employee', 'hr']])
        ->and($entry->subject_id)->toBe($target->id)
        ->and($entry->actor_user_id)->toBe($this->admin->id);
});

it('does not log when nothing changes', function () {
    Sanctum::actingAs($this->admin);
    $target = tap(User::factory()->create())->assignRole('owner');

    $this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['owner']])->assertOk();

    expect(AuditLog::query()->where('action', AuditAction::RolesChanged)->count())->toBe(0);
});

it('keeps the employee role on accounts linked to an employee', function () {
    Sanctum::actingAs($this->admin);
    $target = tap(User::factory()->forEmployee()->create())->assignRole('employee');

    $this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['hr']])
        ->assertUnprocessable()
        ->assertJsonPath('errors.roles.0', __('identity.employee_role_required'));

    expect($target->fresh()->getRoleNames()->all())->toBe(['employee']);
});

it('refuses the employee role for accounts without an employee', function () {
    Sanctum::actingAs($this->admin);
    $target = User::factory()->create();

    $this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['employee']])
        ->assertUnprocessable()
        ->assertJsonPath('errors.roles.0', __('identity.employee_role_not_allowed'));
});

it('never removes system_admin from the last active system admin', function () {
    Sanctum::actingAs($this->admin);
    User::factory()->inactive()->create()->assignRole('system_admin'); // disabled admins do not count

    $this->putJson("/api/v1/users/{$this->admin->id}/roles", ['roles' => ['auditor']])
        ->assertUnprocessable()
        ->assertJsonPath('errors.roles.0', __('identity.last_system_admin'));

    expect($this->admin->fresh()->hasRole('system_admin'))->toBeTrue();
});

it('allows removing system_admin while another active system admin remains', function () {
    Sanctum::actingAs($this->admin);
    $other = tap(User::factory()->create())->assignRole('system_admin');

    $this->putJson("/api/v1/users/{$other->id}/roles", ['roles' => []])->assertOk()->assertJsonPath('data.roles', []);
});

it('validates the input', function (array $payload, string $error) {
    Sanctum::actingAs($this->admin);
    $target = User::factory()->create();

    $this->putJson("/api/v1/users/{$target->id}/roles", $payload)->assertUnprocessable()->assertJsonValidationErrors($error);
})->with([
    'missing' => [[], 'roles'],
    'not a list' => [['roles' => 'owner'], 'roles'],
    'unknown role' => [['roles' => ['king']], 'roles.0'],
    'duplicate' => [['roles' => ['owner', 'owner']], 'roles.0'],
]);

// administration (storekeeper only) and owner (ceo/owner only) have narrow rights: RoleGrantLockdownTest.
it('is forbidden for other roles', function (string $role) {
    Sanctum::actingAs(tap(User::factory()->create())->assignRole($role));
    $target = User::factory()->create();

    $this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['owner']])->assertForbidden();
})->with(['employee', 'hr', 'ceo', 'deputy_ceo', 'auditor', 'storekeeper']);

it('requires authentication', function () {
    $this->putJson("/api/v1/users/{$this->admin->id}/roles", ['roles' => []])->assertUnauthorized();
});
