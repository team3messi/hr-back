<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Modules\Calendar\Models\ScheduleAssignment;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Employees\Enums\EmploymentType;
use Modules\Leave\Enums\DayPart;
use Modules\Leave\Enums\LeaveRequestStatus;
use Modules\Leave\Enums\LedgerKind;
use Modules\Leave\Models\EmployeeLeaveEntitlement;
use Modules\Leave\Models\LeaveBalanceEntry;
use Modules\Leave\Services\BalanceCalculator;

require_once __DIR__.'/Support/helpers.php';

beforeEach(function () {
    lvSetup();
    $this->travelTo('2026-11-19 10:00:00');
    $this->calc = app(BalanceCalculator::class);
});

function lvAt(string $date): CarbonImmutable
{
    return CarbonImmutable::parse($date);
}

describe('monthly accrual (annual leave)', function () {
    it('makes each month usable from its 1st: 21 / 12 = 1.75 per month', function () {
        $employee = lvEmployee();

        expect($this->calc->balance($employee, lvType('annual'), lvAt('2026-03-10'))->available)->toBe(5.25)
            ->and($this->calc->balance($employee, lvType('annual'), lvAt('2026-12-31'))->available)->toBe(21.0)
            ->and($this->calc->balance($employee, lvType('annual'), lvAt('2026-03-10'))->entitlement)->toBe(21.0);
    });

    it('lets December absorb the rounding so the year totals exactly', function () {
        $employee = lvEmployee();
        EmployeeLeaveEntitlement::query()->create(['employee_id' => $employee->id, 'leave_type_id' => lvType('annual')->id, 'amount' => 20, 'effective_from' => '2020-01-01']);

        expect($this->calc->balance($employee, lvType('annual'), lvAt('2026-11-30'))->accrued)->toBe(18.37) // 11 × 1.67
            ->and($this->calc->accrualDue($employee, lvType('annual'), 2026, 12))->toBe(1.63)
            ->and($this->calc->balance($employee, lvType('annual'), lvAt('2026-12-31'))->available)->toBe(20.0);
    });

    it('uses posted accruals as-is and projects the missing months', function () {
        $employee = lvEmployee();
        LeaveBalanceEntry::query()->create([
            'employee_id' => $employee->id, 'leave_type_id' => lvType('annual')->id, 'year' => 2026, 'month' => 1,
            'kind' => LedgerKind::Accrual, 'amount' => 2.00, 'effective_on' => '2026-01-01',
        ]);

        expect($this->calc->balance($employee, lvType('annual'), lvAt('2026-02-01'))->accrued)->toBe(3.75)
            ->and($this->calc->accrualDue($employee, lvType('annual'), 2026, 1))->toBeNull();
    });

    it('starts accrual in the hire month only when hired on or before the 15th (D8)', function (string $hire, float $expected) {
        $employee = lvEmployee(hire: $hire);

        expect($this->calc->balance($employee, lvType('annual'), lvAt('2026-05-31'))->accrued)->toBe($expected);
    })->with([
        'on the 15th' => ['2026-03-15', 5.25],  // Mar, Apr, May
        'on the 16th' => ['2026-03-16', 3.5],   // Apr, May
    ]);

    it('stops after the termination month, which accrues only if terminated on or after the 15th (E6)', function (string $terminated, float $expected) {
        $employee = lvEmployee(['status' => 'terminated', 'terminated_at' => $terminated, 'termination_reason' => 'x']);

        expect($this->calc->balance($employee, lvType('annual'), lvAt('2026-12-31'))->accrued)->toBe($expected);
    })->with([
        'on the 15th' => ['2026-06-15', 10.5],  // Jan–Jun
        'on the 14th' => ['2026-06-14', 8.75],  // Jan–May
    ]);

    it('deducts approved and completed leave as used and pending leave as reserved, for the whole year (R13)', function () {
        $employee = lvEmployee();
        lvRequest($employee, lvType('annual'), ['2026-12-20', '2026-12-21']);
        lvRequest($employee, lvType('annual'), ['2026-02-01'], LeaveRequestStatus::Completed);
        lvRequest($employee, lvType('annual'), ['2026-12-22'], LeaveRequestStatus::Pending);
        lvRequest($employee, lvType('annual'), ['2026-12-23'], LeaveRequestStatus::Rejected)->days()->update(['is_active' => false]);
        lvRequest($employee, lvType('annual'), ['2026-03-01'], part: DayPart::FirstHalf);

        $balance = $this->calc->balance($employee, lvType('annual'), lvAt('2026-03-10'));

        expect($balance->used)->toBe(3.5)
            ->and($balance->reserved)->toBe(1.0)
            ->and($balance->available)->toBe(0.75); // 5.25 − 3.5 − 1
    });

    it('counts only next year\'s own accrual for a next-year date (E10)', function () {
        $employee = lvEmployee();
        lvRequest($employee, lvType('annual'), ['2027-01-03']);

        expect($this->calc->balance($employee, lvType('annual'), lvAt('2027-01-05'))->available)->toBe(0.75);
    });

    it('treats the employment type of each month from the job history (I4): trainee → permanent in July', function () {
        $employee = lvEmployee(type: EmploymentType::Trainee, periods: ['2026-07-01' => EmploymentType::Permanent]);

        expect($this->calc->balance($employee, lvType('annual'), lvAt('2026-06-30'))->accrued)->toBe(0.0)
            ->and($this->calc->balance($employee, lvType('annual'), lvAt('2026-07-01'))->accrued)->toBe(1.75)
            ->and($this->calc->balance($employee, lvType('annual'), lvAt('2026-12-31'))->available)->toBe(10.5);
    });

    it('pro-rates by the employee\'s assigned schedule for any employment type (I3)', function () {
        $employee = lvEmployee(); // permanent, but scheduled 4 of the company's 6 days
        $short = WorkSchedule::factory()->withHours(weekdays: [0, 1, 2, 3])->create();
        ScheduleAssignment::factory()->forEmployee($employee)->create(['work_schedule_id' => $short->id, 'effective_from' => '2000-01-01']);

        expect($this->calc->balance($employee, lvType('annual'), lvAt('2026-01-01'))->accrued)->toBe(1.17) // 14 / 12
            ->and($this->calc->balance($employee, lvType('annual'), lvAt('2026-12-31'))->available)->toBe(14.0)
            ->and($this->calc->balance($employee, lvType('hourly'), lvAt('2026-11-19'))->entitlement)->toBe(120.0);
    });

    it('applies an override as the final amount, never pro-rated', function () {
        $employee = lvEmployee();
        $short = WorkSchedule::factory()->withHours(weekdays: [0, 1, 2])->create();
        ScheduleAssignment::factory()->forEmployee($employee)->create(['work_schedule_id' => $short->id, 'effective_from' => '2000-01-01']);
        EmployeeLeaveEntitlement::query()->create(['employee_id' => $employee->id, 'leave_type_id' => lvType('annual')->id, 'amount' => 24, 'effective_from' => '2026-07-01']);

        // Jan–Jun: 21 × 3/6 = 10.5 → 0.88; Jul–Dec: 24 → 2.00.
        expect($this->calc->balance($employee, lvType('annual'), lvAt('2026-06-30'))->accrued)->toBe(5.28)
            ->and($this->calc->balance($employee, lvType('annual'), lvAt('2026-12-31'))->available)->toBe(17.25); // round(5.25 + 12, 2)
    });
});

