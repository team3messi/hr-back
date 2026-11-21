<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC (round-2 re-verification of slave2's fixes). Each asserts the SAFE behaviour.
 *  P-A01 (c): targeting a PARENT department covers the HR member's own department (targets include each department's
 *             whole subtree), so it is self-targeting too. Safe: 403/422, like targeting the own department.
 *  G-11 (c): the storekeeper manages department D and hands stock to D WITHOUT naming a receiver; the default receiver
 *             (follow-up person, else the manager) is the storekeeper themselves. Safe: 403/422 (never to self).
 */

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Modules\Calendar\Models\ScheduleOverride;
use Modules\Identity\Enums\Role;
use Modules\Organization\Models\Department;
use Modules\Store\Models\StoreItem;

require_once dirname(__DIR__, 2).'/Feature/Calendar/w3_helpers.php';
require_once dirname(__DIR__, 2).'/Feature/Store/StoreHelpers.php';

beforeEach(fn () => expect(DB::connection()->getDatabaseName())->toStartWith('hr_test'));

it('P-A01 bypass (c): an HR member cannot target a parent department that contains their own', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $override = ScheduleOverride::factory()->create(['applies_to_everyone' => false]);
    $parent = Department::factory()->create();
    $own = Department::factory()->childOf($parent)->create();
    $hr = w3User(Role::Hr);
    $hr->employee->update(['department_id' => $own->id]);
    w3ActingAs($hr->refresh());

    $status = $this->patchJson("/api/v1/schedule-overrides/{$override->id}", ['department_ids' => [$parent->id]])->status();
    expect($status)->toBeIn([403, 422]);
});

it('G-11 bypass (c): the storekeeper cannot receive a handover to a department they manage through the default receiver', function () {
    Storage::fake('local');
    $this->travelTo('2026-11-20 10:00:00');
    $s = stSetup();
    $paper = StoreItem::factory()->create(['name_ar' => 'ورق']);
    stStock($paper, '10');
    $managed = Department::factory()->create(['manager_employee_id' => $s['keeper']->employee_id]);
    Sanctum::actingAs($s['keeper']);

    $status = $this->postJson('/api/v1/handovers', [
        'recipient_type' => 'department', 'recipient_id' => $managed->id, 'reason' => 'Kit',
        'lines' => [['item_id' => $paper->id, 'quantity' => 2]],
    ])->status();
    expect($status)->toBeIn([403, 422]);
});
