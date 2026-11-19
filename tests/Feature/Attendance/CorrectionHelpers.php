<?php

declare(strict_types=1);

/*
| Fixture for worker 3's attendance tests (corrections, manual punches, views, notifications).
| Builds on the Requests fixture (roles, default chains incl. fingerprint_correction: manager → hr):
|
|   GM (manager: topManager) └── IT (manager: manager) └── employee, colleague
|   OPS (no manager): admin (administration), hr (hr)
|
| Company schedule Sat–Thu 08:00–16:00 effective since 2000 (Friday is the weekend).
| "Today" is Tuesday 2026-11-24 18:00 (Asia/Baghdad).
*/

use Illuminate\Testing\TestResponse;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Calendar\Models\ScheduleAssignment;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Leave\Enums\DayPart;
use Modules\Leave\Models\LeaveRequest;
use Modules\Leave\Models\LeaveRequestDay;
use Modules\Leave\Models\LeaveType;

require_once __DIR__.'/../Requests/w3_needs_helpers.php';

if (! function_exists('w3AttendanceWorld')) {
    function w3AttendanceWorld(): stdClass
    {
        test()->travelTo('2026-11-24 18:00:00');
        $w = w3NeedsWorld();
        ScheduleAssignment::factory()->create(['work_schedule_id' => WorkSchedule::factory()->withHours('08:00', '16:00')->create()->id]);

        return $w;
    }

    function w3Punch(User $user, string $at, array $attributes = []): AttendancePunch
    {
        return AttendancePunch::factory()->create(['employee_id' => $user->employee_id, 'punched_at' => $at, ...$attributes]);
    }

    /** Approved leave of $user on $date (full day by default, or a half day / hours). */
    function w3ApprovedLeave(User $user, string $date, DayPart $part = DayPart::Full, ?string $from = null, ?string $to = null): LeaveRequest
    {
        $leave = LeaveRequest::factory()->approved()->create([
            'employee_id' => $user->employee_id,
            'leave_type_id' => LeaveType::query()->where('code', $part === DayPart::Hours ? 'hourly' : 'annual')->value('id'),
            'starts_on' => $date,
            'ends_on' => $date,
            'day_part' => $part === DayPart::Hours ? DayPart::Full : $part,
            'starts_at' => $from,
            'ends_at' => $to,
        ]);
        LeaveRequestDay::factory()->create(['leave_request_id' => $leave->id, 'date' => $date, 'part' => $part, 'amount' => $part === DayPart::Full ? 1 : 0.5]);

        return $leave;
    }

    /** @param  array<string, mixed>  $payload */
    function w3Correct(User $as, array $payload = []): TestResponse
    {
        w3ActingAs($as);

        return test()->postJson('/api/v1/attendance/corrections', [
            'date' => '2026-11-23', 'requested_in' => '08:00', 'requested_out' => '16:00', 'reason' => 'نسيت البصمة', ...$payload,
        ]);
    }

    function w3EmployeeOf(User $user): Employee
    {
        return Employee::query()->findOrFail($user->employee_id);
    }
}
