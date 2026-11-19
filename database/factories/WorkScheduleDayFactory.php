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
            'work_schedule_version_id' => fn (): string => WorkSchedule::factory()->create()
                ->versions()->create(['effective_from' => '2000-01-01'])->id,
            'weekday' => 0,
            'starts_at' => '08:00',
            'ends_at' => '16:00',
            'crosses_midnight' => false,
        ];
    }
}
