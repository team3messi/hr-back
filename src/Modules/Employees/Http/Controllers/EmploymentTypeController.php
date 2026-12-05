<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;
use Modules\Employees\Actions\DeleteEmploymentType;
use Modules\Employees\Actions\SaveEmploymentType;
use Modules\Employees\Http\Requests\SaveEmploymentTypeRequest;
use Modules\Employees\Http\Resources\EmploymentTypeResource;
use Modules\Employees\Models\EmploymentTypeRecord;
use Modules\Identity\Enums\Permission;

/**
 * @tags Employees: employment types
 */
final class EmploymentTypeController
{
    /** The employment (= contract) types, cancelled ones included. Any signed-in account (dropdowns and names). */
    public function index(): AnonymousResourceCollection
    {
        return EmploymentTypeResource::collection(EmploymentTypeRecord::query()->orderBy('position')->orderBy('created_at')->get());
    }

    /** Add a type (`settings.manage`). */
    public function store(SaveEmploymentTypeRequest $request, SaveEmploymentType $action): EmploymentTypeResource
    {
        /** @status 201 */
        return new EmploymentTypeResource($action->handle(null, $request->typeAttributes(), $request->copyLeaveFrom()));
    }

    /** Edit, cancel (`is_active: false`) or bring back a type (`settings.manage`). */
    public function update(SaveEmploymentTypeRequest $request, EmploymentTypeRecord $employmentType, SaveEmploymentType $action): EmploymentTypeResource
    {
        return new EmploymentTypeResource($action->handle($employmentType, $request->typeAttributes()));
    }

    /**
     * Delete a type (`settings.manage`): a used one is only cancelled (`deleted: false`); the last active one → 422.
     *
     * @throws ValidationException
     */
    public function destroy(Request $request, EmploymentTypeRecord $employmentType, DeleteEmploymentType $action): JsonResponse
    {
        abort_unless($request->user()?->can(Permission::SettingsManage->value) ?? false, 403);

        return response()->json(['data' => ['deleted' => $action->handle($employmentType)]]);
    }
}
