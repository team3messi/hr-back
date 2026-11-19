<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Performance\Models\EvaluationCriterion;

/**
 * @extends Factory<EvaluationCriterion>
 */
class EvaluationCriterionFactory extends Factory
{
    protected $model = EvaluationCriterion::class;

    public function definition(): array
    {
        return [
            'code' => fake()->unique()->lexify('criterion_????'),
            'name_ar' => 'معيار '.fake()->unique()->numerify('###'),
            'name_en' => 'Criterion',
            'position' => fake()->numberBetween(10, 99),
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
