<?php

declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Modules\Custody\Contracts\CustodyRegistry;
use Modules\Custody\Enums\CustodyStatus;
use Modules\Custody\Models\DepartmentCustodyFollower;
use Modules\Organization\Models\Department;

require_once __DIR__.'/CustodyFixtures.php';

beforeEach(function () {
    $this->w = custodyWorld();
});

describe('CustodyRegistry', function () {
    it('opens personal custody from a handover line, held by the recipient since the handover', function () {
        $record = makeCustody($this->w->employee->employee, '2');

        expect($record->status)->toBe(CustodyStatus::Open)
            ->and($record->holder_type->value)->toBe('employee')
            ->and($record->holder_employee_id)->toBe($this->w->employee->employee_id)
            ->and($record->holder_department_id)->toBeNull()
            ->and((float) $record->quantity)->toBe(2.0)
            ->and($record->opened_at->toIso8601String())->toBe('2026-11-24T10:00:00+03:00');
    });

    it('opens shared custody for a department', function () {
        $record = makeCustody($this->w->it);

        expect($record->holder_type->value)->toBe('department')
            ->and($record->holder_department_id)->toBe($this->w->it->id)
            ->and($record->holder_employee_id)->toBeNull();
    });

    it('closes an open record once', function () {
        $record = makeCustody($this->w->employee->employee);
        $registry = app(CustodyRegistry::class);

        $registry->close($record, CustodyStatus::Returned, $this->w->storekeeper, 'done');

        expect($record->refresh()->status)->toBe(CustodyStatus::Returned)
            ->and($record->closed_by_user_id)->toBe($this->w->storekeeper->id)
            ->and(fn () => $registry->close($record, CustodyStatus::WrittenOff, null, 'again'))->toThrow(ValidationException::class);
    });
});

describe('GET employees/{id}/custody', function () {
    it('lists the open personal custody (history with status=all)', function () {
        $open = makeCustody($this->w->employee->employee, '3');
        $closed = makeCustody($this->w->employee->employee);
        app(CustodyRegistry::class)->close($closed, CustodyStatus::Returned, null, null);
        actingAsUser($this->w->employee);

        $this->getJson("/api/v1/employees/{$this->w->employee->employee_id}/custody")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $open->id)
            ->assertJsonPath('data.0.open_quantity', '3.000')
            ->assertJsonPath('data.0.status', 'open')
            ->assertJsonStructure(['data' => [['item' => ['id', 'name', 'unit'], 'handover' => ['id', 'number', 'acknowledged_at']]]]);

        $this->getJson("/api/v1/employees/{$this->w->employee->employee_id}/custody?status=all")->assertJsonCount(2, 'data');
    });

    it('is visible to the employee, their managers and custody.view_all; not to others', function () {
        makeCustody($this->w->employee->employee);
        $url = "/api/v1/employees/{$this->w->employee->employee_id}/custody";

        foreach ([$this->w->employee, $this->w->manager, $this->w->topManager, $this->w->admin, $this->w->hr, $this->w->storekeeper] as $allowed) {
            actingAsUser($allowed);
            $this->getJson($url)->assertOk();
        }

        actingAsUser($this->w->colleague);
        $this->getJson($url)->assertNotFound(); // A.18: a colleague cannot see the employee at all
    });
});

describe('GET departments/{id}/custody', function () {
    it('is visible to the department managers, its follow-up person and custody.view_all', function () {
        makeCustody($this->w->it);
        DepartmentCustodyFollower::factory()->create(['department_id' => $this->w->it->id, 'employee_id' => $this->w->colleague->employee_id]);
        $url = "/api/v1/departments/{$this->w->it->id}/custody";

        foreach ([$this->w->manager, $this->w->topManager, $this->w->colleague, $this->w->storekeeper, $this->w->hr] as $allowed) {
            actingAsUser($allowed);
            $this->getJson($url)->assertOk()->assertJsonCount(1, 'data');
        }

        foreach ([$this->w->employee, managerUserOf(Department::factory()->create())] as $refused) {
            actingAsUser($refused);
            $this->getJson($url)->assertForbidden();
        }
    });

    it('validates the status filter', function () {
        actingAsUser($this->w->admin);

        $this->getJson("/api/v1/departments/{$this->w->it->id}/custody?status=lost")->assertUnprocessable()->assertJsonValidationErrors('status');
    });
});
