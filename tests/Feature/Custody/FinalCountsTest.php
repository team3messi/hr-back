<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Custody\Actions\ProcessInventoryCounts;
use Modules\Custody\Enums\CountStatus;
use Modules\Custody\Models\DepartmentCustodyFollower;
use Modules\Custody\Models\InventoryCount;
use Modules\Custody\Models\InventoryCountSchedule;
use Modules\Custody\Models\Room;
use Modules\Store\Models\StockMovement;

require_once __DIR__.'/CustodyFixtures.php';

/*
 * V38: no review step. A submitted count is final (`completed`), never edited or submitted again; the old review
 * endpoint answers 410 Gone; nothing is applied to custody or stock; one open count per room / department stays.
 */
beforeEach(function () {
    $this->w = custodyWorld(); // Tue 2026-11-24
    $this->record = makeCustody($this->w->it, '4');
    DepartmentCustodyFollower::factory()->create(['department_id' => $this->w->it->id, 'employee_id' => $this->w->colleague->employee_id]);
    InventoryCountSchedule::factory()->create(['next_due_on' => '2026-11-24']);
    app(ProcessInventoryCounts::class)->handle();
    $this->count = InventoryCount::query()->whereNull('room_id')->sole();
});

it('completes a count at submit; it is final: no new lines, no second submit; custody and stock untouched', function () {
    $line = $this->count->lines()->sole()->id;
    $movements = StockMovement::query()->count();
    actingAsUser($this->w->colleague);

    $this->putJson("/api/v1/inventory-counts/{$this->count->id}/lines", ['lines' => [['id' => $line, 'counted_quantity' => '2']]])->assertOk();
    $this->postJson("/api/v1/inventory-counts/{$this->count->id}/submit")->assertOk()
        ->assertJsonPath('data.status', 'completed')
        ->assertJsonPath('data.reviewed_by_user_id', null);

    $this->putJson("/api/v1/inventory-counts/{$this->count->id}/lines", ['lines' => [['id' => $line, 'counted_quantity' => '4']]])->assertUnprocessable();
    $this->postJson("/api/v1/inventory-counts/{$this->count->id}/submit")->assertUnprocessable()->assertJsonValidationErrors('count');

    expect((string) $this->record->fresh()->quantity)->toBe('4.000')
        ->and(StockMovement::query()->count())->toBe($movements)
        ->and($this->count->fresh()->has_differences)->toBeTrue();
});

it('answers 410 Gone with a clear message on the old review endpoint, in English and Arabic, for any id; 401 without a session', function () {
    actingAsUser($this->w->admin);

    $this->postJson("/api/v1/inventory-counts/{$this->count->id}/review")->assertStatus(410)
        ->assertJsonPath('message', 'Inventory count review was removed: a submitted count is final.');
    $this->withHeader('Accept-Language', 'ar')->postJson('/api/v1/inventory-counts/'.str()->uuid7().'/review')->assertStatus(410)
        ->assertJsonPath('message', 'أُلغيت مراجعة الجرد: الجرد المُرسل نهائي.');

    app('auth')->forgetGuards();
    $this->withHeader('Authorization', '')->postJson("/api/v1/inventory-counts/{$this->count->id}/review")->assertUnauthorized();
});

it('lists counts by the new statuses only (open | completed)', function () {
    actingAsUser($this->w->admin);

    $this->getJson('/api/v1/inventory-counts?status=completed')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/inventory-counts?status=open')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/inventory-counts?status=submitted')->assertUnprocessable()->assertJsonValidationErrors('status');
});

it('keeps one open count per room and per department; a completed one does not block the next', function () {
    $room = Room::query()->create(['department_id' => $this->w->it->id, 'name_ar' => 'غرفة الجرد', 'general' => false, 'is_active' => true]);
    InventoryCount::factory()->create(['department_id' => $this->w->it->id, 'room_id' => $room->id, 'status' => CountStatus::Open]);

    expect(fn () => DB::transaction(fn () => InventoryCount::factory()->create(['department_id' => $this->w->it->id, 'room_id' => $room->id, 'status' => CountStatus::Open])))
        ->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => InventoryCount::factory()->create(['department_id' => $this->w->it->id, 'room_id' => null, 'status' => CountStatus::Open])))
        ->toThrow(QueryException::class);

    InventoryCount::query()->where('room_id', $room->id)->update(['status' => CountStatus::Completed]);
    InventoryCount::factory()->create(['department_id' => $this->w->it->id, 'room_id' => $room->id, 'status' => CountStatus::Open]);

    expect(InventoryCount::query()->where('room_id', $room->id)->count())->toBe(2);
});
