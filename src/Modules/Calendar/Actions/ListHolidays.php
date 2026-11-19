<?php

declare(strict_types=1);

namespace Modules\Calendar\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Calendar\Models\Holiday;

final class ListHolidays
{
    /** @return LengthAwarePaginator<int, Holiday> */
    public function handle(?int $year, int $perPage): LengthAwarePaginator
    {
        $query = Holiday::query();

        if ($year !== null) {
            $query->inYear($year);
        }

        return $query->orderBy('starts_on')->paginate($perPage);
    }
}
