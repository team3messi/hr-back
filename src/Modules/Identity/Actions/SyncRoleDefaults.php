<?php

declare(strict_types=1);

namespace Modules\Identity\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\RolePermissionRemoval;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Spatie\Permission\Models\Permission as PermissionModel;
use Spatie\Permission\Models\Role as RoleModel;
use Spatie\Permission\PermissionRegistrar;

/**
 * V26 (deploy step, idempotent): every role gets each of its code defaults (Role::defaultPermissions()) it lacks,
 * EXCEPT a permission deliberately removed in the app (RolePermissionRemoval). Never removes anything. Missing roles
 * and permission rows are created first (as the seeder does); a role created by the run (a fresh install) gets its
 * defaults without audit rows. Each addition to an EXISTING role is audit-logged without an actor, with
 * the reason "added by deploy sync" and whether it is SENSITIVE (V8); a run that adds nothing writes nothing.
 */
final readonly class SyncRoleDefaults
{
    public const string REASON = 'added by deploy sync';

    public function __construct(private AuditLogger $audit) {}

    /** @return array<string, array{added: list<string>, sensitive: list<string>, skipped_removed: list<string>}> per role */
    public function handle(bool $dryRun = false): array
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();

        $result = DB::transaction(function () use ($dryRun): array {
            $result = [];

            if (! $dryRun) {
                foreach (Permission::cases() as $permission) {
                    PermissionModel::query()->firstOrCreate(['name' => $permission->value, 'guard_name' => 'web']);
                }
            }

            foreach (Role::cases() as $role) {
                $model = RoleModel::query()->where(['name' => $role->value, 'guard_name' => 'web'])->first();

                $created = false;

                if (! $model instanceof RoleModel && ! $dryRun) {
                    $model = RoleModel::query()->create(['name' => $role->value, 'guard_name' => 'web']);
                    $created = true;
                }

                $held = $model instanceof RoleModel ? $model->permissions()->pluck('name')->map(fn ($p): string => (string) $p)->all() : [];
                $removed = RolePermissionRemoval::query()->where('role_name', $role->value)->pluck('permission_name')->map(fn ($p): string => (string) $p)->all();
                $entry = ['added' => [], 'sensitive' => [], 'skipped_removed' => []];

                foreach ($role->defaultPermissions() as $permission) {
                    if (in_array($permission->value, $held, true)) {
                        continue;
                    }

                    if (in_array($permission->value, $removed, true)) {
                        $entry['skipped_removed'][] = $permission->value;

                        continue;
                    }

                    $entry['added'][] = $permission->value;

                    if ($permission->isSensitive()) {
                        $entry['sensitive'][] = $permission->value;
                    }

                    if ($model instanceof RoleModel && ! $dryRun) {
                        $model->givePermissionTo($permission->value);

                        if ($created) {
                            continue; // a role created by this run gets its defaults as a fresh install: nothing to audit
                        }

                        $this->audit->record(AuditAction::RolePermissionsChanged, new: ['permissions' => [$permission->value]], meta: [
                            'role_id' => $model->id,
                            'role' => $role->value,
                            'permission' => $permission->value,
                            'reason' => self::REASON,
                            'sensitive' => $permission->isSensitive(),
                        ]);
                    }
                }

                $result[$role->value] = $entry;
            }

            return $result;
        });

        $registrar->forgetCachedPermissions();

        return $result;
    }
}
