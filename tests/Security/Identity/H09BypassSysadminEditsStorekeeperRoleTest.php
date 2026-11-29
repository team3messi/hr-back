<?php

declare(strict_types=1);

/*
 * Security spec (re-verification of H-09). Scenario: since H-09 the system admin no longer GRANTS storekeeper,
 * so the V21 lock ("nobody but the CEO edits the permissions of a role they may grant") no longer covers the storekeeper
 * role for them. The system admin calls PUT /roles/{storekeeper}/permissions adding the ordinary permission
 * roles.grant_storekeeper → every storekeeper can now grant storekeeper (re-opening what H-09 closed: "HR and the CEO").
 * Safe: the system admin cannot give roles.grant_storekeeper to any role (403/422), nor edit the storekeeper role.
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role as SpatieRole;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

it('H-09 bypass (superseded by V48): only the CEO and the system admin hand roles.grant_storekeeper to the storekeeper role, HR never', function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $w = CoreWorld::build();
    $role = SpatieRole::findByName('storekeeper', 'web');
    $with = [...$role->permissions->pluck('name')->all(), 'roles.grant_storekeeper'];

    Sanctum::actingAs($w->hr);
    expect($this->putJson("/api/v1/roles/{$role->id}/permissions", ['permissions' => $with])->status())->toBeIn([403, 422])
        ->and($role->fresh()->hasPermissionTo('roles.grant_storekeeper'))->toBeFalse();

    Sanctum::actingAs($w->sysadmin);
    $this->putJson("/api/v1/roles/{$role->id}/permissions", ['permissions' => $with])->assertOk();
    expect($role->fresh()->hasPermissionTo('roles.grant_storekeeper'))->toBeTrue();
});
