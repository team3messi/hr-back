<?php

declare(strict_types=1);

namespace Modules\Identity\Actions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role as RoleName;
use Modules\Identity\Events\SensitivePermissionsChanged;
use Modules\Identity\Models\RolePermissionRemoval;
use Modules\Identity\Models\User;
use Modules\Identity\Services\RoleGrantGuard;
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

    /**
     * V48 (owner decision, supersedes V8/V21): an active CEO or an active system admin changes any permission of any
     * role, sensitive ones, the CEO / Deputy CEO / HR roles and the seat-bound permissions included. Still locked: your
     * own role's permissions and roles.manage on system_admin. V9: sensitive changes notify the CEO and Deputy CEO.
     *
     * @param  list<string>  $permissions
     *
     * @throws AuthorizationException
     */
    public function handle(Role $role, array $permissions, ?User $actor = null): Role
    {
        if ($role->name === RoleName::SystemAdmin->value && ! in_array(Permission::RolesManage->value, $permissions, true)) {
            throw ValidationException::withMessages(['permissions' => __('identity.system_admin_needs_roles_manage')]);
        }

        return DB::transaction(function () use ($role, $permissions, $actor): Role {
            /** @var list<string> $old */
            $old = $role->permissions()->pluck('name')->sort()->values()->all();
            $added = array_values(array_diff($permissions, $old));
            $removed = array_values(array_diff($old, $permissions));
            $sensitive = array_values(array_filter([...$added, ...$removed], fn (string $name): bool => Permission::tryFrom($name)?->isSensitive() ?? false));
            $isSystemAdminRole = $role->name === RoleName::SystemAdmin->value;

            if (($sensitive !== [] || ($isSystemAdminRole && ($added !== [] || $removed !== [])))
                && ! ($actor instanceof User && RoleGrantGuard::isPrivileged($actor))) {
                throw new AuthorizationException(__('identity.sensitive_permissions_ceo_only'));
            }

            if ($added !== [] || $removed !== []) {
                $this->checkTwoPersonControl($role, [...$added, ...$removed], $actor);
            }

            // V21: nobody but the CEO edits a role they may grant (else: add powers to storekeeper, grant it to a puppet).
            if (($added !== [] || $removed !== []) && $actor instanceof User && ! RoleGrantGuard::isPrivileged($actor)
                && in_array($role->name, RoleGrantGuard::grantableBy($actor), true)) {
                throw new AuthorizationException(__('identity.grantable_role_permissions_ceo_only'));
            }

            $role->syncPermissions($permissions);
            $this->recordRemovals($role->name, $added, $removed, $actor);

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

            if ($sensitive !== [] || ($isSystemAdminRole && ($added !== [] || $removed !== []))) {
                SensitivePermissionsChanged::dispatch($role->name, $added, $removed, $actor?->id);
            }

            return $role->load('permissions');
        });
    }

    /**
     * Nobody edits the permissions of a role they hold (V48 lifted the other two-person locks).
     *
     * @param  list<string>  $changed
     *
     * @throws AuthorizationException
     */
    private function checkTwoPersonControl(Role $role, array $changed, ?User $actor): void
    {
        if ($actor instanceof User && $actor->hasRole($role->name)) {
            throw new AuthorizationException(__('identity.own_role_permissions_locked'));
        }

    }

    /**
     * V26: a permission removed here is remembered, so `identity:sync-role-defaults` never re-adds it; a permission
     * granted here again clears that record.
     *
     * @param  list<string>  $added
     * @param  list<string>  $removed
     */
    private function recordRemovals(string $role, array $added, array $removed, ?User $actor): void
    {
        if ($added !== []) {
            RolePermissionRemoval::query()->where('role_name', $role)->whereIn('permission_name', $added)->delete();
        }

        $now = now();

        foreach ($removed as $permission) {
            RolePermissionRemoval::query()->updateOrCreate(
                ['role_name' => $role, 'permission_name' => $permission],
                ['removed_by_user_id' => $actor?->id, 'removed_at' => $now],
            );
        }
    }
}
