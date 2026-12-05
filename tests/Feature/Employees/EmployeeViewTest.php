<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Models\Employee;
use Modules\Employees\Models\EmployeeJobHistory;
use Modules\Employees\Services\FinancialAttributeFilter;
use Modules\Identity\Enums\Role;
use Modules\Organization\Models\Department;

require_once __DIR__.'/Support/helpers.php';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
});

describe('GET employees', function () {
    it('lists every employee for hr, administration and ceo (employees.view_all), paginated', function (Role $role) {
        Employee::factory()->count(3)->create();
        Employee::factory()->terminated()->create();
        Sanctum::actingAs(userWithRoles([$role]));

        $this->getJson('/api/v1/employees')
            ->assertOk()
            ->assertJsonPath('meta.total', 5) // 4 + the viewer
            ->assertJsonPath('meta.per_page', 15)
            ->assertJsonStructure(['data' => [['id', 'employee_number', 'name', 'full_name_ar', 'department' => ['id', 'code', 'name'], 'job_title' => ['id', 'name'], 'status']], 'links', 'meta']);
    })->with([Role::Hr, Role::Ceo, Role::DeputyCeo]);

    it('filters by department, status, employment type and search', function () {
        $department = Department::factory()->create();
        $inDept = Employee::factory()->inDepartment($department)->create(['employee_number' => 'X-100', 'full_name_ar' => 'زهيرون تجريبي', 'full_name_en' => 'Zuhairon Testcase']);
        $terminated = Employee::factory()->terminated()->create(['employment_type' => EmploymentType::trainee()]);
        Employee::factory()->create(['employee_number' => 'E-200', 'full_name_en' => 'Sara']);
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        expect($this->getJson("/api/v1/employees?department_id={$department->id}")->json('data.*.id'))->toBe([$inDept->id])
            ->and($this->getJson('/api/v1/employees?status=terminated')->json('data.*.id'))->toBe([$terminated->id])
            ->and($this->getJson('/api/v1/employees?employment_type=trainee')->json('data.*.id'))->toBe([$terminated->id])
            ->and($this->getJson('/api/v1/employees?search=zuhairon')->json('data.*.id'))->toBe([$inDept->id])
            ->and($this->getJson('/api/v1/employees?search='.urlencode('زهيرون'))->json('data.*.id'))->toBe([$inDept->id])
            ->and($this->getJson('/api/v1/employees?search=x-10')->json('data.*.id'))->toBe([$inDept->id])
            ->and($this->getJson('/api/v1/employees?search=%25')->json('data'))->toBe([]);
    });

    it('validates filters and per_page', function () {
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->getJson('/api/v1/employees?status=sleeping&employment_type=x&department_id=nope&per_page=500')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status', 'employment_type', 'department_id', 'per_page']);
    });

    it('shows a department manager only the employees of their whole subtree', function () {
        $it = Department::factory()->create();
        $support = Department::factory()->childOf($it)->create();
        $finance = Department::factory()->create();

        $manager = Employee::factory()->inDepartment($it)->create();
        makeDepartmentManager($manager, $it);
        $inIt = Employee::factory()->inDepartment($it)->create();
        $inSupport = Employee::factory()->inDepartment($support)->create();
        $leftSupport = Employee::factory()->inDepartment($support)->terminated()->create();
        Employee::factory()->inDepartment($finance)->create();

        Sanctum::actingAs(userWithRoles(employee: $manager));

        expect($this->getJson('/api/v1/employees')->assertOk()->json('data.*.id'))
            ->toEqualCanonicalizing([$manager->id, $inIt->id, $inSupport->id, $leftSupport->id])
            ->and($this->getJson("/api/v1/employees?department_id={$finance->id}")->json('data'))->toBe([]);
    });

    it('forbids users who neither have employees.view_all nor manage a department', function (Role $role) {
        Sanctum::actingAs(userWithRoles([$role], withEmployee: ! in_array($role, [Role::SystemAdmin], true)));

        $this->getJson('/api/v1/employees')->assertForbidden();
    })->with(rolesExcept([Role::Hr, Role::Ceo, Role::DeputyCeo]));

    it('requires authentication', function () {
        $this->getJson('/api/v1/employees')->assertUnauthorized();
    });
});

