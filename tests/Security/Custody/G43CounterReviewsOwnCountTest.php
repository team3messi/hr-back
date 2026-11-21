<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC (Phase 2). G-43 (Low-Med, owner promotion): the person who COUNTS a department's custody
 * (follower or subtree manager) also holds inventory.manage (an HR member), fills the lines, submits, then reviews and
 * approves their own count: POST /inventory-counts/{id}/review → 200; a missing item disappears with no second look.
 * Safe: the reviewer differs from the counter and from the department's follower → 403. Tagged: FAILS on d2b4500.
 */

use Illuminate\Support\Facades\DB;
use Modules\Custody\Actions\ProcessInventoryCounts;
use Modules\Custody\Models\DepartmentCustodyFollower;
use Modules\Custody\Models\InventoryCount;
use Modules\Custody\Models\InventoryCountSchedule;

require_once dirname(__DIR__, 2).'/Feature/Custody/CustodyFixtures.php';

it('G-43: the person who counted cannot review their own inventory count', function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $w = w3CustodyWorld();
    w3Custody($w->it, '4');
    DepartmentCustodyFollower::factory()->create(['department_id' => $w->it->id, 'employee_id' => $w->colleague->employee_id]);
    InventoryCountSchedule::factory()->create(['next_due_on' => '2026-11-24']);
    app(ProcessInventoryCounts::class)->handle();
    $count = InventoryCount::query()->sole();

    $w->colleague->assignRole('hr'); // the follower is (also) an HR member: inventory.manage
    w3ActingAs($w->colleague->fresh());
    $this->putJson("/api/v1/inventory-counts/{$count->id}/lines", ['lines' => [['id' => $count->lines()->sole()->id, 'counted_quantity' => '3', 'condition' => 'good', 'note' => 'one missing']]])->assertOk();
    $this->postJson("/api/v1/inventory-counts/{$count->id}/submit")->assertOk();

    $this->postJson("/api/v1/inventory-counts/{$count->id}/review", ['notes' => 'ok'])->assertForbidden();
});
