<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Organization\Models\JobTitle;

/**
 * @extends Factory<JobTitle>
 */
class JobTitleFactory extends Factory
{
    protected $model = JobTitle::class;

    public function definition(): array
    {
        return [
            'name_ar' => 'مسمى '.fake()->unique()->numerify('#####'),
            'name_en' => fake()->unique()->jobTitle(),
            'is_active' => true,
        ];
    }
}
