<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->admin = tap(User::factory()->create())->assignRole('system_admin');
});

it('lists roles with their permissions and translated labels', function () {
    Sanctum::actingAs($this->admin);

    $response = $this->withHeader('Accept-Language', 'en')->getJson('/api/v1/roles')
        ->assertOk()
        ->assertJsonCount(9, 'data')
        ->assertJsonPath('meta.per_page', 15);

    $admin = collect($response->json('data'))->firstWhere('name', 'system_admin');
    $deputy = collect($response->json('data'))->firstWhere('name', 'deputy_ceo');
    expect($deputy['label'])->toBe('Deputy CEO')
        ->and($deputy['permissions'])->toBe(['attendance.view_all', 'employees.view_all'])
        ->and($admin['label'])->toBe('System Administrator')
        ->and($admin['permissions'])->toBe(['attendance.devices', 'audit.view', 'roles.manage', 'settings.manage']);
});

it('lists every permission with a translated label', function () {
    Sanctum::actingAs($this->admin);

    $response = $this->withHeader('Accept-Language', 'ar')->getJson('/api/v1/permissions?per_page=100')->assertOk();

    expect($response->json('data.*.name'))->toEqualCanonicalizing(array_column(Permission::cases(), 'value'))
        ->and(collect($response->json('data'))->firstWhere('name', 'audit.view')['label'])->toBe('عرض سجل التدقيق');
});

it('replaces the permissions of a role and audit-logs the change', function () {
    Sanctum::actingAs($this->admin);
    $ceo = Role::findByName('ceo', 'web');
    $ceoUser = tap(User::factory()->create())->assignRole('ceo');

    $this->putJson("/api/v1/roles/{$ceo->id}/permissions", ['permissions' => ['employees.view_all', 'audit.view']])
        ->assertOk()
        ->assertJsonPath('data.permissions', ['audit.view', 'employees.view_all']);

    expect($ceoUser->fresh()->can('audit.view'))->toBeTrue();

    $entry = AuditLog::query()->where('action', AuditAction::RolePermissionsChanged)->sole();
    expect($entry->old_values)->toBe(['permissions' => ['attendance.view_all', 'employees.view_all', 'thank_you.approve', 'thank_you.draft']])
        ->and($entry->new_values)->toBe(['permissions' => ['audit.view', 'employees.view_all']])
        ->and($entry->meta)->toEqual(['role_id' => $ceo->id, 'role' => 'ceo'])
        ->and($entry->actor_user_id)->toBe($this->admin->id);
});

it('never removes roles.manage from the system_admin role', function () {
    Sanctum::actingAs($this->admin);
    $role = Role::findByName('system_admin', 'web');

    $this->putJson("/api/v1/roles/{$role->id}/permissions", ['permissions' => ['audit.view']])
        ->assertUnprocessable()
        ->assertJsonPath('errors.permissions.0', __('identity.system_admin_needs_roles_manage'));

    expect($role->fresh()->hasPermissionTo('roles.manage'))->toBeTrue();
});

it('validates the permissions', function (array $payload, string $error) {
    Sanctum::actingAs($this->admin);
    $role = Role::findByName('ceo', 'web');

    $this->putJson("/api/v1/roles/{$role->id}/permissions", $payload)->assertUnprocessable()->assertJsonValidationErrors($error);
})->with([
    'missing' => [[], 'permissions'],
    'unknown' => [['permissions' => ['fly']], 'permissions.0'],
    'duplicate' => [['permissions' => ['audit.view', 'audit.view']], 'permissions.0'],
]);

it('returns 404 for an unknown role', function () {
    Sanctum::actingAs($this->admin);

    $this->putJson('/api/v1/roles/999999/permissions', ['permissions' => []])->assertNotFound();
});

it('is forbidden for other roles', function (string $role) {
    Sanctum::actingAs(tap(User::factory()->create())->assignRole($role));
    $ceo = Role::findByName('ceo', 'web');

    $this->getJson('/api/v1/roles')->assertForbidden();
    $this->getJson('/api/v1/permissions')->assertForbidden();
    $this->putJson("/api/v1/roles/{$ceo->id}/permissions", ['permissions' => []])->assertForbidden();
})->with(['employee', 'hr', 'administration', 'ceo', 'deputy_ceo', 'auditor', 'owner']);

it('requires authentication', function () {
    $this->getJson('/api/v1/roles')->assertUnauthorized();
    $this->getJson('/api/v1/permissions')->assertUnauthorized();
    $this->putJson('/api/v1/roles/1/permissions', ['permissions' => []])->assertUnauthorized();
});
