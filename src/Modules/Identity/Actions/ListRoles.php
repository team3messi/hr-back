<?php

declare(strict_types=1);

namespace Modules\Identity\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Spatie\Permission\Models\Role;

final class ListRoles
{
    /** @return LengthAwarePaginator<int, Role> */
    public function handle(int $perPage): LengthAwarePaginator
    {
        return Role::query()->with('permissions')->orderBy('id')->paginate($perPage);
    }
}
