<?php

declare(strict_types=1);

/*
 * Security spec: who may conduct an inventory count after V38 / V44 (decisions 2026-11-25; replaces the G-43
 * follower-review bypass probe, whose review step no longer exists). Only holders of inventory.conduct (HR and the
 * storekeeper) open, fill and submit a count. The department head, a department colleague and anyone else are refused
 * (403/404) and nothing changes. Nobody reviews (410).
 */

use Illuminate\Support\Facades\DB;
use Modules\Custody\Actions\ProcessInventoryCounts;
use Modules\Custody\Models\InventoryCount;
use Modules\Custody\Models\InventoryCountSchedule;

require_once dirname(__DIR__, 2).'/Feature/Custody/CustodyFixtures.php';

it('V44: only inventory.conduct holders (HR, the storekeeper) fill or submit a count; heads and anyone else are refused; nobody reviews', function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $w = custodyWorld();
    makeCustody($w->it, '4');
    InventoryCountSchedule::factory()->create(['next_due_on' => '2026-11-24']);
    app(ProcessInventoryCounts::class)->handle();
    $count = InventoryCount::query()->sole();
    $line = $count->lines()->sole()->id;
    $lines = ['lines' => [['id' => $line, 'counted_quantity' => '4', 'condition' => 'good']]];

    // Refused: the department head, a colleague of the department and an unrelated employee (no inventory.conduct).
    foreach ([$w->manager, $w->colleague, userWithRoleList()] as $refused) {
        actingAsUser($refused->fresh());
        expect($this->putJson("/api/v1/inventory-counts/{$count->id}/lines", $lines)->status())->toBeIn([403, 404], 'V44: a non-conductor filled the count')
            ->and($this->postJson("/api/v1/inventory-counts/{$count->id}/submit")->status())->toBeIn([403, 404], 'V44: a non-conductor submitted the count')
            ->and($count->fresh()->status->value)->not->toBe('completed');
    }

    // Permitted: the storekeeper and HR (inventory.conduct).
    actingAsUser($w->storekeeper->fresh());
    $this->putJson("/api/v1/inventory-counts/{$count->id}/lines", $lines)->assertOk();
    actingAsUser($w->hr->fresh());
    $this->putJson("/api/v1/inventory-counts/{$count->id}/lines", $lines)->assertOk();
    $this->postJson("/api/v1/inventory-counts/{$count->id}/submit")->assertOk();
    expect($count->fresh()->status->value)->toBe('completed');

    foreach ([$w->storekeeper, $w->manager, $w->hr] as $u) {
        actingAsUser($u->fresh());
        expect($this->postJson("/api/v1/inventory-counts/{$count->id}/review", ['notes' => 'ok'])->status())->toBe(410, 'V38: the removed review step still answers');
    }
});
