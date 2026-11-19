<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Calendar\Models\WorkScheduleDay;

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
     * Adds the same hours on the given weekdays (default: Saturday–Thursday).
     *
     * @param  list<int>  $weekdays  Carbon day numbers (0 = Sunday ... 6 = Saturday)
     */
    public function withHours(string $start = '08:00', string $end = '16:00', array $weekdays = [6, 0, 1, 2, 3, 4], bool $crossesMidnight = false): static
    {
        return $this->afterCreating(function (WorkSchedule $schedule) use ($start, $end, $weekdays, $crossesMidnight): void {
            foreach ($weekdays as $weekday) {
                WorkScheduleDay::factory()->create([
                    'work_schedule_id' => $schedule->id,
                    'weekday' => $weekday,
                    'starts_at' => $start,
                    'ends_at' => $end,
                    'crosses_midnight' => $crossesMidnight,
                ]);
            }
        });
    }
}
