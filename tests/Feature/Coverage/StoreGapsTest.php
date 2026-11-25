<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Organization\Models\Department;
use Modules\Store\Models\ItemRequest;
use Modules\Store\Models\StoreCategory;
use Modules\Store\Models\StoreItem;

require_once __DIR__.'/../Store/StoreHelpers.php';

/*
| Coverage part 2: Store authorization and validation gaps.
*/

beforeEach(function () {
    $this->s = stSetup();
    $this->paper = StoreItem::factory()->create();
});

it('validates an item request', function () {
    Sanctum::actingAs($this->s['user']);

    $this->postJson('/api/v1/item-requests', [])->assertUnprocessable()->assertJsonValidationErrors('lines');
    $this->postJson('/api/v1/item-requests', [
        'for_department_id' => 'nope',
        'reason' => str_repeat('x', 2001),
        'lines' => [['item_id' => 'nope', 'quantity' => -1], ['quantity' => 'abc']],
    ])->assertUnprocessable()->assertJsonValidationErrors(['for_department_id', 'reason', 'lines.0.item_id', 'lines.0.quantity', 'lines.1.item_id', 'lines.1.quantity']);
    $this->postJson('/api/v1/item-requests', ['lines' => array_fill(0, 51, ['item_id' => $this->paper->id, 'quantity' => 1])])
        ->assertUnprocessable()->assertJsonValidationErrors('lines');
});

it('refuses an on-behalf item request for someone outside the manager\'s subtree', function () {
    $outsider = Employee::factory()->inDepartment(Department::factory()->create())->create();
    Sanctum::actingAs($this->s['managerUser']);

    $this->postJson('/api/v1/item-requests', ['employee_id' => $outsider->id, 'lines' => [['item_id' => $this->paper->id, 'quantity' => 1]]])->assertForbidden();
    // A plain employee can't submit for a colleague either.
    Sanctum::actingAs($this->s['user']);
    $this->postJson('/api/v1/item-requests', ['employee_id' => $this->s['manager']->id, 'lines' => [['item_id' => $this->paper->id, 'quantity' => 1]]])->assertForbidden();
    expect(ItemRequest::query()->count())->toBe(0);
});

it('lowering lines: 403 for others, 404 for an unknown request, 422 for bad input', function () {
    Sanctum::actingAs($this->s['user']);
    $request = ItemRequest::query()->findOrFail($this->postJson('/api/v1/item-requests', ['lines' => [['item_id' => $this->paper->id, 'quantity' => 5]]])->json('data.id'));
    stApprove($request, $this->s['managerUser']);
    $url = "/api/v1/item-requests/{$request->id}/lines";
    $line = $request->lines()->firstOrFail();

    foreach ([$this->s['user'], $this->s['keeper'], $this->s['managerUser']] as $refused) {
        Sanctum::actingAs($refused);
        $this->patchJson($url, ['lines' => [['line_id' => $line->id, 'quantity' => 1]]])->assertForbidden();
    }

    Sanctum::actingAs($this->s['admin']);
    $this->patchJson('/api/v1/item-requests/01a1f3cc-0000-7000-8000-000000000000/lines', ['lines' => [['line_id' => $line->id, 'quantity' => 1]]])->assertNotFound();
    $this->patchJson($url, [])->assertUnprocessable()->assertJsonValidationErrors('lines');
    $this->patchJson($url, ['lines' => [['line_id' => 'x', 'quantity' => 'many', 'note' => str_repeat('x', 1001)]]])
        ->assertUnprocessable()->assertJsonValidationErrors(['lines.0.line_id', 'lines.0.quantity', 'lines.0.note']);
    $this->patchJson($url, ['lines' => [['line_id' => $line->id, 'quantity' => 1], ['line_id' => $line->id, 'quantity' => 2]]])
        ->assertUnprocessable()->assertJsonValidationErrors('lines.0.line_id');
    expect($line->fresh()->quantity_approved)->toBe($line->quantity_approved);
});

it('validates a stock write-off (and keeps it for custody.write_off holders)', function () {
    Sanctum::actingAs($this->s['keeper']);
    $this->postJson('/api/v1/store/write-offs', ['item_id' => $this->paper->id, 'quantity' => 1, 'reason' => 'x'])->assertForbidden();

    Sanctum::actingAs($this->s['admin']);
    $this->postJson('/api/v1/store/write-offs', [])->assertUnprocessable()->assertJsonValidationErrors(['item_id', 'quantity', 'reason']);
    $this->postJson('/api/v1/store/write-offs', [
        'item_id' => '01a1f3cc-0000-7000-8000-000000000000', 'quantity' => -2, 'reason' => str_repeat('x', 2001), 'unit_ids' => ['a', 'a'],
    ])->assertUnprocessable()->assertJsonValidationErrors(['item_id', 'quantity', 'reason', 'unit_ids.0']);
});

it('lists, creates and updates categories with validation and rights', function () {
    $category = StoreCategory::factory()->create(['name_ar' => 'قرطاسية']);

    Sanctum::actingAs($this->s['keeper']);
    $this->getJson('/api/v1/store/categories')->assertOk()->assertJsonFragment(['id' => $category->id]);
    $this->postJson('/api/v1/store/categories', [])->assertUnprocessable()->assertJsonValidationErrors('name_ar');
    $this->postJson('/api/v1/store/categories', ['name_ar' => 'قرطاسية'])->assertUnprocessable()->assertJsonValidationErrors('name_ar');
    $this->patchJson("/api/v1/store/categories/{$category->id}", ['name_en' => 'Stationery', 'is_active' => 'perhaps'])
        ->assertUnprocessable()->assertJsonValidationErrors('is_active');
    $this->patchJson("/api/v1/store/categories/{$category->id}", ['name_en' => 'Stationery'])->assertOk()->assertJsonPath('data.name_en', 'Stationery');
    $this->patchJson('/api/v1/store/categories/01a1f3cc-0000-7000-8000-000000000000', ['name_en' => 'x'])->assertNotFound();

    Sanctum::actingAs($this->s['user']);
    $this->patchJson("/api/v1/store/categories/{$category->id}", ['name_en' => 'x'])->assertForbidden();
    Sanctum::actingAs(userWithRoles([Role::DeputyCeo]));
    $this->postJson('/api/v1/store/categories', ['name_ar' => 'y'])->assertForbidden();
});

it('never lets the storekeeper receive a handover for a department they receive for (G-11)', function () {
    $keeperEmployee = Employee::query()->findOrFail($this->s['keeper']->employee_id);
    makeDepartmentManager($keeperEmployee, $this->s['department']);
    stStock($this->paper, '5');
    Sanctum::actingAs($this->s['keeper']);

    $this->postJson('/api/v1/handovers', [
        'recipient_type' => 'department', 'recipient_id' => $this->s['department']->id, 'received_by_employee_id' => $keeperEmployee->id,
        'reason' => 'Kit', 'lines' => [['item_id' => $this->paper->id, 'quantity' => 1]],
    ])->assertUnprocessable()->assertJsonValidationErrors('recipient_id');
    expect($this->paper->fresh()->current_stock)->toBe('5.000');
});
