<?php

declare(strict_types=1);

namespace Modules\Calendar\Http\Resources;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;
use Modules\Calendar\Models\Holiday;

/**
 * One date of the company calendar.
 *
 * @property array{date: CarbonImmutable, is_weekend: bool, is_holiday: bool, holidays: Collection<int, Holiday>, is_working_day: bool} $resource
 */
final class CalendarDayResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $holidays = $this->resource['holidays'];

        return [
            /** Y-m-d */
            'date' => $this->resource['date']->toDateString(),
            /**
             * Carbon weekday: 0 = Sunday ... 6 = Saturday.
             *
             * @var int
             */
            'weekday' => $this->resource['date']->dayOfWeek,
            /** @var bool */
            'is_weekend' => $this->resource['is_weekend'],
            /** @var bool */
            'is_holiday' => $this->resource['is_holiday'],
            /**
             * Name of the first holiday covering the date (request locale), or null.
             *
             * @var string|null
             */
            'holiday_name' => $holidays->first()?->name,
            /** Every holiday covering the date. */
            'holidays' => self::holidays($holidays),
            /**
             * Company working day: not a weekend day and not a holiday.
             *
             * @var bool
             */
            'is_working_day' => $this->resource['is_working_day'],
        ];
    }

    /**
     * @param  iterable<Holiday>  $holidays
     * @return list<array{id: string, name: string}>
     */
    private static function holidays(iterable $holidays): array
    {
        $rows = [];

        foreach ($holidays as $holiday) {
            $rows[] = [
                'id' => $holiday->id,
                /** @var string */
                'name' => $holiday->name,
            ];
        }

        return $rows;
    }
}
