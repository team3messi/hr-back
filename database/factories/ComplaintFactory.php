<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ComplaintStatus;
use Modules\Complaints\Models\Complaint;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;

/**
 * Raw complaints for listing / counting tests ONLY. Routing, forced levels and parties are NOT applied: use
 * Modules\Complaints\Actions\FileComplaint for anything about visibility.
 *
 * @extends Factory<Complaint>
 */
class ComplaintFactory extends Factory
{
    protected $model = Complaint::class;

    public function definition(): array
    {
        $employee = Employee::factory()->create();

        return [
            'number' => 'CMP-'.now()->format('Y').'-'.fake()->unique()->numerify('9###'),
            'complainant_employee_id' => $employee->id,
            'submitted_by_user_id' => User::factory()->forEmployee($employee),
            'routing_department_id' => $employee->department_id,
            'level' => ComplaintLevel::Normal,
            'minimum_level' => ComplaintLevel::Normal,
            'channel' => ComplaintChannel::DepartmentManager,
            // H-30: a department_manager-channel complaint always has its frozen routing manager.
            'routing_manager_employee_id' => fn (): string => Employee::factory()->create()->id,
            'status' => ComplaintStatus::Open,
            'subject' => fake()->sentence(4),
            'description' => fake()->paragraph(),
            'submitted_at' => now(),
            'due_at' => now()->addDays(14),
        ];
    }

    public function level(ComplaintLevel $level): static
    {
        return $this->state(['level' => $level, 'minimum_level' => $level, 'channel' => $level->initialChannel()]);
    }

    public function overdue(): static
    {
        return $this->state(['submitted_at' => now()->subDays(20), 'due_at' => now()->subDay()]);
    }
}
