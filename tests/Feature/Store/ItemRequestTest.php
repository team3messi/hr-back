<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Custody\Models\DepartmentCustodyFollower;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Store\Enums\ItemRequestStatus;
use Modules\Store\Events\ItemRequestReadyForHandover;
use Modules\Store\Models\ItemRequest;
use Modules\Store\Models\StoreItem;
use Modules\Workflow\Enums\StepStatus;
use Modules\Workflow\Services\ApprovalEngine;

require_once __DIR__.'/StoreHelpers.php';

beforeEach(function () {
    $this->s = stSetup();
    $this->paper = StoreItem::factory()->create(['name_ar' => 'ورق']);
    $this->pens = StoreItem::factory()->create(['name_ar' => 'أقلام']);
});

function stSubmit(array $payload): TestResponse
{
    return test()->postJson('/api/v1/item-requests', $payload);
}

it('submits a personal request to the department manager, then Administration (K1, K5)', function () {
    Sanctum::actingAs($this->s['user']);

    $id = stSubmit(['reason' => 'Office', 'lines' => [['item_id' => $this->paper->id, 'quantity' => 5], ['item_id' => $this->pens->id, 'quantity' => '2']]])
        ->assertCreated()
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.awaiting', 'Awaiting department manager')
        ->assertJsonCount(2, 'data.lines')
        ->assertJsonPath('data.lines.0.quantity_requested', '5')
        ->json('data.id');

    expect(ItemRequest::query()->findOrFail($id)->approvalInstance?->steps)->toHaveCount(2);
});

it('validates lines: active items, once each, whole numbers for counted units', function () {
    Sanctum::actingAs($this->s['user']);

    stSubmit(['lines' => []])->assertUnprocessable()->assertJsonValidationErrors('lines');
    stSubmit(['lines' => [['item_id' => $this->paper->id, 'quantity' => '1.5']]])->assertUnprocessable()->assertJsonValidationErrors('lines.0.quantity');
    stSubmit(['lines' => [['item_id' => $this->paper->id, 'quantity' => 1], ['item_id' => $this->paper->id, 'quantity' => 2]]])->assertUnprocessable()->assertJsonValidationErrors('lines.1.item_id');
    stSubmit(['lines' => [['item_id' => StoreItem::factory()->create(['is_active' => false])->id, 'quantity' => 1]]])->assertUnprocessable()->assertJsonValidationErrors('lines.0.item_id');
});

it('allows shared (department) requests only to the department manager or its follow-up person (K1)', function () {
    $payload = ['for_department_id' => $this->s['department']->id, 'lines' => [['item_id' => $this->paper->id, 'quantity' => 1]]];

    Sanctum::actingAs($this->s['user']);
    stSubmit($payload)->assertUnprocessable()->assertJsonValidationErrors('for_department_id');

    Sanctum::actingAs($this->s['managerUser']);
    stSubmit($payload)->assertCreated()->assertJsonPath('data.for_department.id', $this->s['department']->id);

    DepartmentCustodyFollower::query()->create(['department_id' => $this->s['department']->id, 'employee_id' => $this->s['employee']->id, 'appointed_at' => now()]);
    Sanctum::actingAs($this->s['user']);
    stSubmit($payload)->assertCreated();
});

it('lets a manager submit on behalf of staff (manager step skipped), not of others', function () {
    Sanctum::actingAs($this->s['managerUser']);

    stSubmit(['employee_id' => $this->s['employee']->id, 'lines' => [['item_id' => $this->paper->id, 'quantity' => 1]]])
        ->assertCreated()->assertJsonPath('data.awaiting', 'Awaiting Administration & HR');
    stSubmit(['employee_id' => Employee::factory()->create()->id, 'lines' => [['item_id' => $this->paper->id, 'quantity' => 1]]])->assertForbidden();
    // Unknown or malformed ids look exactly like forbidden ones (no probing of which ids exist).
    stSubmit(['employee_id' => '01890000-0000-7000-8000-000000000000', 'lines' => [['item_id' => $this->paper->id, 'quantity' => 1]]])->assertForbidden();
    stSubmit(['employee_id' => 'nope', 'lines' => [['item_id' => $this->paper->id, 'quantity' => 1]]])->assertForbidden();
});

