<?php

declare(strict_types=1);

/*
 * The permissions added with the later modules (correspondence, store import, import disputes, recruitment, training)
 * are role defaults: HR gets all five on a fresh install, the storekeeper also gets store.import, and the V26 sync
 * adds any of them to a database where the role lacks them (an install created before the module existed).
 */

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Artisan;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;
use Spatie\Permission\Models\Role as RoleModel;
use Spatie\Permission\PermissionRegistrar;

const LATE_MODULE_PERMISSIONS = [
    Permission::CorrespondenceManage,
    Permission::CustodyImportDisputesDecide,
    Permission::RecruitmentManage,
    Permission::StoreImport,
    Permission::TrainingManage,
];

beforeEach(fn () => $this->seed(RolesAndPermissionsSeeder::class));

it('gives HR all five late-module permissions and the storekeeper store.import on a fresh install', function () {
    $hr = RoleModel::findByName(Role::Hr->value);
    foreach (LATE_MODULE_PERMISSIONS as $permission) {
        expect($hr->hasPermissionTo($permission->value))->toBeTrue("hr lacks {$permission->value}");
    }

    expect(RoleModel::findByName(Role::Storekeeper->value)->hasPermissionTo(Permission::StoreImport->value))->toBeTrue();
});

it('restores the five permissions to HR (and store.import to the storekeeper) on an old database that lacks them', function () {
    $hr = RoleModel::findByName(Role::Hr->value);
    $storekeeper = RoleModel::findByName(Role::Storekeeper->value);
    foreach (LATE_MODULE_PERMISSIONS as $permission) {
        $hr->revokePermissionTo($permission->value); // a role created before the module, not a removal made in the app
    }
    $storekeeper->revokePermissionTo(Permission::StoreImport->value);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    expect(Artisan::call('identity:sync-role-defaults'))->toBe(0);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $hr = $hr->fresh();
    foreach (LATE_MODULE_PERMISSIONS as $permission) {
        expect($hr->hasPermissionTo($permission->value))->toBeTrue("sync did not restore {$permission->value} to hr");
    }
    expect($storekeeper->fresh()->hasPermissionTo(Permission::StoreImport->value))->toBeTrue();
});

it('keeps the late-module permissions away from the employee, CEO and Deputy roles by default', function (Role $role) {
    $model = RoleModel::findByName($role->value);
    foreach (LATE_MODULE_PERMISSIONS as $permission) {
        expect($model->hasPermissionTo($permission->value))->toBeFalse("{$role->value} has {$permission->value}");
    }
})->with([Role::Employee, Role::Ceo, Role::DeputyCeo]);