describe('GET employees/{id}', function () {
    it('lets an employee see their own record', function () {
        $user = userWithRoles();
        Sanctum::actingAs($user);

        $this->getJson("/api/v1/employees/{$user->employee_id}")->assertOk()->assertJsonPath('data.id', $user->employee_id);
    });

    it('lets view_all roles see anyone', function (Role $role) {
        $other = Employee::factory()->create();
        Sanctum::actingAs(userWithRoles([$role]));

        $this->getJson("/api/v1/employees/{$other->id}")
            ->assertOk()
            ->assertJsonPath('data.employee_number', $other->employee_number)
            ->assertJsonPath('data.hire_date', $other->hire_date->toDateString());
    })->with([Role::Hr, Role::Ceo, Role::DeputyCeo]);

    it('lets a department manager see their subtree but not other departments', function () {
        $it = Department::factory()->create();
        $support = Department::factory()->childOf($it)->create();
        $manager = Employee::factory()->inDepartment($it)->create();
        makeDepartmentManager($manager, $it);
        $inSupport = Employee::factory()->inDepartment($support)->create();
        $outside = Employee::factory()->create();

        Sanctum::actingAs(userWithRoles(employee: $manager));

        $this->getJson("/api/v1/employees/{$inSupport->id}")->assertOk();
        $this->getJson("/api/v1/employees/{$outside->id}")->assertNotFound(); // A.18: outside the subtree → hidden
    });

    it('forbids other roles from seeing someone else', function (Role $role) {
        $other = Employee::factory()->create();
        Sanctum::actingAs(userWithRoles([$role], withEmployee: ! in_array($role, [Role::SystemAdmin], true)));

        $this->getJson("/api/v1/employees/{$other->id}")->assertStatus(a18Status($role));
    })->with(rolesExcept([Role::Hr, Role::Ceo, Role::DeputyCeo]));

    it('returns 404 for unknown, malformed or deleted employees and 401 when logged out', function () {
        $deleted = Employee::factory()->create();
        $deleted->delete();

        $this->getJson("/api/v1/employees/{$deleted->id}")->assertUnauthorized();

        Sanctum::actingAs(userWithRoles([Role::Hr]));
        $this->getJson("/api/v1/employees/{$deleted->id}")->assertNotFound();
        $this->getJson('/api/v1/employees/123')->assertNotFound();
    });
});

describe('GET me/profile', function () {
    it('returns the logged-in user\'s own employee record', function () {
        $user = userWithRoles();
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/me/profile')->assertOk()->assertJsonPath('data.id', $user->employee_id);
    });

    it('returns 404 for an account without an employee record', function () {
        Sanctum::actingAs(userWithRoles([Role::SystemAdmin], withEmployee: false));

        $this->getJson('/api/v1/me/profile', ['Accept-Language' => 'en'])
            ->assertNotFound()
            ->assertJsonPath('message', 'Your account has no employee record.');
    });

    it('requires authentication', function () {
        $this->getJson('/api/v1/me/profile')->assertUnauthorized();
    });
});

describe('GET employees/{id}/job-history', function () {
    it('lists periods newest first, for the same people who can view the profile', function () {
        $department = Department::factory()->create();
        $manager = Employee::factory()->inDepartment($department)->create();
        makeDepartmentManager($manager, $department);
        $employee = Employee::factory()->inDepartment($department)->create();
        EmployeeJobHistory::factory()->create(['employee_id' => $employee->id, 'started_on' => '2020-01-01', 'ended_on' => '2021-12-31']);
        $current = EmployeeJobHistory::factory()->create(['employee_id' => $employee->id, 'department_id' => $department->id, 'started_on' => '2022-01-01', 'employment_type' => 'trainee']);

        foreach ([userWithRoles(employee: $employee), userWithRoles(employee: $manager), userWithRoles([Role::Ceo])] as $viewer) {
            Sanctum::actingAs($viewer);

            $this->getJson("/api/v1/employees/{$employee->id}/job-history")
                ->assertOk()
                ->assertJsonCount(2, 'data')
                ->assertJsonPath('data.0.id', $current->id)
                ->assertJsonPath('data.0.ended_on', null)
                ->assertJsonPath('data.0.department.id', $department->id)
                ->assertJsonPath('data.0.employment_type', 'trainee')
                ->assertJsonPath('data.1.ended_on', '2021-12-31');
        }
    });

    it('forbids users who cannot view the profile', function () {
        $employee = Employee::factory()->create();
        Sanctum::actingAs(userWithRoles([Role::Employee]));

        $this->getJson("/api/v1/employees/{$employee->id}/job-history")->assertNotFound(); // A.18: hidden
    });

    it('requires authentication', function () {
        $employee = Employee::factory()->create();

        $this->getJson("/api/v1/employees/{$employee->id}/job-history")->assertUnauthorized();
    });
});

