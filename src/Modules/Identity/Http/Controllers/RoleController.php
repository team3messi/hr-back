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
     * `roles.manage` only. The `system_admin` role must keep `roles.manage` (422 on `permissions`).
     */
    public function syncPermissions(SyncRolePermissionsRequest $request, Role $role, SyncRolePermissions $sync): RoleResource
    {
        $actor = $request->user();

        return new RoleResource($sync->handle($role, $request->permissions(), $actor instanceof User ? $actor : null));
    }
}
