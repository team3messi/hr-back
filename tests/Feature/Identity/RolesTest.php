<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Events\SensitivePermissionsChanged;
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
        ->assertJsonCount(6, 'data')
        ->assertJsonPath('meta.per_page', 15);

    $admin = collect($response->json('data'))->firstWhere('name', 'system_admin');
    $deputy = collect($response->json('data'))->firstWhere('name', 'deputy_ceo');
    expect($deputy['label'])->toBe('Deputy CEO')
        ->and($deputy['permissions'])->toBe(['attendance.view_all', 'contracts.renewals.decide', 'employees.view_all', 'performance.monitor', 'warnings.decide'])
        ->and($admin['label'])->toBe('System Administrator')
        ->and($admin['permissions'])->toBe(['audit.view', 'roles.manage', 'settings.manage'] /* G-05: devices stay with HR */);
});

it('lists every permission with a translated label', function () {
    Sanctum::actingAs($this->admin);

    $response = $this->withHeader('Accept-Language', 'ar')->getJson('/api/v1/permissions')->assertOk();
    $rows = collect($response->json('data'))->flatMap(fn (array $group): array => $group['permissions']);

    expect($rows->pluck('name')->all())->toEqualCanonicalizing(array_column(Permission::cases(), 'value'))
        ->and($rows->firstWhere('name', 'audit.view')['label'])->toBe('عرض سجل التدقيق');
});

it('lets the system admin change ORDINARY permissions of a role, audit-logged (V8)', function () {
    Sanctum::actingAs($this->admin);
    // hr: a role the system admin can neither grant (V21) nor hold; the executive roles are locked (review fix).
    $storekeeper = Role::findByName('hr', 'web');
    $old = $storekeeper->permissions->pluck('name')->sort()->values()->all();
    $ordinary = collect(Permission::cases())
        ->first(fn ($p) => ! $p->isSensitive() && ! in_array($p->value, Permission::SEAT_BOUND, true) && ! in_array($p->value, $old, true));
    $new = [...$old, $ordinary->value];
    sort($new);

    $this->putJson("/api/v1/roles/{$storekeeper->id}/permissions", ['permissions' => $new])
        ->assertOk()
        ->assertJsonPath('data.permissions', $new);

    $entry = AuditLog::query()->where('action', AuditAction::RolePermissionsChanged)->sole();
    expect($entry->old_values)->toBe(['permissions' => $old])
        ->and($entry->new_values)->toBe(['permissions' => $new])
        ->and($entry->meta)->toEqual(['role_id' => $storekeeper->id, 'role' => 'hr'])
        ->and($entry->actor_user_id)->toBe($this->admin->id);
});

it('lets the system admin and the CEO change SENSITIVE permissions and the system_admin role, and notifies the CEO and Deputy CEO (V48, V9)', function () {
    Event::fake([SensitivePermissionsChanged::class]);
    $role = Role::findByName('storekeeper', 'web');
    $adminRole = Role::findByName('system_admin', 'web');
    $permissions = $role->permissions->pluck('name')->all();
    $hrRole = Role::findByName('hr', 'web');

    // The system admin: sensitive permissions yes; the system_admin role it holds itself, never (own role).
    Sanctum::actingAs($this->admin);
    $this->putJson("/api/v1/roles/{$role->id}/permissions", ['permissions' => [...$permissions, 'audit.view']])->assertOk();
    $this->putJson("/api/v1/roles/{$adminRole->id}/permissions", ['permissions' => [...$adminRole->permissions->pluck('name')->all(), 'employees.view_financial']])->assertForbidden();
    expect($role->fresh()->hasPermissionTo('audit.view'))->toBeTrue();

    // The CEO may too, the system admin role included.
    $ceo = tap(User::factory()->forEmployee()->create())->assignRole('ceo');
    Sanctum::actingAs($ceo);
    $this->getJson('/api/v1/roles')->assertOk();
    $this->putJson("/api/v1/roles/{$adminRole->id}/permissions", ['permissions' => [...$adminRole->permissions->pluck('name')->all(), 'store.view_all']])->assertOk();
    $this->putJson("/api/v1/roles/{$role->id}/permissions", ['permissions' => $permissions])->assertOk();

    Event::assertDispatched(SensitivePermissionsChanged::class, fn (SensitivePermissionsChanged $e) => $e->roleName === 'storekeeper' && $e->added === ['audit.view'] && $e->actorUserId === $this->admin->id);
    expect($hrRole->fresh()->permissions)->not->toBeEmpty();
});

it('never removes roles.manage from the system_admin role', function () {
    Sanctum::actingAs(tap(User::factory()->forEmployee()->create())->assignRole('ceo'));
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
    Sanctum::actingAs(tap((in_array($role, ['ceo', 'deputy_ceo'], true) ? User::factory()->forEmployee() : User::factory())->create())->assignRole($role));
    $ceo = Role::findByName('ceo', 'web');

    $this->getJson('/api/v1/roles')->assertForbidden();
    $this->getJson('/api/v1/permissions')->assertForbidden();
    $this->putJson("/api/v1/roles/{$ceo->id}/permissions", ['permissions' => []])->assertForbidden();
})->with(['employee', 'hr', 'deputy_ceo', 'storekeeper']);

