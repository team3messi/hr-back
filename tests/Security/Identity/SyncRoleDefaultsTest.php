<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (owner decision (D), FULL tier, security review, 2026-11-23). Target: tests/Security/Identity/.
 * `php artisan identity:sync-role-defaults` (idempotent; also run once by a migration):
 *  - ADDS every default permission (Role::defaultPermissions) a role lacks, each audit-logged (role, permission,
 *    "added by deploy sync"); a SENSITIVE (V8) addition is flagged in the output and in the audit row;
 *  - NEVER removes anything (an extra permission granted in the app stays);
 *  - NEVER re-adds a permission the CEO / system admin deliberately removed in the app (removals through
 *    PUT roles/{id}/permissions are recorded); a later re-grant clears that record;
 *  - idempotent: a second run changes nothing and writes no audit row.
 * Tagged: fails today (no command).
 */

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

function srdHas(string $role, string $permission): bool
{
    return DB::table('role_has_permissions')->join('roles', 'roles.id', '=', 'role_has_permissions.role_id')
        ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
        ->where('roles.name', $role)->where('permissions.name', $permission)->exists();
}

/** Drops a role permission at the database level (as a role predating the permission would be): no removal record. */
function srdDropRaw(string $role, string $permission): void
{
    DB::table('role_has_permissions')
        ->where('role_id', DB::table('roles')->where('name', $role)->value('id'))
        ->where('permission_id', DB::table('permissions')->where('name', $permission)->value('id'))->delete();
    app(PermissionRegistrar::class)->forgetCachedPermissions();
}

/** The CEO replaces the hr role's permissions through the app (PUT roles/{id}/permissions). */
function srdPutHr(CoreWorld $w, array $permissions): void
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($w->ceo->fresh());
    $id = DB::table('roles')->where('name', Role::Hr->value)->value('id');
    test()->putJson("/api/v1/roles/{$id}/permissions", ['permissions' => array_values($permissions)])->assertOk();
    app(PermissionRegistrar::class)->forgetCachedPermissions();
}

/** @return list<string> */
function srdHrPermissions(): array
{
    return DB::table('role_has_permissions')->join('roles', 'roles.id', '=', 'role_has_permissions.role_id')
        ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
        ->where('roles.name', Role::Hr->value)->pluck('permissions.name')->map(fn ($p): string => (string) $p)->sort()->values()->all();
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-23 10:00:00');
    $this->w = CoreWorld::build();
    $this->sensitive = 'leave.view_all';      // an HR default that is SENSITIVE (V8)
    expect(in_array($this->sensitive, Role::Hr->defaultPermissions(), true) || in_array(Permission::from($this->sensitive), Role::Hr->defaultPermissions(), true))
        ->toBeTrue('setup: leave.view_all is not an HR default');
});

it('SYNC: adds a missing default (no removal record), audited "added by deploy sync", a sensitive one flagged', function () {
    srdDropRaw(Role::Hr->value, $this->sensitive);
    $code = Artisan::call('identity:sync-role-defaults');
    $out = Artisan::output();
    expect($code)->toBe(0, 'SYNC: the command failed: '.$out)
        ->and(srdHas(Role::Hr->value, $this->sensitive))->toBeTrue('SYNC: the missing default was not added');
    $blob = (string) json_encode(DB::table('audit_logs')->orderByDesc('id')->limit(20)->get()->all());
    expect(str_contains($blob, $this->sensitive) && str_contains($blob, 'added by deploy sync'))->toBeTrue('SYNC: the addition is not audited as "added by deploy sync"')
        ->and(str_contains(strtolower($out), 'sensitive'))->toBeTrue('SYNC: the sensitive addition is not flagged in the output')
        ->and(str_contains(strtolower($blob), 'sensitive'))->toBeTrue('SYNC: the sensitive addition is not flagged in the audit row');
});

