<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Employees\Models\Employee;
use Modules\Requests\Enums\FaultStatus;
use Modules\Requests\Models\FaultReport;

/**
 * @extends Factory<FaultReport>
 */
class FaultReportFactory extends Factory
{
    protected $model = FaultReport::class;

    public function definition(): array
    {
        return [
            'reporter_employee_id' => Employee::factory(),
            // The reporter's department at report time.
            'department_id' => fn (array $attributes): string => Employee::query()->withTrashed()->whereKey($attributes['reporter_employee_id'])->firstOrFail()->department_id,
            'reported_by_user_id' => null,
            'item_text' => fake()->randomElement(['طابعة', 'حاسبة', 'مكيف', 'كرسي']),
            'location' => fake()->optional()->bothify('غرفة ##'),
            'description' => fake()->sentence(),
            'status' => FaultStatus::Open,
            'status_note' => null,
            'handled_by_user_id' => null,
            'resolved_at' => null,
        ];
    }

    public function forReporter(Employee $employee): static
    {
        return $this->state(fn (): array => [
            'reporter_employee_id' => $employee->id,
            'department_id' => $employee->department_id,
        ]);
    }

    public function status(FaultStatus $status): static
    {
        return $this->state(fn (): array => [
            'status' => $status,
            'resolved_at' => in_array($status, [FaultStatus::Resolved, FaultStatus::ClosedNotFault], true) ? now() : null,
        ]);
    }
}
