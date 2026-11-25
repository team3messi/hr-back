<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Modules\Custody\Actions\ProcessInventoryCounts;
use Modules\Custody\Enums\CountStatus;
use Modules\Custody\Enums\CustodyStatus;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Models\CustodyWriteOff;
use Modules\Custody\Models\DepartmentCustodyFollower;
use Modules\Custody\Models\InventoryCount;
use Modules\Custody\Models\InventoryCountSchedule;
use Modules\Custody\Services\CustodyRecords;
use Modules\Store\Enums\StoreUnit;
use Modules\Store\Models\Handover;
use Modules\Store\Models\StoreItem;

require_once __DIR__.'/CustodyFixtures.php';

beforeEach(function () {
    $this->w = custodyWorld(); // Tue 2026-11-24 10:00
});

function openCustodyQuantity(string $employeeId): ?string
{
    return test()->getJson("/api/v1/employees/{$employeeId}/custody")->json('data.0.open_quantity');
}

it('(HIGH) does not subtract a written-off damaged return twice: 3 held, 1 damaged + written off → 2 still held', function () {
    $record = makeCustody($this->w->employee->employee, '3');
    actingAsUser($this->w->storekeeper);
    $returnId = $this->postJson("/api/v1/custody/{$record->id}/return", ['quantity' => '1', 'condition' => 'damaged'])->json('data.id');
    actingAsUser($this->w->admin);
    $this->postJson("/api/v1/custody-returns/{$returnId}/decision", ['decision' => 'written_off', 'reason' => 'تالف'])->assertOk();

    expect(openCustodyQuantity($this->w->employee->employee_id))->toBe('2.000')
        ->and(CustodyWriteOff::query()->sole()->custody_return_id)->toBe($returnId)
        ->and($record->refresh()->status)->toBe(CustodyStatus::Open);

    // The holder can still give back the 2 they hold.
    actingAsUser($this->w->storekeeper);
    $this->postJson("/api/v1/custody/{$record->id}/return", ['quantity' => '2', 'condition' => 'good'])->assertCreated();
    expect($record->refresh()->status)->toBe(CustodyStatus::Returned);
});

it('(HIGH) never goes negative: a single item returned damaged and written off', function () {
    $record = makeCustody($this->w->employee->employee, '1');
    actingAsUser($this->w->storekeeper);
    $returnId = $this->postJson("/api/v1/custody/{$record->id}/return", ['quantity' => '1', 'condition' => 'damaged'])->json('data.id');
    actingAsUser($this->w->admin);
    $this->postJson("/api/v1/custody-returns/{$returnId}/decision", ['decision' => 'written_off', 'reason' => 'تالف'])->assertOk();

    expect(app(CustodyRecords::class)->openQuantity($record->refresh()))->toBe('0.000');
});

