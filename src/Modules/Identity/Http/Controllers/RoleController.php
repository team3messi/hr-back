<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Controllers;

use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Pagination\LengthAwarePaginator;
use Modules\Identity\Actions\ListRoles;
use Modules\Identity\Actions\SyncRolePermissions;
use Modules\Identity\Http\Requests\ListRolesRequest;
use Modules\Identity\Http\Requests\SyncRolePermissionsRequest;
use Modules\Identity\Http\Resources\RoleResource;
use Modules\Identity\Models\User;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @tags Roles & permissions
 */
final class RoleController
{
    /**
     * List roles with their permissions.
     *
     * `roles.manage` only.
     *
     * @return AnonymousResourceCollection<LengthAwarePaginator<int, RoleResource>>
     */
    public function index(ListRolesRequest $request, ListRoles $listRoles): AnonymousResourceCollection
    {
        return RoleResource::collection($listRoles->handle($request->perPage()));
    }

    /**
     * Replace a role's permissions.
     *
     * `roles.manage` only. The `system_admin` role must keep `roles.manage` (422 on `permissions`). An unknown or
     * non-numeric role id answers 404 (G-25: resolved here, after authorization, never bound into a bigint query).
     */
    public function syncPermissions(SyncRolePermissionsRequest $request, string $role, SyncRolePermissions $sync): RoleResource
    {
        $model = ctype_digit($role) && strlen($role) <= 18 ? Role::query()->find($role) : null;

        if (! $model instanceof Role) {
            throw new NotFoundHttpException;
        }

        $actor = $request->user();

        return new RoleResource($sync->handle($model, $request->permissions(), $actor instanceof User ? $actor : null));
    }
}
