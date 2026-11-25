<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (docs/the rooms decisions RM-R3, RM-R4, RM-R5, RM-R8, RM-R9, FULL tier, security review, 2026-11-23). Target: tests/Security/Rooms/.
 * Written from the approved plan only (not from the implementation). Picks: RoomsSupport.php.
 * - RM-R4-2 registration handover: HR registers items in a room WITHOUT stock: a numbered handover (HO-YYYY-NNNN, kind
 * registration), no stock movement, a new item created returnable with zero stock (audited); department custody of
 * the room's department with room, condition, serial; nobody else may register;
 * - RM-R4-1: a store handover to a room lowers stock and places the custody in that room; a room of another department → 422;
 * - RM-R5: splitting by condition makes two records from the same handover line (audited); an invalid quantity → 422;
 * - RM-R9: moving custody between rooms is a transfer, audited, by those with transfer rights only;
 * - RM-R8 / RM-R3: HR sets an employee's room; the room view shows that employee's personal custody in a separate read-only
 * section, never among the room's lines; an employee of the room still sees nothing of it.
 * Tagged: fails today (no rooms).
 */

use Illuminate\Support\Facades\DB;
use Modules\Store\Models\StoreItem;

require_once __DIR__.'/RoomsSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->w = rmWorld();
    $this->room = rmRoom($this->w->hr, $this->w->it, ['name_ar' => 'غرفة البرمجة 1', 'responsible_employee_id' => $this->w->colleague->employee_id]);
    $this->room2 = rmRoom($this->w->hr, $this->w->it, ['name_ar' => 'غرفة البرمجة 2']);
    $this->opsRoom = rmRoom($this->w->hr, $this->w->ops);
    $this->ac = StoreItem::factory()->returnable()->create(['name_ar' => 'مكيف هواء']);
    stStock($this->ac, '5');
});

it('ROOMS (RM-R4-2): HR registers a room\'s contents without stock: a numbered handover, no movement, a new item at zero stock (audited)', function () {
    $movements = DB::table('stock_movements')->count();
    $r = rmRegister($this->w->hr, $this->room, [
        ['item_id' => $this->ac->id, 'quantity' => 2, 'condition' => 'used', 'serial' => 'AC-778'],
        ['item_name' => 'ستارة نافذة', 'quantity' => 3, 'condition' => 'new'],
    ]);
    expect($r->status())->toBe(201, 'R4-2: HR cannot register room contents: '.$r->status());
    $handover = DB::table('handovers')->where('id', $r->json('data.id'))->first();
    expect($handover?->kind)->toBe('registration')
        ->and((string) $handover?->number)->toMatch('/^HO-\d{4}-\d{4,}$/')
        ->and(DB::table('stock_movements')->count())->toBe($movements, 'R4-2: a registration moved stock')
        ->and((float) $this->ac->fresh()->current_stock)->toBe(5.0);
    $curtain = DB::table('store_items')->where('name_ar', 'ستارة نافذة')->first();
    expect($curtain)->not->toBeNull('R4-2: the unknown item was not created')
        ->and($curtain->kind)->toBe('returnable')->and((float) $curtain->current_stock)->toBe(0.0);
    expect(DB::table('audit_logs')->where('subject_id', $curtain->id)->exists())->toBeTrue('R4-2: the on-the-fly item is not audited');
    $records = collect(rmRoomRecords($this->room));
    expect($records->pluck('holder_department_id')->unique()->all())->toBe([$this->w->it->id])
        ->and($records->firstWhere('item_id', $this->ac->id)?->condition)->toBe('used')
        ->and($records->firstWhere('item_id', $this->ac->id)?->serial)->toBe('AC-778');
});

it('ROOMS (RM-R4-2): nobody but HR registers room contents (nothing is created)', function () {
    $before = [DB::table('handovers')->count(), DB::table('custody_records')->count(), DB::table('store_items')->count()];
    foreach (['storekeeper', 'manager', 'colleague', 'employee', 'ceo', 'sysadmin'] as $who) {
        $s = rmRegister($this->w->{$who}, $this->room, [['item_name' => 'مروحة', 'quantity' => 1, 'condition' => 'new']])->status();
        expect($s)->toBeIn([403, 404], "R4-2: {$who} registered room contents ({$s})");
    }
    expect([DB::table('handovers')->count(), DB::table('custody_records')->count(), DB::table('store_items')->count()])->toBe($before);
});

it('ROOMS (RM-R4-1): a store handover to a room lowers stock and places the custody there; a room of another department → 422', function () {
    $hand = fn (string $room) => rmCall($this->w->storekeeper, 'POST', '/api/v1/handovers', [
        'recipient_type' => 'department', 'recipient_id' => $this->w->it->id, 'room_id' => $room, 'reason' => 'Room kit',
        'lines' => [['item_id' => $this->ac->id, 'quantity' => 1]],
    ]);
    $before = DB::table('custody_records')->count();
    expect($hand($this->opsRoom)->status())->toBe(422, 'R4-1: an IT handover was placed in an OPS room')
        ->and(DB::table('custody_records')->count())->toBe($before);
    expect($hand($this->room)->status())->toBe(201);
    expect((float) $this->ac->fresh()->current_stock)->toBe(4.0)
        ->and(collect(rmRoomRecords($this->room))->where('item_id', $this->ac->id)->count())->toBe(1, 'R4-1: the custody is not in the room');
});