describe('opening balance (D9)', function () {
    it('folds earlier credits and leave into the opening and accrues only after its month', function () {
        $employee = lvEmployee();
        $type = lvType('annual');
        LeaveBalanceEntry::query()->create([
            'employee_id' => $employee->id, 'leave_type_id' => $type->id, 'year' => 2026, 'month' => 1,
            'kind' => LedgerKind::Accrual, 'amount' => 1.75, 'effective_on' => '2026-01-01',
        ]);
        LeaveBalanceEntry::query()->create([
            'employee_id' => $employee->id, 'leave_type_id' => $type->id, 'year' => 2026,
            'kind' => LedgerKind::Opening, 'amount' => 8, 'effective_on' => '2026-04-10',
        ]);
        lvRequest($employee, $type, ['2026-04-05']);   // before go-live: already in the opening
        lvRequest($employee, $type, ['2026-04-20']);   // after go-live: deducted

        $balance = $this->calc->balance($employee, $type, lvAt('2026-05-01'));

        expect($balance->opening)->toBe(8.0)
            ->and($balance->accrued)->toBe(1.75) // May only
            ->and($balance->used)->toBe(1.0)
            ->and($balance->available)->toBe(8.75)
            ->and($this->calc->accrualDue($employee, $type, 2026, 4))->toBeNull()
            ->and($this->calc->accrualDue($employee, $type, 2026, 5))->toBe(1.75);
    });

    it('replaces the sick grant of its year', function () {
        $employee = lvEmployee();
        LeaveBalanceEntry::query()->create([
            'employee_id' => $employee->id, 'leave_type_id' => lvType('sick')->id, 'year' => 2026,
            'kind' => LedgerKind::Opening, 'amount' => 3, 'effective_on' => '2026-04-10',
        ]);

        expect($this->calc->balance($employee, lvType('sick'), lvAt('2026-11-19'))->available)->toBe(3.0)
            ->and($this->calc->grantDue($employee, lvType('sick'), 2026))->toBeNull();
    });
});

