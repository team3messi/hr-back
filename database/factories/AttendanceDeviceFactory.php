<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Attendance\Models\AttendanceDevice;

/**
 * @extends Factory<AttendanceDevice>
 */
class AttendanceDeviceFactory extends Factory
{
    protected $model = AttendanceDevice::class;

    public function definition(): array
    {
        return [
            'serial_number' => strtoupper(fake()->unique()->bothify('CQZ#########')),
            'name' => 'Main entrance',
            'location' => 'Office',
            'allowed_ips' => null,
            'is_active' => true,
            'last_seen_at' => null,
            // G-46: factory devices are APPROVED (as existing rows); pending() for tests that need an unapproved one.
            'approval_status' => 'approved',
        ];
    }

    public function pending(): static
    {
        return $this->state(['approval_status' => 'pending', 'approved_by_user_id' => null, 'approved_at' => null]);
    }
}
