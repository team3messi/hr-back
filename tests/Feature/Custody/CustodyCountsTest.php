<?php

declare(strict_types=1);

use Modules\Custody\Actions\ProcessInventoryCounts;
use Modules\Custody\Models\DepartmentCustodyFollower;
use Modules\Custody\Models\InventoryCount;
use Modules\Custody\Models\InventoryCountSchedule;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;

require_once __DIR__.'/CustodyFixtures.php';

beforeEach(function () {
    $this->w = custodyWorld(); // Tue 2026-11-24
});

function custodyNotificationKindsOf(User $user): array
{
    return $user->notifications()->reorder()->orderBy('created_at')->orderBy('id')->pluck('type')->all();
}

describe('PUT departments/{id}/custody-follower', function () {
    it('lets the department manager appoint (and replace) the follow-up person', function () {
        actingAsUser($this->w->manager);
        $url = "/api/v1/departments/{$this->w->it->id}/custody-follower";

        $this->putJson($url, ['employee_id' => $this->w->colleague->employee_id])->assertCreated()->assertJsonPath('data.employee.id', $this->w->colleague->employee_id);
        $this->putJson($url, ['employee_id' => $this->w->employee->employee_id])->assertOk(); // replaced

        expect(DepartmentCustodyFollower::query()->where('department_id', $this->w->it->id)->sole()->employee_id)->toBe($this->w->employee->employee_id);
    });

    it('refuses an employee of another department, and users without rights (before validation)', function () {
        actingAsUser($this->w->manager);
        $this->putJson("/api/v1/departments/{$this->w->it->id}/custody-follower", ['employee_id' => $this->w->hr->employee_id])
            ->assertUnprocessable()->assertJsonValidationErrors('employee_id');

        foreach ([$this->w->employee, managerUserOf(Department::factory()->create()), $this->w->storekeeper] as $refused) {
            actingAsUser($refused);
            $this->putJson("/api/v1/departments/{$this->w->it->id}/custody-follower", [])->assertForbidden();
        }
    });
});

describe('inventory schedules', function () {
    it('are managed by HR (inventory.manage) only', function () {
        actingAsUser($this->w->admin);
        $id = $this->postJson('/api/v1/inventory-schedules', ['frequency' => 'monthly', 'next_due_on' => '2026-12-01'])
            ->assertCreated()->assertJsonPath('data.department_id', null)->json('data.id');
        $this->patchJson("/api/v1/inventory-schedules/{$id}", ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);
        $this->getJson('/api/v1/inventory-schedules')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson('/api/v1/inventory-schedules', ['frequency' => 'weekly', 'next_due_on' => '2026-12-01'])->assertUnprocessable()->assertJsonValidationErrors('frequency');

        foreach ([$this->w->storekeeper, $this->w->deputy, $this->w->manager] as $refused) {
            actingAsUser($refused);
            $this->postJson('/api/v1/inventory-schedules', [])->assertForbidden();
            $this->getJson('/api/v1/inventory-schedules')->assertForbidden();
        }
    });
});

describe('the daily count job', function () {
    it('opens a count per department holding shared custody, with its lines, and advances the schedule', function () {
        $itRecord = makeCustody($this->w->it, '4');
        makeCustody($this->w->ops, '1');
        makeCustody($this->w->employee->employee); // personal: never counted
        $schedule = InventoryCountSchedule::factory()->create(['frequency' => 'monthly', 'next_due_on' => '2026-11-24']);
        DepartmentCustodyFollower::factory()->create(['department_id' => $this->w->it->id, 'employee_id' => $this->w->colleague->employee_id]);

        $result = app(ProcessInventoryCounts::class)->handle();

        $count = InventoryCount::query()->where('department_id', $this->w->it->id)->sole();
        expect($result['opened'])->toBe(2)
            ->and($count->due_on->toDateString())->toBe('2026-11-24')
            ->and($count->lines()->sole()->custody_record_id)->toBe($itRecord->id)
            ->and((float) $count->lines()->sole()->expected_quantity)->toBe(4.0)
            ->and($schedule->refresh()->next_due_on->toDateString())->toBe('2026-12-24')
            ->and(custodyNotificationKindsOf($this->w->colleague))->toBe(['custody.count_due'])   // the follow-up person
            ->and(custodyNotificationKindsOf($this->w->manager))->toBe([]);

        // Same day again: nothing new.
        expect(app(ProcessInventoryCounts::class)->handle())->toBe(['opened' => 0, 'reminded' => 0, 'overdue' => 0]);
    });

    it('notifies the manager when the department has no follow-up person; respects a department schedule', function () {
        makeCustody($this->w->it);
        makeCustody($this->w->ops);
        InventoryCountSchedule::factory()->create(['department_id' => $this->w->it->id, 'next_due_on' => '2026-11-20']);

        app(ProcessInventoryCounts::class)->handle();

        expect(InventoryCount::query()->pluck('department_id')->all())->toBe([$this->w->it->id])
            ->and(custodyNotificationKindsOf($this->w->manager))->toBe(['custody.count_due']);
    });

    it('reminds daily until the deadline (3 working days), then tells Administration once', function () {
        makeCustody($this->w->it);
        InventoryCountSchedule::factory()->create(['next_due_on' => '2026-11-24']);
        app(ProcessInventoryCounts::class)->handle();

        $this->travelTo('2026-11-25 07:00:00');
        app(ProcessInventoryCounts::class)->handle();
        // Deadline: Tue 24 + 3 working days (Fri is the weekend) = Sat 28.
        $this->travelTo('2026-11-28 07:00:00');
        app(ProcessInventoryCounts::class)->handle();
        expect(custodyNotificationKindsOf($this->w->manager))->toBe(['custody.count_due', 'custody.count_reminder', 'custody.count_reminder'])
            ->and(custodyNotificationKindsOf($this->w->admin))->toBe([]);

        $this->travelTo('2026-11-29 07:00:00');
        app(ProcessInventoryCounts::class)->handle();
        $this->travelTo('2026-11-30 07:00:00');
        app(ProcessInventoryCounts::class)->handle();

        expect(custodyNotificationKindsOf($this->w->admin))->toBe(['custody.count_overdue'])
            ->and(custodyNotificationKindsOf($this->w->manager))->toHaveCount(3);
    });

    it('runs as the custody:process-counts command', function () {
        $this->artisan('custody:process-counts')->assertSuccessful();
    });
});