describe('sick grant (E10)', function () {
    it('grants 14 days on 1 January, 7 for trainees', function () {
        expect($this->calc->balance(lvEmployee(), lvType('sick'), lvAt('2026-01-01'))->granted)->toBe(14.0)
            ->and($this->calc->balance(lvEmployee(type: EmploymentType::Trainee), lvType('sick'), lvAt('2026-01-01'))->granted)->toBe(7.0);
    });

    it('pro-rates new hires by remaining months, to the nearest 0.5, from the hire date', function (string $hire, float $grant) {
        $employee = lvEmployee(hire: $hire);

        expect($this->calc->grantDue($employee, lvType('sick'), 2026))->toBe($grant)
            ->and($this->calc->balance($employee, lvType('sick'), lvAt($hire))->granted)->toBe($grant)
            ->and($this->calc->balance($employee, lvType('sick'), lvAt($hire)->subDay())->granted)->toBe(0.0);
    })->with([
        'hired 10 March: 10 months → 11.67' => ['2026-03-10', 11.5],
        'hired 20 March: 9 months → 10.5' => ['2026-03-20', 10.5],
    ]);
});

describe('hourly quota (R8, R9)', function () {
    it('is the month\'s quota minus that month\'s active minutes, without carry-over', function () {
        $employee = lvEmployee();
        lvRequest($employee, lvType('hourly'), ['2026-11-10'], part: DayPart::Hours, amountPerDay: 60, startsAt: '09:00', endsAt: '10:00');
        lvRequest($employee, lvType('hourly'), ['2026-11-12'], LeaveRequestStatus::Pending, DayPart::Hours, 30, '09:00', '09:30');
        lvRequest($employee, lvType('hourly'), ['2026-10-12'], part: DayPart::Hours, amountPerDay: 180, startsAt: '08:00', endsAt: '11:00');

        $balance = $this->calc->balance($employee, lvType('hourly'), lvAt('2026-11-19'));

        expect($balance->month)->toBe(11)
            ->and($balance->entitlement)->toBe(180.0)
            ->and($balance->used)->toBe(60.0)
            ->and($balance->reserved)->toBe(30.0)
            ->and($balance->available)->toBe(90.0)
            ->and($this->calc->balance($employee, lvType('hourly'), lvAt('2026-12-01'))->available)->toBe(180.0);
    });
});
