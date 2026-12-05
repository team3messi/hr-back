<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Custody\Enums\CustodyStatus;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Models\CustodyReturn;
use Modules\Custody\Models\CustodyWriteOff;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Store\Enums\StoreUnitStatus;
use Modules\Store\Models\Handover;
use Modules\Store\Models\StockMovement;

require_once __DIR__.'/CustodyFixtures.php';

beforeEach(function () {
    $this->w = custodyWorld();
});

describe('POST custody/{id}/return', function () {
    it('returns good items to stock (a return movement) and closes the record when nothing is held', function () {
        $record = makeCustody($this->w->employee->employee, '3');
        actingAsUser($this->w->storekeeper);

        $this->postJson("/api/v1/custody/{$record->id}/return", ['quantity' => '1', 'condition' => 'good', 'file' => UploadedFile::fake()->create('proof.pdf', 10, 'application/pdf')])->assertCreated()->assertJsonPath('data.condition', 'good');
        expect($record->refresh()->status)->toBe(CustodyStatus::Open)
            ->and((float) $record->item->refresh()->current_stock)->toBe(11.0);

        $this->postJson("/api/v1/custody/{$record->id}/return", ['quantity' => '2', 'condition' => 'good', 'file' => UploadedFile::fake()->create('proof.pdf', 10, 'application/pdf')])->assertCreated();

        $movements = StockMovement::query()->where('custody_record_id', $record->id)->get();
        expect($record->refresh()->status)->toBe(CustodyStatus::Returned)
            ->and((float) $record->item->refresh()->current_stock)->toBe(13.0)
            ->and($movements)->toHaveCount(2)
            ->and($movements->every(fn ($m) => $m->type->value === 'return'))->toBeTrue();
    });

    it('takes an optional proof attachment (V60): stored with the return, refused when not a PDF or image', function () {
        $record = makeCustody($this->w->employee->employee, '2');
        actingAsUser($this->w->storekeeper);

        $this->postJson("/api/v1/custody/{$record->id}/return", ['quantity' => '1', 'condition' => 'good', 'file' => UploadedFile::fake()->create('proof.exe', 10, 'application/octet-stream')])->assertUnprocessable()->assertJsonValidationErrors('file');
        expect(CustodyReturn::query()->count())->toBe(0);

        $this->postJson("/api/v1/custody/{$record->id}/return", ['quantity' => '1', 'condition' => 'good', 'file' => UploadedFile::fake()->create('proof.pdf', 10, 'application/pdf')])
            ->assertCreated()->assertJsonCount(1, 'data.attachments')->assertJsonPath('data.attachments.0.original_name', 'proof.pdf');
        expect(CustodyReturn::query()->firstOrFail()->attachments()->count())->toBe(1);

        // Without a file the return is recorded all the same, with no attachment.
        $id = $this->postJson("/api/v1/custody/{$record->id}/return", ['quantity' => '1', 'condition' => 'good'])
            ->assertCreated()->assertJsonCount(0, 'data.attachments')->json('data.id');
        expect(CustodyReturn::query()->findOrFail($id)->attachments()->count())->toBe(0)
            ->and(CustodyReturn::query()->count())->toBe(2);
    });

    it('lists, for the clearance, only the open personal custody of employees who left', function () {
        $stays = makeCustody($this->w->employee->employee, '1');
        $leaver = Employee::factory()->create();
        $leaves = makeCustody($leaver, '1');
        $leaver->forceFill(['status' => EmployeeStatus::Terminated, 'terminated_at' => now()->toDateString()])->save();
        actingAsUser($this->w->storekeeper);

        $ids = collect($this->getJson('/api/v1/custody?clearance=1')->assertOk()->json('data'))->pluck('id');

        expect($ids->all())->toBe([$leaves->id])->and($ids->contains($stays->id))->toBeFalse();
    });

    it('refuses more than the quantity still held, and a closed record', function () {
        $record = makeCustody($this->w->employee->employee, '2');
        actingAsUser($this->w->storekeeper);

        $this->postJson("/api/v1/custody/{$record->id}/return", ['quantity' => '2.5', 'condition' => 'good', 'file' => UploadedFile::fake()->create('proof.pdf', 10, 'application/pdf')])->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $this->postJson("/api/v1/custody/{$record->id}/return", ['quantity' => '2', 'condition' => 'good', 'file' => UploadedFile::fake()->create('proof.pdf', 10, 'application/pdf')])->assertCreated();
        $this->postJson("/api/v1/custody/{$record->id}/return", ['quantity' => '1', 'condition' => 'good', 'file' => UploadedFile::fake()->create('proof.pdf', 10, 'application/pdf')])->assertUnprocessable()->assertJsonValidationErrors('custody');
    });

    it('puts a returned serial unit back in stock', function () {
        [$item, $unit] = serialStoreItem();
        $record = makeCustody($this->w->employee->employee, '1', $item, $unit);
        actingAsUser($this->w->storekeeper);

        $this->postJson("/api/v1/custody/{$record->id}/return", ['quantity' => '1', 'condition' => 'good', 'file' => UploadedFile::fake()->create('proof.pdf', 10, 'application/pdf')])->assertCreated();

        expect($unit->refresh()->status)->toBe(StoreUnitStatus::InStock);
    });

    it('keeps a damaged item out of stock until Administration decides (repaired → stock)', function () {
        $record = makeCustody($this->w->employee->employee, '1');
        actingAsUser($this->w->storekeeper);
        $returnId = $this->postJson("/api/v1/custody/{$record->id}/return", ['quantity' => '1', 'condition' => 'damaged', 'file' => UploadedFile::fake()->create('proof.pdf', 10, 'application/pdf'), 'notes' => 'شاشة مكسورة'])
            ->assertCreated()->assertJsonPath('data.decision', null)->json('data.id');

        expect((float) $record->item->refresh()->current_stock)->toBe(10.0)
            ->and($record->refresh()->status)->toBe(CustodyStatus::Returned);

        actingAsUser($this->w->admin);
        $this->postJson("/api/v1/custody-returns/{$returnId}/decision", ['decision' => 'repaired', 'reason' => 'أُصلحت'])
            ->assertOk()->assertJsonPath('data.decision', 'repaired');
        expect((float) $record->item->refresh()->current_stock)->toBe(11.0);

        $this->postJson("/api/v1/custody-returns/{$returnId}/decision", ['decision' => 'written_off', 'reason' => 'x'])
            ->assertUnprocessable()->assertJsonValidationErrors('decision');
    });

    it('writes off a damaged serial unit on Administration\'s decision', function () {
        [$item, $unit] = serialStoreItem();
        $record = makeCustody($this->w->employee->employee, '1', $item, $unit);
        actingAsUser($this->w->storekeeper);
        $returnId = $this->postJson("/api/v1/custody/{$record->id}/return", ['quantity' => '1', 'condition' => 'damaged', 'file' => UploadedFile::fake()->create('proof.pdf', 10, 'application/pdf')])->json('data.id');

        actingAsUser($this->w->admin);
        $this->postJson("/api/v1/custody-returns/{$returnId}/decision", ['decision' => 'written_off', 'reason' => 'غير قابل للإصلاح'])->assertOk();

        expect(CustodyWriteOff::query()->where('custody_record_id', $record->id)->sole()->reason)->toBe('غير قابل للإصلاح')
            ->and($unit->refresh()->status)->toBe(StoreUnitStatus::WrittenOff)
            ->and(StockMovement::query()->where('custody_record_id', $record->id)->exists())->toBeFalse();
    });

    it('refuses a decision on a good return', function () {
        $record = makeCustody($this->w->employee->employee, '1');
        actingAsUser($this->w->storekeeper);
        $returnId = $this->postJson("/api/v1/custody/{$record->id}/return", ['quantity' => '1', 'condition' => 'good', 'file' => UploadedFile::fake()->create('proof.pdf', 10, 'application/pdf')])->json('data.id');

        actingAsUser($this->w->admin);
        $this->postJson("/api/v1/custody-returns/{$returnId}/decision", ['decision' => 'repaired', 'reason' => 'x'])->assertUnprocessable();
    });

    it('is only for custody.manage (storekeeper); decisions only for custody.write_off (Administration)', function () {
        $record = makeCustody($this->w->employee->employee, '1');

        foreach ([$this->w->employee, $this->w->admin, $this->w->hr, $this->w->manager] as $refused) {
            actingAsUser($refused);
            $this->postJson("/api/v1/custody/{$record->id}/return", [])->assertForbidden();
        }

        $return = CustodyReturn::factory()->damaged()->create(['custody_record_id' => $record->id]);
        actingAsUser($this->w->storekeeper);
        $this->postJson("/api/v1/custody-returns/{$return->id}/decision", [])->assertForbidden();
    });
});