describe('count sessions', function () {
    beforeEach(function () {
        $this->record = makeCustody($this->w->it, '4');
        DepartmentCustodyFollower::factory()->create(['department_id' => $this->w->it->id, 'employee_id' => $this->w->colleague->employee_id]);
        InventoryCountSchedule::factory()->create(['next_due_on' => '2026-11-24']);
        app(ProcessInventoryCounts::class)->handle();
        $this->count = InventoryCount::query()->sole();
    });

    it('is filled and submitted by the follow-up person, and the submitted count is final (V38: no review)', function () {
        $lineId = $this->count->lines()->sole()->id;
        actingAsUser($this->w->colleague);

        $this->postJson("/api/v1/inventory-counts/{$this->count->id}/submit")->assertUnprocessable()->assertJsonValidationErrors('lines');
        $this->putJson("/api/v1/inventory-counts/{$this->count->id}/lines", ['lines' => [['id' => $lineId, 'counted_quantity' => '3', 'condition' => 'good', 'note' => 'واحدة مفقودة']]])
            ->assertOk()
            ->assertJsonPath('data.lines.0.difference', '-1.000');
        $this->postJson("/api/v1/inventory-counts/{$this->count->id}/submit", ['notes' => 'تم'])
            ->assertOk()->assertJsonPath('data.status', 'completed')->assertJsonPath('data.counted_by_employee_id', $this->w->colleague->employee_id);
        $this->putJson("/api/v1/inventory-counts/{$this->count->id}/lines", ['lines' => [['id' => $lineId, 'counted_quantity' => '4']]])
            ->assertUnprocessable()->assertJsonValidationErrors('count');
        $this->postJson("/api/v1/inventory-counts/{$this->count->id}/submit")->assertUnprocessable()->assertJsonValidationErrors('count');

        // V38: the review endpoint is gone for everyone; the count stays completed, never reviewed.
        actingAsUser($this->w->admin);
        $this->postJson("/api/v1/inventory-counts/{$this->count->id}/review", ['notes' => 'x'])
            ->assertStatus(410)->assertJsonPath('message', __('custody.count_review_removed'));
        expect($this->count->fresh()->status->value)->toBe('completed')->and($this->count->fresh()->reviewed_by_user_id)->toBeNull();
    });

    it('refuses a line of another count', function () {
        actingAsUser($this->w->colleague);

        $this->putJson("/api/v1/inventory-counts/{$this->count->id}/lines", ['lines' => [['id' => '0195f3b0-0000-7000-8000-000000000000', 'counted_quantity' => '1']]])
            ->assertUnprocessable()->assertJsonValidationErrors('lines.0.id');
    });

    it('is visible and editable only for the department\'s counters; visible to Administration and custody.view_all', function () {
        foreach ([$this->w->colleague, $this->w->manager, $this->w->admin, $this->w->storekeeper] as $viewer) {
            actingAsUser($viewer);
            $this->getJson("/api/v1/inventory-counts/{$this->count->id}")->assertOk();
        }

        actingAsUser($this->w->employee);
        $this->getJson("/api/v1/inventory-counts/{$this->count->id}")->assertForbidden();
        $this->getJson('/api/v1/inventory-counts')->assertOk()->assertJsonCount(0, 'data');
        $this->putJson("/api/v1/inventory-counts/{$this->count->id}/lines", [])->assertForbidden();

        actingAsUser($this->w->admin);
        $this->putJson("/api/v1/inventory-counts/{$this->count->id}/lines", [])->assertUnprocessable(); // V38: HR (inventory.conduct) may count any department
        $this->getJson('/api/v1/inventory-counts?status=open')->assertJsonCount(1, 'data');
    });
});
