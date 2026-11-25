<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * V38: `inventory.conduct` (open, fill and submit an inventory count of any room or department; not sensitive), granted
 * to the hr role by default. Later deploys keep it through `identity:sync-role-defaults`.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        DB::table('permissions')->insertOrIgnore(['name' => 'inventory.conduct', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
        $permissionId = DB::table('permissions')->where('name', 'inventory.conduct')->where('guard_name', 'web')->value('id');

        foreach (DB::table('roles')->where('name', 'hr')->where('guard_name', 'web')->pluck('id') as $roleId) {
            DB::table('role_has_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        DB::table('permissions')->where('name', 'inventory.conduct')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
