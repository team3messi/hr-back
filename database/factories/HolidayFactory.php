<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Calendar\Models\Holiday;

/**
 * @extends Factory<Holiday>
 */
class HolidayFactory extends Factory
{
    protected $model = Holiday::class;

    public function definition(): array
    {
        $day = fake()->dateTimeBetween('now', '+1 year')->format('Y-m-d');

        return [
            'name_ar' => 'عطلة '.fake()->numerify('###'),
            'name_en' => 'Holiday',
            'starts_on' => $day,
            'ends_on' => $day,
            'repeats_yearly' => false,
        ];
    }
}