describe('POST custody/{id}/write-off', function () {
    it('lets Administration write off (part of) a custody with a reason; no stock movement', function () {
        $record = makeCustody($this->w->employee->employee, '3');
        actingAsUser($this->w->admin);

        $this->postJson("/api/v1/custody/{$record->id}/write-off", ['quantity' => '1', 'reason' => 'مفقود'])->assertCreated()->assertJsonPath('data.reason', 'مفقود');
        expect($record->refresh()->status)->toBe(CustodyStatus::Open);

        $this->postJson("/api/v1/custody/{$record->id}/write-off", ['quantity' => '2', 'reason' => 'مفقود'])->assertCreated();
        expect($record->refresh()->status)->toBe(CustodyStatus::WrittenOff)
            ->and((float) $record->item->refresh()->current_stock)->toBe(10.0);

        actingAsUser($this->w->employee);
        $this->getJson("/api/v1/employees/{$this->w->employee->employee_id}/custody")->assertJsonCount(0, 'data');
    });

    it('marks a lost serial unit as written off', function () {
        [$item, $unit] = serialStoreItem();
        $record = makeCustody($this->w->employee->employee, '1', $item, $unit);
        actingAsUser($this->w->admin);

        $this->postJson("/api/v1/custody/{$record->id}/write-off", ['quantity' => '1', 'reason' => 'مفقود'])->assertCreated();

        expect($unit->refresh()->status)->toBe(StoreUnitStatus::WrittenOff);
    });

    it('requires a reason and custody.write_off', function () {
        $record = makeCustody($this->w->employee->employee, '1');

        actingAsUser($this->w->admin);
        $this->postJson("/api/v1/custody/{$record->id}/write-off", ['quantity' => '1'])->assertUnprocessable()->assertJsonValidationErrors('reason');

        actingAsUser($this->w->storekeeper);
        $this->postJson("/api/v1/custody/{$record->id}/write-off", ['quantity' => '1', 'reason' => 'x'])->assertForbidden();
    });
});

