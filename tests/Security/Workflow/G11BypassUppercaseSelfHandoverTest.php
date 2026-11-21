<?php

declare(strict_types=1);

/*
 * BYPASS PROBE (re-verification, belongs in tests/Security/Workflow/). G-11 / H-04 storekeeper hands stock to self.
 * Fix: HandoverService.php:213-219 (record) compares $actor->employee_id === $recipientId / $receivedBy with ===.
 * DirectHandoverRequest rules: recipient_id / received_by_employee_id are only 'uuid' (case-insensitive);
 * HandoverService::receiver() (HandoverService.php:308-337) returns the RAW recipient id for an employee
 * (isActive() = whereKey, case-insensitive) and the RAW chosen receiver for a department. So:
 *  (a) recipient_type employee, recipient_id = strtoupper(own) → stock deducted to oneself;
 *  (b) recipient_type department (own department), received_by_employee_id = strtoupper(own) → oneself receives.
 * Safe: 403/422 and the stock unchanged.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Modules\Store\Models\StoreItem;

require_once dirname(__DIR__, 2).'/Feature/Leave/Support/helpers.php';
require_once dirname(__DIR__, 2).'/Feature/Store/StoreHelpers.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    Storage::fake('local');
    $this->travelTo('2026-11-20 10:00:00');
    $this->s = stSetup();
    $this->paper = StoreItem::factory()->create(['name_ar' => 'ورق']);
    stStock($this->paper, '10');
});

it('G-11 bypass (a): the storekeeper cannot hand stock to themselves with an upper-cased employee id', function () {
    Sanctum::actingAs($this->s['keeper']);

    $status = $this->postJson('/api/v1/handovers', [
        'recipient_type' => 'employee', 'recipient_id' => strtoupper((string) $this->s['keeper']->employee_id), 'reason' => 'Kit',
        'lines' => [['item_id' => $this->paper->id, 'quantity' => 5]],
    ])->status();

    expect($status)->toBeIn([403, 422])
        ->and((string) $this->paper->fresh()->current_stock)->toStartWith('10');
});

it('G-11 bypass (b): the storekeeper cannot receive a department handover themselves with an upper-cased id', function () {
    $this->s['keeper']->employee->update(['department_id' => $this->s['department']->id]);
    Sanctum::actingAs($this->s['keeper']->fresh());

    $status = $this->postJson('/api/v1/handovers', [
        'recipient_type' => 'department', 'recipient_id' => $this->s['department']->id,
        'received_by_employee_id' => strtoupper((string) $this->s['keeper']->employee_id), 'reason' => 'Kit',
        'lines' => [['item_id' => $this->paper->id, 'quantity' => 5]],
    ])->status();

    expect($status)->toBeIn([403, 422]);
});
