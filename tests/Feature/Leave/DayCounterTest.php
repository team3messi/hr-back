<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Calendar\Models\Holiday;
use Modules\Calendar\Models\ScheduleAssignment;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Employees\Models\Employee;
use Modules\Leave\Enums\DayPart;
use Modules\Leave\Enums\LedgerKind;
use Modules\Leave\Models\LeaveBalanceEntry;
use Modules\Leave\Services\DayCounter;
use Modules\Leave\Services\LeaveCount;
use Modules\Leave\Services\LeaveLock;

require_once __DIR__.'/Support/helpers.php';

beforeEach(function () {
    lvSetup();
    $this->counter = app(DayCounter::class);
});

function lvCount(string $from, string $to, string $code = 'annual', DayPart $part = DayPart::Full, ?string $startsAt = null, ?string $endsAt = null, ?Employee $employee = null): LeaveCount
{
    return app(DayCounter::class)->count($employee ?? lvEmployee(), lvType($code), CarbonImmutable::parse($from), CarbonImmutable::parse($to), $part, $startsAt, $endsAt);
}

function lvCountError(callable $count): array
{
    try {
        $count();
    } catch (ValidationException $e) {
        return $e->errors();
    }

    throw new RuntimeException('No validation error.');
}

it('counts working days only: no weekend (Friday), no holidays (R12c)', function () {
    Holiday::factory()->create(['starts_on' => '2026-11-21', 'ends_on' => '2026-11-21']);

    $count = lvCount('2026-11-19', '2026-11-22'); // Thu, Fri (weekend), Sat (holiday), Sun

    expect($count->total)->toBe(2.0)
        ->and(array_map(fn ($d) => $d->date->toDateString(), $count->days))->toBe(['2026-11-19', '2026-11-22']);
});

it('only deducts the days the employee is scheduled to work (E3, I3)', function () {
    $employee = lvEmployee();
    $short = WorkSchedule::factory()->withHours(weekdays: [0, 1, 2, 3])->create(); // Sun–Wed
    ScheduleAssignment::factory()->forEmployee($employee)->create(['work_schedule_id' => $short->id, 'effective_from' => '2000-01-01']);

    expect(lvCount('2026-11-19', '2026-11-24', employee: $employee)->total)->toBe(3.0); // Sun, Mon, Tue
});

it('counts every calendar day for maternity', function () {
    expect(lvCount('2026-11-19', '2027-02-24', 'maternity')->total)->toBe(98.0);
});

it('counts a half day as 0.5 on one date of a half-day type only', function () {
    expect(lvCount('2026-11-22', '2026-11-22', part: DayPart::SecondHalf)->days[0])
        ->part->toBe(DayPart::SecondHalf)->amount->toBe(0.5)
        ->and(lvCountError(fn () => lvCount('2026-11-22', '2026-11-23', part: DayPart::FirstHalf)))->toHaveKey('day_part')
        ->and(lvCountError(fn () => lvCount('2026-11-22', '2026-11-22', 'sick', DayPart::FirstHalf)))->toHaveKey('day_part');
});

it('rejects a range without working days, a reversed range and a range over 366 days', function () {
    expect(lvCountError(fn () => lvCount('2026-11-20', '2026-11-20')))->toHaveKey('starts_on')
        ->and(lvCountError(fn () => lvCount('2026-11-22', '2026-11-21')))->toHaveKey('ends_on')
        ->and(lvCountError(fn () => lvCount('2026-01-01', '2027-01-02')))->toHaveKey('ends_on');
});

describe('hourly leave (E11)', function () {
    it('counts the minutes inside the shift', function () {
        $count = lvCount('2026-11-19', '2026-11-19', 'hourly', DayPart::Hours, '09:00', '10:30');

        expect($count->total)->toBe(90.0)
            ->and($count->days[0]->part)->toBe(DayPart::Hours)
            ->and($count->startsAt?->format('Y-m-d H:i'))->toBe('2026-11-19 09:00');
    });

    it('rejects times outside the shift, off the 15-minute step, missing, or on a day without hours', function () {
        expect(lvCountError(fn () => lvCount('2026-11-19', '2026-11-19', 'hourly', DayPart::Hours, '07:30', '09:00')))->toHaveKey('starts_at')
            ->and(lvCountError(fn () => lvCount('2026-11-19', '2026-11-19', 'hourly', DayPart::Hours, '15:30', '16:30')))->toHaveKey('starts_at')
            ->and(lvCountError(fn () => lvCount('2026-11-19', '2026-11-19', 'hourly', DayPart::Hours, '09:10', '10:10')))->toHaveKey('starts_at')
            ->and(lvCountError(fn () => lvCount('2026-11-19', '2026-11-19', 'hourly', DayPart::Hours, null, '10:00')))->toHaveKey('starts_at')
            ->and(lvCountError(fn () => lvCount('2026-11-20', '2026-11-20', 'hourly', DayPart::Hours, '09:00', '10:00')))->toHaveKey('starts_on')
            ->and(lvCountError(fn () => lvCount('2026-11-19', '2026-11-22', 'hourly', DayPart::Hours, '09:00', '10:00')))->toHaveKey('ends_on');
    });

    it('handles a night shift crossing midnight', function () {
        $employee = lvEmployee();
        $night = WorkSchedule::factory()->withHours('22:00', '06:00', crossesMidnight: true)->create();
        ScheduleAssignment::factory()->forEmployee($employee)->create(['work_schedule_id' => $night->id, 'effective_from' => '2000-01-01']);

        $count = lvCount('2026-11-19', '2026-11-19', 'hourly', DayPart::Hours, '23:00', '01:00', $employee);

        expect($count->total)->toBe(120.0)
            ->and($count->endsAt?->format('Y-m-d H:i'))->toBe('2026-11-20 01:00');
    });
});

it('takes the per-employee leave lock inside a transaction', function () {
    // (Outside a transaction it throws; RefreshDatabase always wraps tests in one, so only this path is testable.)
    $employee = lvEmployee();

    DB::transaction(function () use ($employee): void {
        app(LeaveLock::class)->forEmployee($employee->id);
        app(LeaveLock::class)->forEmployee($employee->id); // re-entrant within the same transaction
    });

    expect(true)->toBeTrue();
});

it('keeps the ledger append-only', function () {
    $entry = LeaveBalanceEntry::query()->create([
        'employee_id' => lvEmployee()->id, 'leave_type_id' => lvType('annual')->id, 'year' => 2026,
        'kind' => LedgerKind::Adjustment, 'amount' => 1, 'effective_on' => '2026-01-01', 'reason' => 'x',
    ]);

    expect(fn () => $entry->update(['amount' => 2]))->toThrow(LogicException::class)
        ->and(fn () => $entry->delete())->toThrow(LogicException::class)
        ->and(fn () => DB::table('leave_balance_entries')->where('id', $entry->id)->update(['amount' => 2]))
        ->toThrow(QueryException::class);
});
