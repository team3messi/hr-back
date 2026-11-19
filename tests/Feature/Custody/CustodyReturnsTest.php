<?php

declare(strict_types=1);

use Modules\Custody\Enums\CustodyStatus;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Models\CustodyReturn;
use Modules\Custody\Models\CustodyWriteOff;
use Modules\Custody\Models\DepartmentCustodyFollower;
use Modules\Store\Enums\StoreUnitStatus;
use Modules\Store\Models\Handover;
use Modules\Store\Models\StockMovement;

require_once __DIR__.'/CustodyFixtures.php';

beforeEach(function () {
    $this->w = w3CustodyWorld();
});

describe('POST custody/{id}/return', function () {
    it('returns good items to stock (a return movement) and closes the record when nothing is held', function () {
        $record = w3Custody($this->w->employee->employee, '3');
        w3ActingAs($this->w->storekeeper);

        $this->postJson("/api/v1/custody/{$record->id}/return", ['quantity' => '1', 'condition' => 'good'])->assertCreated()->assertJsonPath('data.condition', 'good');
        expect($record->refresh()->status)->toBe(CustodyStatus::Open)
            ->and((float) $record->item->refresh()->current_stock)->toBe(11.0);

        $this->postJson("/api/v1/custody/{$record->id}/return", ['quantity' => '2', 'condition' => 'good'])->assertCreated();

        $movements = StockMovement::query()->where('custody_record_id', $record->id)->get();
        expect($record->refresh()->status)->toBe(CustodyStatus::Returned)
            ->and((float) $record->item->refresh()->current_stock)->toBe(13.0)
            ->and($movements)->toHaveCount(2)
            ->and($movements->every(fn ($m) => $m->type->value === 'return'))->toBeTrue();
    });

    it('refuses more than the quantity still held, and a closed record', function () {
        $record = w3Custody($this->w->employee->employee, '2');
        w3ActingAs($this->w->storekeeper);

        $this->postJson("/api/v1/custody/{$record->id}/return", ['quantity' => '2.5', 'condition' => 'good'])->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $this->postJson("/api/v1/custody/{$record->id}/return", ['quantity' => '2', 'condition' => 'good'])->assertCreated();
        $this->postJson("/api/v1/custody/{$record->id}/return", ['quantity' => '1', 'condition' => 'good'])->assertUnprocessable()->assertJsonValidationErrors('custody');
    });

    it('puts a returned serial unit back in stock', function () {
        [$item, $unit] = w3Serial();
        $record = w3Custody($this->w->employee->employee, '1', $item, $unit);
        w3ActingAs($this->w->storekeeper);

        $this->postJson("/api/v1/custody/{$record->id}/return", ['quantity' => '1', 'condition' => 'good'])->assertCreated();

        expect($unit->refresh()->status)->toBe(StoreUnitStatus::InStock);
    });

    it('keeps a damaged item out of stock until Administration decides (repaired → stock)', function () {
        $record = w3Custody($this->w->employee->employee, '1');
        w3ActingAs($this->w->storekeeper);
        $returnId = $this->postJson("/api/v1/custody/{$record->id}/return", ['quantity' => '1', 'condition' => 'damaged', 'notes' => 'شاشة مكسورة'])
            ->assertCreated()->assertJsonPath('data.decision', null)->json('data.id');

        expect((float) $record->item->refresh()->current_stock)->toBe(10.0)
            ->and($record->refresh()->status)->toBe(CustodyStatus::Returned);

        w3ActingAs($this->w->admin);
        $this->postJson("/api/v1/custody-returns/{$returnId}/decision", ['decision' => 'repaired', 'reason' => 'أُصلحت'])
            ->assertOk()->assertJsonPath('data.decision', 'repaired');
        expect((float) $record->item->refresh()->current_stock)->toBe(11.0);

        $this->postJson("/api/v1/custody-returns/{$returnId}/decision", ['decision' => 'written_off', 'reason' => 'x'])
            ->assertUnprocessable()->assertJsonValidationErrors('decision');
    });

    it('writes off a damaged serial unit on Administration\'s decision', function () {
        [$item, $unit] = w3Serial();
        $record = w3Custody($this->w->employee->employee, '1', $item, $unit);
        w3ActingAs($this->w->storekeeper);
        $returnId = $this->postJson("/api/v1/custody/{$record->id}/return", ['quantity' => '1', 'condition' => 'damaged'])->json('data.id');

        w3ActingAs($this->w->admin);
        $this->postJson("/api/v1/custody-returns/{$returnId}/decision", ['decision' => 'written_off', 'reason' => 'غير قابل للإصلاح'])->assertOk();

        expect(CustodyWriteOff::query()->where('custody_record_id', $record->id)->sole()->reason)->toBe('غير قابل للإصلاح')
            ->and($unit->refresh()->status)->toBe(StoreUnitStatus::WrittenOff)
            ->and(StockMovement::query()->where('custody_record_id', $record->id)->exists())->toBeFalse();
    });

    it('refuses a decision on a good return', function () {
        $record = w3Custody($this->w->employee->employee, '1');
        w3ActingAs($this->w->storekeeper);
        $returnId = $this->postJson("/api/v1/custody/{$record->id}/return", ['quantity' => '1', 'condition' => 'good'])->json('data.id');

        w3ActingAs($this->w->admin);
        $this->postJson("/api/v1/custody-returns/{$returnId}/decision", ['decision' => 'repaired', 'reason' => 'x'])->assertUnprocessable();
    });

    it('is only for custody.manage (storekeeper); decisions only for custody.write_off (Administration)', function () {
        $record = w3Custody($this->w->employee->employee, '1');

        foreach ([$this->w->employee, $this->w->admin, $this->w->hr, $this->w->manager] as $refused) {
            w3ActingAs($refused);
            $this->postJson("/api/v1/custody/{$record->id}/return", [])->assertForbidden();
        }

        $return = CustodyReturn::factory()->damaged()->create(['custody_record_id' => $record->id]);
        w3ActingAs($this->w->storekeeper);
        $this->postJson("/api/v1/custody-returns/{$return->id}/decision", [])->assertForbidden();
    });
});

