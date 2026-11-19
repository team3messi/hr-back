<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Attendance\Enums\CorrectionStatus;
use Modules\Attendance\Models\FingerprintCorrection;
use Modules\Employees\Models\Employee;

/**
 * @extends Factory<FingerprintCorrection>
 */
class FingerprintCorrectionFactory extends Factory
{
    protected $model = FingerprintCorrection::class;

    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory(),
            'date' => '2026-11-22',
            'requested_in' => null,
            'requested_out' => '16:00',
            'requested_out_next_day' => false,
            'reason' => 'Forgot to punch out',
            'status' => CorrectionStatus::Pending,
            'submitted_by_user_id' => null,
        ];
    }
}