describe('financial-field hiding (Q26)', function () {
    it('keeps financial attributes only for viewers with employees.view_financial', function (Role $role, bool $sees) {
        $data = ['id' => 'x', 'salary' => 1000, 'bank_account' => 'IQ00', 'phone' => '07'];
        $viewer = userWithRoles([$role]);

        $filtered = app(FinancialAttributeFilter::class)->filter($data, $viewer, financialAttributes: ['salary', 'bank_account']);

        expect($filtered)->toBe($sees ? $data : ['id' => 'x', 'phone' => '07']);
    })->with([
        'hr' => [Role::Hr, true],
        'ceo' => [Role::Ceo, false],
        'employee' => [Role::Employee, false],
    ]);

    it('never gives financial attributes to a department manager, nor to a guest', function () {
        $department = Department::factory()->create();
        $manager = Employee::factory()->inDepartment($department)->create();
        makeDepartmentManager($manager, $department);

        $filter = app(FinancialAttributeFilter::class);

        expect($filter->filter(['salary' => 1, 'id' => 'x'], userWithRoles(employee: $manager), Employee::factory()->inDepartment($department)->create()->id, ['salary']))->toBe(['id' => 'x'])
            ->and($filter->filter(['salary' => 1], null, financialAttributes: ['salary']))->toBe([]);
    });

    it('lets an hr person who also manages a department see financial attributes (roles stack)', function () {
        $department = Department::factory()->create();
        $manager = Employee::factory()->inDepartment($department)->create();
        makeDepartmentManager($manager, $department);

        expect(app(FinancialAttributeFilter::class)->filter(['salary' => 1], userWithRoles([Role::Hr], $manager), Employee::factory()->inDepartment($department)->create()->id, ['salary']))->toBe(['salary' => 1]);
    });

    it('always lets an employee see their own financial attributes, but not a colleague\'s (decision e)', function () {
        $employee = Employee::factory()->create();
        $colleague = Employee::factory()->create();
        $viewer = userWithRoles(employee: $employee);
        $filter = app(FinancialAttributeFilter::class);

        expect($filter->filter(['salary' => 1, 'id' => 'x'], $viewer, $employee->id, ['salary']))->toBe(['salary' => 1, 'id' => 'x'])
            ->and($filter->filter(['salary' => 1, 'id' => 'x'], $viewer, $colleague->id, ['salary']))->toBe(['id' => 'x'])
            ->and($filter->filter(['salary' => 1], $viewer, null, ['salary']))->toBe([]);
    });

    it('lets a department manager see their own financial attributes but never their staff\'s', function () {
        $department = Department::factory()->create();
        $manager = Employee::factory()->inDepartment($department)->create();
        makeDepartmentManager($manager, $department);
        $staff = Employee::factory()->inDepartment($department)->create();
        $viewer = userWithRoles(employee: $manager);
        $filter = app(FinancialAttributeFilter::class);

        expect($filter->canView($viewer, $manager->id))->toBeTrue()
            ->and($filter->canView($viewer, $staff->id))->toBeFalse();
    });

    it('uses Employee::FINANCIAL_ATTRIBUTES by default and the API returns the non-financial profile', function () {
        $department = Department::factory()->create();
        $manager = Employee::factory()->inDepartment($department)->create();
        makeDepartmentManager($manager, $department);
        $employee = Employee::factory()->inDepartment($department)->create();

        expect(app(FinancialAttributeFilter::class)->filter(['a' => 1], null))->toBe(['a' => 1]);

        Sanctum::actingAs(userWithRoles(employee: $manager));
        $this->getJson("/api/v1/employees/{$employee->id}")
            ->assertOk()
            ->assertJsonPath('data.national_id_number', $employee->national_id_number)
            ->assertJsonPath('data.phone', $employee->phone);
    });
});
