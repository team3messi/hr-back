<?php

declare(strict_types=1);

namespace Modules\Identity\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Spatie\Permission\Models\Permission;

final class ListPermissions
{
    /** @return LengthAwarePaginator<int, Permission> */
    public function handle(int $perPage): LengthAwarePaginator
    {
        return Permission::query()->orderBy('id')->paginate($perPage);
    }
}
