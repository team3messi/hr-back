<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Enums\Gender;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Leave\Models\EmployeeLeaveEntitlement;
use Modules\Organization\Models\Department;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;

require_once __DIR__.'/Support/helpers.php';

beforeEach(function () {
    lvSetup();
    $this->travelTo('2026-11-19 10:00:00');
    $this->department = Department::factory()->create();
    $this->employee = lvEmployee(['department_id' => $this->department->id, 'gender' => Gender::Male]);
});

describe('GET employees/{id}/leave-balances', function () {
    it('returns the balances of the types the employee may use, at a date', function () {
        Sanctum::actingAs(userWithRoles(employee: $this->employee));

        $this->getJson("/api/v1/employees/{$this->employee->id}/leave-balances?date=2026-03-10")
            ->assertOk()
            ->assertJsonCount(3, 'data') // annual, sick, hourly (unpaid/maternity have no balance)
            ->assertJsonPath('data.0.leave_type.code', 'annual')
            ->assertJsonPath('data.0.accrued', 5.25)
            ->assertJsonPath('data.0.available', 5.25)
            ->assertJsonPath('data.0.date', '2026-03-10');
    });

    it('hides types the employee is not eligible for (trainee: no annual leave)', function () {
        $trainee = lvEmployee(type: EmploymentType::trainee());
        Sanctum::actingAs(userWithRoles(employee: $trainee));

        $codes = collect($this->getJson("/api/v1/employees/{$trainee->id}/leave-balances")->assertOk()->json('data'))
            ->pluck('leave_type.code')->sort()->values()->all();

        expect($codes)->toBe(['hourly', 'sick']);
    });

    it('is visible to the employee, their department manager and leave.view_all only', function () {
        $manager = Employee::factory()->inDepartment($this->department)->create();
        makeDepartmentManager($manager, $this->department);
        $url = "/api/v1/employees/{$this->employee->id}/leave-balances";

        foreach ([userWithRoles(employee: $this->employee), userWithRoles(employee: $manager), userWithRoles([Role::Hr]), userWithRoles([Role::Hr])] as $user) {
            Sanctum::actingAs($user);
            $this->getJson($url)->assertOk();
            $this->getJson("{$url}/history?leave_type_id=".lvType('annual')->id)->assertOk();
            $this->getJson("/api/v1/employees/{$this->employee->id}/leave-entitlements")->assertOk();
            $this->getJson("/api/v1/employees/{$this->employee->id}/leave-types/available")->assertOk();
        }

        // A.18: the CEO sees the employee (403 on the balances); the others may not see them at all (404).
        foreach ([[userWithRoles(), 404], [userWithRoles([Role::Ceo]), 403], [userWithRoles([Role::Storekeeper]), 404], [userWithRoles([Role::SystemAdmin], withEmployee: false), 404]] as [$user, $status]) {
            Sanctum::actingAs($user);
            $this->getJson($url)->assertStatus($status);
            $this->getJson("/api/v1/employees/{$this->employee->id}/leave-entitlements")->assertStatus($status);
        }
    });

    it('validates the date and requires authentication', function () {
        Sanctum::actingAs(userWithRoles([Role::Hr]));
        $this->getJson("/api/v1/employees/{$this->employee->id}/leave-balances?date=19-11-2026")->assertUnprocessable()->assertJsonValidationErrors('date');

        $this->app['auth']->forgetGuards();
        $this->withoutToken()->getJson("/api/v1/employees/{$this->employee->id}/leave-balances")->assertUnauthorized();
    });
});

describe('GET employees/{id}/leave-types/available', function () {
    it('lists the active types the employee can request (employment type and gender)', function () {
        $trainee = lvEmployee(['gender' => Gender::Female], EmploymentType::trainee());
        $woman = lvEmployee(['gender' => Gender::Female]);
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $codes = fn (Employee $e): array => collect($this->getJson("/api/v1/employees/{$e->id}/leave-types/available")->assertOk()->json('data'))
            ->pluck('code')->sort()->values()->all();

        expect($codes($this->employee))->toBe(['annual', 'hourly', 'sick', 'unpaid'])
            ->and($codes($woman))->toBe(['annual', 'hourly', 'maternity', 'sick', 'unpaid'])
            ->and($codes($trainee))->toBe(['hourly', 'sick', 'unpaid']);
    });
});

