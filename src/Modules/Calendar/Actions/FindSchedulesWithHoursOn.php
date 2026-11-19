<?php

declare(strict_types=1);

namespace Modules\Calendar\Actions;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Modules\Calendar\Models\WorkSchedule;

/**
 * Active schedules whose current or future hours versions place hours on any of the given weekdays.
 * Used before a weekday becomes a weekend day (P1: no hours on weekend days). Past versions are
 * ignored: they only describe dates that are already over.
 */
final class FindSchedulesWithHoursOn
{
    /**
     * @param  list<int>  $weekdays  Carbon day numbers (0 = Sunday ... 6 = Saturday)
     * @return Collection<int, WorkSchedule>
     */
    public function handle(array $weekdays): Collection
    {
        if ($weekdays === []) {
            return new Collection;
        }

        return WorkSchedule::query()
            ->where('is_active', true)
            ->whereHas('versions', fn (Builder $version) => $version
                ->currentOrFuture()
                ->whereHas('days', fn (Builder $day) => $day->whereIn('weekday', $weekdays)))
            ->orderBy('name_ar')
            ->get();
    }
}
