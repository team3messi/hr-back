<?php

declare(strict_types=1);

namespace Modules\Leave\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Leave\Actions\QuoteLeave;
use Modules\Leave\Enums\DayPart;
use Modules\Leave\Http\Requests\QuoteLeaveRequest;
use Modules\Leave\Models\LeaveType;
use Modules\Leave\Services\CountedDay;

/**
 * @tags Leave: requests
 */
final class QuoteController
{
    /**
     * Quote a leave request (dry run).
     *
     * Nothing is written. For the logged-in employee, or (employee_id) an employee of their department
     * subtree (on behalf, D4) or anyone with `leave.record_any_date` (hr, who also skips the timing rules).
     * Every rule is checked and returns 422 like a submission would: type active and available for the
     * employee (employment type, gender), dates, hourly times inside the shift on the type's step (V51: any minute),
     * min/max/fixed length, notice / late-submission / same-day windows (D7) and overlaps.
     *
     * The balance is always returned (200) per calendar year (per month for hourly leave), as earned at the
     * leave's first day of that year (R14): `before`, `after` and `sufficient`. `balances` is null for types
     * without a balance (unpaid, maternity), and for a restricted (medical) type quoted by anyone but the employee and
     * `leave.view_all` (H-17). Submitting with `sufficient = false` is refused.
     *
     * @response array{data: array{employee_id: string, leave_type: array{id: string, code: string|null, name: string, unit: string}, starts_on: string, ends_on: string, day_part: string, starts_at: string|null, ends_at: string|null, unit: string, amount: float, days: list<array{date: string, part: string, amount: float}>, balances: list<array{year: int, month: int|null, date: string, before: float, after: float, sufficient: bool}>|null, sufficient: bool, attachment_required: bool}}
     */
    public function __invoke(QuoteLeaveRequest $request, QuoteLeave $action): JsonResponse
    {
        $employee = Employee::query()->findOrFail($request->employeeId());
        $type = LeaveType::query()->findOrFail($request->string('leave_type_id')->toString());
        $anyDate = $request->user()?->can(Permission::LeaveRecordAnyDate->value) ?? false;

        $quote = $action->handle($employee, $type, $request->spec(), $anyDate);
        // H-17: a manager quoting a restricted (medical) type for a subordinate never sees that balance.
        $balances = $type->visibleTo($request->user() instanceof User ? $request->user() : null, $employee->id) ? $quote->balances : null;

        return response()->json(['data' => [
            'employee_id' => $employee->id,
            'leave_type' => ['id' => $type->id, 'code' => $type->code, 'name' => $type->name, 'unit' => $type->unit],
            'starts_on' => $quote->startsOn->toDateString(),
            'ends_on' => $quote->endsOn->toDateString(),
            'day_part' => $type->isHourly() ? DayPart::Hours : DayPart::Full,
            'starts_at' => $quote->count->startsAt?->format('H:i'),
            'ends_at' => $quote->count->endsAt?->format('H:i'),
            'unit' => $type->unit,
            'amount' => round($quote->count->total, 2),
            'days' => array_map(fn (CountedDay $day): array => [
                'date' => $day->date->toDateString(),
                'part' => $day->part,
                'amount' => $day->amount,
            ], $quote->count->days),
            'balances' => $balances === null ? null : array_map(fn (array $b): array => [
                'year' => $b['year'],
                'month' => $b['month'],
                'date' => $b['at']->toDateString(),
                'before' => $b['before'],
                'after' => $b['after'],
                'sufficient' => $b['sufficient'],
            ], $balances),
            'sufficient' => $quote->sufficient(),
            'attachment_required' => $quote->attachmentRequired,
        ]]);
    }
}