it('SYNC: never re-adds a permission deliberately removed in the app; a later re-grant clears the record', function () {
    $without = array_values(array_diff(srdHrPermissions(), [$this->sensitive]));
    srdPutHr($this->w, $without);                                  // the CEO removes it (recorded)
    Artisan::call('identity:sync-role-defaults');
    expect(srdHas(Role::Hr->value, $this->sensitive))->toBeFalse('SYNC: a deliberately removed permission was re-added');

    srdPutHr($this->w, [...$without, $this->sensitive]);           // the CEO grants it back (clears the record)
    srdDropRaw(Role::Hr->value, $this->sensitive);                 // later lost at the database level
    Artisan::call('identity:sync-role-defaults');
    expect(srdHas(Role::Hr->value, $this->sensitive))->toBeTrue('SYNC: after a re-grant the removal record still blocks the default');
});

it('SYNC: never removes anything; a second run changes nothing and writes no audit row', function () {
    $extra = 'store.receive_stock'; // a storekeeper default, never an HR one
    expect(in_array($extra, array_map(fn (Permission $p): string => $p->value, Role::Hr->defaultPermissions()), true))->toBeFalse('setup: the extra is an HR default')
        ->and(in_array($extra, srdHrPermissions(), true))->toBeFalse('setup: HR already holds the extra');
    srdPutHr($this->w, [...srdHrPermissions(), $extra]);           // an extra permission granted in the app
    srdDropRaw(Role::Hr->value, $this->sensitive);
    expect(Artisan::call('identity:sync-role-defaults'))->toBe(0);
    expect(srdHas(Role::Hr->value, $extra))->toBeTrue('SYNC: the sync removed a permission granted in the app');
    $perms = srdHrPermissions();
    $audits = DB::table('audit_logs')->count();
    expect(Artisan::call('identity:sync-role-defaults'))->toBe(0);
    expect(srdHrPermissions())->toBe($perms, 'SYNC: the second run changed the permissions')
        ->and(DB::table('audit_logs')->count())->toBe($audits, 'SYNC: the second run wrote audit rows');
});

it('SYNC probes: an unauthorized re-grant never clears a removal; --dry-run writes nothing; a removal blocks only its own role; user permissions untouched', function () {
    $without = array_values(array_diff(srdHrPermissions(), [$this->sensitive]));
    srdPutHr($this->w, $without); // the CEO's recorded removal

    // the system admin may not edit HR's sensitive permissions: the attempt is refused and the record stays
    app('auth')->forgetGuards();
    Sanctum::actingAs($this->w->sysadmin->fresh());
    $hrId = DB::table('roles')->where('name', Role::Hr->value)->value('id');
    DB::beginTransaction();
    try {
        $s = test()->putJson("/api/v1/roles/{$hrId}/permissions", ['permissions' => [...$without, $this->sensitive]])->status();
        DB::commit();
    } catch (Throwable $e) {
        DB::rollBack();

        throw $e;
    }
    expect($s)->toBeIn([403, 404, 422], 'SYNC probe: the system admin re-granted a sensitive HR permission');
    Artisan::call('identity:sync-role-defaults');
    expect(srdHas(Role::Hr->value, $this->sensitive))->toBeFalse('SYNC probe: a refused re-grant cleared the removal record');

    // --dry-run writes nothing
    srdDropRaw(Role::Storekeeper->value, 'store.view_all');
    $audits = DB::table('audit_logs')->count();
    $removals = DB::table('role_permission_removals')->count();
    Artisan::call('identity:sync-role-defaults', ['--dry-run' => true]);
    expect(srdHas(Role::Storekeeper->value, 'store.view_all'))->toBeFalse('SYNC probe: --dry-run added a permission')
        ->and(DB::table('audit_logs')->count())->toBe($audits, 'SYNC probe: --dry-run wrote audit rows')
        ->and(DB::table('role_permission_removals')->count())->toBe($removals);

    // the HR removal does not block another role's defaults; user-level permissions are never touched
    $direct = DB::table('model_has_permissions')->count();
    Artisan::call('identity:sync-role-defaults');
    expect(srdHas(Role::Storekeeper->value, 'store.view_all'))->toBeTrue('SYNC probe: another role\'s missing default was not added')
        ->and(srdHas(Role::Hr->value, $this->sensitive))->toBeFalse()
        ->and(DB::table('model_has_permissions')->count())->toBe($direct, 'SYNC probe: the sync touched user permissions');
});
