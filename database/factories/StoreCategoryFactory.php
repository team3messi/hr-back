<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Store\Models\StoreCategory;

/**
 * @extends Factory<StoreCategory>
 */
class StoreCategoryFactory extends Factory
{
    protected $model = StoreCategory::class;

    public function definition(): array
    {
        return [
            'name_ar' => 'فئة '.fake()->unique()->numerify('#####'),
            'name_en' => fake()->unique()->lexify('Category ?????'),
            'is_active' => true,
        ];
    }
}
