<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Employees\Models\Employee;
use Modules\Workflow\Models\Delegation;

/**
 * @extends Factory<Delegation>
 */
class DelegationFactory extends Factory
{
    protected $model = Delegation::class;

    /** In force today and for the next 6 days. The engine only uses it when the delegator manages a department. */
    public function definition(): array
    {
        return [
            'delegator_employee_id' => Employee::factory(),
            'delegate_employee_id' => Employee::factory(),
            'starts_on' => now()->toDateString(),
            'ends_on' => now()->addDays(6)->toDateString(),
            'reason' => null,
            'created_by_user_id' => null,
            'revoked_at' => null,
            'revoked_by_user_id' => null,
        ];
    }

    public function from(Employee $delegator): static
    {
        return $this->state(['delegator_employee_id' => $delegator->id]);
    }

    public function to(Employee $delegate): static
    {
        return $this->state(['delegate_employee_id' => $delegate->id]);
    }

    public function between(string $startsOn, string $endsOn): static
    {
        return $this->state(['starts_on' => $startsOn, 'ends_on' => $endsOn]);
    }

    public function revoked(): static
    {
        return $this->state(['revoked_at' => now()]);
    }
}
