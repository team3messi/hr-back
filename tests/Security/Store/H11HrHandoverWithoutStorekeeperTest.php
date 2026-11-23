<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC: H-11 (owner: "With no active storekeeper, HR can hand over (logged, never to self).")
 * Written from docs/security/audit-2026-11.md §4 only. Scenario (d2b4500): the storekeeper is away / disabled; approved item requests
 * stall because only store.handover may deliver. Safe: with NO active storekeeper an HR member can record a handover
 * (audited), never to themselves. contract notes (guard): while an active storekeeper exists, HR still cannot hand over.
 * Tagged tests FAIL on d2b4500; untagged guards pass.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Modules\Shared\Models\AuditLog;
use Modules\Store\Models\Handover;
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

function h11Handover($test, string $recipientEmployeeId)
{
    return $test->postJson('/api/v1/handovers', [
        'recipient_type' => 'employee', 'recipient_id' => $recipientEmployeeId, 'reason' => 'Storekeeper away',
        'lines' => [['item_id' => test()->paper->id, 'quantity' => 2]],
    ]);
}

it('H-11: with no active storekeeper, HR records a handover, and it is audited', function () {
    $this->s['keeper']->update(['is_active' => false]);
    Sanctum::actingAs($this->s['hr']);
    $before = AuditLog::query()->pluck('id')->all();

    h11Handover($this, $this->s['employee']->id)->assertCreated();

    $handover = Handover::query()->latest('created_at')->firstOrFail();
    expect(AuditLog::query()->whereNotIn('id', $before)->get()
        ->contains(fn (AuditLog $row): bool => $row->subject_id === $handover->id || str_contains(json_encode($row->meta) ?: '', $handover->id)))
        ->toBeTrue('H-11: the HR handover was not audited');
});

it('H-11 guard: even with no active storekeeper, HR never hands over to themselves', function () {
    $this->s['keeper']->update(['is_active' => false]);
    Sanctum::actingAs($this->s['hr']);

    expect(h11Handover($this, (string) $this->s['hr']->employee_id)->status())->toBeIn([403, 422]);
});

it('H-11 guard (decided, H-24): while an active storekeeper exists, HR cannot hand over', function () {
    Sanctum::actingAs($this->s['hr']);

    expect(h11Handover($this, $this->s['employee']->id)->status())->toBe(403);
});
