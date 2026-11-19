<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Employees\Models\Employee;
use Modules\Leave\Enums\DayPart;
use Modules\Leave\Enums\LeaveRequestStatus;
use Modules\Leave\Models\LeaveRequest;
use Modules\Leave\Models\LeaveType;

/**
 * A pending one-day request WITHOUT counted days: create its LeaveRequestDay rows explicitly
 * (LeaveRequestDay::factory()->for($request, 'request')) when the balance must see it.
 *
 * @extends Factory<LeaveRequest>
 */
class LeaveRequestFactory extends Factory
{
    protected $model = LeaveRequest::class;

    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory(),
            'leave_type_id' => LeaveType::factory(),
            'starts_on' => '2026-11-22',
            'ends_on' => '2026-11-22',
            'day_part' => DayPart::Full,
            'starts_at' => null,
            'ends_at' => null,
            'amount' => 1,
            'reason' => null,
            'status' => LeaveRequestStatus::Pending,
            'submitted_by_user_id' => null,
            'recorded_by_hr' => false,
            'original_ends_on' => null,
        ];
    }

    public function approved(): static
    {
        return $this->state(['status' => LeaveRequestStatus::Approved]);
    }
}
