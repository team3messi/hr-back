<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Modules\Attendance\Contracts\EmployeeMonthTotals;
use Modules\Attendance\Contracts\MonthlyTotals;
use Modules\Attendance\Enums\DayStatus;
use Modules\Attendance\Models\AttendanceDay;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;

require_once __DIR__.'/CorrectionHelpers.php';

beforeEach(function () {
    $this->w = attendanceCorrectionWorld(); // today: Tue 2026-11-24 18:00
    // The calculator may already have computed days from the fixture's schedule; these view tests
    // control the computed days themselves.
    AttendanceDay::query()->delete();
});

function makeAttendanceDay(User $user, string $date, DayStatus $status = DayStatus::Present, array $attributes = []): AttendanceDay
{
    return AttendanceDay::factory()->create(['employee_id' => $user->employee_id, 'date' => $date, 'status' => $status, ...$attributes]);
}

/** A MonthlyTotals fake: every employee has 2 late days of 15 minutes and 1 unexcused absence. */
function fakeAttendanceTotals(): void
{
    app()->instance(MonthlyTotals::class, new class implements MonthlyTotals
    {
        public function forEmployee(Employee $employee, int $year, int $month): EmployeeMonthTotals
        {
            return new EmployeeMonthTotals($employee->id, $year, $month, 18, 1, 1, 0, 2, 8640, 30, 10, 0, 0, 2, 1);
        }

        public function forDepartment(Department $department, int $year, int $month): array
        {
            return Employee::query()->whereIn('department_id', $department->subtreeIds())->orderBy('employee_number')->get()
                ->map(fn (Employee $e) => $this->forEmployee($e, $year, $month))->values()->all();
        }

        public function forPeriod(array $employeeIds, CarbonImmutable $from, CarbonImmutable $to): array
        {
            return [];
        }
    });
}

describe('GET employees/{id}/attendance', function () {
    it('returns the computed days of the range, oldest first', function () {
        makeAttendanceDay($this->w->employee, '2026-11-23', DayStatus::Present, ['late_minutes' => 12]);
        makeAttendanceDay($this->w->employee, '2026-11-22', DayStatus::Absent);
        makeAttendanceDay($this->w->employee, '2026-10-01');
        actingAsUser($this->w->employee);

        $this->getJson("/api/v1/employees/{$this->w->employee->employee_id}/attendance?from=2026-11-01&to=2026-11-30")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.date', '2026-11-22')
            ->assertJsonPath('data.0.status', 'absent')
            ->assertJsonPath('data.1.late_minutes', 12)
            ->assertJsonStructure(['data' => [['date', 'status', 'is_excused', 'scheduled_start', 'first_in', 'last_out', 'worked_minutes', 'late_minutes', 'early_leave_minutes', 'overtime_minutes', 'covered_by_leave_minutes']]]);
    });

    it('is visible to the employee, managers of the subtree and attendance.view_all', function (string $who) {
        actingAsUser(match ($who) {
            'employee' => $this->w->employee,
            'manager' => $this->w->manager,
            'top manager' => $this->w->topManager,
            'hr' => $this->w->hr,
            'ceo' => userWithRoleList(Role::Ceo),
            'deputy_ceo' => $this->w->deputy, // one holder per seat (V20)
        });

        $this->getJson("/api/v1/employees/{$this->w->employee->employee_id}/attendance?from=2026-11-01&to=2026-11-30")->assertOk();
    })->with(['employee', 'manager', 'top manager', 'hr', 'ceo', 'deputy_ceo']);

    it('refuses others, before validating the query', function (string $who) {
        actingAsUser(match ($who) {
            'colleague' => $this->w->colleague,
            'other manager' => managerUserOf(Department::factory()->create()),
            'storekeeper' => userWithRoleList(Role::Storekeeper),
        });

        $this->getJson("/api/v1/employees/{$this->w->employee->employee_id}/attendance")->assertNotFound(); // A.18: hidden employee
    })->with(['colleague', 'other manager', 'storekeeper']);

    it('validates the range (max 93 days)', function (string $query, string $error) {
        actingAsUser($this->w->employee);

        $this->getJson("/api/v1/employees/{$this->w->employee->employee_id}/attendance?{$query}")->assertUnprocessable()->assertJsonValidationErrors($error);
    })->with([
        'missing' => ['', 'from'],
        'to before from' => ['from=2026-11-10&to=2026-11-01', 'to'],
        '94 days' => ['from=2026-01-01&to=2026-04-04', 'to'],
    ]);

    it('accepts exactly 93 days and requires authentication', function () {
        actingAsUser($this->w->employee);
        $this->getJson("/api/v1/employees/{$this->w->employee->employee_id}/attendance?from=2026-01-01&to=2026-04-03")->assertOk();

        app('auth')->forgetGuards();
        $this->getJson("/api/v1/employees/{$this->w->employee->employee_id}/attendance?from=2026-01-01&to=2026-01-02")->assertUnauthorized();
    });
});

