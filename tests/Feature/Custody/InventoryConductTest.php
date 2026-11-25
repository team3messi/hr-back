<?php

declare(strict_types=1);

/*
 * V38: `inventory.conduct` (hr by default, not sensitive) opens a count of any room or department (POST
 * inventory-counts), sees it and fills / submits it; the follow-up person, the heads and the room's responsible keep
 * counting their own. One open count per room / per department's room-less custody.
 */

use Illuminate\Support\Facades\DB;
use Modules\Custody\Models\InventoryCount;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;
use Modules\Store\Models\StoreItem;
use Spatie\Permission\Models\Role as RoleModel;

require_once dirname(__DIR__, 2).'/Security/Rooms/RoomsSupport.php';

beforeEach(function () {
    $this->w = rmWorld();
    $this->room = rmRoom($this->w->hr, $this->w->it, ['name_ar' => 'غرفة الجرد', 'responsible_employee_id' => $this->w->colleague->employee_id]);
    rmRegister($this->w->hr, $this->room, [['item_id' => StoreItem::factory()->returnable()->create()->id, 'quantity' => 4, 'condition' => 'used']])->assertCreated();
    // A conductor who is nothing else: an ops employee, not the room's responsible nor any department's follower / head.
    $this->conductor = $this->w->opsWorker;
    $this->conductor->givePermissionTo(Permission::InventoryConduct->value);
});

it('gives inventory.conduct to the hr role by default, as a non-sensitive permission', function () {
    expect(RoleModel::findByName(Role::Hr->value, 'web')->hasPermissionTo(Permission::InventoryConduct->value))->toBeTrue()
        ->and(Permission::InventoryConduct->isSensitive())->toBeFalse()
        ->and(__('labels.permissions.inventory.conduct', [], 'ar'))->toBe('تنفيذ الجرد')
        ->and(__('labels.permissions.inventory.conduct', [], 'en'))->toBe('Conduct inventory counts');
});

it('lets only a conductor open a count (403 for the room responsible, heads, the storekeeper, employees)', function () {
    foreach (['colleague', 'manager', 'opsHead', 'storekeeper', 'employee', 'ceo', 'sysadmin'] as $who) {
        rmCall($this->w->{$who}, 'POST', '/api/v1/inventory-counts', ['room_id' => $this->room])->assertForbidden();
        rmCall($this->w->{$who}, 'POST', '/api/v1/inventory-counts', [])->assertForbidden(); // authorized before validation
    }

    expect(DB::table('inventory_counts')->count())->toBe(0);

    rmCall($this->w->hr, 'POST', '/api/v1/inventory-counts', ['room_id' => $this->room])->assertCreated()
        ->assertJsonPath('data.status', 'open');
});

it('opens a room count due today with lines pre-filled from the room, then a conductor fills and signs it', function () {
    $id = (string) rmCall($this->conductor, 'POST', '/api/v1/inventory-counts', ['room_id' => $this->room])->assertCreated()->json('data.id');
    $count = InventoryCount::query()->findOrFail($id);
    $line = DB::table('inventory_count_lines')->where('inventory_count_id', $id)->first();

    expect($count->schedule_id)->toBeNull()
        ->and($count->department_id)->toBe($this->w->it->id)
        ->and($count->due_on->toDateString())->toBe(now()->toDateString())
        ->and((float) $line->counted_quantity)->toBe(4.0)
        ->and($line->condition)->toBe('used');

    rmCall($this->conductor, 'GET', "/api/v1/inventory-counts/{$id}")->assertOk();
    expect(rmCall($this->conductor, 'GET', '/api/v1/inventory-counts')->assertOk()->json('data.*.id'))->toContain($id);
    rmCall($this->conductor, 'PUT', "/api/v1/inventory-counts/{$id}/lines", ['lines' => [['id' => $line->id, 'counted_quantity' => 3]]])->assertOk();
    rmCall($this->conductor, 'POST', "/api/v1/inventory-counts/{$id}/submit", ['password' => 'password1'])->assertOk()
        ->assertJsonPath('data.status', 'completed');

    expect($count->fresh()?->signed_by_employee_id)->toBe($this->conductor->employee_id);
});

