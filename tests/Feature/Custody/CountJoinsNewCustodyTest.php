<?php

declare(strict_types=1);

use Modules\Custody\Enums\CountStatus;
use Modules\Custody\Models\InventoryCount;
use Modules\Custody\Models\Room;
use Modules\Store\Models\StoreItem;

require_once __DIR__.'/CustodyFixtures.php';

/*
 * V49: a count opened on an empty room (or a department with no room-less custody yet) is not left empty for good:
 * shared custody that reaches the target while the count is open joins it as a line.
 */
beforeEach(function () {
    $this->w = custodyWorld();
    $this->room = Room::query()->create(['department_id' => $this->w->it->id, 'name_ar' => 'غرفة فارغة', 'general' => false, 'is_active' => true]);
});

it('adds the contents registered in a room to the room count already open', function () {
    actingAsUser($this->w->hr);
    $countId = $this->postJson('/api/v1/inventory-counts', ['room_id' => $this->room->id])->assertCreated()
        ->assertJsonCount(0, 'data.lines')->json('data.id');

    $item = StoreItem::factory()->returnable()->withStock('0')->create();
    $this->postJson("/api/v1/rooms/{$this->room->id}/registrations", ['lines' => [
        ['item_id' => $item->id, 'quantity' => '3', 'condition' => 'used'],
    ]])->assertCreated();

    $this->getJson("/api/v1/inventory-counts/{$countId}")->assertOk()
        ->assertJsonCount(1, 'data.lines')
        ->assertJsonPath('data.lines.0.expected_quantity', '3.000')
        ->assertJsonPath('data.lines.0.counted_quantity', '3.000');
});

it('adds new room-less department custody to the department count already open, once', function () {
    makeCustody($this->w->it, '2');
    actingAsUser($this->w->hr);
    $countId = $this->postJson('/api/v1/inventory-counts', ['department_id' => $this->w->it->id])->assertCreated()->json('data.id');

    $record = makeCustody($this->w->it, '5');

    $lines = InventoryCount::query()->findOrFail($countId)->lines();
    expect($lines->count())->toBe(2)
        ->and($lines->where('custody_record_id', $record->id)->sole()->counted_quantity)->toBeNull();
});

it('leaves completed counts, other rooms and personal custody alone', function () {
    $other = Room::query()->create(['department_id' => $this->w->it->id, 'name_ar' => 'غرفة أخرى', 'general' => false, 'is_active' => true]);
    $completed = InventoryCount::factory()->create(['department_id' => $this->w->it->id, 'room_id' => $this->room->id, 'status' => CountStatus::Completed]);
    $open = InventoryCount::factory()->create(['department_id' => $this->w->it->id, 'room_id' => $other->id, 'status' => CountStatus::Open]);

    makeCustody($this->w->employee->employee, '1');
    makeCustody($this->w->it, '1');

    expect($completed->lines()->count())->toBe(0)->and($open->lines()->count())->toBe(0);
});

it('lets HR register the contents of a room in the department they head (V50), and the count picks them up', function () {
    $hr = $this->w->hr;
    $this->w->ops->forceFill(['manager_employee_id' => $hr->employee_id])->save();
    $room = Room::query()->create(['department_id' => $this->w->ops->id, 'name_ar' => 'غرفة الموارد', 'general' => false, 'is_active' => true]);
    actingAsUser($hr);
    $countId = $this->postJson('/api/v1/inventory-counts', ['room_id' => $room->id])->assertCreated()->json('data.id');

    $item = StoreItem::factory()->returnable()->withStock('0')->create();
    $this->postJson("/api/v1/rooms/{$room->id}/registrations", ['lines' => [
        ['item_id' => $item->id, 'quantity' => '2', 'condition' => 'new'],
    ]])->assertCreated()->assertJsonPath('data.received_by.id', $hr->employee_id);

    expect(InventoryCount::query()->findOrFail($countId)->lines()->count())->toBe(1);
});