it('ROOMS (RM-R5): splitting by condition makes two records of the same handover line (audited); invalid quantities and non-HR are refused', function () {
    rmRegister($this->w->hr, $this->room, [['item_id' => $this->ac->id, 'quantity' => 4, 'condition' => 'used']])->assertCreated();
    $record = rmRoomRecords($this->room)[0];
    foreach (['manager', 'colleague', 'employee'] as $who) {
        expect(rmCall($this->w->{$who}, 'POST', "/api/v1/custody/{$record->id}/split", ['condition' => 'damaged', 'quantity' => 1])->status())
            ->toBeIn([403, 404], "R5: {$who} split room custody");
    }
    foreach ([0, 4, 5] as $bad) {
        expect(rmCall($this->w->hr, 'POST', "/api/v1/custody/{$record->id}/split", ['condition' => 'damaged', 'quantity' => $bad])->status())
            ->toBe(422, "R5: a split of {$bad} of 4 was accepted");
    }
    expect(rmCall($this->w->hr, 'POST', "/api/v1/custody/{$record->id}/split", ['condition' => 'damaged', 'quantity' => 1])->status())->toBeIn([200, 201]);
    $records = collect(rmRoomRecords($this->room));
    expect($records->map(fn ($r): string => $r->condition.':'.(float) $r->quantity)->sort()->values()->all())->toBe(['damaged:1', 'used:3'])
        ->and($records->pluck('handover_line_id')->unique()->count())->toBe(1, 'R5: the split records do not share the handover line')
        ->and(DB::table('audit_logs')->where('actor_user_id', $this->w->hr->id)->whereIn('subject_id', $records->pluck('id'))->exists())->toBeTrue('R5: the split is not audited');
});

it('ROOMS (RM-R9): moving custody between rooms is a transfer, audited; no transfer right → refused', function () {
    rmRegister($this->w->hr, $this->room, [['item_id' => $this->ac->id, 'quantity' => 1, 'condition' => 'used']])->assertCreated();
    $record = rmRoomRecords($this->room)[0];
    foreach (['manager', 'colleague', 'employee'] as $who) {
        expect(rmCall($this->w->{$who}, 'POST', "/api/v1/custody/{$record->id}/transfer", ['room_id' => $this->room2])->status())
            ->toBeIn([403, 404], "R9: {$who} moved room custody");
    }
    expect(rmCall($this->w->storekeeper, 'POST', "/api/v1/custody/{$record->id}/transfer", ['room_id' => $this->room2])->status())->toBeIn([200, 201]);
    expect(DB::table('custody_records')->where('room_id', $this->room2)->where('status', 'open')->where('item_id', $this->ac->id)->exists())->toBeTrue('R9: the custody is not in the new room')
        ->and(DB::table('audit_logs')->where('actor_user_id', $this->w->storekeeper->id)->where(fn ($q) => $q->where('meta', 'like', '%'.$this->room2.'%')->orWhere('new_values', 'like', '%'.$this->room2.'%'))->exists())
        ->toBeTrue('R9: the room move is not audited');
});

it('ROOMS (RM-R8/RM-R3): HR sets an employee\'s room; personal custody shows in a separate read-only section; the employee still sees nothing', function () {
    expect(rmCall($this->w->manager, 'PATCH', "/api/v1/employees/{$this->w->employee->employee_id}", ['room_id' => $this->room])->status())->toBeIn([403, 422]);
    expect(DB::table('employees')->where('id', $this->w->employee->employee_id)->value('room_id'))->toBeNull('R8: the head set an employee\'s room');
    expect(rmCall($this->w->hr, 'PATCH', "/api/v1/employees/{$this->w->employee->employee_id}", ['room_id' => $this->room])->status())->toBe(200);
    $laptop = makeCustody($this->w->employee->employee, '1'); // personal custody
    rmRegister($this->w->hr, $this->room, [['item_id' => $this->ac->id, 'quantity' => 1, 'condition' => 'used']])->assertCreated();

    $view = rmCall($this->w->hr, 'GET', "/api/v1/rooms/{$this->room}/custody")->assertOk()->json('data');
    expect(in_array($laptop->id, collect($view['lines'] ?? [])->pluck('id')->all(), true))->toBeFalse('R3: personal custody is counted among the room lines')
        ->and(in_array($laptop->id, collect($view['personal'] ?? [])->pluck('id')->all(), true))->toBeTrue('R8: the room view misses the personal-custody section');
    expect(DB::table('custody_records')->where('id', $laptop->id)->value('room_id'))->toBeNull('R3: personal custody was placed in the room');
    expect(rmCall($this->w->employee, 'GET', "/api/v1/rooms/{$this->room}/custody")->status())->toBe(404, 'R11: an employee of the room sees it');
});
