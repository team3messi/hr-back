<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * V48 (client decision): the CEO creates accounts and gives roles and permissions to every employee, so the CEO role
 * gets `accounts.manage` and `roles.manage` (the system admin already has the second).
 */
return new class extends Migration
{
    private const array PERMISSIONS = ['accounts.manage', 'roles.manage'];

    public function up(): void
    {
        foreach (DB::table('roles')->where('name', 'ceo')->where('guard_name', 'web')->pluck('id') as $roleId) {
            foreach (self::PERMISSIONS as $name) {
                DB::table('permissions')->insertOrIgnore(['name' => $name, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
                $permissionId = DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->value('id');
                DB::table('role_has_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        foreach (DB::table('roles')->where('name', 'ceo')->where('guard_name', 'web')->pluck('id') as $roleId) {
            $ids = DB::table('permissions')->whereIn('name', self::PERMISSIONS)->pluck('id');
            DB::table('role_has_permissions')->where('role_id', $roleId)->whereIn('permission_id', $ids)->delete();
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
