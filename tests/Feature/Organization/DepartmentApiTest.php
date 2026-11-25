<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Organization\Models\Department;
use Modules\Organization\Models\JobTitle;

require_once __DIR__.'/../Employees/Support/helpers.php';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
});

describe('reading (any logged-in user, S9)', function () {
    it('lists departments paginated, ordered by code, with parent and manager (id + name only)', function () {
        $parent = Department::factory()->create(['code' => 'A-1']);
        $child = Department::factory()->childOf($parent)->create(['code' => 'B-1']);
        $manager = Employee::factory()->inDepartment($parent)->create(['full_name_ar' => 'مدير', 'full_name_en' => 'Boss']);
        makeDepartmentManager($manager, $parent);

        Sanctum::actingAs(userWithRoles(employee: Employee::factory()->inDepartment($child)->create()));

        $response = $this->getJson('/api/v1/departments', ['Accept-Language' => 'en'])
            ->assertOk()
            ->assertJsonPath('meta.per_page', 15)
            ->assertJsonPath('data.0.code', 'A-1')
            ->assertJsonPath('data.0.manager', ['id' => $manager->id, 'name' => 'Boss'])
            ->assertJsonPath('data.1.code', 'B-1')
            ->assertJsonPath('data.1.parent.id', $parent->id);

        expect($response->json('data.0.manager'))->toHaveKeys(['id', 'name'])->toHaveCount(2);
    });

    it('filters by is_active, parent_id and root', function () {
        $root = Department::factory()->create();
        $child = Department::factory()->childOf($root)->create();
        $inactive = Department::factory()->inactive()->create();

        Sanctum::actingAs(userWithRoles(employee: Employee::factory()->inDepartment($root)->create()));

        expect($this->getJson('/api/v1/departments?is_active=0')->assertOk()->json('data.*.id'))->toBe([$inactive->id])
            ->and($this->getJson("/api/v1/departments?parent_id={$root->id}")->json('data.*.id'))->toBe([$child->id])
            ->and($this->getJson('/api/v1/departments?root=1')->json('data.*.id'))->toEqualCanonicalizing([$root->id, $inactive->id]);
    });

    it('respects per_page and rejects more than 100', function () {
        Department::factory()->count(3)->create();
        Sanctum::actingAs(userWithRoles());

        $this->getJson('/api/v1/departments?per_page=2')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.per_page', 2);
        $this->getJson('/api/v1/departments?per_page=101')->assertUnprocessable()->assertJsonValidationErrors('per_page');
        $this->getJson('/api/v1/departments?parent_id=nope')->assertUnprocessable()->assertJsonValidationErrors('parent_id');
    });

    it('returns the nested tree (any depth)', function () {
        $it = Department::factory()->create(['code' => 'IT']);
        $support = Department::factory()->childOf($it)->create(['code' => 'IT-SUP']);
        $helpdesk = Department::factory()->childOf($support)->create(['code' => 'IT-SUP-HD']);
        $finance = Department::factory()->create(['code' => 'FIN']);

        Sanctum::actingAs(userWithRoles(employee: Employee::factory()->inDepartment($helpdesk)->create()));

        $this->getJson('/api/v1/departments/tree')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $finance->id)
            ->assertJsonPath('data.0.children', [])
            ->assertJsonPath('data.1.id', $it->id)
            ->assertJsonPath('data.1.children.0.id', $support->id)
            ->assertJsonPath('data.1.children.0.children.0.id', $helpdesk->id);
    });

    it('filters the tree by is_active', function () {
        $root = Department::factory()->create();
        Department::factory()->childOf($root)->inactive()->create();

        Sanctum::actingAs(userWithRoles(employee: Employee::factory()->inDepartment($root)->create()));

        $this->getJson('/api/v1/departments/tree?is_active=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.children', []);
    });

    it('shows one department', function () {
        $department = Department::factory()->create(['name_ar' => 'المالية', 'name_en' => 'Finance']);
        Sanctum::actingAs(userWithRoles());

        $this->getJson("/api/v1/departments/{$department->id}", ['Accept-Language' => 'ar'])
            ->assertOk()
            ->assertJsonPath('data.name', 'المالية')
            ->assertJsonPath('data.manager', null);

        $this->getJson("/api/v1/departments/{$department->id}", ['Accept-Language' => 'en'])->assertJsonPath('data.name', 'Finance');
    });

    it('returns 404 for an unknown or malformed id', function () {
        Sanctum::actingAs(userWithRoles());

        $this->getJson('/api/v1/departments/0195f0d2-0000-7000-8000-000000000000')->assertNotFound();
        $this->getJson('/api/v1/departments/not-a-uuid')->assertNotFound();
    });

    it('is readable by every role, including accounts without an employee record', function (Role $role) {
        $department = Department::factory()->create();
        Sanctum::actingAs(userWithRoles([$role], withEmployee: ! in_array($role, [Role::SystemAdmin], true)));

        $this->getJson('/api/v1/departments')->assertOk();
        $this->getJson('/api/v1/departments/tree')->assertOk();
        $this->getJson("/api/v1/departments/{$department->id}")->assertOk();
    })->with(Role::cases());

    it('requires authentication', function () {
        $department = Department::factory()->create();

        $this->getJson('/api/v1/departments')->assertUnauthorized();
        $this->getJson('/api/v1/departments/tree')->assertUnauthorized();
        $this->getJson("/api/v1/departments/{$department->id}")->assertUnauthorized();
    });
});

