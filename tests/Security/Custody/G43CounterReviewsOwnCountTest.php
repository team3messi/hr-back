<?php

declare(strict_types=1);

/*
 * Security spec: inventory counts after V38 (decision 2026-11-25; replaces G-43 "the counter never reviews own count",
 * whose review step no longer exists). A submitted count is final (status completed); POST inventory-counts/{id}/review
 * answers 410 Gone for everyone; a count NEVER changes custody or stock (differences are only reported, HR notified).
 */

use Illuminate\Support\Facades\DB;
use Modules\Custody\Actions\ProcessInventoryCounts;
use Modules\Custody\Models\DepartmentCustodyFollower;
use Modules\Custody\Models\InventoryCount;
use Modules\Custody\Models\InventoryCountSchedule;

require_once dirname(__DIR__, 2).'/Feature/Custody/CustodyFixtures.php';

/** Everything a count could change: custody quantities and conditions, stock, stock movements. */
function v38Footprint(): array
{
    return [
        'custody' => DB::table('custody_records')->orderBy('id')->get(['id', 'quantity', 'status', 'condition'])->map(fn ($r) => json_encode($r))->all(),
        'stock' => (string) DB::table('store_items')->sum('current_stock'),
        'movements' => DB::table('stock_movements')->count(),
    ];
}

it('V38: a submitted count with a missing item is final, changes no custody or stock, tells HR, and review answers 410', function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $w = custodyWorld();
    makeCustody($w->it, '4');
    DepartmentCustodyFollower::factory()->create(['department_id' => $w->it->id, 'employee_id' => $w->colleague->employee_id]);
    InventoryCountSchedule::factory()->create(['next_due_on' => '2026-11-24']);
    app(ProcessInventoryCounts::class)->handle();
    $count = InventoryCount::query()->sole();
    $before = v38Footprint();
    $notices = DB::table('notifications')->count();

    $w->colleague->assignRole('hr'); // the follower is (also) an HR member
    actingAsUser($w->colleague->fresh());
    $this->putJson("/api/v1/inventory-counts/{$count->id}/lines", ['lines' => [['id' => $count->lines()->sole()->id, 'counted_quantity' => '3', 'condition' => 'good', 'note' => 'one missing']]])->assertOk();
    $this->postJson("/api/v1/inventory-counts/{$count->id}/submit")->assertOk();

    expect($count->fresh()->status->value)->toBe('completed', 'V38: a submitted count is not final')
        ->and(v38Footprint())->toBe($before, 'V38: the count changed custody or stock')
        ->and(DB::table('notifications')->count())->toBeGreaterThan($notices, 'V38: HR is not told of the difference');
    foreach ([$w->colleague, $w->hr] as $u) {
        actingAsUser($u->fresh());
        expect($this->postJson("/api/v1/inventory-counts/{$count->id}/review", ['notes' => 'ok'])->status())->toBe(410, 'V38: the removed review step still answers');
    }
    expect(v38Footprint())->toBe($before, 'V38: a review call changed custody or stock');
});
