<?php

declare(strict_types=1);

/*
 * Security spec: who may conduct an inventory count after V38 (decision 2026-11-25; replaces the G-43 follower-review
 * bypass probe, whose review step no longer exists). Only permitted people open, fill and submit a count: the
 * department's follower, its head, and holders of inventory.conduct (hr by default). Anyone else is refused (403/404)
 * and nothing changes. Nobody reviews (410).
 */

use Illuminate\Support\Facades\DB;
use Modules\Custody\Actions\ProcessInventoryCounts;
use Modules\Custody\Models\DepartmentCustodyFollower;
use Modules\Custody\Models\InventoryCount;
use Modules\Custody\Models\InventoryCountSchedule;

require_once dirname(__DIR__, 2).'/Feature/Custody/CustodyFixtures.php';

it('V38: only the follower, the head and inventory.conduct holders fill or submit a count; anyone else is refused; nobody reviews', function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $w = custodyWorld();
    makeCustody($w->it, '4');
    DepartmentCustodyFollower::factory()->create(['department_id' => $w->it->id, 'employee_id' => $w->colleague->employee_id]);
    InventoryCountSchedule::factory()->create(['next_due_on' => '2026-11-24']);
    app(ProcessInventoryCounts::class)->handle();
    $count = InventoryCount::query()->sole();
    $line = $count->lines()->sole()->id;
    $lines = ['lines' => [['id' => $line, 'counted_quantity' => '4', 'condition' => 'good']]];

    // Refused: someone with no part in this count (another department's employee, no inventory.conduct).
    $outsider = userWithRoleList();
    actingAsUser($outsider);
    expect($this->putJson("/api/v1/inventory-counts/{$count->id}/lines", $lines)->status())->toBeIn([403, 404], 'V38: an unrelated employee filled the count')
        ->and($this->postJson("/api/v1/inventory-counts/{$count->id}/submit")->status())->toBeIn([403, 404], 'V38: an unrelated employee submitted the count')
        ->and($count->fresh()->status->value)->not->toBe('completed');

    // Permitted: the follower fills, an inventory.conduct holder (HR) may fill too, the head submits.
    actingAsUser($w->colleague->fresh());
    $this->putJson("/api/v1/inventory-counts/{$count->id}/lines", $lines)->assertOk();
    actingAsUser($w->hr->fresh());
    $this->putJson("/api/v1/inventory-counts/{$count->id}/lines", $lines)->assertOk();
    actingAsUser($w->manager);
    $this->postJson("/api/v1/inventory-counts/{$count->id}/submit")->assertOk();
    expect($count->fresh()->status->value)->toBe('completed');

    foreach ([$w->colleague, $w->manager, $w->hr] as $u) {
        actingAsUser($u->fresh());
        expect($this->postJson("/api/v1/inventory-counts/{$count->id}/review", ['notes' => 'ok'])->status())->toBe(410, 'V38: the removed review step still answers');
    }
});