describe('POST employees/{id}/leave-balances/opening', function () {
    it('records the opening balance once per type and year, audited', function () {
        $hr = userWithRoles([Role::Hr]);
        Sanctum::actingAs($hr);
        $url = "/api/v1/employees/{$this->employee->id}/leave-balances/opening";
        $annual = lvType('annual');

        $this->postJson($url, ['leave_type_id' => $annual->id, 'amount' => 12.5, 'effective_on' => '2026-11-01'])
            ->assertCreated()
            ->assertJsonPath('data.kind', 'opening')
            ->assertJsonPath('data.amount', 12.5)
            ->assertJsonPath('data.year', 2026);

        $this->postJson($url, ['leave_type_id' => $annual->id, 'amount' => 3, 'effective_on' => '2026-11-10'])
            ->assertUnprocessable()->assertJsonValidationErrors('leave_type_id');

        expect(AuditLog::query()->where('action', AuditAction::BalanceAdjusted)->where('actor_user_id', $hr->id)->count())->toBe(1);

        $this->getJson("/api/v1/employees/{$this->employee->id}/leave-balances?date=2026-12-01")
            ->assertJsonPath('data.0.opening', 12.5)
            ->assertJsonPath('data.0.available', 14.25); // + December
    });

    it('rejects types without a ledger, future or pre-hire dates, and bad amounts', function () {
        Sanctum::actingAs(userWithRoles([Role::Hr]));
        $url = "/api/v1/employees/{$this->employee->id}/leave-balances/opening";

        $this->postJson($url, ['leave_type_id' => lvType('hourly')->id, 'amount' => 1])->assertUnprocessable()->assertJsonValidationErrors('leave_type_id');
        $this->postJson($url, ['leave_type_id' => lvType('unpaid')->id, 'amount' => 1])->assertUnprocessable()->assertJsonValidationErrors('leave_type_id');
        $this->postJson($url, ['leave_type_id' => lvType('annual')->id, 'amount' => 1, 'effective_on' => '2026-11-20'])->assertUnprocessable()->assertJsonValidationErrors('effective_on');
        $this->postJson($url, ['leave_type_id' => lvType('annual')->id, 'amount' => 1, 'effective_on' => '2019-12-31'])->assertUnprocessable()->assertJsonValidationErrors('effective_on');
        $this->postJson($url, ['leave_type_id' => lvType('annual')->id, 'amount' => -1])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->postJson($url, ['leave_type_id' => lvType('annual')->id, 'amount' => 1.234])->assertUnprocessable()->assertJsonValidationErrors('amount');
    });
});

