<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Documents\Models\DocumentType;
use Modules\Documents\Models\EmployeeDocument;
use Modules\Employees\Models\Employee;

/**
 * @extends Factory<EmployeeDocument>
 */
class EmployeeDocumentFactory extends Factory
{
    protected $model = EmployeeDocument::class;

    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory(),
            'document_type_id' => DocumentType::factory(),
            'title' => fake()->sentence(3),
            'file_path' => 'employee-documents/'.fake()->uuid().'.pdf',
            'original_name' => fake()->word().'.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => fake()->numberBetween(10_000, 2_000_000),
            'expires_on' => null,
            'uploaded_by_user_id' => null,
        ];
    }
}
