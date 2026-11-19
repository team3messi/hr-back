<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Leave\Enums\DayPart;
use Modules\Leave\Models\LeaveRequest;
use Modules\Leave\Models\LeaveRequestDay;

/**
 * One counted day; employee, type and date default to the request's (first day).
 *
 * @extends Factory<LeaveRequestDay>
 */
class LeaveRequestDayFactory extends Factory
{
    protected $model = LeaveRequestDay::class;

    public function definition(): array
    {
        return [
            'leave_request_id' => LeaveRequest::factory(),
            'employee_id' => fn (array $attributes): string => LeaveRequest::query()->whereKey($attributes['leave_request_id'])->firstOrFail()->employee_id,
            'leave_type_id' => fn (array $attributes): string => LeaveRequest::query()->whereKey($attributes['leave_request_id'])->firstOrFail()->leave_type_id,
            'date' => fn (array $attributes): string => LeaveRequest::query()->whereKey($attributes['leave_request_id'])->firstOrFail()->starts_on->toDateString(),
            'year' => fn (array $attributes): int => (int) substr($attributes['date'], 0, 4),
            'month' => fn (array $attributes): int => (int) substr($attributes['date'], 5, 2),
            'part' => DayPart::Full,
            'amount' => 1,
            'is_active' => true,
        ];
    }
}