describe('POST custody/{id}/write-off', function () {
    it('lets Administration write off (part of) a custody with a reason; no stock movement', function () {
        $record = w3Custody($this->w->employee->employee, '3');
        w3ActingAs($this->w->admin);

        $this->postJson("/api/v1/custody/{$record->id}/write-off", ['quantity' => '1', 'reason' => 'مفقود'])->assertCreated()->assertJsonPath('data.reason', 'مفقود');
        expect($record->refresh()->status)->toBe(CustodyStatus::Open);

        $this->postJson("/api/v1/custody/{$record->id}/write-off", ['quantity' => '2', 'reason' => 'مفقود'])->assertCreated();
        expect($record->refresh()->status)->toBe(CustodyStatus::WrittenOff)
            ->and((float) $record->item->refresh()->current_stock)->toBe(10.0);

        w3ActingAs($this->w->employee);
        $this->getJson("/api/v1/employees/{$this->w->employee->employee_id}/custody")->assertJsonCount(0, 'data');
    });

    it('marks a lost serial unit as written off', function () {
        [$item, $unit] = w3Serial();
        $record = w3Custody($this->w->employee->employee, '1', $item, $unit);
        w3ActingAs($this->w->admin);

        $this->postJson("/api/v1/custody/{$record->id}/write-off", ['quantity' => '1', 'reason' => 'مفقود'])->assertCreated();

        expect($unit->refresh()->status)->toBe(StoreUnitStatus::WrittenOff);
    });

    it('requires a reason and custody.write_off', function () {
        $record = w3Custody($this->w->employee->employee, '1');

        w3ActingAs($this->w->admin);
        $this->postJson("/api/v1/custody/{$record->id}/write-off", ['quantity' => '1'])->assertUnprocessable()->assertJsonValidationErrors('reason');

        w3ActingAs($this->w->storekeeper);
        $this->postJson("/api/v1/custody/{$record->id}/write-off", ['quantity' => '1', 'reason' => 'x'])->assertForbidden();
    });
});

