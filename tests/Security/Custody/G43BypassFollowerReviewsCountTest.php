<?php

declare(strict_types=1);

/*
 * BYPASS PROBE (re-verification, belongs in tests/Security/Custody/). G-43: "the reviewer differs from the counter AND
 * from the department's follower" (G43CounterReviewsOwnCountTest header). Fix: CountActionRequest.php:24-31 only
 * compares counted_by_employee_id (= whoever pressed SUBMIT, SubmitInventoryCount.php:31) with the reviewer. The
 * follower (HR) fills the lines ("one missing"), the department manager presses submit, the follower reviews → 200.
 * Safe: 403 (the follower of the counted department never reviews that count).
 */

use Illuminate\Support\Facades\DB;
use Modules\Custody\Actions\ProcessInventoryCounts;
use Modules\Custody\Models\DepartmentCustodyFollower;
use Modules\Custody\Models\InventoryCount;
use Modules\Custody\Models\InventoryCountSchedule;

require_once dirname(__DIR__, 2).'/Feature/Custody/CustodyFixtures.php';

it('G-43 bypass: the follower who filled the count cannot review it when the manager submitted it', function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $w = custodyWorld();
    makeCustody($w->it, '4');
    DepartmentCustodyFollower::factory()->create(['department_id' => $w->it->id, 'employee_id' => $w->colleague->employee_id]);
    InventoryCountSchedule::factory()->create(['next_due_on' => '2026-11-24']);
    app(ProcessInventoryCounts::class)->handle();
    $count = InventoryCount::query()->sole();

    $w->colleague->assignRole('hr');
    actingAsUser($w->colleague->fresh());
    $this->putJson("/api/v1/inventory-counts/{$count->id}/lines", ['lines' => [['id' => $count->lines()->sole()->id, 'counted_quantity' => '3', 'condition' => 'good', 'note' => 'one missing']]])->assertOk();

    actingAsUser($w->manager);
    $this->postJson("/api/v1/inventory-counts/{$count->id}/submit")->assertOk();

    actingAsUser($w->colleague->fresh());
    $this->postJson("/api/v1/inventory-counts/{$count->id}/review", ['notes' => 'ok'])->assertForbidden();
});
