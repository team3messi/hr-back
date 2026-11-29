<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Modules\Custody\Enums\CustodyStatus;
use Modules\Custody\Models\CustodyRecord;
use Modules\Employees\Actions\TerminateEmployee;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Organization\Models\Department;
use Modules\Store\Enums\ItemRequestStatus;
use Modules\Store\Enums\RecipientType;
use Modules\Store\Enums\StockMovementType;
use Modules\Store\Enums\StoreUnitStatus;
use Modules\Store\Events\HandoverRecorded;
use Modules\Store\Models\Handover;
use Modules\Store\Models\ItemRequest;
use Modules\Store\Models\StoreItem;
use Modules\Store\Models\StoreItemUnit;
use Modules\Store\Services\HandoverService;
use Modules\Store\Services\StockLedger;

require_once __DIR__.'/StoreHelpers.php';

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-11-20 10:00:00');
    $this->s = stSetup();
    $this->paper = StoreItem::factory()->create(['name_ar' => 'ورق']);
    $this->chair = StoreItem::factory()->returnable()->create(['name_ar' => 'كرسي']);
    stStock($this->paper, '10');
    stStock($this->chair, '3');
});

/** An approved personal request of the team's employee. */
function stApprovedRequest(array $lines, ?string $forDepartmentId = null): ItemRequest
{
    $s = test()->s;
    Sanctum::actingAs($forDepartmentId === null ? $s['user'] : $s['managerUser']);
    $id = test()->postJson('/api/v1/item-requests', array_filter(['for_department_id' => $forDepartmentId, 'lines' => $lines]))->assertCreated()->json('data.id');
    $request = ItemRequest::query()->findOrFail($id);
    // A manager's own (shared) request goes up to HR for step 1; then the final HR step needs ANOTHER HR user (E1).
    $ownRequest = $s['managerUser']->employee_id === $request->employee_id;
    stApprove($request, $ownRequest ? $s['admin'] : $s['managerUser']);

    if ($request->fresh()?->status === ItemRequestStatus::Pending) {
        stApprove($request, $ownRequest ? $s['hr'] : $s['admin']);
    }

    return $request->fresh() ?? $request;
}

