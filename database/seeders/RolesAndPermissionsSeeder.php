<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Identity\Actions\SyncRoleDefaults;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;

/**
 * Creates missing roles and permissions and brings every role up to its code defaults (V26, SyncRoleDefaults):
 * - a NEW role gets all its default permissions;
 * - an existing role gets each default it lacks, unless that permission was removed in the app (recorded);
 * - nothing is ever revoked.
 */
class RolesAndPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        // V26: every Permission case exists and every role holds its code defaults (never removing anything, never
        // re-adding a permission removed in the app): the same step as `identity:sync-role-defaults`.
        app(SyncRoleDefaults::class)->handle();
    }
}
