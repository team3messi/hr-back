<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Calendar\Models\WorkScheduleDay;

/**
 * @extends Factory<WorkScheduleDay>
 */
class WorkScheduleDayFactory extends Factory
{
    protected $model = WorkScheduleDay::class;

    public function definition(): array
    {
        return [
            'work_schedule_id' => WorkSchedule::factory(),
            'weekday' => 0,
            'starts_at' => '08:00',
            'ends_at' => '16:00',
            'crosses_midnight' => false,
        ];
    }
}