describe('handing over a request (K2, K5)', function () {
    it('hands over partially, deducts the stock, opens custody for returnable items only, numbers the record', function () {
        Event::fake([HandoverRecorded::class]);
        $request = stApprovedRequest([['item_id' => $this->paper->id, 'quantity' => 5], ['item_id' => $this->chair->id, 'quantity' => 2]]);
        [$paperLine, $chairLine] = $request->lines()->get()->all();

        Sanctum::actingAs($this->s['keeper']);
        $first = $this->postJson("/api/v1/item-requests/{$request->id}/handovers", ['lines' => [
            ['line_id' => $paperLine->id, 'quantity' => 3], ['line_id' => $chairLine->id, 'quantity' => 2],
        ]])->assertCreated()
            ->assertJsonPath('data.number', 'HO-2026-0001')
            ->assertJsonPath('data.recipient_type', 'employee')
            ->assertJsonPath('data.received_by.id', $this->s['employee']->id)
            ->assertJsonCount(2, 'data.lines')
            ->json('data.id');

        expect($request->fresh()?->status)->toBe(ItemRequestStatus::PartiallyHandedOver)
            ->and($this->paper->fresh()?->current_stock)->toBe('7.000')
            ->and($this->chair->fresh()?->current_stock)->toBe('1.000')
            ->and(CustodyRecord::query()->sole())->item_id->toBe($this->chair->id)->quantity->toBe('2.000')
            ->holder_employee_id->toBe($this->s['employee']->id)->status->toBe(CustodyStatus::Open);
        Event::assertDispatched(HandoverRecorded::class, fn ($e): bool => $e->handoverId === $first);

        $this->postJson("/api/v1/item-requests/{$request->id}/handovers", ['lines' => [['line_id' => $paperLine->id, 'quantity' => 3]]])
            ->assertUnprocessable()->assertJsonValidationErrors('lines.0.quantity'); // only 2 left
        $this->postJson("/api/v1/item-requests/{$request->id}/handovers", ['lines' => [['line_id' => $paperLine->id, 'quantity' => 2]]])
            ->assertCreated()->assertJsonPath('data.number', 'HO-2026-0002');

        expect($request->fresh()?->status)->toBe(ItemRequestStatus::HandedOver);
    });

    it('refuses to hand over more than the stock (ST2) and keeps everything unchanged', function () {
        $request = stApprovedRequest([['item_id' => $this->chair->id, 'quantity' => 3], ['item_id' => $this->paper->id, 'quantity' => 1]]);
        DB::table('store_items')->where('id', $this->chair->id)->update(['current_stock' => 2]); // 2 left, 3 approved
        [$chairLine, $paperLine] = $request->lines()->get()->all();

        Sanctum::actingAs($this->s['keeper']);
        $this->postJson("/api/v1/item-requests/{$request->id}/handovers", ['lines' => [
            ['line_id' => $paperLine->id, 'quantity' => 1], ['line_id' => $chairLine->id, 'quantity' => 3],
        ]])->assertUnprocessable()->assertJsonValidationErrors('quantity');

        expect(Handover::query()->count())->toBe(0)
            ->and($this->paper->fresh()?->current_stock)->toBe('10.000')
            ->and(CustodyRecord::query()->count())->toBe(0);
    });

    it('hands serial units over one by one: each in custody', function () {
        $laptop = StoreItem::factory()->serialized()->create();
        Sanctum::actingAs($this->s['keeper']);
        $this->postJson('/api/v1/store/receipts', ['item_id' => $laptop->id, 'quantity' => 2, 'serial_numbers' => ['L1', 'L2']])->assertCreated();
        $request = stApprovedRequest([['item_id' => $laptop->id, 'quantity' => 2]]);
        $units = StoreItemUnit::query()->where('item_id', $laptop->id)->pluck('id')->all();
        $line = $request->lines()->firstOrFail();

        Sanctum::actingAs($this->s['keeper']);
        $this->postJson("/api/v1/item-requests/{$request->id}/handovers", ['lines' => [['line_id' => $line->id, 'quantity' => 2, 'unit_ids' => [$units[0]]]]])
            ->assertUnprocessable()->assertJsonValidationErrors('lines.0.unit_ids');
        $this->postJson("/api/v1/item-requests/{$request->id}/handovers", ['lines' => [['line_id' => $line->id, 'quantity' => 2, 'unit_ids' => $units]]])
            ->assertCreated()->assertJsonCount(2, 'data.lines')->assertJsonPath('data.lines.0.quantity', '1');

        expect(StoreItemUnit::query()->whereKey($units)->where('status', StoreUnitStatus::InCustody)->count())->toBe(2)
            ->and(CustodyRecord::query()->whereNotNull('unit_id')->count())->toBe(2);
    });

    it('hands a shared request to the department, received by the requester', function () {
        $request = stApprovedRequest([['item_id' => $this->chair->id, 'quantity' => 1]], $this->s['department']->id);

        Sanctum::actingAs($this->s['keeper']);
        $this->postJson("/api/v1/item-requests/{$request->id}/handovers", ['lines' => [['line_id' => $request->lines()->firstOrFail()->id, 'quantity' => 1]]])
            ->assertCreated()
            ->assertJsonPath('data.recipient_type', 'department')
            ->assertJsonPath('data.recipient_department.id', $this->s['department']->id)
            ->assertJsonPath('data.received_by.id', $this->s['manager']->id);

        expect(CustodyRecord::query()->sole()->holder_department_id)->toBe($this->s['department']->id);
    });

    it('lets Administration close the rest; only store.handover hands over', function () {
        $request = stApprovedRequest([['item_id' => $this->paper->id, 'quantity' => 5]]);

        Sanctum::actingAs($this->s['admin']);
        $this->postJson("/api/v1/item-requests/{$request->id}/handovers", ['lines' => [['line_id' => $request->lines()->firstOrFail()->id, 'quantity' => 1]]])->assertForbidden();
        $this->postJson("/api/v1/item-requests/{$request->id}/close")->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->postJson("/api/v1/item-requests/{$request->id}/close", ['note' => 'Out of budget'])->assertOk()->assertJsonPath('data.status', 'closed');

        Sanctum::actingAs($this->s['keeper']);
        $this->postJson("/api/v1/item-requests/{$request->id}/close", ['note' => 'x'])->assertForbidden();
        $this->postJson("/api/v1/item-requests/{$request->id}/handovers", ['lines' => [['line_id' => $request->lines()->firstOrFail()->id, 'quantity' => 1]]])
            ->assertUnprocessable()->assertJsonValidationErrors('item_request');
    });
});

