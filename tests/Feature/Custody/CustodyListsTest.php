<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Custody\Enums\CountStatus;
use Modules\Custody\Models\InventoryCount;
use Modules\Custody\Models\InventoryCountLine;

require_once __DIR__.'/CustodyFixtures.php';

/*
| GET custody, GET custody/{id}, GET custody-returns (owner-approved gap).
*/
beforeEach(function (): void {
    $this->w = custodyWorld();
    $this->personal = makeCustody($this->w->employee->employee, '3');
    $this->shared = makeCustody($this->w->it, '2');
    $this->other = makeCustody($this->w->hr->employee, '1');
});

describe('GET custody', function (): void {
    it('lists every record for custody.view_all, with filters', function (): void {
        foreach ([$this->w->storekeeper, $this->w->admin, $this->w->hr] as $viewer) {
            actingAsUser($viewer);
            $this->getJson('/api/v1/custody')->assertOk()->assertJsonCount(3, 'data');
        }

        $this->getJson('/api/v1/custody?holder_type=department')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.holder_department.id', $this->w->it->id);
        $this->getJson('/api/v1/custody?employee_id='.$this->w->employee->employee_id)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.holder_employee.id', $this->w->employee->employee_id)
            ->assertJsonPath('data.0.open_quantity', '3.000');
        $this->getJson('/api/v1/custody?department_id='.$this->w->it->id)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/custody?item_id='.$this->other->item_id)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/custody?status=returned')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/custody?status=bogus')->assertUnprocessable();
    });

    it('is forbidden without custody.view_all, before validation', function (): void {
        foreach ([$this->w->manager, $this->w->employee] as $viewer) {
            actingAsUser($viewer);
            $this->getJson('/api/v1/custody?status=bogus')->assertForbidden();
        }
    });

    it('loads a page in a fixed number of queries', function (): void {
        actingAsUser($this->w->storekeeper);
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/v1/custody')->assertOk();

            return count(DB::getQueryLog());
        };
        $count();
        $before = $count();
        makeCustody($this->w->colleague->employee);
        makeCustody($this->w->gm);

        expect($count())->toBe($before);
    });
});

describe('GET custody/{custody}', function (): void {
    it('shows the record with handover, returns, write-offs and count history', function (): void {
        actingAsUser($this->w->storekeeper);
        $this->postJson("/api/v1/custody/{$this->personal->id}/return", ['quantity' => '1', 'condition' => 'damaged', 'file' => UploadedFile::fake()->create('proof.pdf', 10, 'application/pdf')])->assertCreated();
        actingAsUser($this->w->admin);
        $this->postJson("/api/v1/custody/{$this->personal->id}/write-off", ['quantity' => '1', 'reason' => 'مفقود'])->assertCreated();

        $count = InventoryCount::factory()->create(['department_id' => $this->w->it->id, 'due_on' => '2026-11-20', 'status' => CountStatus::Completed]);
        InventoryCountLine::factory()->create(['inventory_count_id' => $count->id, 'custody_record_id' => $this->shared->id, 'expected_quantity' => '2', 'counted_quantity' => '2', 'condition' => 'good']);

        actingAsUser($this->w->employee);
        $this->getJson("/api/v1/custody/{$this->personal->id}")->assertOk()
            ->assertJsonPath('data.handover.number', $this->personal->handoverLine->handover->number)
            ->assertJsonCount(1, 'data.returns')
            ->assertJsonPath('data.returns.0.condition', 'damaged')
            ->assertJsonCount(1, 'data.write_offs')
            ->assertJsonPath('data.write_offs.0.reason', 'مفقود')
            ->assertJsonPath('data.open_quantity', '1.000');

        actingAsUser($this->w->manager);
        $this->getJson("/api/v1/custody/{$this->shared->id}")->assertOk()
            ->assertJsonCount(1, 'data.counts')
            ->assertJsonPath('data.counts.0.due_on', '2026-11-20')
            ->assertJsonPath('data.counts.0.counted_quantity', '2.000');
    });

    it('is visible to the holder, their managers and custody.view_all only', function (): void {
        $member = moveUserToDepartment(userWithRoleList(), $this->w->it); // a department member is nobody's follower any more (V45)

        $cases = [
            [$this->personal, $this->w->employee, 200], [$this->personal, $this->w->manager, 200], [$this->personal, $this->w->topManager, 200],
            // M-1 / A.18: a record the viewer may not see answers 404 (a 403 would confirm it exists).
            [$this->personal, $this->w->hr, 200], [$this->personal, $this->w->colleague, 404], [$this->personal, $member, 404],
            [$this->shared, $this->w->manager, 200], [$this->shared, $member, 404], [$this->shared, $this->w->storekeeper, 200],
            [$this->shared, $this->w->employee, 404], [$this->other, $this->w->manager, 404],
        ];

        foreach ($cases as [$record, $viewer, $status]) {
            actingAsUser($viewer);
            $this->getJson("/api/v1/custody/{$record->id}")->assertStatus($status);
        }

        $this->getJson('/api/v1/custody/'.fake()->uuid())->assertNotFound();
    });
});

describe('GET custody-returns', function (): void {
    beforeEach(function (): void {
        actingAsUser($this->w->storekeeper);
        $this->damaged = $this->postJson("/api/v1/custody/{$this->personal->id}/return", ['quantity' => '1', 'condition' => 'damaged', 'file' => UploadedFile::fake()->create('proof.pdf', 10, 'application/pdf')])->assertCreated()->json('data.id');
        $this->travel(1)->hours();
        $this->damaged2 = $this->postJson("/api/v1/custody/{$this->other->id}/return", ['quantity' => '1', 'condition' => 'damaged', 'file' => UploadedFile::fake()->create('proof.pdf', 10, 'application/pdf')])->assertCreated()->json('data.id');
        $this->good = $this->postJson("/api/v1/custody/{$this->shared->id}/return", ['quantity' => '1', 'condition' => 'good', 'file' => UploadedFile::fake()->create('proof.pdf', 10, 'application/pdf')])->assertCreated()->json('data.id');
    });

    it('gives Administration the queue of damaged returns awaiting a decision, oldest first', function (): void {
        actingAsUser($this->w->admin);
        $this->getJson('/api/v1/custody-returns?status=pending_decision')->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $this->damaged)
            ->assertJsonPath('data.0.custody.holder_employee.id', $this->w->employee->employee_id);

        $this->postJson("/api/v1/custody-returns/{$this->damaged}/decision", ['decision' => 'repaired', 'reason' => 'تم الإصلاح'])->assertOk();

        $this->getJson('/api/v1/custody-returns?status=pending_decision')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/custody-returns?status=decided')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.decision', 'repaired');
        $this->getJson('/api/v1/custody-returns?condition=good')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->good);
        $this->getJson('/api/v1/custody-returns?employee_id='.$this->w->hr->employee_id)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->damaged2);
        $this->getJson('/api/v1/custody-returns?status=bogus')->assertUnprocessable();
    });

    it('is for custody.write_off / custody.view_all only, before validation', function (): void {
        actingAsUser($this->w->hr); // custody.view_all
        $this->getJson('/api/v1/custody-returns')->assertOk()->assertJsonCount(3, 'data');
        foreach ([$this->w->manager, $this->w->employee] as $viewer) {
            actingAsUser($viewer);
            $this->getJson('/api/v1/custody-returns?status=bogus')->assertForbidden();
        }
    });
});

beforeEach(fn () => Storage::fake('local'));
