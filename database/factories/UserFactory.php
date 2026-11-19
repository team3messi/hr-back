<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    protected $model = User::class;

    protected static ?string $password = null;

    public function definition(): array
    {
        return [
            'employee_id' => null,
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'password' => static::$password ??= Hash::make('password1'),
            'must_change_password' => false,
            'is_active' => true,
        ];
    }

    /** Account linked to a new employee; name and email follow the employee (kept in sync). */
    public function forEmployee(?Employee $employee = null): static
    {
        return $this->state(function () use ($employee): array {
            $employee ??= Employee::factory()->create();

            return [
                'employee_id' => $employee->id,
                'name' => $employee->full_name_ar,
                'email' => $employee->email,
            ];
        });
    }

    public function mustChangePassword(): static
    {
        return $this->state(['must_change_password' => true]);
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
