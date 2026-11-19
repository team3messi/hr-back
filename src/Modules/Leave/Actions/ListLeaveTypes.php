<?php

declare(strict_types=1);

namespace Modules\Leave\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Leave\Models\LeaveType;

final class ListLeaveTypes
{
    /** @return LengthAwarePaginator<int, LeaveType> */
    public function handle(?bool $active, int $perPage): LengthAwarePaginator
    {
        return LeaveType::query()
            ->when($active !== null, fn ($query) => $query->where('is_active', $active))
            ->orderByDesc('is_system')
            ->orderBy('name_ar')
            ->paginate($perPage);
    }
}
