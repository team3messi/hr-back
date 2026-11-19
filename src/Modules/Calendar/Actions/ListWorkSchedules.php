<?php

declare(strict_types=1);

namespace Modules\Calendar\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Calendar\Models\WorkSchedule;

final class ListWorkSchedules
{
    /** @return LengthAwarePaginator<int, WorkSchedule> */
    public function handle(?bool $isActive, int $perPage): LengthAwarePaginator
    {
        return WorkSchedule::query()
            ->with(['currentVersion.days', 'versions.days'])
            ->when($isActive !== null, fn ($query) => $query->where('is_active', $isActive))
            ->orderBy('name_ar')
            ->paginate($perPage);
    }
}
