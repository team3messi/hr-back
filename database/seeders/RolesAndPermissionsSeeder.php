<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;
use Spatie\Permission\Models\Permission as PermissionModel;
use Spatie\Permission\Models\Role as RoleModel;
use Spatie\Permission\PermissionRegistrar;

/**
 * Creates missing roles and permissions. Default permissions are applied ONLY to newly
 * created roles, so re-running never overwrites what system_admin changed in the admin panel.
 */
class RolesAndPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (Permission::cases() as $permission) {
            PermissionModel::findOrCreate($permission->value, 'web');
        }

        foreach (Role::cases() as $role) {
            $model = RoleModel::query()->where(['name' => $role->value, 'guard_name' => 'web'])->first();

            if ($model === null) {
                $model = RoleModel::create(['name' => $role->value, 'guard_name' => 'web']);
                $model->syncPermissions(array_map(fn (Permission $p) => $p->value, $role->defaultPermissions()));
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