it('keeps the room responsible counting their own room (fill and submit), without opening counts', function () {
    $id = (string) rmCall($this->w->hr, 'POST', '/api/v1/inventory-counts', ['room_id' => $this->room])->assertCreated()->json('data.id');

    rmCall($this->w->colleague, 'POST', "/api/v1/inventory-counts/{$id}/submit", ['password' => 'password1'])->assertOk()
        ->assertJsonPath('data.status', 'completed');
    // Someone who neither sees the room nor conducts: 404 (R11), not 403.
    rmCall($this->w->employee, 'GET', "/api/v1/inventory-counts/{$id}")->assertNotFound();
});

it('allows one open count per room: a second → 409 count_already_open, a new one after the first is submitted', function () {
    $id = (string) rmCall($this->conductor, 'POST', '/api/v1/inventory-counts', ['room_id' => $this->room])->assertCreated()->json('data.id');

    rmCall($this->w->hr, 'POST', '/api/v1/inventory-counts', ['room_id' => $this->room])->assertStatus(409)
        ->assertJsonPath('code', 'count_already_open');
    expect(DB::table('inventory_counts')->where('room_id', $this->room)->count())->toBe(1);

    rmCall($this->conductor, 'POST', "/api/v1/inventory-counts/{$id}/submit", ['password' => 'password1'])->assertOk();
    rmCall($this->conductor, 'POST', '/api/v1/inventory-counts', ['room_id' => $this->room])->assertCreated();
});

it('opens a department\'s room-less count once (409 after), 422 when it holds no shared custody outside rooms', function () {
    rmCall($this->conductor, 'POST', '/api/v1/inventory-counts', ['department_id' => $this->w->it->id])->assertUnprocessable()
        ->assertJsonValidationErrors('department_id');

    makeCustody($this->w->it, '2');
    $id = (string) rmCall($this->conductor, 'POST', '/api/v1/inventory-counts', ['department_id' => $this->w->it->id])->assertCreated()
        ->assertJsonPath('data.status', 'open')->json('data.id');
    rmCall($this->conductor, 'POST', '/api/v1/inventory-counts', ['department_id' => $this->w->it->id])->assertStatus(409);
    // The room's count is a separate target.
    rmCall($this->conductor, 'POST', '/api/v1/inventory-counts', ['room_id' => $this->room])->assertCreated();

    $line = DB::table('inventory_count_lines')->where('inventory_count_id', $id)->first();
    rmCall($this->conductor, 'PUT', "/api/v1/inventory-counts/{$id}/lines", ['lines' => [['id' => $line->id, 'counted_quantity' => 2]]])->assertOk();
    rmCall($this->conductor, 'POST', "/api/v1/inventory-counts/{$id}/submit")->assertOk()->assertJsonPath('data.status', 'completed');
});

it('validates the target: exactly one of room_id / department_id, an existing active room', function () {
    rmCall($this->conductor, 'POST', '/api/v1/inventory-counts', [])->assertUnprocessable()->assertJsonValidationErrors(['room_id', 'department_id']);
    rmCall($this->conductor, 'POST', '/api/v1/inventory-counts', ['room_id' => $this->room, 'department_id' => $this->w->it->id])->assertUnprocessable();
    rmCall($this->conductor, 'POST', '/api/v1/inventory-counts', ['room_id' => (string) str()->uuid7()])->assertUnprocessable()->assertJsonValidationErrors('room_id');

    DB::table('rooms')->where('id', $this->room)->update(['is_active' => false]);
    rmCall($this->conductor, 'POST', '/api/v1/inventory-counts', ['room_id' => $this->room])->assertUnprocessable()->assertJsonValidationErrors('room_id');
});