describe('POST employees/{id}/leave-balances/adjustments', function () {
    it('adds a signed adjustment with its reason, audited and shown in the history', function () {
        Sanctum::actingAs(userWithRoles([Role::Hr]));
        $annual = lvType('annual');
        lvRequest($this->employee, $annual, ['2026-11-10']);

        $this->postJson("/api/v1/employees/{$this->employee->id}/leave-balances/adjustments", [
            'leave_type_id' => $annual->id, 'amount' => -2.25, 'reason' => 'Correction after audit',
        ])->assertCreated()->assertJsonPath('data.amount', -2.25)->assertJsonPath('data.reason', 'Correction after audit');

        expect(AuditLog::query()->where('action', AuditAction::BalanceAdjusted)->sole()->new_values)
            ->toMatchArray(['kind' => 'adjustment', 'amount' => -2.25, 'reason' => 'Correction after audit']);

        $history = $this->getJson("/api/v1/employees/{$this->employee->id}/leave-balances/history?leave_type_id={$annual->id}")
            ->assertOk()->json('data');

        expect(collect($history)->pluck('kind')->all())->toBe(['adjustment', 'leave'])
            ->and($history[1])->toMatchArray(['type' => 'consumed', 'amount' => -1, 'status' => 'approved']);
    });

    it('refuses to take the balance below zero (R13), a missing reason and a zero amount', function () {
        Sanctum::actingAs(userWithRoles([Role::Hr]));
        $url = "/api/v1/employees/{$this->employee->id}/leave-balances/adjustments";
        $annual = lvType('annual');

        $this->postJson($url, ['leave_type_id' => $annual->id, 'amount' => -19.26, 'reason' => 'x'])
            ->assertUnprocessable()->assertJsonValidationErrors('amount'); // 19.25 available on 19 Nov
        $this->postJson($url, ['leave_type_id' => $annual->id, 'amount' => -19.25, 'reason' => 'x'])->assertCreated();
        $this->postJson($url, ['leave_type_id' => $annual->id, 'amount' => 1])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson($url, ['leave_type_id' => $annual->id, 'amount' => 0, 'reason' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->postJson($url, ['leave_type_id' => lvType('hourly')->id, 'amount' => 30, 'reason' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('leave_type_id');
    });

    it('is forbidden without leave_balances.manage, including for the employee and administration', function (Role $role) {
        Sanctum::actingAs(userWithRoles([$role], employee: $role === Role::Employee ? $this->employee : null));

        $this->postJson("/api/v1/employees/{$this->employee->id}/leave-balances/adjustments", ['leave_type_id' => lvType('annual')->id, 'amount' => 1, 'reason' => 'x'])->assertForbidden();
        $this->postJson("/api/v1/employees/{$this->employee->id}/leave-balances/opening", ['leave_type_id' => lvType('annual')->id, 'amount' => 1])->assertForbidden();
        $this->postJson("/api/v1/employees/{$this->employee->id}/leave-entitlements", ['leave_type_id' => lvType('annual')->id, 'amount' => 1, 'effective_from' => '2026-01-01'])->assertForbidden();
    })->with([Role::Employee, Role::DeputyCeo, Role::Ceo]);
});

describe('employee leave-entitlement overrides', function () {
    it('lets hr add and delete overrides, which change the balance', function () {
        Sanctum::actingAs(userWithRoles([Role::Hr]));
        $annual = lvType('annual');

        $id = $this->postJson("/api/v1/employees/{$this->employee->id}/leave-entitlements", [
            'leave_type_id' => $annual->id, 'amount' => 30, 'effective_from' => '2026-01-01', 'reason' => 'Contract',
        ])->assertCreated()->assertJsonPath('data.amount', 30)->assertJsonPath('data.leave_type.code', 'annual')->json('data.id');

        $this->getJson("/api/v1/employees/{$this->employee->id}/leave-balances?date=2026-12-31")->assertJsonPath('data.0.available', 30);
        $this->postJson("/api/v1/employees/{$this->employee->id}/leave-entitlements", ['leave_type_id' => $annual->id, 'amount' => 25, 'effective_from' => '2026-01-01'])
            ->assertUnprocessable()->assertJsonValidationErrors('effective_from');

        $this->deleteJson("/api/v1/leave-entitlements/{$id}")->assertNoContent();
        expect(EmployeeLeaveEntitlement::query()->count())->toBe(0);
    });

    it('rejects types without a balance and off-step minutes', function () {
        lvType('hourly')->update(['step_minutes' => 15]); // V51: the seeded type is 1 minute; a type may still have steps
        Sanctum::actingAs(userWithRoles([Role::Hr]));
        $url = "/api/v1/employees/{$this->employee->id}/leave-entitlements";

        $this->postJson($url, ['leave_type_id' => lvType('unpaid')->id, 'amount' => 5, 'effective_from' => '2026-01-01'])->assertUnprocessable()->assertJsonValidationErrors('leave_type_id');
        $this->postJson($url, ['leave_type_id' => lvType('hourly')->id, 'amount' => 100, 'effective_from' => '2026-01-01'])->assertUnprocessable()->assertJsonValidationErrors('amount');
    });

    it('forbids deleting without leave_balances.manage', function () {
        $override = EmployeeLeaveEntitlement::query()->create(['employee_id' => $this->employee->id, 'leave_type_id' => lvType('annual')->id, 'amount' => 5, 'effective_from' => '2026-01-01']);
        Sanctum::actingAs(userWithRoles(employee: $this->employee));

        $this->deleteJson("/api/v1/leave-entitlements/{$override->id}")->assertForbidden();
    });
});

describe('GET leave-balances (team, D4)', function () {
    it('shows a manager their subtree without themselves, and leave.view_all everyone with a department filter', function () {
        $child = Department::factory()->create(['parent_id' => $this->department->id]);
        $inChild = lvEmployee(['department_id' => $child->id]);
        $outside = lvEmployee();
        $manager = lvEmployee(['department_id' => $this->department->id]);
        makeDepartmentManager($manager, $this->department);

        Sanctum::actingAs(userWithRoles(employee: $manager));
        $ids = collect($this->getJson('/api/v1/leave-balances')->assertOk()->json('data'))->pluck('employee.id')->sort()->values()->all();
        expect($ids)->toBe(collect([$this->employee->id, $inChild->id])->sort()->values()->all());

        Sanctum::actingAs(userWithRoles([Role::Hr]));
        $this->getJson('/api/v1/leave-balances?per_page=100')->assertOk()->assertJsonFragment(['id' => $outside->id]);
        $this->getJson("/api/v1/leave-balances?department_id={$child->id}")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.employee.id', $inChild->id)
            ->assertJsonPath('data.0.balances.0.leave_type.code', 'annual');
    });

    it('is forbidden for employees who manage nothing and roles without leave.view_all', function () {
        Sanctum::actingAs(userWithRoles(employee: $this->employee));
        $this->getJson('/api/v1/leave-balances')->assertForbidden();

        Sanctum::actingAs(userWithRoles([Role::Ceo]));
        $this->getJson('/api/v1/leave-balances')->assertForbidden();
    });
});
