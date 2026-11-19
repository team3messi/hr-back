<?php

declare(strict_types=1);

namespace Modules\Organization\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Modules\Organization\Actions\ActivateDepartment;
use Modules\Organization\Actions\BuildDepartmentTree;
use Modules\Organization\Actions\CreateDepartment;
use Modules\Organization\Actions\DeactivateDepartment;
use Modules\Organization\Actions\ListDepartments;
use Modules\Organization\Actions\UpdateDepartment;
use Modules\Organization\Http\Requests\DepartmentTreeRequest;
use Modules\Organization\Http\Requests\ListDepartmentsRequest;
use Modules\Organization\Http\Requests\StoreDepartmentRequest;
use Modules\Organization\Http\Requests\UpdateDepartmentRequest;
use Modules\Organization\Http\Resources\DepartmentResource;
use Modules\Organization\Http\Resources\DepartmentTreeResource;
use Modules\Organization\Models\Department;

/**
 * @tags Departments
 */
final class DepartmentController extends Controller
{
    /**
     * List departments.
     *
     * Paginated (15 per page by default, `per_page` up to 100), ordered by code.
     * Readable by every logged-in user.
     */
    public function index(ListDepartmentsRequest $request, ListDepartments $action): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Department::class);

        return DepartmentResource::collection($action->handle(
            $request->activeFilter(),
            $request->parentFilter(),
            $request->boolean('root'),
            $request->integer('per_page', 15),
        ));
    }

    /**
     * Department tree.
     *
     * All departments nested under their parents (any depth), each with its `children`.
     * Not paginated. Readable by every logged-in user.
     */
    public function tree(DepartmentTreeRequest $request, BuildDepartmentTree $action): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Department::class);

        return DepartmentTreeResource::collection($action->handle($request->activeFilter()));
    }

    /**
     * Show a department.
     *
     * Readable by every logged-in user.
     */
    public function show(Department $department): DepartmentResource
    {
        Gate::authorize('view', $department);

        return new DepartmentResource($department->load(['parent', 'manager']));
    }

    /**
     * Create a department.
     *
     * Requires `organization.manage`. The parent must be active; the manager must be an active employee.
     * New departments are active.
     */
    public function store(StoreDepartmentRequest $request, CreateDepartment $action): DepartmentResource
    {
        return new DepartmentResource($action->handle($request->validated())->load(['parent', 'manager']));
    }

    /**
     * Update a department.
     *
     * Requires `organization.manage`. Only the sent fields change. The new parent must be active and
     * cannot be the department itself or one of its descendants. Send `manager_employee_id: null` to
     * remove the manager.
     */
    public function update(UpdateDepartmentRequest $request, Department $department, UpdateDepartment $action): DepartmentResource
    {
        return new DepartmentResource($action->handle($department, $request->validated())->load(['parent', 'manager']));
    }

    /**
     * Deactivate a department.
     *
     * Requires `organization.manage`. Blocked (422) while the department has active employees or
     * active sub-departments; the error lists what must be moved first.
     */
    public function deactivate(Department $department, DeactivateDepartment $action): DepartmentResource
    {
        Gate::authorize('update', $department);

        return new DepartmentResource($action->handle($department)->load(['parent', 'manager']));
    }

    /**
     * Activate a department.
     *
     * Requires `organization.manage`. Blocked (422) while its parent department is inactive.
     */
    public function activate(Department $department, ActivateDepartment $action): DepartmentResource
    {
        Gate::authorize('update', $department);

        return new DepartmentResource($action->handle($department)->load(['parent', 'manager']));
    }
}
