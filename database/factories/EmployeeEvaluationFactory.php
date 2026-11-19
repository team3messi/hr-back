<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Employees\Models\Employee;
use Modules\Performance\Enums\EvaluationStatus;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Performance\Models\PerformanceCycle;

/**
 * A raw draft form (for counting / listing tests). Prefer OpenEvaluationForms for anything about who evaluates whom.
 *
 * @extends Factory<EmployeeEvaluation>
 */
class EmployeeEvaluationFactory extends Factory
{
    protected $model = EmployeeEvaluation::class;

    public function definition(): array
    {
        $employee = Employee::factory()->create();

        return [
            'cycle_id' => PerformanceCycle::factory(),
            'employee_id' => $employee->id,
            'department_id' => $employee->department_id,
            'evaluator_employee_id' => null,
            'evaluated_by_administration' => true,
            'status' => EvaluationStatus::Draft,
        ];
    }

    public function submitted(): static
    {
        return $this->state(['status' => EvaluationStatus::Submitted, 'submitted_at' => now()]);
    }

    public function excluded(string $reason = 'Full-month leave'): static
    {
        return $this->state(['status' => EvaluationStatus::Excluded, 'exclusion_reason' => $reason, 'submitted_at' => now()]);
    }
}
