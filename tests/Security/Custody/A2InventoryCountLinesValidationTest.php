<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (decision A2). PUT inventory-counts/{id}/lines gets a dedicated request with real validation:
 * `lines` required array; `id` = uuid of a line of THIS count; `counted_quantity` decimal ≥ 0; `condition` enum;
 * `note` ≤ 2000. Security: a line id from ANOTHER count → 422 and that line is never updated.
 * Scenario: the follow-up person of IT sends a real line id of the OPS count in IT's count; negative / non-decimal
 * quantities. Written from the decisions only.
 * STATUS: already enforced by the current code (CountActionRequest rules + SaveInventoryCountLines line_not_in_count),
 * so these are permanent GUARDS (untagged); A2's remaining work is the OpenAPI body (A1).
 */

use Illuminate\Support\Facades\DB;
use Modules\Custody\Actions\ProcessInventoryCounts;
use Modules\Custody\Models\DepartmentCustodyFollower;
use Modules\Custody\Models\InventoryCount;
use Modules\Custody\Models\InventoryCountLine;
use Modules\Custody\Models\InventoryCountSchedule;

require_once dirname(__DIR__, 2).'/Feature/Custody/CustodyFixtures.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->w = custodyWorld();
    makeCustody($this->w->it, '4');
    makeCustody($this->w->ops, '2');
    DepartmentCustodyFollower::factory()->create(['department_id' => $this->w->it->id, 'employee_id' => $this->w->colleague->employee_id]);
    InventoryCountSchedule::factory()->create(['next_due_on' => '2026-11-24']);
    app(ProcessInventoryCounts::class)->handle();
    $this->itCount = InventoryCount::query()->where('department_id', $this->w->it->id)->firstOrFail();
    $this->opsCount = InventoryCount::query()->where('department_id', $this->w->ops->id)->firstOrFail();
    $this->opsLine = InventoryCountLine::query()->where('inventory_count_id', $this->opsCount->id)->firstOrFail();
});

it('A2: a real line id of ANOTHER count is refused (422) and that line is never updated', function () {
    actingAsUser($this->w->colleague);
    $before = $this->opsLine->fresh()->counted_quantity;

    $this->putJson("/api/v1/inventory-counts/{$this->itCount->id}/lines", ['lines' => [['id' => $this->opsLine->id, 'counted_quantity' => '0', 'condition' => 'good']]])
        ->assertUnprocessable()->assertJsonValidationErrors('lines.0.id');
    expect($this->opsLine->fresh()->counted_quantity)->toBe($before);
});

it('A2: a negative or non-decimal counted quantity is refused (422)', function (mixed $quantity) {
    actingAsUser($this->w->colleague);
    $line = InventoryCountLine::query()->where('inventory_count_id', $this->itCount->id)->firstOrFail();

    $this->putJson("/api/v1/inventory-counts/{$this->itCount->id}/lines", ['lines' => [['id' => $line->id, 'counted_quantity' => $quantity, 'condition' => 'good']]])
        ->assertUnprocessable()->assertJsonValidationErrors('lines.0.counted_quantity');
})->with(['-1', 'abc', '1e3', '1.2.3']);

it('A2: lines must be a non-empty array, and condition must be a known value', function () {
    actingAsUser($this->w->colleague);
    $line = InventoryCountLine::query()->where('inventory_count_id', $this->itCount->id)->firstOrFail();
    $url = "/api/v1/inventory-counts/{$this->itCount->id}/lines";

    $this->putJson($url, [])->assertUnprocessable()->assertJsonValidationErrors('lines');
    $this->putJson($url, ['lines' => [['id' => $line->id, 'counted_quantity' => '1', 'condition' => 'stolen-by-aliens']]])
        ->assertUnprocessable()->assertJsonValidationErrors('lines.0.condition');
    $this->putJson($url, ['lines' => [['id' => $line->id, 'counted_quantity' => '1', 'note' => str_repeat('x', 2001)]]])
        ->assertUnprocessable()->assertJsonValidationErrors('lines.0.note');
});

it('A2 guard: a valid line of this count is saved', function () {
    actingAsUser($this->w->colleague);
    $line = InventoryCountLine::query()->where('inventory_count_id', $this->itCount->id)->firstOrFail();

    $this->putJson("/api/v1/inventory-counts/{$this->itCount->id}/lines", ['lines' => [['id' => $line->id, 'counted_quantity' => '3', 'condition' => 'good']]])->assertOk();
});