describe('Administration lowering quantities (K5)', function () {
    beforeEach(function () {
        Sanctum::actingAs($this->s['user']);
        $this->request = ItemRequest::query()->findOrFail(stSubmit(['lines' => [['item_id' => $this->paper->id, 'quantity' => 5], ['item_id' => $this->pens->id, 'quantity' => 2]]])->json('data.id'));
        $this->lines = $this->request->lines()->get();
    });

    it('lets only the pending final-step decider lower, never raise', function () {
        $lower = fn (array $lines) => $this->patchJson("/api/v1/item-requests/{$this->request->id}/lines", ['lines' => $lines]);

        Sanctum::actingAs($this->s['admin']);
        $lower([['line_id' => $this->lines[0]->id, 'quantity' => 3]])->assertForbidden(); // still at the manager step

        stApprove($this->request, $this->s['managerUser']);
        Sanctum::actingAs($this->s['managerUser']);
        $lower([['line_id' => $this->lines[0]->id, 'quantity' => 3]])->assertForbidden();

        Sanctum::actingAs($this->s['admin']);
        $lower([['line_id' => $this->lines[0]->id, 'quantity' => 6]])->assertUnprocessable()->assertJsonValidationErrors('lines.0.quantity');
        $lower([['line_id' => $this->lines[0]->id, 'quantity' => 3, 'note' => 'Budget']])
            ->assertOk()->assertJsonPath('data.lines.0.quantity_approved', '3')->assertJsonPath('data.lines.0.approval_note', 'Budget');
    });

    it('approves unlowered lines as requested and notifies the storekeepers', function () {
        Event::fake([ItemRequestReadyForHandover::class]);
        stApprove($this->request, $this->s['managerUser']);
        Sanctum::actingAs($this->s['admin']);
        $this->patchJson("/api/v1/item-requests/{$this->request->id}/lines", ['lines' => [['line_id' => $this->lines[0]->id, 'quantity' => 3]]])->assertOk();
        stApprove($this->request, $this->s['admin']);

        expect($this->request->fresh()?->status)->toBe(ItemRequestStatus::Approved)
            ->and($this->lines[1]->fresh()?->quantity_approved)->toBe('2.000');
        Event::assertDispatched(ItemRequestReadyForHandover::class, fn ($e): bool => $e->itemRequestId === $this->request->id);
    });

    it('closes a request whose lines were all lowered to 0, without notifying', function () {
        Event::fake([ItemRequestReadyForHandover::class]);
        stApprove($this->request, $this->s['managerUser']);
        Sanctum::actingAs($this->s['admin']);
        $this->patchJson("/api/v1/item-requests/{$this->request->id}/lines", ['lines' => [
            ['line_id' => $this->lines[0]->id, 'quantity' => 0], ['line_id' => $this->lines[1]->id, 'quantity' => 0],
        ]])->assertOk();
        stApprove($this->request, $this->s['admin']);

        expect($this->request->fresh()?->status)->toBe(ItemRequestStatus::Closed);
        Event::assertNotDispatched(ItemRequestReadyForHandover::class);
    });
});

it('locks the request row before its lines on final approval, like lowering does (no deadlock)', function () {
    Sanctum::actingAs($this->s['user']);
    $request = ItemRequest::query()->findOrFail(stSubmit(['lines' => [['item_id' => $this->paper->id, 'quantity' => 2]]])->json('data.id'));
    stApprove($request, $this->s['managerUser']);
    $order = [];
    DB::listen(function ($query) use (&$order): void {
        if (str_contains($query->sql, 'from "item_requests"') && str_contains($query->sql, 'for update')) {
            $order[] = 'lock request';
        } elseif (str_starts_with($query->sql, 'update "item_request_lines"')) {
            $order[] = 'update lines';
        }
    });

    stApprove($request, $this->s['admin']);

    expect($order)->toBe(['lock request', 'update lines'])
        ->and($request->fresh()?->status)->toBe(ItemRequestStatus::Approved);
});

it('lets the employee withdraw a pending request, not someone else', function () {
    Sanctum::actingAs($this->s['user']);
    $id = stSubmit(['lines' => [['item_id' => $this->paper->id, 'quantity' => 1]]])->json('data.id');

    Sanctum::actingAs($this->s['managerUser']);
    $this->postJson("/api/v1/item-requests/{$id}/withdraw")->assertForbidden();

    Sanctum::actingAs($this->s['user']);
    $this->postJson("/api/v1/item-requests/{$id}/withdraw", ['reason' => 'Not needed'])->assertOk()->assertJsonPath('data.status', 'cancelled');
    $this->postJson("/api/v1/item-requests/{$id}/withdraw")->assertUnprocessable();
});

it('shows requests by visibility, and the ready list to the storekeeper only', function () {
    Sanctum::actingAs($this->s['user']);
    $mine = ItemRequest::query()->findOrFail(stSubmit(['lines' => [['item_id' => $this->paper->id, 'quantity' => 1]]])->json('data.id'));
    stApprove($mine, $this->s['managerUser']);
    stApprove($mine, $this->s['admin']);
    $other = ItemRequest::factory()->create();

    $ids = fn (string $url = '/api/v1/item-requests'): array => collect($this->getJson($url)->assertOk()->json('data'))->pluck('id')->all();

    Sanctum::actingAs($this->s['managerUser']);
    expect($ids())->toBe([$mine->id]);
    $this->getJson("/api/v1/item-requests/{$other->id}")->assertNotFound(); // M-1 / A.18: a hidden record answers 404
    $this->getJson('/api/v1/item-requests?ready=1')->assertForbidden();

    Sanctum::actingAs($this->s['keeper']);
    expect($ids('/api/v1/item-requests?ready=1'))->toBe([$mine->id])
        ->and($ids())->toHaveCount(2);
    $this->getJson("/api/v1/item-requests/{$mine->id}")->assertOk()->assertJsonPath('data.approval.status', 'approved');

    Sanctum::actingAs(userWithRoles([Role::Ceo]));
    expect($ids())->toBe([]);
});

it('lets the rejection end the request', function () {
    Sanctum::actingAs($this->s['user']);
    $request = ItemRequest::query()->findOrFail(stSubmit(['lines' => [['item_id' => $this->paper->id, 'quantity' => 1]]])->json('data.id'));
    $step = $request->approvalInstance()->firstOrFail()->steps()->where('status', StepStatus::Pending)->firstOrFail();

    app(ApprovalEngine::class)->reject($step, $this->s['managerUser'], 'No budget');

    expect($request->fresh()?->status)->toBe(ItemRequestStatus::Rejected);
});
