<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Attendance\Enums\PunchSource;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Employees\Models\Employee;

/**
 * A device punch of an employee (fingerprint_id taken from the employee).
 *
 * @extends Factory<AttendancePunch>
 */
class AttendancePunchFactory extends Factory
{
    protected $model = AttendancePunch::class;

    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory(),
            'fingerprint_id' => fn (array $attributes): ?string => Employee::query()->whereKey($attributes['employee_id'])->firstOrFail()->fingerprint_id,
            'punched_at' => '2026-11-22 08:00:00',
            'source' => PunchSource::Device,
            'device_id' => null,
            'import_batch_id' => null,
            'fingerprint_correction_id' => null,
            'raw' => null,
            'reason' => null,
            'created_by_user_id' => null,
            'voided_at' => null,
            'voided_by_user_id' => null,
            'void_reason' => null,
        ];
    }

    public function at(string $dateTime): static
    {
        return $this->state(['punched_at' => $dateTime]);
    }

    public function unmatched(string $fingerprintId): static
    {
        return $this->state(['employee_id' => null, 'fingerprint_id' => $fingerprintId]);
    }

    public function manual(string $reason = 'Device outage'): static
    {
        return $this->state(['source' => PunchSource::Manual, 'reason' => $reason]);
    }

    public function voided(string $reason = 'Wrong punch'): static
    {
        return $this->state(['voided_at' => now(), 'void_reason' => $reason]);
    }
}