describe('creating', function () {
    it('lets hr and administration create a department', function (Role $role) {
        $parent = Department::factory()->create();
        $manager = Employee::factory()->create();
        Sanctum::actingAs(userWithRoles([$role]));

        $this->postJson('/api/v1/departments', [
            'code' => 'HR-01',
            'name_ar' => 'الموارد البشرية',
            'name_en' => 'Human Resources',
            'parent_id' => $parent->id,
            'manager_employee_id' => $manager->id,
        ])
            ->assertCreated()
            ->assertJsonPath('data.code', 'HR-01')
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.parent.id', $parent->id)
            ->assertJsonPath('data.manager.id', $manager->id);

        expect(Department::query()->where('code', 'HR-01')->first())
            ->manager_employee_id->toBe($manager->id)
            ->parent_id->toBe($parent->id);
    })->with([Role::Hr]);

    it('allows one person to manage several departments (Q3)', function () {
        $manager = Employee::factory()->create();
        Department::factory()->create(['manager_employee_id' => $manager->id]);
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->postJson('/api/v1/departments', ['code' => 'X', 'name_ar' => 'س', 'manager_employee_id' => $manager->id])
            ->assertCreated();

        expect($manager->managedDepartments()->count())->toBe(2);
    });

    it('validates required fields and unique code', function () {
        Department::factory()->create(['code' => 'DUP']);
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->postJson('/api/v1/departments', [])->assertUnprocessable()->assertJsonValidationErrors(['code', 'name_ar']);
        $this->postJson('/api/v1/departments', ['code' => 'DUP', 'name_ar' => 'س'])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->postJson('/api/v1/departments', ['code' => 'N', 'name_ar' => 'س', 'parent_id' => 'bad'])->assertUnprocessable()->assertJsonValidationErrors('parent_id');
        $this->postJson('/api/v1/departments', ['code' => 'N', 'name_ar' => 'س', 'parent_id' => '0195f0d2-0000-7000-8000-000000000000'])
            ->assertUnprocessable()->assertJsonValidationErrors('parent_id');
    });

    it('rejects an inactive parent', function () {
        $parent = Department::factory()->inactive()->create();
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->postJson('/api/v1/departments', ['code' => 'N', 'name_ar' => 'س', 'parent_id' => $parent->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['parent_id' => __('organization.parent_inactive')]);
    });

    it('rejects a terminated or deleted manager', function () {
        $terminated = Employee::factory()->terminated()->create();
        $deleted = Employee::factory()->create();
        $deleted->delete();
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->postJson('/api/v1/departments', ['code' => 'N', 'name_ar' => 'س', 'manager_employee_id' => $terminated->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['manager_employee_id' => __('organization.manager_inactive')]);
        $this->postJson('/api/v1/departments', ['code' => 'N', 'name_ar' => 'س', 'manager_employee_id' => $deleted->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('manager_employee_id');
    });

    it('forbids every other role', function (Role $role) {
        Sanctum::actingAs(userWithRoles([$role]));

        $this->postJson('/api/v1/departments', ['code' => 'N', 'name_ar' => 'س'])->assertForbidden();
    })->with(rolesExcept([Role::Hr]));

    it('forbids a department manager without organization.manage', function () {
        $department = Department::factory()->create();
        $manager = Employee::factory()->inDepartment($department)->create();
        makeDepartmentManager($manager, $department);
        Sanctum::actingAs(userWithRoles(employee: $manager));

        $this->postJson('/api/v1/departments', ['code' => 'N', 'name_ar' => 'س', 'parent_id' => $department->id])->assertForbidden();
        $this->patchJson("/api/v1/departments/{$department->id}", ['name_ar' => 'جديد'])->assertForbidden();
    });

    it('requires authentication', function () {
        $this->postJson('/api/v1/departments', ['code' => 'N', 'name_ar' => 'س'])->assertUnauthorized();
    });
});

describe('updating', function () {
    it('updates only the sent fields and can remove the manager', function () {
        $manager = Employee::factory()->create();
        $department = Department::factory()->create(['code' => 'OLD', 'manager_employee_id' => $manager->id]);
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/departments/{$department->id}", ['code' => 'NEW', 'manager_employee_id' => null])
            ->assertOk()
            ->assertJsonPath('data.code', 'NEW')
            ->assertJsonPath('data.manager', null)
            ->assertJsonPath('data.name_ar', $department->name_ar);

        expect($department->fresh())->code->toBe('NEW')->manager_employee_id->toBeNull();
    });

    it('keeps its own code valid and rejects another department\'s code', function () {
        $department = Department::factory()->create(['code' => 'MINE']);
        Department::factory()->create(['code' => 'TAKEN']);
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/departments/{$department->id}", ['code' => 'MINE'])->assertOk();
        $this->patchJson("/api/v1/departments/{$department->id}", ['code' => 'TAKEN'])->assertUnprocessable()->assertJsonValidationErrors('code');
    });

    it('moves a department under a new active parent or to the top level', function () {
        $department = Department::factory()->create();
        $newParent = Department::factory()->create();
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/departments/{$department->id}", ['parent_id' => $newParent->id])->assertOk()->assertJsonPath('data.parent_id', $newParent->id);
        $this->patchJson("/api/v1/departments/{$department->id}", ['parent_id' => null])->assertOk()->assertJsonPath('data.parent_id', null);
    });

    it('prevents cycles: itself or a descendant as parent', function () {
        $root = Department::factory()->create();
        $child = Department::factory()->childOf($root)->create();
        $grandchild = Department::factory()->childOf($child)->create();
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        foreach ([$root, $child, $grandchild] as $candidate) {
            $this->patchJson("/api/v1/departments/{$root->id}", ['parent_id' => $candidate->id])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['parent_id' => __('organization.parent_cycle')]);
        }

        expect($root->fresh()->parent_id)->toBeNull();
    });

    it('rejects an inactive parent and an inactive manager', function () {
        $department = Department::factory()->create();
        $inactive = Department::factory()->inactive()->create();
        $terminated = Employee::factory()->terminated()->create();
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/departments/{$department->id}", ['parent_id' => $inactive->id])->assertUnprocessable()->assertJsonValidationErrors('parent_id');
        $this->patchJson("/api/v1/departments/{$department->id}", ['manager_employee_id' => $terminated->id])->assertUnprocessable()->assertJsonValidationErrors('manager_employee_id');
    });

    it('records the change in the audit log', function () {
        $department = Department::factory()->create(['name_ar' => 'قديم']);
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->patchJson("/api/v1/departments/{$department->id}", ['name_ar' => 'جديد'])->assertOk();

        $this->assertDatabaseHas('audit_logs', ['action' => 'updated', 'subject_id' => $department->id]);
    });

    it('forbids every other role', function (Role $role) {
        $department = Department::factory()->create();
        Sanctum::actingAs(userWithRoles([$role]));

        $this->patchJson("/api/v1/departments/{$department->id}", ['name_ar' => 'جديد'])->assertForbidden();
        $this->postJson("/api/v1/departments/{$department->id}/deactivate")->assertForbidden();
        $this->postJson("/api/v1/departments/{$department->id}/activate")->assertForbidden();
    })->with(rolesExcept([Role::Hr]));

    it('requires authentication', function () {
        $department = Department::factory()->create();

        $this->patchJson("/api/v1/departments/{$department->id}", ['name_ar' => 'جديد'])->assertUnauthorized();
        $this->postJson("/api/v1/departments/{$department->id}/deactivate")->assertUnauthorized();
        $this->postJson("/api/v1/departments/{$department->id}/activate")->assertUnauthorized();
    });
});

describe('deactivating and activating (P5)', function () {
    it('deactivates an empty department', function () {
        $department = Department::factory()->create();
        Employee::factory()->inDepartment($department)->terminated()->create();
        Department::factory()->childOf($department)->inactive()->create();
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->postJson("/api/v1/departments/{$department->id}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);

        expect($department->fresh()->is_active)->toBeFalse();
    });

    it('is blocked while the department has active employees or active sub-departments, listing them', function () {
        $department = Department::factory()->create();
        Employee::factory()->count(2)->inDepartment($department)->create();
        Department::factory()->childOf($department)->create(['code' => 'SUB-1', 'name_ar' => 'فرعي', 'name_en' => null]);
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $response = $this->postJson("/api/v1/departments/{$department->id}/deactivate")->assertUnprocessable();

        expect($response->json('errors.department'))->toBe([
            __('organization.has_active_employees', ['count' => 2]),
            __('organization.has_active_children', ['departments' => 'فرعي (SUB-1)']),
        ])
            ->and($department->fresh()->is_active)->toBeTrue();
    });

    it('activates a department whose parent is active', function () {
        $department = Department::factory()->inactive()->create();
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->postJson("/api/v1/departments/{$department->id}/activate")->assertOk()->assertJsonPath('data.is_active', true);
    });

    it('blocks activation while the parent is inactive', function () {
        $parent = Department::factory()->inactive()->create();
        $department = Department::factory()->childOf($parent)->inactive()->create();
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->postJson("/api/v1/departments/{$department->id}/activate")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['department' => __('organization.parent_inactive')]);
    });

    it('returns English messages when asked', function () {
        $department = Department::factory()->create();
        Employee::factory()->inDepartment($department)->create();
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->postJson("/api/v1/departments/{$department->id}/deactivate", [], ['Accept-Language' => 'en'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.department.0', 'Move its 1 active employee(s) to another department first.');
    });
});

describe('authorization before validation (review fix 1)', function () {
    it('answers 403, not 422, to an unauthorized user sending a duplicate code or job-title name', function () {
        $department = Department::factory()->create(['code' => 'TAKEN']);
        $jobTitle = JobTitle::factory()->create(['name_ar' => 'مأخوذ']);
        Sanctum::actingAs(userWithRoles());

        $this->postJson('/api/v1/departments', ['code' => 'TAKEN', 'name_ar' => 'س'])->assertForbidden()->assertJsonMissingPath('errors');
        $this->patchJson("/api/v1/departments/{$department->id}", ['code' => 'TAKEN'])->assertForbidden();
        $this->postJson('/api/v1/job-titles', ['name_ar' => 'مأخوذ'])->assertForbidden();
        $this->patchJson("/api/v1/job-titles/{$jobTitle->id}", ['name_ar' => 'مأخوذ'])->assertForbidden();
    });
});
