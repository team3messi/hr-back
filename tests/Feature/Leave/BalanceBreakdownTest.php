<?php

declare(strict_types=1);

/*
 * BE-07 (frontend QA): each balance shows why `remaining` is what it is. `pending` (= `reserved`) and `remaining`
 * (= `available`) sit next to the components, and remaining = opening + accrued + granted + carried_over − forfeited
 * − moved_to_next_year + adjustments − used − pending.
 */

use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Leave\Actions\RunCarryOver;
use Modules\Leave\Enums\LeaveRequestStatus;

require_once __DIR__.'/Support/helpers.php';

beforeEach(function () {
    lvSetup();
    $this->travelTo('2026-11-19 10:00:00');
    $this->employee = lvEmployee();
});

/** @return array<string, mixed> the employee's annual balance through the API */
function be07Annual(Employee $employee): array
{
    Sanctum::actingAs($employee->user()->first() ?? userWithRoles(employee: $employee));
    $rows = test()->getJson("/api/v1/employees/{$employee->id}/leave-balances")->assertOk()->json('data');

    return collect($rows)->firstWhere('leave_type.code', 'annual');
}

/** @param  array<string, mixed>  $b */
function be07AssertIdentity(array $b): void
{
    $sum = $b['opening'] + $b['accrued'] + $b['granted'] + $b['carried_over'] - $b['forfeited']
        - $b['moved_to_next_year'] + $b['adjustments'] - $b['used'] - $b['pending'];

    expect(round((float) $b['remaining'], 2))->toBe(round((float) $sum, 2), 'remaining is not the sum of its parts')
        ->and($b['remaining'])->toBe($b['available'])
        ->and($b['pending'])->toBe($b['reserved']);
}

it('without carry-over: remaining is the accrual alone and the identity holds', function () {
    $b = be07Annual($this->employee);

    expect((float) $b['carried_over'])->toBe(0.0)
        ->and((float) $b['pending'])->toBe(0.0)
        ->and((float) $b['used'])->toBe(0.0)
        ->and((float) $b['remaining'])->toBe((float) $b['accrued']);
    be07AssertIdentity($b);
});

it('with carry-over: all of last year\'s leftover arrives (V48, no cap) and shows as carried_over', function () {
    $before = be07Annual($this->employee);
    lvChooseCarryOver($this->employee, 2025); // V53: else the year closes as a payout
    $this->travelTo('2026-01-01 00:30:00');
    app(RunCarryOver::class)->handle(2025);
    $this->travelTo('2026-11-19 10:00:00');

    $b = be07Annual($this->employee);

    expect((float) $b['carried_over'])->toBe(21.0)
        ->and(round((float) $b['remaining'], 2))->toBe(round((float) $before['remaining'] + 21, 2));
    be07AssertIdentity($b);
});

it('with pending and used leave: pending is the pending requests\' days and is deducted, as is used', function () {
    $annual = lvType('annual');
    lvRequest($this->employee, $annual, ['2026-11-10']); // approved, 1 day
    lvRequest($this->employee, $annual, ['2026-12-02', '2026-12-03'], LeaveRequestStatus::Pending);
    $rejected = lvRequest($this->employee, $annual, ['2026-12-06'], LeaveRequestStatus::Rejected);
    $rejected->days()->update(['is_active' => false]); // as the reject flow leaves it: not counted

    $b = be07Annual($this->employee);

    expect((float) $b['pending'])->toBe(2.0)
        ->and((float) $b['used'])->toBe(1.0)
        ->and(round((float) $b['remaining'], 2))->toBe(round((float) $b['accrued'] - 3, 2));
    be07AssertIdentity($b);
});
