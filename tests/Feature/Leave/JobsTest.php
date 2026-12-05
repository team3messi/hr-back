<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Modules\Employees\Enums\EmploymentType;
use Modules\Leave\Enums\LeaveRequestStatus;
use Modules\Leave\Enums\LedgerKind;
use Modules\Leave\Models\LeaveBalanceEntry;
use Modules\Leave\Services\BalanceCalculator;

require_once __DIR__.'/Support/helpers.php';

beforeEach(function () {
    lvSetup();
});

function lvEntries(string $employeeId, LedgerKind $kind): Collection
{
    return LeaveBalanceEntry::query()->where('employee_id', $employeeId)->where('kind', $kind)->orderBy('year')->orderBy('month')->get();
}

describe('leave:accrue-monthly', function () {
    it('catches up the previous and current year, is idempotent, and skips ineligible and terminated employees', function () {
        $this->travelTo('2026-03-01 00:10:00');
        $employee = lvEmployee();
        $trainee = lvEmployee(type: EmploymentType::trainee());
        $gone = lvEmployee(['status' => 'terminated', 'terminated_at' => '2024-06-30', 'termination_reason' => 'x']);

        $this->artisan('leave:accrue-monthly')->assertSuccessful();

        $accruals = lvEntries($employee->id, LedgerKind::Accrual);
        expect($accruals)->toHaveCount(15) // 2025 Jan–Dec + 2026 Jan–Mar
            ->and($accruals->sum('amount'))->toBe(26.25)
            ->and($accruals->last()?->effective_on->toDateString())->toBe('2026-03-01')
            ->and(lvEntries($trainee->id, LedgerKind::Accrual))->toHaveCount(0)
            ->and(lvEntries($gone->id, LedgerKind::Accrual))->toHaveCount(0);

        $this->artisan('leave:accrue-monthly')->assertSuccessful();
        expect(lvEntries($employee->id, LedgerKind::Accrual))->toHaveCount(15);
    });

    it('never changes a balance: posted and projected values are the same', function () {
        $this->travelTo('2026-11-19 10:00:00');
        $employee = lvEmployee(hire: '2026-02-10');
        $before = app(BalanceCalculator::class)->balance($employee, lvType('annual'), CarbonImmutable::parse('2026-12-31'))->available;

        $this->travelTo('2026-12-01 00:10:00');
        $this->artisan('leave:accrue-monthly')->assertSuccessful();

        expect(app(BalanceCalculator::class)->balance($employee, lvType('annual'), CarbonImmutable::parse('2026-12-31'))->available)->toBe($before)
            ->and($before)->toBe(19.25); // Feb–Dec
    });
});

describe('leave:grant-yearly', function () {
    it('grants on 1 January, catches up new hires on their hire date, and is idempotent', function () {
        $this->travelTo('2026-01-01 00:20:00');
        $employee = lvEmployee();
        $newHire = lvEmployee(hire: '2026-03-10');

        $this->artisan('leave:grant-yearly')->assertSuccessful();
        $this->artisan('leave:grant-yearly')->assertSuccessful();

        expect(lvEntries($employee->id, LedgerKind::Grant)->pluck('amount')->all())->toBe([14.0])
            ->and(lvEntries($newHire->id, LedgerKind::Grant))->toHaveCount(0);

        $this->travelTo('2026-03-10 00:20:00');
        $this->artisan('leave:grant-yearly')->assertSuccessful();

        expect(lvEntries($newHire->id, LedgerKind::Grant)->sole())
            ->amount->toBe(11.5)
            ->effective_on->toDateString()->toBe('2026-03-10');
    });
});

