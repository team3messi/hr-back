<?php

declare(strict_types=1);

/*
 * BYPASS PROBE (re-verification of G-36). Target: tests/Security/Store/.
 * Fix: Store/Actions/SubmitItemRequest.php:61 (DocumentNumber inside the submit transaction); `number` became
 * fillable (Store/Models/ItemRequest.php:54).
 * Scenarios:
 *  1. A client sends its own `number` in POST item-requests: it must be ignored (mass-assignment through fillable),
 *     the server number is assigned. SAFE: number matches IR-2026-NNNN and != the forged one.
 *  2. An on-behalf submission (the department manager for an employee) gets a number too, sequential with the
 *     employee's own submission (same counter, no gap, no duplicate).
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Modules\Store\Models\ItemRequest;
use Modules\Store\Models\StoreItem;

require_once dirname(__DIR__, 2).'/Feature/Store/StoreHelpers.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    Storage::fake('local');
    $this->travelTo('2026-11-20 10:00:00');
    $this->s = stSetup();
    $this->paper = StoreItem::factory()->create(['name_ar' => 'ورق']);
    stStock($this->paper, '10');
});

it('G-36 bypass: a client-supplied number is ignored', function () {
    Sanctum::actingAs($this->s['user']);
    $data = (array) $this->postJson('/api/v1/item-requests', ['number' => 'IR-2026-0777', 'lines' => [['item_id' => $this->paper->id, 'quantity' => 1]]])
        ->assertCreated()->json('data');

    expect($data['number'] ?? null)->toMatch('/^IR-2026-\d{4}$/')->not->toBe('IR-2026-0777')
        ->and(ItemRequest::query()->where('number', 'IR-2026-0777')->exists())->toBeFalse();
});

it('G-36 bypass: an on-behalf submission is numbered on the same gapless counter', function () {
    Sanctum::actingAs($this->s['user']);
    $own = (string) $this->postJson('/api/v1/item-requests', ['lines' => [['item_id' => $this->paper->id, 'quantity' => 1]]])->assertCreated()->json('data.number');

    Sanctum::actingAs($this->s['managerUser']);
    $behalf = (string) $this->postJson('/api/v1/item-requests', ['employee_id' => $this->s['employee']->id, 'lines' => [['item_id' => $this->paper->id, 'quantity' => 1]]])
        ->assertCreated()->json('data.number');

    expect($behalf)->toMatch('/^IR-2026-\d{4}$/')
        ->and((int) substr($behalf, -4))->toBe((int) substr($own, -4) + 1)
        ->and(ItemRequest::query()->whereNull('number')->exists())->toBeFalse();
});
