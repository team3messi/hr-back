<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Modules\Identity\Actions\ListPermissions;
use Modules\Identity\Http\Requests\ListRolesRequest;

/**
 * @tags Identity: roles & permissions
 */
final class PermissionController
{
    /**
     * List all permissions, grouped by module.
     *
     * `roles.manage` (the system admin) or the active CEO. One group per module (the part of the name before the first
     * dot), sorted by the module's name; permissions sorted by name. Names (`module_label`, `label`) come from the labels
     * dictionary (`GET labels`) in the request language. `sensitive`: only the CEO may grant or remove it (V8). Not
     * paginated (a small, fixed list).
     *
     * @response array{data: list<array{module: string, module_label: string, permissions: list<array{id: int, name: string, label: string, sensitive: bool}>}>}
     */
    public function index(ListRolesRequest $request, ListPermissions $listPermissions): JsonResponse
    {
        return response()->json(['data' => $listPermissions->handle(app()->getLocale())]);
    }
}