describe('leave:carry-over', function () {
    it('carries up to 10 days, forfeits the rest, closes the old year at 0, and posts corrections on re-runs', function () {
        $this->travelTo('2026-01-01 00:30:00');
        $employee = lvEmployee();
        $type = lvType('annual');
        $type->update(['carry_over_max' => 10]); // the seeded type carries everything (V48); this tests the cap itself
        $request = lvRequest($employee, $type, ['2025-03-02', '2025-03-03', '2025-03-04', '2025-03-05', '2025-03-08']);
        lvChooseCarryOver($employee, 2025);
        $calc = app(BalanceCalculator::class);

        $this->artisan('leave:carry-over')->assertSuccessful(); // remaining 16 → carry 10, forfeit 6

        expect(lvEntries($employee->id, LedgerKind::CarryOver)->sole())->year->toBe(2026)->amount->toBe(10.0)
            ->and(lvEntries($employee->id, LedgerKind::CarryOverForfeit)->sole())->year->toBe(2025)->amount->toBe(-6.0)
            ->and($calc->balance($employee, $type, CarbonImmutable::parse('2025-12-31'))->available)->toBe(0.0)
            ->and($calc->balance($employee, $type, CarbonImmutable::parse('2026-01-01'))->available)->toBe(11.75);

        $this->artisan('leave:carry-over')->assertSuccessful(); // nothing changed
        expect(LeaveBalanceEntry::query()->where('employee_id', $employee->id)->count())->toBe(2);

        // Old-year leave cancelled: remaining 18 → carry still 10, forfeit 8 (correction −2).
        $request->days()->where('date', '2025-03-08')->update(['is_active' => false]);
        $request->days()->where('date', '2025-03-05')->update(['is_active' => false]);
        $this->artisan('leave:carry-over --year=2025')->assertSuccessful();

        expect(lvEntries($employee->id, LedgerKind::CarryOverForfeit)->pluck('amount')->all())->toBe([-6.0, -2.0])
            ->and($calc->balance($employee, $type, CarbonImmutable::parse('2025-12-31'))->available)->toBe(0.0);
    });

    it('posts a second carry_over entry as a correction when the carried amount grows', function () {
        $this->travelTo('2026-01-01 00:30:00');
        $employee = lvEmployee();
        $dates = ['2025-02-01', '2025-02-02', '2025-02-03', '2025-02-04', '2025-02-05', '2025-02-07', '2025-02-08', '2025-02-09', '2025-02-10', '2025-02-11', '2025-02-12', '2025-02-14'];
        $type = lvType('annual');
        $type->update(['carry_over_max' => 10]); // the seeded type carries everything (V48); this tests the cap itself
        $request = lvRequest($employee, $type, $dates); // 12 used → remaining 9
        lvChooseCarryOver($employee, 2025);

        $this->artisan('leave:carry-over')->assertSuccessful();
        $request->days()->whereIn('date', ['2025-02-01', '2025-02-02'])->update(['is_active' => false]); // remaining 11
        $this->artisan('leave:carry-over')->assertSuccessful();

        expect(lvEntries($employee->id, LedgerKind::CarryOver)->pluck('amount')->all())->toBe([9.0, 1.0])
            ->and(lvEntries($employee->id, LedgerKind::CarryOverForfeit)->pluck('amount')->all())->toBe([-1.0]);
    });

    it('carries every unused day of the seeded annual type (V48), forfeiting nothing', function () {
        $this->travelTo('2026-01-01 00:30:00');
        $employee = lvEmployee();
        $type = lvType('annual');
        $type->update(['carry_over_max' => 366]);
        lvRequest($employee, $type, ['2025-03-02', '2025-03-03', '2025-03-04', '2025-03-05', '2025-03-08']);
        lvChooseCarryOver($employee, 2025);

        $this->artisan('leave:carry-over')->assertSuccessful(); // remaining 16 → carry all 16

        expect(lvEntries($employee->id, LedgerKind::CarryOver)->sole())->year->toBe(2026)->amount->toBe(16.0)
            ->and(lvEntries($employee->id, LedgerKind::CarryOverForfeit))->toBeEmpty()
            ->and(app(BalanceCalculator::class)->balance($employee, $type, CarbonImmutable::parse('2025-12-31'))->available)->toBe(0.0);
    });

    it('refuses to close a year that is not over', function () {
        $this->travelTo('2026-06-01');

        $this->artisan('leave:carry-over --year=2026')->assertFailed();
    });
});

describe('leave:complete', function () {
    it('completes approved leave whose last day has passed', function () {
        $this->travelTo('2026-11-19 01:00:00');
        $employee = lvEmployee();
        $past = lvRequest($employee, lvType('annual'), ['2026-11-17', '2026-11-18']);
        $today = lvRequest($employee, lvType('annual'), ['2026-11-19']);
        $pending = lvRequest($employee, lvType('annual'), ['2026-11-10'], LeaveRequestStatus::Pending);

        $this->artisan('leave:complete')->assertSuccessful();

        expect($past->fresh()?->status)->toBe(LeaveRequestStatus::Completed)
            ->and($today->fresh()?->status)->toBe(LeaveRequestStatus::Approved)
            ->and($pending->fresh()?->status)->toBe(LeaveRequestStatus::Pending);
    });
});
