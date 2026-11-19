<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Attendance\Enums\DayStatus;
use Modules\Attendance\Models\AttendanceDay;
use Modules\Employees\Models\Employee;

/**
 * @extends Factory<AttendanceDay>
 */
class AttendanceDayFactory extends Factory
{
    protected $model = AttendanceDay::class;

    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory(),
            'date' => '2026-11-22',
            'status' => DayStatus::Present,
            'is_excused' => false,
            'scheduled_start' => '2026-11-22 08:00:00',
            'scheduled_end' => '2026-11-22 16:00:00',
            'first_in' => '2026-11-22 08:00:00',
            'last_out' => '2026-11-22 16:00:00',
            'worked_minutes' => 480,
            'late_minutes' => 0,
            'early_leave_minutes' => 0,
            'overtime_minutes' => 0,
            'covered_by_leave_minutes' => 0,
            'work_schedule_id' => null,
            'computed_at' => now(),
        ];
    }
}
