<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Leave\Enums\BalanceMode;
use Modules\Leave\Enums\LeaveCounting;
use Modules\Leave\Enums\LeaveUnit;
use Modules\Leave\Models\LeaveType;

/**
 * An HR-created (non-system) day-based type without a balance. Use the states for other shapes; the 5
 * system types come from LeaveSetupSeeder.
 *
 * @extends Factory<LeaveType>
 */
class LeaveTypeFactory extends Factory
{
    protected $model = LeaveType::class;

    public function definition(): array
    {
        return [
            'code' => null,
            'name_ar' => 'إجازة '.fake()->unique()->numerify('#####'),
            'name_en' => fake()->unique()->lexify('Leave ?????'),
            'unit' => LeaveUnit::Days,
            'counting' => LeaveCounting::WorkingDays,
            'balance_mode' => BalanceMode::None,
            'allows_half_day' => false,
            'attachment_restricted' => false,
            'same_day_only' => false,
            'start_after_today' => false,
            'is_active' => true,
            'is_system' => false,
        ];
    }

    /** Monthly accrual with half days and carry-over (like annual leave). */
    public function accrual(float $carryOverMax = 10): static
    {
        return $this->state(['balance_mode' => BalanceMode::AccrualMonthly, 'allows_half_day' => true, 'carry_over_max' => $carryOverMax]);
    }

    /** Yearly grant (like sick leave). */
    public function grant(): static
    {
        return $this->state(['balance_mode' => BalanceMode::AnnualGrant]);
    }

    /** Minutes against a monthly quota (like hourly leave): 15-minute steps, 30–180 minutes. */
    public function hourly(): static
    {
        return $this->state([
            'unit' => LeaveUnit::Minutes,
            'balance_mode' => BalanceMode::MonthlyQuota,
            'step_minutes' => 15,
            'min_per_request_minutes' => 30,
            'max_per_request_minutes' => 180,
        ]);
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
