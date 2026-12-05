<?php

declare(strict_types=1);

use Modules\Custody\Models\CustodyRecord;
use Modules\Store\Enums\HandoverKind;
use Modules\Store\Models\Handover;
use Modules\Store\Models\StockMovement;
use Modules\Store\Models\StoreItem;

require_once __DIR__.'/CustodyFixtures.php';

/*
 * V54: HR records custody an employee already holds, without a request and without stock: one
 * registration handover to the employee, who acknowledges it.
 */
beforeEach(function () {
    $this->w = custodyWorld();
    $this->employee = $this->w->employee->employee;
    $this->employee->update(['hire_date' => '2020-01-01']);
    $this->url = "/api/v1/employees/{$this->employee->id}/custody/registrations";
});

it('records existing custody with its serial, condition and date, moving no stock', function () {
    $laptop = StoreItem::factory()->returnable()->withStock('4')->create();
    actingAsUser($this->w->hr);

    $number = $this->postJson($this->url, [
        'given_on' => '2025-03-10',
        'lines' => [
            ['item_id' => $laptop->id, 'quantity' => '1', 'condition' => 'used', 'serial' => ' SN-4471 ', 'notes' => 'لابتوب العمل'],
            ['item_name' => 'سماعة رأس', 'quantity' => '2', 'condition' => 'new'],
        ],
    ])->assertCreated()->json('data.number');

    $handover = Handover::query()->where('number', $number)->sole();
    expect($handover->kind)->toBe(HandoverKind::Registration)
        ->and($handover->recipient_employee_id)->toBe($this->employee->id)
        ->and($handover->received_by_employee_id)->toBe($this->employee->id)
        ->and($handover->acknowledged_at)->toBeNull()
        ->and($handover->handed_over_at->toDateString())->toBe('2025-03-10');

    $records = CustodyRecord::query()->where('holder_employee_id', $this->employee->id)->orderBy('created_at')->get();
    expect($records)->toHaveCount(2)
        ->and($records[0]->serial)->toBe('SN-4471')
        ->and($records[0]->notes)->toBe('لابتوب العمل')
        ->and($records[0]->opened_at->toDateString())->toBe('2025-03-10')
        ->and(StoreItem::query()->where('name_ar', 'سماعة رأس')->exists())->toBeTrue()
        ->and(StockMovement::query()->count())->toBe(0)
        ->and($laptop->refresh()->current_stock)->toEqual('4.000');

    // The employee confirms it like any handover.
    actingAsUser($this->w->employee);
    $this->postJson("/api/v1/handovers/{$handover->id}/acknowledge")->assertOk();
});

it('is for HR only: the storekeeper does not see employee records, the employee may not add their own', function () {
    $item = StoreItem::factory()->returnable()->withStock('0')->create();
    $line = ['lines' => [['item_id' => $item->id, 'quantity' => '1', 'condition' => 'used']]];

    actingAsUser($this->w->storekeeper);
    $this->postJson($this->url, $line)->assertNotFound();

    actingAsUser($this->w->employee);
    $this->postJson($this->url, $line)->assertForbidden();

    expect(Handover::query()->count())->toBe(0);
});

it('refuses oneself, a date in the future or before the hire date, and empty lines', function () {
    $item = StoreItem::factory()->returnable()->withStock('0')->create();
    $line = [['item_id' => $item->id, 'quantity' => '1', 'condition' => 'used']];
    actingAsUser($this->w->hr);

    $this->postJson("/api/v1/employees/{$this->w->hr->employee_id}/custody/registrations", ['lines' => $line])
        ->assertUnprocessable()->assertJsonValidationErrors('employee');
    $this->postJson($this->url, ['lines' => $line, 'given_on' => '2026-12-30'])->assertUnprocessable()->assertJsonValidationErrors('given_on');
    $this->postJson($this->url, ['lines' => $line, 'given_on' => '1990-01-01'])->assertUnprocessable()->assertJsonValidationErrors('given_on');
    $this->postJson($this->url, ['lines' => []])->assertUnprocessable()->assertJsonValidationErrors('lines');

    expect(Handover::query()->count())->toBe(0);
});
