<?php

declare(strict_types=1);

namespace Modules\Identity\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role as RoleName;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Spatie\Permission\Models\Role;

/**
 * Replaces a role's permissions (admin panel, system_admin).
 * The system_admin role can never lose roles.manage (Q5), so role management is never locked out.
 *
 * Roles use integer IDs (P2) while audit subjects are UUIDs, so the role is identified in `meta`.
 */
final readonly class SyncRolePermissions
{
    public function __construct(private AuditLogger $audit) {}

    /** @param list<string> $permissions */
    public function handle(Role $role, array $permissions): Role
    {
        if ($role->name === RoleName::SystemAdmin->value && ! in_array(Permission::RolesManage->value, $permissions, true)) {
            throw ValidationException::withMessages(['permissions' => __('identity.system_admin_needs_roles_manage')]);
        }

        return DB::transaction(function () use ($role, $permissions): Role {
            $old = $role->permissions()->pluck('name')->sort()->values()->all();

            $role->syncPermissions($permissions);

            $new = $permissions;
            sort($new);

            if ($old !== $new) {
                $this->audit->record(
                    AuditAction::RolePermissionsChanged,
                    old: ['permissions' => $old],
                    new: ['permissions' => $new],
                    meta: ['role_id' => $role->id, 'role' => $role->name],
                );
            }

            return $role->load('permissions');
        });
    }
}
