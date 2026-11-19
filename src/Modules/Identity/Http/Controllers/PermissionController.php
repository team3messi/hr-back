<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Controllers;

use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Pagination\LengthAwarePaginator;
use Modules\Identity\Actions\ListPermissions;
use Modules\Identity\Http\Requests\ListRolesRequest;
use Modules\Identity\Http\Resources\PermissionResource;

/**
 * @tags Roles & permissions
 */
final class PermissionController
{
    /**
     * List all permissions.
     *
     * `roles.manage` only.
     *
     * @return AnonymousResourceCollection<LengthAwarePaginator<int, PermissionResource>>
     */
    public function index(ListRolesRequest $request, ListPermissions $listPermissions): AnonymousResourceCollection
    {
        return PermissionResource::collection($listPermissions->handle($request->perPage()));
    }
}
