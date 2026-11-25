<?php

declare(strict_types=1);

use Modules\Custody\Actions\ProcessInventoryCounts;
use Modules\Custody\Models\DepartmentCustodyFollower;
use Modules\Custody\Models\InventoryCount;
use Modules\Custody\Models\InventoryCountSchedule;
use Modules\Organization\Models\Department;

require_once __DIR__.'/../Custody/CustodyFixtures.php';

/*
| Coverage part 2: authorization and validation gaps on inventory counts and schedules.
*/

beforeEach(function () {
    $this->w = custodyWorld(); // Tue 2026-11-24
    makeCustody($this->w->it, '4');
    DepartmentCustodyFollower::factory()->create(['department_id' => $this->w->it->id, 'employee_id' => $this->w->colleague->employee_id]);
    $this->schedule = InventoryCountSchedule::factory()->create(['next_due_on' => '2026-11-24']);
    app(ProcessInventoryCounts::class)->handle();
    $this->count = InventoryCount::query()->sole();
});

it('lets only the follow-up person, the manager or an inventory.conduct holder submit a count: others 403, unknown 404', function () {
    // V38: HR holds inventory.conduct and may count any department, so it is no longer refused here.
    foreach ([$this->w->employee, $this->w->storekeeper, managerUserOf(Department::factory()->create())] as $refused) {
        actingAsUser($refused);
        $this->postJson("/api/v1/inventory-counts/{$this->count->id}/submit")->assertForbidden();
    }

    actingAsUser($this->w->colleague);
    $this->postJson('/api/v1/inventory-counts/01a1f3cc-0000-7000-8000-000000000000/submit')->assertNotFound();
});

it('answers 410 Gone on the removed review endpoint (V38), whatever the count, its status or the body', function () {
    actingAsUser($this->w->admin);
    $this->postJson("/api/v1/inventory-counts/{$this->count->id}/review")->assertStatus(410);
    $this->postJson("/api/v1/inventory-counts/{$this->count->id}/review", ['notes' => str_repeat('x', 2001)])->assertStatus(410);
    $this->postJson('/api/v1/inventory-counts/01a1f3cc-0000-7000-8000-000000000000/review')->assertStatus(410);
    expect($this->count->fresh()->status->value)->toBe('open');
});

it('lets only inventory.manage holders (HR) update a schedule (403 / 404), and validates the update', function () {
    $url = "/api/v1/inventory-schedules/{$this->schedule->id}";

    foreach ([$this->w->storekeeper, $this->w->manager, $this->w->employee] as $refused) {
        actingAsUser($refused);
        $this->patchJson($url, ['is_active' => false])->assertForbidden();
    }

    actingAsUser($this->w->admin);
    $this->patchJson('/api/v1/inventory-schedules/01a1f3cc-0000-7000-8000-000000000000', ['is_active' => false])->assertNotFound();
    $this->patchJson($url, ['frequency' => 'weekly', 'next_due_on' => '24/11/2026', 'department_id' => '01a1f3cc-0000-7000-8000-000000000000', 'is_active' => 'maybe'])
        ->assertUnprocessable()->assertJsonValidationErrors(['frequency', 'next_due_on', 'department_id', 'is_active']);
    expect($this->schedule->fresh()->is_active)->toBeTrue();
});
