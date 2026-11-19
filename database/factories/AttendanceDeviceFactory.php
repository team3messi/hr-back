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
        ];
    }
}
