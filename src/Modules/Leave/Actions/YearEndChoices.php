<?php

declare(strict_types=1);

namespace Modules\Leave\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Leave\Enums\BalanceMode;
use Modules\Leave\Enums\PayoutStatus;
use Modules\Leave\Enums\YearEndChoice;
use Modules\Leave\Events\YearEndPayoutDecided;
use Modules\Leave\Models\LeaveType;
use Modules\Leave\Models\LeaveYearEndChoice;
use Modules\Leave\Services\BalanceCalculator;
use Modules\Leave\Services\EntitlementResolver;
use Modules\Leave\Services\LeaveLock;

/**
 * V53: the year-end choice for annual leave (carry the remaining days over, or take them as a payout).
 *
 * - The employee chooses for the current year during December only (all of the remaining days, either way)
 *   and may change their mind until 31 December. A year closed without a choice becomes a payout.
 * - Payouts wait for HR (`leave_balances.manage`, never on one's own record, G-10): approve keeps them,
 *   reject carries the days over instead. The year is closed again right away (RunCarryOver).
 */
final readonly class YearEndChoices
{
    /** The month the choice opens (December). */
    public const int OPENS_MONTH = 12;

    public function __construct(
        private BalanceCalculator $balances,
        private EntitlementResolver $entitlements,
        private LeaveLock $lock,
        private RunCarryOver $carryOver,
    ) {}

    /** @return Collection<int, LeaveType> the types closed at year end (annual leave) */
    public function types(): Collection
    {
        return LeaveType::query()
            ->where('balance_mode', BalanceMode::AccrualMonthly)
            ->where('is_active', true)
            ->whereNotNull('carry_over_max')
            ->orderBy('name_ar')
            ->get();
    }

    public function isOpen(int $year, CarbonImmutable $today): bool
    {
        return $today->year === $year && $today->month >= self::OPENS_MONTH;
    }

    /**
     * The employee's rows for the current year (one per eligible type, chosen or not) and the previous year's
     * payouts (their HR status).
     *
     * @return list<array{year: int, leave_type: LeaveType, choice: LeaveYearEndChoice|null, remaining: float|null, open: bool, opens_on: string, closes_on: string}>
     */
    public function forEmployee(Employee $employee, CarbonImmutable $today): array
    {
        $year = $today->year;
        $rows = [];
        $chosen = LeaveYearEndChoice::query()
            ->where('employee_id', $employee->id)
            ->whereIn('year', [$year - 1, $year])
            ->get();

        foreach ($this->types() as $type) {
            $previous = $chosen->first(fn (LeaveYearEndChoice $c): bool => $c->leave_type_id === $type->id && $c->year === $year - 1);

            if ($previous !== null) {
                $rows[] = $this->row($year - 1, $type, $previous, null, $today);
            }

            if ($this->entitlements->isEligible($employee, $type, $today)) {
                $current = $chosen->first(fn (LeaveYearEndChoice $c): bool => $c->leave_type_id === $type->id && $c->year === $year);
                $rows[] = $this->row($year, $type, $current, $this->balances->remainingBeforeClosing($employee, $type, $year), $today);
            }
        }

        return $rows;
    }

    public function choose(Employee $employee, LeaveType $type, YearEndChoice $choice, User $actor, CarbonImmutable $today): LeaveYearEndChoice
    {
        $year = $today->year;

        if (! $this->types()->contains('id', $type->id) || ! $this->entitlements->isEligible($employee, $type, $today)) {
            throw ValidationException::withMessages(['leave_type_id' => __('leave.year_end.not_closed_type')]);
        }

        if (! $this->isOpen($year, $today)) {
            throw ValidationException::withMessages(['choice' => __('leave.year_end.window_closed', ['date' => sprintf('%04d-%02d-01', $year, self::OPENS_MONTH)])]);
        }

        return DB::transaction(function () use ($employee, $type, $choice, $actor, $year): LeaveYearEndChoice {
            $this->lock->forEmployee($employee->id);

            return LeaveYearEndChoice::query()->updateOrCreate(
                ['employee_id' => $employee->id, 'leave_type_id' => $type->id, 'year' => $year],
                ['choice' => $choice, 'chosen_by_user_id' => $actor->id, 'chosen_at' => now()],
            )->load('leaveType');
        });
    }

    /** @return LengthAwarePaginator<int, LeaveYearEndChoice> */
    public function payouts(?PayoutStatus $status, ?int $year, int $perPage): LengthAwarePaginator
    {
        return LeaveYearEndChoice::query()
            ->with(['employee.department', 'leaveType'])
            ->whereNotNull('status')
            ->when($status !== null, fn ($q) => $q->where('status', $status))
            ->when($year !== null, fn ($q) => $q->where('year', $year))
            ->orderByRaw("case when status = 'pending' then 0 else 1 end")
            ->orderByDesc('year')
            ->orderByDesc('updated_at')
            ->paginate($perPage);
    }

    public function decide(LeaveYearEndChoice $payout, bool $approve, ?string $note, User $actor): LeaveYearEndChoice
    {
        if ($payout->status !== PayoutStatus::Pending) {
            throw ValidationException::withMessages(['status' => __('leave.year_end.not_pending')]);
        }

        $employee = Employee::withTrashed()->findOrFail($payout->employee_id);

        DB::transaction(function () use ($payout, $approve, $note, $actor, $employee): void {
            $this->lock->forEmployee($employee->id);
            $payout->update([
                'status' => $approve ? PayoutStatus::Approved : PayoutStatus::Rejected,
                'decided_by_user_id' => $actor->id,
                'decided_at' => now(),
                'decision_note' => $note,
            ]);
            // A rejected payout is carried over; an approved one keeps its days.
            $this->carryOver->closeEmployee($employee, $payout->year, [$payout->leaveType]);
            DB::afterCommit(fn () => Event::dispatch(new YearEndPayoutDecided($payout->id)));
        });

        return $payout->refresh()->load(['employee.department', 'leaveType']);
    }

    /** @return array{year: int, leave_type: LeaveType, choice: LeaveYearEndChoice|null, remaining: float|null, open: bool, opens_on: string, closes_on: string} */
    private function row(int $year, LeaveType $type, ?LeaveYearEndChoice $choice, ?float $remaining, CarbonImmutable $today): array
    {
        return [
            'year' => $year,
            'leave_type' => $type,
            'choice' => $choice,
            'remaining' => $remaining,
            'open' => $this->isOpen($year, $today),
            'opens_on' => sprintf('%04d-%02d-01', $year, self::OPENS_MONTH),
            'closes_on' => $year.'-12-31',
        ];
    }
}
