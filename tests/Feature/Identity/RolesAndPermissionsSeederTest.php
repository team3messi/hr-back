<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;
use Spatie\Permission\Models\Role as RoleModel;
use Spatie\Permission\PermissionRegistrar;

beforeEach(fn () => $this->seed(RolesAndPermissionsSeeder::class));

it('creates the 7 agreed roles and all permissions', function () {
    expect(RoleModel::query()->pluck('name')->sort()->values()->all())
        ->toBe(collect(Role::cases())->map->value->sort()->values()->all())
        ->and(Spatie\Permission\Models\Permission::query()->count())->toBe(count(Permission::cases()));
});

it('gives each role exactly its approved default permissions', function (Role $role) {
    $actual = RoleModel::findByName($role->value)->permissions->pluck('name')->sort()->values()->all();
    $expected = collect($role->defaultPermissions())->map->value->sort()->values()->all();

    expect($actual)->toBe($expected);
})->with(Role::cases());

it('never gives department-level or financial powers to employee, auditor or owner', function () {
    foreach ([Role::Employee, Role::Owner] as $role) {
        expect(RoleModel::findByName($role->value)->permissions)->toBeEmpty();
    }

    // The auditor only monitors evaluation completion / consistency (Phase 6, PDF "تقرير المراجعة"): counts, no files.
    expect(RoleModel::findByName(Role::Auditor->value)->permissions->pluck('name')->all())->toBe(['performance.monitor']);
});

it('only lets hr and administration view financial data', function () {
    $roles = RoleModel::query()->get()
        ->filter(fn (RoleModel $r) => $r->hasPermissionTo(Permission::EmployeesViewFinancial->value))
        ->pluck('name')->sort()->values()->all();

    expect($roles)->toBe(['administration', 'hr']);
});

it('does not overwrite permissions changed by system_admin when re-run', function () {
    RoleModel::findByName(Role::Ceo->value)->syncPermissions([]);

    $this->seed(RolesAndPermissionsSeeder::class);

    expect(RoleModel::findByName(Role::Ceo->value)->permissions)->toBeEmpty();
});

it('grants a permission added in a later phase to the existing roles that have it by default', function () {
    // Simulate a database seeded before Phase 2: the permission does not exist yet.
    Spatie\Permission\Models\Permission::findByName(Permission::LeaveViewAll->value)->delete();
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $this->seed(RolesAndPermissionsSeeder::class);

    expect(RoleModel::findByName(Role::Hr->value)->hasPermissionTo(Permission::LeaveViewAll->value))->toBeTrue()
        ->and(RoleModel::findByName(Role::Administration->value)->hasPermissionTo(Permission::LeaveViewAll->value))->toBeTrue()
        ->and(RoleModel::findByName(Role::Ceo->value)->hasPermissionTo(Permission::LeaveViewAll->value))->toBeFalse();
});