describe('GET employees/{id}/attendance/punches', function () {
    it('lists the punches of the range, voided ones flagged, with the next morning for night shifts', function () {
        makePunch($this->w->employee, '2026-11-22 07:59:00');
        makePunch($this->w->employee, '2026-11-22 16:02:00', ['voided_at' => now(), 'void_reason' => 'مكررة']);
        makePunch($this->w->employee, '2026-11-23 06:00:00'); // next morning of the range end
        makePunch($this->w->employee, '2026-11-23 13:00:00'); // beyond it
        makePunch($this->w->colleague, '2026-11-22 08:00:00');
        actingAsUser($this->w->manager);

        $this->getJson("/api/v1/employees/{$this->w->employee->employee_id}/attendance/punches?from=2026-11-22&to=2026-11-22")
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.punched_at', '2026-11-22T07:59:00+03:00')
            ->assertJsonPath('data.1.is_voided', true)
            ->assertJsonPath('data.1.void_reason', 'مكررة')
            ->assertJsonPath('data.2.punched_at', '2026-11-23T06:00:00+03:00')
            ->assertJsonMissingPath('data.0.raw');
    });

    it('refuses a colleague', function () {
        actingAsUser($this->w->colleague);

        $this->getJson("/api/v1/employees/{$this->w->employee->employee_id}/attendance/punches?from=2026-11-22&to=2026-11-22")->assertNotFound(); // A.18
    });
});

describe('GET attendance/department', function () {
    it('shows one day for the department subtree, with null for days not computed yet', function () {
        makeAttendanceDay($this->w->employee, '2026-11-23', DayStatus::Absent);
        actingAsUser($this->w->topManager);

        $rows = collect($this->getJson("/api/v1/attendance/department?department_id={$this->w->gm->id}&date=2026-11-23")->assertOk()->json('data'))
            ->keyBy('employee.id');

        expect($rows->keys()->all())->toContain($this->w->employee->employee_id, $this->w->colleague->employee_id, $this->w->manager->employee_id)
            ->not->toContain($this->w->hr->employee_id)
            ->and($rows[$this->w->employee->employee_id]['day']['status'])->toBe('absent')
            ->and($rows[$this->w->colleague->employee_id]['day'])->toBeNull();
    });

    it('lists terminated employees only when they have a day on that date', function () {
        $this->w->colleague->employee->update(['status' => 'terminated', 'terminated_at' => '2026-11-20']);
        $this->w->employee->employee->update(['status' => 'terminated', 'terminated_at' => '2026-11-24']);
        makeAttendanceDay($this->w->employee, '2026-11-23');
        actingAsUser($this->w->hr);

        $ids = collect($this->getJson("/api/v1/attendance/department?department_id={$this->w->it->id}&date=2026-11-23")->json('data'))->pluck('employee.id')->all();

        expect($ids)->toContain($this->w->employee->employee_id)->not->toContain($this->w->colleague->employee_id);
    });

    it('refuses managers of other departments, a sub-department manager for the parent, and unknown ids (403)', function () {
        actingAsUser($this->w->manager);
        $this->getJson("/api/v1/attendance/department?department_id={$this->w->gm->id}")->assertForbidden();
        $this->getJson('/api/v1/attendance/department?department_id=0195f3b0-0000-7000-8000-000000000000')->assertForbidden();
        $this->getJson('/api/v1/attendance/department')->assertForbidden();

        actingAsUser($this->w->employee);
        $this->getJson("/api/v1/attendance/department?department_id={$this->w->it->id}")->assertForbidden();
    });

    it('validates the date', function () {
        actingAsUser($this->w->hr);

        $this->getJson("/api/v1/attendance/department?department_id={$this->w->it->id}&date=23-11-2026")->assertUnprocessable()->assertJsonValidationErrors('date');
    });
});

describe('monthly totals', function () {
    it('returns an employee\'s month through the MonthlyTotals contract', function () {
        fakeAttendanceTotals();
        actingAsUser($this->w->manager);

        $this->getJson("/api/v1/employees/{$this->w->employee->employee_id}/attendance/monthly?year=2026&month=11")
            ->assertOk()
            ->assertJsonPath('data.employee_id', $this->w->employee->employee_id)
            ->assertJsonPath('data.late_minutes', 30)
            ->assertJsonPath('data.early_leave_minutes', 10)
            ->assertJsonPath('data.lateness_minutes', 40)
            ->assertJsonPath('data.unexcused_absent_days', 1);
    });

    it('returns a department\'s month per employee plus the total', function () {
        fakeAttendanceTotals();
        actingAsUser($this->w->hr);

        $data = $this->getJson("/api/v1/attendance/monthly?department_id={$this->w->it->id}&year=2026&month=11")->assertOk()->json('data');

        expect($data['department_id'])->toBe($this->w->it->id)
            ->and($data['employees'])->toHaveCount(3) // manager, employee, colleague
            ->and($data['total']['employee_id'])->toBeNull()
            ->and($data['total']['late_minutes'])->toBe(90)
            ->and($data['total']['lateness_minutes'])->toBe(120);
    });

    it('applies the same visibility and validates year/month', function () {
        fakeAttendanceTotals();

        actingAsUser($this->w->colleague);
        $this->getJson("/api/v1/employees/{$this->w->employee->employee_id}/attendance/monthly?year=2026&month=11")->assertNotFound(); // A.18
        $this->getJson("/api/v1/attendance/monthly?department_id={$this->w->it->id}&year=2026&month=11")->assertForbidden();

        actingAsUser($this->w->employee);
        $this->getJson("/api/v1/employees/{$this->w->employee->employee_id}/attendance/monthly?year=2026&month=13")->assertUnprocessable()->assertJsonValidationErrors('month');
        $this->getJson("/api/v1/employees/{$this->w->employee->employee_id}/attendance/monthly?month=11")->assertUnprocessable()->assertJsonValidationErrors('year');
    });
});
