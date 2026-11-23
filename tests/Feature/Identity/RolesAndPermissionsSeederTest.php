<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\RolePermissionRemoval;
use Spatie\Permission\Models\Role as RoleModel;
use Spatie\Permission\PermissionRegistrar;

beforeEach(fn () => $this->seed(RolesAndPermissionsSeeder::class));

it('creates the 6 roles (V1) and all permissions', function () {
    expect(RoleModel::query()->pluck('name')->sort()->values()->all())
        ->toBe(collect(Role::cases())->map->value->sort()->values()->all())
        ->and(Spatie\Permission\Models\Permission::query()->count())->toBe(count(Permission::cases()));
});

it('gives each role exactly its approved default permissions', function (Role $role) {
    $actual = RoleModel::findByName($role->value)->permissions->pluck('name')->sort()->values()->all();
    $expected = collect($role->defaultPermissions())->map->value->sort()->values()->all();

    expect($actual)->toBe($expected);
})->with(Role::cases());

it('never gives department-level or financial powers to the employee role; the Deputy CEO decides and monitors (V3, V4)', function () {
    expect(RoleModel::findByName(Role::Employee->value)->permissions)->toBeEmpty()
        ->and(RoleModel::findByName(Role::DeputyCeo->value)->hasPermissionTo(Permission::WarningsDecide->value))->toBeTrue()
        ->and(RoleModel::findByName(Role::DeputyCeo->value)->hasPermissionTo(Permission::PerformanceMonitor->value))->toBeTrue()
        ->and(RoleModel::findByName(Role::Hr->value)->hasPermissionTo(Permission::WarningsDecide->value))->toBeFalse();
});

it('only lets hr view financial data', function () {
    $roles = RoleModel::query()->get()
        ->filter(fn (RoleModel $r) => $r->hasPermissionTo(Permission::EmployeesViewFinancial->value))
        ->pluck('name')->sort()->values()->all();

    expect($roles)->toBe(['hr']);
});

it('V26: keeps permissions removed in the app (recorded) when re-run, and re-adds a default lost without a record', function () {
    $ceo = array_map(fn (Permission $p): string => $p->value, Role::Ceo->defaultPermissions());
    foreach ($ceo as $permission) {
        RolePermissionRemoval::query()->create(['role_name' => Role::Ceo->value, 'permission_name' => $permission, 'removed_at' => now()]);
    }
    RoleModel::findByName(Role::Ceo->value)->syncPermissions([]);
    RoleModel::findByName(Role::Hr->value)->revokePermissionTo(Permission::LeaveViewAll->value); // lost, never removed in the app
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $this->seed(RolesAndPermissionsSeeder::class);

    expect(RoleModel::findByName(Role::Ceo->value)->permissions)->toBeEmpty()
        ->and(RoleModel::findByName(Role::Hr->value)->hasPermissionTo(Permission::LeaveViewAll->value))->toBeTrue();
});

it('V26: after migrate + db:seed every role holds exactly its code defaults minus the recorded removals', function () {
    RolePermissionRemoval::query()->create(['role_name' => Role::Storekeeper->value, 'permission_name' => Permission::StoreImport->value, 'removed_at' => now()]);
    RoleModel::findByName(Role::Storekeeper->value)->revokePermissionTo(Permission::StoreImport->value);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $this->seed(RolesAndPermissionsSeeder::class);

    foreach (Role::cases() as $role) {
        $removed = RolePermissionRemoval::query()->where('role_name', $role->value)->pluck('permission_name')->all();
        $expected = array_values(array_diff(array_map(fn (Permission $p): string => $p->value, $role->defaultPermissions()), $removed));
        sort($expected);
        $actual = RoleModel::findByName($role->value)->permissions->pluck('name')->sort()->values()->all();
        expect($actual)->toBe($expected, "role {$role->value}");
    }
});

it('grants a permission added in a later phase to the existing roles that have it by default', function () {
    // Simulate a database seeded before this permission existed: it does not exist yet.
    Spatie\Permission\Models\Permission::findByName(Permission::LeaveViewAll->value)->delete();
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $this->seed(RolesAndPermissionsSeeder::class);

    expect(RoleModel::findByName(Role::Hr->value)->hasPermissionTo(Permission::LeaveViewAll->value))->toBeTrue()
        ->and(RoleModel::findByName(Role::Ceo->value)->hasPermissionTo(Permission::LeaveViewAll->value))->toBeFalse();
});
