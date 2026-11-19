<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Calendar\Models\ScheduleOverride;
use Modules\Calendar\Models\WorkSchedule;

/**
 * @extends Factory<ScheduleOverride>
 */
class ScheduleOverrideFactory extends Factory
{
    protected $model = ScheduleOverride::class;

    public function definition(): array
    {
        return [
            'work_schedule_id' => WorkSchedule::factory(),
            'name_ar' => 'دوام رمضان',
            'name_en' => 'Ramadan hours',
            'starts_on' => '2027-02-08',
            'ends_on' => '2027-03-09',
            'applies_to_everyone' => true,
        ];
    }
}