describe('POST custody/{id}/transfer', function () {
    it('transfers to another employee with a new handover record; no stock movement', function () {
        $record = w3Custody($this->w->employee->employee, '2');
        w3ActingAs($this->w->storekeeper);

        $handoverId = $this->postJson("/api/v1/custody/{$record->id}/transfer", ['to_type' => 'employee', 'to_id' => $this->w->colleague->employee_id, 'notes' => 'نقل'])
            ->assertCreated()->json('data.handover_id');

        $handover = Handover::query()->findOrFail($handoverId);
        $new = $handover->lines()->sole();
        expect($record->refresh()->status)->toBe(CustodyStatus::Transferred)
            ->and($handover->transferred_from_custody_id)->toBe($record->id)
            ->and($handover->recipient_employee_id)->toBe($this->w->colleague->employee_id)
            ->and($handover->acknowledged_at)->toBeNull()
            ->and(CustodyRecord::query()->where('handover_line_id', $new->id)->sole()->holder_employee_id)->toBe($this->w->colleague->employee_id)
            ->and((float) $record->item->refresh()->current_stock)->toBe(10.0);
    });

    it('transfers to a department, received by its follow-up person (default) or manager', function () {
        DepartmentCustodyFollower::factory()->create(['department_id' => $this->w->it->id, 'employee_id' => $this->w->colleague->employee_id]);
        w3ActingAs($this->w->storekeeper);

        $first = w3Custody($this->w->employee->employee);
        $handover = Handover::query()->findOrFail($this->postJson("/api/v1/custody/{$first->id}/transfer", ['to_type' => 'department', 'to_id' => $this->w->it->id])->assertCreated()->json('data.handover_id'));
        expect($handover->received_by_employee_id)->toBe($this->w->colleague->employee_id);

        $second = w3Custody($this->w->employee->employee);
        $this->postJson("/api/v1/custody/{$second->id}/transfer", ['to_type' => 'department', 'to_id' => $this->w->it->id, 'received_by_employee_id' => $this->w->manager->employee_id])->assertCreated();

        $third = w3Custody($this->w->employee->employee);
        $this->postJson("/api/v1/custody/{$third->id}/transfer", ['to_type' => 'department', 'to_id' => $this->w->it->id, 'received_by_employee_id' => $this->w->employee->employee_id])
            ->assertUnprocessable()->assertJsonValidationErrors('received_by_employee_id');
    });

    it('refuses a partly returned record, the same holder and an inactive holder', function () {
        $record = w3Custody($this->w->employee->employee, '2');
        w3ActingAs($this->w->storekeeper);

        $this->postJson("/api/v1/custody/{$record->id}/transfer", ['to_type' => 'employee', 'to_id' => $this->w->employee->employee_id])->assertUnprocessable()->assertJsonValidationErrors('to_id');

        $this->w->colleague->employee->update(['status' => 'terminated', 'terminated_at' => '2026-11-23']);
        $this->postJson("/api/v1/custody/{$record->id}/transfer", ['to_type' => 'employee', 'to_id' => $this->w->colleague->employee_id])->assertUnprocessable()->assertJsonValidationErrors('to_id');

        $this->postJson("/api/v1/custody/{$record->id}/return", ['quantity' => '1', 'condition' => 'good'])->assertCreated();
        $this->postJson("/api/v1/custody/{$record->id}/transfer", ['to_type' => 'employee', 'to_id' => $this->w->manager->employee_id])->assertUnprocessable()->assertJsonValidationErrors('custody');
        expect($record->refresh()->status)->toBe(CustodyStatus::Open);
    });

    it('is only for custody.manage', function () {
        $record = w3Custody($this->w->employee->employee);
        w3ActingAs($this->w->admin);

        $this->postJson("/api/v1/custody/{$record->id}/transfer", [])->assertForbidden();
    });
});
