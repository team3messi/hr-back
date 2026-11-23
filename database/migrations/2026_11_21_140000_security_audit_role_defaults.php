<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Security audit (docs/security/audit-2026-11.md): the role seeder only ADDS missing default permissions, so removals need a
 * migration. H-10: HR loses performance.monitor (the Deputy CEO's). G-05: the system admin loses attendance.devices.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->revoke('hr', 'performance.monitor');
        $this->revoke('system_admin', 'attendance.devices');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Forward-only security change.
    }

    private function revoke(string $role, string $permission): void
    {
        $roleId = DB::table('roles')->where('name', $role)->where('guard_name', 'web')->value('id');
        $permissionId = DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->value('id');

        if ($roleId !== null && $permissionId !== null) {
            DB::table('role_has_permissions')->where('role_id', $roleId)->where('permission_id', $permissionId)->delete();
        }
    }
};
