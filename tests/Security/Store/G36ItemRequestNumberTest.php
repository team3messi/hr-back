<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (Phase 10, owner decision "Fixed instead", G-36; a PDF requirement: "record … the request number").
 * Item requests get a human-readable number IR-YYYY-NNNN (sequential per year, gapless, like HO / TL / WR), shown in the
 * item-request resource and on the handover print.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Modules\Store\Models\ItemRequest;
use Modules\Store\Models\ItemRequestLine;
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

function g36Submit($test): array
{
    Sanctum::actingAs($test->s['user']);

    return (array) $test->postJson('/api/v1/item-requests', ['lines' => [['item_id' => $test->paper->id, 'quantity' => 1]], 'reason' => 'Office'])
        ->assertCreated()->json('data');
}

it('G-36: item requests carry a sequential IR-YYYY-NNNN number in the API', function () {
    $a = g36Submit($this);
    $b = g36Submit($this);

    expect($a['number'] ?? null)->toMatch('/^IR-2026-\d{4}$/')
        ->and($b['number'] ?? null)->toMatch('/^IR-2026-\d{4}$/')
        ->and((int) substr((string) $b['number'], -4))->toBe((int) substr((string) $a['number'], -4) + 1);

    Sanctum::actingAs($this->s['user']);
    expect($this->getJson("/api/v1/item-requests/{$a['id']}")->assertOk()->json('data.number'))->toBe($a['number']);
});

it('G-36: the handover print shows the item request number', function () {
    $request = g36Submit($this);
    stApprove(ItemRequest::query()->findOrFail($request['id']), $this->s['managerUser']);
    stApprove(ItemRequest::query()->findOrFail($request['id']), $this->s['hr']);
    $line = ItemRequestLine::query()->where('item_request_id', $request['id'])->firstOrFail();

    Sanctum::actingAs($this->s['keeper']);
    $handover = $this->postJson("/api/v1/item-requests/{$request['id']}/handovers", ['lines' => [['line_id' => $line->id, 'quantity' => 1]]])->assertCreated()->json('data.id');

    expect($this->get("/api/v1/handovers/{$handover}/print")->assertOk()->getContent())->toContain((string) ($request['number'] ?? 'IR-MISSING'));
});
