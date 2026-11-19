<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Calendar\Models\WorkSchedule;

/**
 * @extends Factory<WorkSchedule>
 */
class WorkScheduleFactory extends Factory
{
    protected $model = WorkSchedule::class;

    public function definition(): array
    {
        return [
            'name_ar' => 'دوام '.fake()->unique()->numerify('#####'),
            'name_en' => fake()->unique()->lexify('Shift ?????'),
            'is_active' => true,
        ];
    }

    /**
     * Adds the same hours on the given weekdays (default: Saturday–Thursday) to the version effective
     * from $effectiveFrom (created if missing; default far in the past so any test date has hours).
     * Chain several calls with different dates to build several versions.
     *
     * @param  list<int>  $weekdays  Carbon day numbers (0 = Sunday ... 6 = Saturday)
     */
    public function withHours(string $start = '08:00', string $end = '16:00', array $weekdays = [6, 0, 1, 2, 3, 4], bool $crossesMidnight = false, string $effectiveFrom = '2000-01-01'): static
    {
        return $this->afterCreating(function (WorkSchedule $schedule) use ($start, $end, $weekdays, $crossesMidnight, $effectiveFrom): void {
            $version = $schedule->versions()->firstOrCreate(['effective_from' => $effectiveFrom]);

            foreach ($weekdays as $weekday) {
                $version->days()->create([
                    'weekday' => $weekday,
                    'starts_at' => $start,
                    'ends_at' => $end,
                    'crosses_midnight' => $crossesMidnight,
                ]);
            }
        });
    }
}