describe('direct handovers, acknowledgment, scan, print', function () {
    it('hands over without a request with a reason; a department defaults to its manager', function () {
        Sanctum::actingAs($this->s['keeper']);
        $this->postJson('/api/v1/handovers', ['recipient_type' => 'employee', 'recipient_id' => $this->s['employee']->id, 'lines' => [['item_id' => $this->paper->id, 'quantity' => 1]]])
            ->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson('/api/v1/handovers', ['recipient_type' => 'employee', 'recipient_id' => $this->s['employee']->id, 'reason' => 'New-hire kit', 'lines' => [['item_id' => $this->paper->id, 'quantity' => 2]]])
            ->assertCreated()->assertJsonPath('data.reason', 'New-hire kit')->assertJsonPath('data.item_request_id', null);

        $this->postJson('/api/v1/handovers', ['recipient_type' => 'department', 'recipient_id' => $this->s['department']->id, 'reason' => 'Meeting room', 'lines' => [['item_id' => $this->chair->id, 'quantity' => 1]]])
            ->assertCreated()->assertJsonPath('data.received_by.id', $this->s['manager']->id);
        $this->postJson('/api/v1/handovers', ['recipient_type' => 'department', 'recipient_id' => $this->s['department']->id, 'received_by_employee_id' => Employee::factory()->create()->id, 'reason' => 'x', 'lines' => [['item_id' => $this->chair->id, 'quantity' => 1]]])
            ->assertUnprocessable()->assertJsonValidationErrors('received_by_employee_id');

        Sanctum::actingAs($this->s['admin']);
        $this->postJson('/api/v1/handovers', ['recipient_type' => 'employee', 'recipient_id' => $this->s['employee']->id, 'reason' => 'x', 'lines' => [['item_id' => $this->paper->id, 'quantity' => 1]]])->assertForbidden();
    });

    it('is acknowledged at creation: the employee confirms nothing (K2, revised 2026-11-25)', function () {
        $handover = app(HandoverService::class)->direct(RecipientType::Employee, $this->s['employee']->id, null, [['item_id' => $this->chair->id, 'quantity' => '1', 'unit_ids' => []]], $this->s['keeper'], 'Kit', null);

        expect($handover->refresh()->acknowledged_at)->not->toBeNull();

        Sanctum::actingAs($this->s['managerUser']);
        $this->postJson("/api/v1/handovers/{$handover->id}/acknowledge")->assertForbidden();

        Sanctum::actingAs($this->s['user']);
        $this->getJson("/api/v1/handovers/{$handover->id}")->assertOk()
            ->assertJsonPath('data.acknowledged_at', $handover->acknowledged_at->toIso8601String())
            ->assertJsonPath('data.abilities.acknowledge', false);
        $this->postJson("/api/v1/handovers/{$handover->id}/acknowledge")->assertUnprocessable();
    });

    it('takes a scan from the storekeeper and prints an escaped Arabic record', function () {
        $this->s['employee']->update(['full_name_ar' => '<b>سارة</b>']);
        $handover = app(HandoverService::class)->direct(RecipientType::Employee, $this->s['employee']->id, null, [['item_id' => $this->paper->id, 'quantity' => '2', 'unit_ids' => []]], $this->s['keeper'], 'Kit', null);

        Sanctum::actingAs($this->s['user']);
        $this->post("/api/v1/handovers/{$handover->id}/attachments", ['file' => UploadedFile::fake()->create('scan.pdf', 50, 'application/pdf')], ['Accept' => 'application/json'])->assertForbidden();

        Sanctum::actingAs($this->s['keeper']);
        $this->post("/api/v1/handovers/{$handover->id}/attachments", ['file' => UploadedFile::fake()->create('scan.pdf', 50, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonCount(1, 'data.attachments');

        Sanctum::actingAs($this->s['user']);
        $html = $this->get("/api/v1/handovers/{$handover->id}/print")->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->getContent();
        expect($html)->toContain('dir="rtl"')->toContain($handover->number)->toContain('&lt;b&gt;سارة&lt;/b&gt;')->not->toContain('<b>سارة</b>');

        Sanctum::actingAs(userWithRoles());
        $this->get("/api/v1/handovers/{$handover->id}/print")->assertNotFound(); // A.18 / RA-1: hidden → 404, never 403
    });

    it('lists handovers by visibility (usage history per employee, K6)', function () {
        $mine = app(HandoverService::class)->direct(RecipientType::Employee, $this->s['employee']->id, null, [['item_id' => $this->paper->id, 'quantity' => '1', 'unit_ids' => []]], $this->s['keeper'], 'Kit', null);
        $other = app(HandoverService::class)->direct(RecipientType::Employee, Employee::factory()->create()->id, null, [['item_id' => $this->paper->id, 'quantity' => '1', 'unit_ids' => []]], $this->s['keeper'], 'Kit', null);

        $ids = fn (string $url = '/api/v1/handovers'): array => collect($this->getJson($url)->assertOk()->json('data'))->pluck('id')->sort()->values()->all();

        Sanctum::actingAs($this->s['user']);
        expect($ids())->toBe([$mine->id]);
        $this->getJson("/api/v1/handovers/{$other->id}")->assertNotFound(); // M-1 / A.18: a hidden record answers 404

        Sanctum::actingAs($this->s['managerUser']);
        expect($ids())->toBe([$mine->id]);

        Sanctum::actingAs($this->s['hr']);
        expect($ids())->toHaveCount(2)
            ->and($ids("/api/v1/handovers?employee_id={$this->s['employee']->id}"))->toBe([$mine->id]);
    });

    it('records a transfer (K8): a new numbered handover without stock movement, opening custody for the new holder', function () {
        $first = app(HandoverService::class)->direct(RecipientType::Employee, $this->s['employee']->id, null, [['item_id' => $this->chair->id, 'quantity' => '1', 'unit_ids' => []]], $this->s['keeper'], 'Kit', null);
        $record = CustodyRecord::query()->sole();
        $stock = $this->chair->fresh()?->current_stock;

        $transfer = DB::transaction(fn () => app(HandoverService::class)->transfer($record, 'employee', $this->s['manager']->id, $this->s['manager']->id, $this->s['keeper'], 'Moved'));

        expect($transfer->transferred_from_custody_id)->toBe($record->id)
            ->and($transfer->number)->toBe('HO-2026-0002')
            ->and($transfer->lines()->sole()->stock_movement_id)->toBeNull()
            ->and($this->chair->fresh()?->current_stock)->toBe($stock)
            ->and(CustodyRecord::query()->where('holder_employee_id', $this->s['manager']->id)->count())->toBe(1)
            ->and($first->number)->toBe('HO-2026-0001');
    });
});

describe('inactive people and termination (review fixes)', function () {
    it('refuses a terminated recipient, an inactive department and an inactive chosen receiver', function () {
        $gone = Employee::factory()->terminated()->create();
        $closed = Department::factory()->inactive()->create();
        $leaver = Employee::factory()->inDepartment($this->s['department'])->terminated()->create();
        Sanctum::actingAs($this->s['keeper']);
        $line = [['item_id' => $this->paper->id, 'quantity' => 1]];

        $this->postJson('/api/v1/handovers', ['recipient_type' => 'employee', 'recipient_id' => $gone->id, 'reason' => 'x', 'lines' => $line])
            ->assertUnprocessable()->assertJsonValidationErrors('recipient_id');
        $this->postJson('/api/v1/handovers', ['recipient_type' => 'department', 'recipient_id' => $closed->id, 'reason' => 'x', 'lines' => $line])
            ->assertUnprocessable()->assertJsonValidationErrors('recipient_id');
        $this->postJson('/api/v1/handovers', ['recipient_type' => 'department', 'recipient_id' => $this->s['department']->id, 'received_by_employee_id' => $leaver->id, 'reason' => 'x', 'lines' => $line])
            ->assertUnprocessable()->assertJsonValidationErrors('received_by_employee_id');
        expect($this->paper->fresh()?->current_stock)->toBe('10.000');
    });

    it('cancels pending personal requests on termination and refuses handing over approved ones (E6 pattern)', function () {
        $approved = stApprovedRequest([['item_id' => $this->paper->id, 'quantity' => 5]]);
        Sanctum::actingAs($this->s['user']);
        $pendingId = $this->postJson('/api/v1/item-requests', ['lines' => [['item_id' => $this->paper->id, 'quantity' => 1]]])->json('data.id');

        app(TerminateEmployee::class)->handle($this->s['employee'], '2026-11-20', 'Resigned');

        expect(ItemRequest::query()->findOrFail($pendingId)->status)->toBe(ItemRequestStatus::Cancelled)
            ->and($approved->fresh()?->status)->toBe(ItemRequestStatus::Approved);

        Sanctum::actingAs($this->s['keeper']);
        $this->postJson("/api/v1/item-requests/{$approved->id}/handovers", ['lines' => [['line_id' => $approved->lines()->firstOrFail()->id, 'quantity' => 1]]])
            ->assertUnprocessable()->assertJsonValidationErrors('item_request');
        expect($this->paper->fresh()?->current_stock)->toBe('10.000');
    });

    it('hands a request over without lazy loading (N+1)', function () {
        $request = stApprovedRequest([['item_id' => $this->paper->id, 'quantity' => 1], ['item_id' => $this->chair->id, 'quantity' => 1]]);
        $lines = $request->lines()->get()->map(fn ($l): array => ['line_id' => $l->id, 'quantity' => '1', 'unit_ids' => []])->all();
        Model::preventLazyLoading();

        try {
            $handover = app(HandoverService::class)->forRequest($request, $lines, $this->s['keeper'], null);
        } finally {
            Model::preventLazyLoading(false);
        }

        expect($handover->lines)->toHaveCount(2);
    });

    it('refuses a receipt that would pull a unit out of someone\'s custody', function () {
        $laptop = StoreItem::factory()->serialized()->create();
        $unit = StoreItemUnit::factory()->inCustody()->create(['item_id' => $laptop->id]);

        expect(fn () => DB::transaction(fn () => app(StockLedger::class)->post($laptop, StockMovementType::Receipt, '1', null, ['unit_id' => $unit->id])))
            ->toThrow(ValidationException::class)
            ->and($unit->fresh()?->status)->toBe(StoreUnitStatus::InCustody);
    });
});

it('lets HR read but not act (K11)', function () {
    Sanctum::actingAs(userWithRoles([Role::Hr]));

    $this->getJson('/api/v1/handovers')->assertOk();
    $this->postJson('/api/v1/handovers', ['recipient_type' => 'employee', 'recipient_id' => $this->s['employee']->id, 'reason' => 'x', 'lines' => [['item_id' => $this->paper->id, 'quantity' => 1]]])->assertForbidden();
    $this->postJson('/api/v1/store/receipts', ['item_id' => $this->paper->id, 'quantity' => 1])->assertForbidden();
});

describe('turning a consumable item into a returnable one (after handovers)', function () {
    it('is refused without confirmation, and with it everything handed out becomes custody, all or nothing', function () {
        $laptop = StoreItem::factory()->create(['name_ar' => 'لابتوب']); // consumable
        stStock($laptop, '5');
        $handover = app(HandoverService::class)->direct(RecipientType::Employee, $this->s['employee']->id, null, [['item_id' => $laptop->id, 'quantity' => '2', 'unit_ids' => []]], $this->s['keeper'], 'Kit', null);
        expect(CustodyRecord::query()->count())->toBe(0);

        Sanctum::actingAs($this->s['keeper']);
        $this->patchJson("/api/v1/store/items/{$laptop->id}", ['kind' => 'returnable'])
            ->assertUnprocessable()->assertJsonValidationErrors('kind');
        expect($laptop->refresh()->isReturnable())->toBeFalse()->and(CustodyRecord::query()->count())->toBe(0);

        $this->patchJson("/api/v1/store/items/{$laptop->id}", ['kind' => 'returnable', 'convert_to_custody' => true])
            ->assertOk()->assertJsonPath('data.kind', 'returnable');

        $record = CustodyRecord::query()->sole();
        expect($laptop->refresh()->isReturnable())->toBeTrue()
            ->and($record->holder_employee_id)->toBe($this->s['employee']->id)
            ->and($record->status)->toBe(CustodyStatus::Open)
            ->and((float) $record->quantity)->toBe(2.0)
            ->and($record->handover_line_id)->toBe($handover->lines->first()->id);

        // Other locked fields stay locked, with or without the confirmation.
        $this->patchJson("/api/v1/store/items/{$laptop->id}", ['unit' => 'box', 'convert_to_custody' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('unit');
    });
});
