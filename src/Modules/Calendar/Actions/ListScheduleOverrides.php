<?php

declare(strict_types=1);

namespace Modules\Calendar\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Calendar\Models\ScheduleOverride;

final class ListScheduleOverrides
{
    /** @return LengthAwarePaginator<int, ScheduleOverride> */
    public function handle(?string $activeOn, int $perPage): LengthAwarePaginator
    {
        $query = ScheduleOverride::query()->with(['schedule', 'targets.department', 'targets.employee']);

        if ($activeOn !== null) {
            $query->activeOn($activeOn);
        }

        return $query->orderByDesc('starts_on')->paginate($perPage);
    }
}
