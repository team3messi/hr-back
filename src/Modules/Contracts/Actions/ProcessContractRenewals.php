<?php

declare(strict_types=1);

namespace Modules\Contracts\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Modules\Calendar\Exceptions\NoWorkingDayFound;
use Modules\Calendar\Services\WorkCalendar;
use Modules\Contracts\Enums\RenewalStatus;
use Modules\Contracts\Events\RenewalNotice;
use Modules\Contracts\Models\ContractRenewalCase;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Contract;
use Modules\Employees\Models\Employee;
use Modules\Shared\Services\Settings;

/**
 * Daily (decisions #2–#3):
 *  1. every contract with an end date in the next 30 days (not past), of an active employee, without a case and not
 *     followed by a later contract → a case (decision due = alert + 5 working days); HR + Administration notified;
 *  2. once a day: HR reminded while a recommendation is pending for 2+ working days; the decider (Deputy CEO, or
 *     the CEO for a Deputy CEO's case) reminded while a decision is overdue; HR reminded while informing the employee
 *     is late (V13: decision + contract_renewal_inform_working_days); the decider is told once when that happens.
 */
final readonly class ProcessContractRenewals
{
    public const int ALERT_DAYS = 30;

    public const int DECISION_WORKING_DAYS = 5;

    public const int RECOMMENDATION_REMINDER_WORKING_DAYS = 2;

    public function __construct(
        private WorkCalendar $calendar,
        private Settings $settings,
    ) {}

    /** @return array{opened: int, cancelled: int, reminded: int} */
    public function handle(?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today();
        $opened = 0;
        $cancelled = $this->cancelStale();

        $contracts = Contract::query()
            ->whereNotNull('ends_on')
            ->whereDate('ends_on', '>=', $today->toDateString())
            ->whereDate('ends_on', '<=', $today->addDays(self::ALERT_DAYS)->toDateString())
            ->whereIn('employee_id', Employee::query()->select('id')->where('status', EmployeeStatus::Active))
            ->whereNotIn('id', ContractRenewalCase::query()->select('contract_id'))
            ->get();

        foreach ($contracts as $contract) {
            $later = Contract::query()->where('employee_id', $contract->employee_id)->whereDate('starts_on', '>', $contract->starts_on->toDateString())->exists();

            if ($later) {
                continue; // already renewed
            }

            try {
                DB::transaction(function () use ($contract, $today): void {
                    $case = ContractRenewalCase::query()->create([
                        'contract_id' => $contract->id,
                        'employee_id' => $contract->employee_id,
                        'ends_on' => $contract->ends_on?->toDateString(),
                        'alerted_at' => now(),
                        'decision_due_on' => $this->addWorkingDays($today, self::DECISION_WORKING_DAYS)->toDateString(),
                        'status' => RenewalStatus::AwaitingRecommendation,
                    ]);
                    RenewalNotice::dispatch($case->id, 'opened');
                });
                $opened++;
            } catch (UniqueConstraintViolationException) {
                continue; // opened by a concurrent run
            }
        }

        return ['opened' => $opened, 'cancelled' => $cancelled, 'reminded' => $this->remind($today)];
    }

    /**
     * Open cases that no longer need a decision are cancelled (no notification): the employee is no longer active,
     * the contract was deleted, or a later contract already exists (renewed before the decision).
     */
    private function cancelStale(): int
    {
        return ContractRenewalCase::query()
            ->whereIn('status', [RenewalStatus::AwaitingRecommendation, RenewalStatus::AwaitingDecision])
            ->where(fn ($q) => $q
                ->whereNotIn('employee_id', Employee::query()->select('id')->where('status', EmployeeStatus::Active))
                ->orWhereNotIn('contract_id', Contract::query()->select('id'))
                ->orWhereExists(fn ($later) => $later->selectRaw('1')
                    ->from('contracts as later')
                    ->join('contracts as current', 'current.id', '=', 'contract_renewal_cases.contract_id')
                    ->whereColumn('later.employee_id', 'current.employee_id')
                    ->whereColumn('later.starts_on', '>', 'current.starts_on')
                    ->whereNull('later.deleted_at')))
            ->update(['status' => RenewalStatus::Cancelled->value, 'updated_at' => now()]);
    }

    private function remind(CarbonImmutable $today): int
    {
        $reminded = 0;

        $open = ContractRenewalCase::query()
            ->whereIn('status', [RenewalStatus::AwaitingRecommendation, RenewalStatus::AwaitingDecision, RenewalStatus::Decided])
            ->where(fn ($q) => $q->whereNull('last_reminded_on')->orWhereDate('last_reminded_on', '<', $today->toDateString()))
            ->get();

        foreach ($open as $case) {
            $alerted = CarbonImmutable::parse($case->alerted_at->toDateString());
            $overdue = $today->greaterThan(CarbonImmutable::parse($case->decision_due_on->toDateString()));

            // Remind whoever blocks the case: HR until it recommends (2 WD after the alert, daily, also when
            // overdue); the decider once the decision is overdue; HR daily once informing is late (V13).
            $kind = match ($case->status) {
                RenewalStatus::AwaitingRecommendation => $today->greaterThanOrEqualTo($this->addWorkingDays($alerted, self::RECOMMENDATION_REMINDER_WORKING_DAYS)) ? 'remind_hr' : null,
                RenewalStatus::AwaitingDecision => $overdue ? 'remind_administration' : null,
                default => $case->decided_at !== null && $today->greaterThan($this->informDueOn($case)) ? 'remind_inform' : null,
            };

            if ($kind !== null) {
                $case->update(['last_reminded_on' => $today->toDateString()]);
                RenewalNotice::dispatch($case->id, $kind);
                $reminded++;
            }
        }

        return $reminded;
    }

    /** V13: HR marks the decision "informed" by this date (decision + N working days, setting). */
    public function informDueOn(ContractRenewalCase $case): CarbonImmutable
    {
        $decided = CarbonImmutable::parse(($case->decided_at ?? now())->toDateString());

        $days = $this->settings->get('contract_renewal_inform_working_days');

        return $this->addWorkingDays($decided, is_int($days) ? $days : 2);
    }

    private function addWorkingDays(CarbonImmutable $from, int $days): CarbonImmutable
    {
        try {
            return $this->calendar->addWorkingDays($from, $days);
        } catch (NoWorkingDayFound) {
            return $from->addDays($days);
        }
    }
}
