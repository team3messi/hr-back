<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Documents\Models\DocumentType;

/**
 * @extends Factory<DocumentType>
 */
class DocumentTypeFactory extends Factory
{
    protected $model = DocumentType::class;

    public function definition(): array
    {
        return [
            'name_ar' => 'نوع مستند '.fake()->unique()->numerify('#####'),
            'name_en' => fake()->unique()->lexify('Document ?????'),
            'visible_to_manager' => false,
            'is_financial' => false,
            'has_expiry' => false,
            'is_active' => true,
        ];
    }

    public function visibleToManager(): static
    {
        return $this->state(['visible_to_manager' => true]);
    }

    public function financial(): static
    {
        return $this->state(['is_financial' => true]);
    }

    public function withExpiry(): static
    {
        return $this->state(['has_expiry' => true]);
    }
}