it('requires authentication', function () {
    $this->getJson('/api/v1/roles')->assertUnauthorized();
    $this->getJson('/api/v1/permissions')->assertUnauthorized();
    $this->putJson('/api/v1/roles/1/permissions', ['permissions' => []])->assertUnauthorized();
});

it('lets the system admin and the CEO edit the permissions of the employee role (V48 lifted V21)', function () {
    $role = Role::findByName('employee', 'web');
    $ordinary = collect(Permission::cases())
        ->first(fn ($p) => ! $p->isSensitive() && ! in_array($p->value, Permission::SEAT_BOUND, true) && ! $role->hasPermissionTo($p->value));
    $new = [...$role->permissions->pluck('name')->all(), $ordinary->value];

    Sanctum::actingAs($this->admin);
    $this->putJson("/api/v1/roles/{$role->id}/permissions", ['permissions' => $new])->assertOk();

    Sanctum::actingAs(tap(User::factory()->forEmployee()->create())->assignRole('ceo'));
    $this->putJson("/api/v1/roles/{$role->id}/permissions", ['permissions' => $new])->assertOk();
});

it('lets the system admin edit ordinary permissions of storekeeper, which it can no longer grant (H-09)', function () {
    $role = Role::findByName('storekeeper', 'web');
    $ordinary = collect(Permission::cases())
        ->first(fn ($p) => ! $p->isSensitive() && ! in_array($p->value, Permission::SEAT_BOUND, true) && ! $role->hasPermissionTo($p->value));

    Sanctum::actingAs($this->admin);
    $this->putJson("/api/v1/roles/{$role->id}/permissions", ['permissions' => [...$role->permissions->pluck('name')->all(), $ordinary->value]])->assertOk();
});

it('treats the decision-rerouting permissions as sensitive (V21), which the system admin may now still change (V48)', function (string $permission) {
    expect(Permission::from($permission)->isSensitive())->toBeTrue();

    $hr = Role::findByName('hr', 'web');
    $current = $hr->permissions->pluck('name')->all();
    $toggled = in_array($permission, $current, true) ? array_values(array_diff($current, [$permission])) : [...$current, $permission];

    Sanctum::actingAs($this->admin);
    $this->putJson("/api/v1/roles/{$hr->id}/permissions", ['permissions' => $toggled])->assertOk(); // V48: the system admin may add and remove them
})->with(['approval_chains.manage', 'attendance.manage', 'leave.record_any_date', 'delegations.manage']);

describe('two-person control on role permissions (review fix)', function () {
    beforeEach(function () {
        $this->ceo = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'ceo']);
    });

    it('lets the CEO edit the deputy_ceo role, never the ceo role they hold (V48)', function () {
        Sanctum::actingAs($this->ceo);

        $ceoRole = Role::findByName('ceo', 'web');
        $this->putJson("/api/v1/roles/{$ceoRole->id}/permissions", ['permissions' => [...$ceoRole->permissions->pluck('name')->all(), 'attendance.devices']])
            ->assertForbidden()->assertJsonPath('message', __('identity.own_role_permissions_locked'));

        $deputy = Role::findByName('deputy_ceo', 'web');
        $this->putJson("/api/v1/roles/{$deputy->id}/permissions", ['permissions' => [...$deputy->permissions->pluck('name')->all(), 'attendance.devices']])->assertOk();
    });

    it('lets the CEO move the seat-bound decision rights too (V48), and HR never', function (string $permission) {
        $hr = Role::findByName('hr', 'web');
        $with = array_values(array_unique([...$hr->permissions->pluck('name')->all(), $permission]));

        $hrUser = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']);
        Sanctum::actingAs($hrUser);
        $this->putJson("/api/v1/roles/{$hr->id}/permissions", ['permissions' => $with])->assertForbidden();

        Sanctum::actingAs($this->ceo);
        $this->putJson("/api/v1/roles/{$hr->id}/permissions", ['permissions' => $with])->assertOk();
        expect($hr->fresh()->hasPermissionTo($permission))->toBeTrue();
    })->with(['warnings.decide', 'contracts.renewals.decide', 'thank_you.approve']);

    it('never lets anyone edit a role they hold', function () {
        $hrRole = Role::findByName('hr', 'web');
        $hrUser = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']);
        $hrUser->givePermissionTo('roles.manage');
        $old = $hrRole->permissions->pluck('name')->all();
        $ordinary = collect(Permission::cases())
            ->first(fn ($p) => ! $p->isSensitive() && ! in_array($p->value, Permission::SEAT_BOUND, true) && ! in_array($p->value, $old, true));

        Sanctum::actingAs($hrUser->fresh());
        $this->putJson("/api/v1/roles/{$hrRole->id}/permissions", ['permissions' => [...$old, $ordinary->value]])
            ->assertForbidden()->assertJsonPath('message', __('identity.own_role_permissions_locked'));
    });
});
