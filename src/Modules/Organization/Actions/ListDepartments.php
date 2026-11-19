<?php

declare(strict_types=1);

namespace Modules\Organization\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Organization\Models\Department;

final class ListDepartments
{
    /** @return LengthAwarePaginator<int, Department> */
    public function handle(?bool $active, ?string $parentId, bool $rootOnly, int $perPage): LengthAwarePaginator
    {
        return Department::query()
            ->with(['parent', 'manager'])
            ->when($active !== null, fn ($query) => $query->where('is_active', $active))
            ->when($parentId !== null, fn ($query) => $query->where('parent_id', $parentId))
            ->when($rootOnly, fn ($query) => $query->whereNull('parent_id'))
            ->orderBy('code')
            ->paginate($perPage);
    }
}