describe('POST custody/{id}/transfer', function () {
    it('transfers to another employee with a new handover record; no stock movement', function () {
        $record = makeCustody($this->w->employee->employee, '2');
        actingAsUser($this->w->storekeeper);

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

    it('transfers to a department, received by its manager', function () {
        actingAsUser($this->w->storekeeper);

        $first = makeCustody($this->w->employee->employee);
        $handover = Handover::query()->findOrFail($this->postJson("/api/v1/custody/{$first->id}/transfer", ['to_type' => 'department', 'to_id' => $this->w->it->id])->assertCreated()->json('data.handover_id'));
        expect($handover->received_by_employee_id)->toBe($this->w->manager->employee_id);

        $second = makeCustody($this->w->employee->employee);
        $this->postJson("/api/v1/custody/{$second->id}/transfer", ['to_type' => 'department', 'to_id' => $this->w->it->id, 'received_by_employee_id' => $this->w->manager->employee_id])->assertCreated();

        $third = makeCustody($this->w->employee->employee);
        $this->postJson("/api/v1/custody/{$third->id}/transfer", ['to_type' => 'department', 'to_id' => $this->w->it->id, 'received_by_employee_id' => $this->w->employee->employee_id])
            ->assertUnprocessable()->assertJsonValidationErrors('received_by_employee_id');
    });

    it('refuses a partly returned record, the same holder and an inactive holder', function () {
        $record = makeCustody($this->w->employee->employee, '2');
        actingAsUser($this->w->storekeeper);

        $this->postJson("/api/v1/custody/{$record->id}/transfer", ['to_type' => 'employee', 'to_id' => $this->w->employee->employee_id])->assertUnprocessable()->assertJsonValidationErrors('to_id');

        $this->w->colleague->employee->update(['status' => 'terminated', 'terminated_at' => '2026-11-23']);
        $this->postJson("/api/v1/custody/{$record->id}/transfer", ['to_type' => 'employee', 'to_id' => $this->w->colleague->employee_id])->assertUnprocessable()->assertJsonValidationErrors('to_id');

        $this->postJson("/api/v1/custody/{$record->id}/return", ['quantity' => '1', 'condition' => 'good', 'file' => UploadedFile::fake()->create('proof.pdf', 10, 'application/pdf')])->assertCreated();
        $this->postJson("/api/v1/custody/{$record->id}/transfer", ['to_type' => 'employee', 'to_id' => $this->w->manager->employee_id])->assertUnprocessable()->assertJsonValidationErrors('custody');
        expect($record->refresh()->status)->toBe(CustodyStatus::Open);
    });

    it('is only for custody.manage', function () {
        $record = makeCustody($this->w->employee->employee);
        actingAsUser($this->w->admin);

        $this->postJson("/api/v1/custody/{$record->id}/transfer", [])->assertForbidden();
    });
});

beforeEach(fn () => Storage::fake('local'));