it('(MEDIUM) refuses fractions of a counted unit on damaged returns and write-offs', function () {
    $chair = StoreItem::factory()->returnable()->unit(StoreUnit::Piece)->withStock('10')->create();
    $record = makeCustody($this->w->employee->employee, '3', $chair);

    actingAsUser($this->w->storekeeper);
    $this->postJson("/api/v1/custody/{$record->id}/return", ['quantity' => '0.5', 'condition' => 'damaged'])->assertUnprocessable()->assertJsonValidationErrors('quantity');
    actingAsUser($this->w->admin);
    $this->postJson("/api/v1/custody/{$record->id}/write-off", ['quantity' => '1.5', 'reason' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('quantity');

    expect(openCustodyQuantity($this->w->employee->employee_id))->toBe('3.000');
});

it('(MEDIUM) locks the custody record during a damaged-return decision', function () {
    $record = makeCustody($this->w->employee->employee, '2');
    actingAsUser($this->w->storekeeper);
    $returnId = $this->postJson("/api/v1/custody/{$record->id}/return", ['quantity' => '1', 'condition' => 'damaged'])->json('data.id');
    actingAsUser($this->w->admin);

    DB::enableQueryLog();
    $this->postJson("/api/v1/custody-returns/{$returnId}/decision", ['decision' => 'repaired', 'reason' => 'أُصلح'])->assertOk();
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();

    expect($queries->contains(fn (string $q) => str_contains($q, 'from "custody_records"') && str_contains($q, 'for update')))->toBeTrue();
});

it('(MEDIUM) never picks a terminated follow-up person as receiver, and tells the manager the role is vacant', function () {
    DepartmentCustodyFollower::factory()->create(['department_id' => $this->w->it->id, 'employee_id' => $this->w->colleague->employee_id]);
    actingAsUser($this->w->hr);
    $this->postJson("/api/v1/employees/{$this->w->colleague->employee_id}/terminate", ['terminated_at' => '2026-11-24', 'termination_reason' => 'x'])->assertOk();

    expect($this->w->manager->notifications()->pluck('type')->all())->toBe(['custody.follower_vacant']);

    $record = makeCustody($this->w->employee->employee);
    actingAsUser($this->w->storekeeper);
    $handoverId = $this->postJson("/api/v1/custody/{$record->id}/transfer", ['to_type' => 'department', 'to_id' => $this->w->it->id])->assertCreated()->json('data.handover_id');
    expect(Handover::query()->findOrFail($handoverId)->received_by_employee_id)->toBe($this->w->manager->employee_id);

    $other = makeCustody($this->w->employee->employee);
    $this->postJson("/api/v1/custody/{$other->id}/transfer", ['to_type' => 'department', 'to_id' => $this->w->it->id, 'received_by_employee_id' => $this->w->colleague->employee_id])
        ->assertUnprocessable()->assertJsonValidationErrors('received_by_employee_id');
});

it('(LOW) reminds a counter at most once per day, however often the job runs', function () {
    makeCustody($this->w->it);
    InventoryCountSchedule::factory()->create(['next_due_on' => '2026-11-24']);
    app(ProcessInventoryCounts::class)->handle();

    $this->travelTo('2026-11-25 07:00:00');
    app(ProcessInventoryCounts::class)->handle();
    $this->travelTo('2026-11-25 15:00:00');
    app(ProcessInventoryCounts::class)->handle();

    expect($this->w->manager->notifications()->where('type', 'custody.count_reminder')->count())->toBe(1);
});

it('(LOW) opens one count per department even when another run opened one meanwhile (unique index)', function () {
    makeCustody($this->w->it);
    InventoryCountSchedule::factory()->create(['next_due_on' => '2026-11-24']);
    // Simulate a concurrent run: AFTER this run checked "no open count yet" (while it loads the department's custody)
    // and before it inserts, another run opens the department's count.
    $raced = false;
    CustodyRecord::retrieved(function (CustodyRecord $record) use (&$raced): void {
        if (! $raced && $record->holder_department_id !== null) {
            $raced = true;
            InventoryCount::query()->create(['department_id' => $record->holder_department_id, 'due_on' => '2026-11-24', 'status' => CountStatus::Open]);
        }
    });

    $result = app(ProcessInventoryCounts::class)->handle();

    expect($result['opened'])->toBe(0)
        ->and(InventoryCount::query()->where('department_id', $this->w->it->id)->count())->toBe(1);
});

it('(LOW) shows count discrepancies clearly in the completed count (flag only; V38: no review)', function () {
    $record = makeCustody($this->w->it, '4');
    DepartmentCustodyFollower::factory()->create(['department_id' => $this->w->it->id, 'employee_id' => $this->w->colleague->employee_id]);
    InventoryCountSchedule::factory()->create(['next_due_on' => '2026-11-24']);
    app(ProcessInventoryCounts::class)->handle();
    $count = InventoryCount::query()->sole();

    actingAsUser($this->w->colleague);
    $this->putJson("/api/v1/inventory-counts/{$count->id}/lines", ['lines' => [['id' => $count->lines()->sole()->id, 'counted_quantity' => '3']]])->assertOk();
    $this->postJson("/api/v1/inventory-counts/{$count->id}/submit")->assertOk();

    actingAsUser($this->w->admin);
    $this->getJson("/api/v1/inventory-counts/{$count->id}")
        ->assertOk()
        ->assertJsonPath('data.status', 'completed')
        ->assertJsonPath('data.discrepancy_count', 1)
        ->assertJsonPath('data.lines.0.has_discrepancy', true)
        ->assertJsonPath('data.lines.0.difference', '-1.000');

    expect($record->refresh()->status)->toBe(CustodyStatus::Open); // nothing automatic
});
