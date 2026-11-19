<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;
use Spatie\Permission\Models\Permission as PermissionModel;
use Spatie\Permission\Models\Role as RoleModel;
use Spatie\Permission\PermissionRegistrar;

/**
 * Creates missing roles and permissions without ever overwriting what system_admin changed:
 * - a NEW role gets all its default permissions;
 * - a NEW permission (added in a later phase) is granted to the existing roles that have it by default;
 * - permissions that already existed are never re-granted or revoked.
 */
class RolesAndPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        /** @var list<string> $newPermissions */
        $newPermissions = [];

        foreach (Permission::cases() as $permission) {
            $model = PermissionModel::query()->where(['name' => $permission->value, 'guard_name' => 'web'])->first();

            if ($model === null) {
                PermissionModel::create(['name' => $permission->value, 'guard_name' => 'web']);
                $newPermissions[] = $permission->value;
            }
        }

        foreach (Role::cases() as $role) {
            $defaults = array_map(fn (Permission $p) => $p->value, $role->defaultPermissions());
            $model = RoleModel::query()->where(['name' => $role->value, 'guard_name' => 'web'])->first();

            if ($model === null) {
                RoleModel::create(['name' => $role->value, 'guard_name' => 'web'])->syncPermissions($defaults);

                continue;
            }

            $toGrant = array_values(array_intersect($defaults, $newPermissions));

            if ($toGrant !== []) {
                $model->givePermissionTo($toGrant);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
