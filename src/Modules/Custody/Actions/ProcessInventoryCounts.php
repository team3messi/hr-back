<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Modules\Calendar\Exceptions\NoWorkingDayFound;
use Modules\Calendar\Services\WorkCalendar;
use Modules\Custody\Enums\CountStatus;
use Modules\Custody\Enums\CustodyStatus;
use Modules\Custody\Enums\HolderType;
use Modules\Custody\Events\InventoryCountDue;
use Modules\Custody\Events\InventoryCountOverdue;
use Modules\Custody\Events\InventoryCountReminder;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Models\InventoryCount;
use Modules\Custody\Models\InventoryCountSchedule;
use Modules\Custody\Services\CustodyRecords;

/**
 * The daily count job (K7, C3, C4), idempotent:
 *  1. for each active schedule due (next_due_on ≤ today), opens a count for each department concerned (the
 *     schedule's department, or every department holding open shared custody) that has open shared custody and
 *     no open count yet; its lines = the department's own open shared custody (expected = open quantity); then
 *     moves next_due_on forward by the frequency (past today);
 *  2. reminds the counter of every open count from the day after it opened until its deadline (due_on + 3
 *     working days);
 *  3. after the deadline: overdue → Administration (the listener sends it once).
 */
final readonly class ProcessInventoryCounts
{
    public const int DEADLINE_WORKING_DAYS = 3;

    public function __construct(
        private CustodyRecords $records,
        private WorkCalendar $calendar,
    ) {}

    /** @return array{opened: int, reminded: int, overdue: int} */
    public function handle(?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today();
        $opened = 0;

        foreach (InventoryCountSchedule::query()->where('is_active', true)->whereDate('next_due_on', '<=', $today->toDateString())->pluck('id') as $scheduleId) {
            $opened += DB::transaction(fn (): int => $this->openForSchedule($scheduleId, $today));
        }

        $reminded = 0;
        $overdue = 0;

        foreach (InventoryCount::query()->where('status', CountStatus::Open)->get() as $count) {
            $deadline = $this->deadline(CarbonImmutable::parse($count->due_on->toDateString()));

            if ($deadline !== null && $today->greaterThan($deadline)) {
                InventoryCountOverdue::dispatch($count->id);
                $overdue++;
            } elseif ($today->greaterThan(CarbonImmutable::parse($count->created_at?->toDateString() ?? $count->due_on->toDateString()))) {
                InventoryCountReminder::dispatch($count->id);
                $reminded++;
            }
        }

        return ['opened' => $opened, 'reminded' => $reminded, 'overdue' => $overdue];
    }

    /** The last day to submit a count due on $dueOn; null when the calendar has no working day to count. */
    public function deadline(CarbonImmutable $dueOn): ?CarbonImmutable
    {
        try {
            return $this->calendar->addWorkingDays($dueOn, self::DEADLINE_WORKING_DAYS);
        } catch (NoWorkingDayFound) {
            return null;
        }
    }

    private function openForSchedule(string $scheduleId, CarbonImmutable $today): int
    {
        $schedule = InventoryCountSchedule::query()->lockForUpdate()->findOrFail($scheduleId);

        if (! $schedule->is_active || $schedule->next_due_on->toDateString() > $today->toDateString()) {
            return 0; // handled meanwhile
        }

        $departmentIds = $schedule->department_id !== null
            ? [$schedule->department_id]
            : CustodyRecord::query()->where('status', CustodyStatus::Open)->where('holder_type', HolderType::Department)
                ->distinct()->pluck('holder_department_id')->filter()->values()->all();

        $opened = 0;

        foreach ($departmentIds as $departmentId) {
            $alreadyOpen = InventoryCount::query()->where('department_id', $departmentId)->where('status', CountStatus::Open)->exists();
            $records = CustodyRecord::query()->where('status', CustodyStatus::Open)
                ->where('holder_type', HolderType::Department)->where('holder_department_id', $departmentId)->get();

            if ($alreadyOpen || $records->isEmpty()) {
                continue;
            }

            try {
                // A savepoint: a concurrent run that opened the same department's count (partial unique index
                // "one open count per department") only rolls back this department, not the whole schedule.
                $count = DB::transaction(function () use ($schedule, $departmentId, $records): InventoryCount {
                    $count = InventoryCount::query()->create([
                        'schedule_id' => $schedule->id,
                        'department_id' => $departmentId,
                        'due_on' => $schedule->next_due_on->toDateString(),
                        'status' => CountStatus::Open,
                    ]);

                    foreach ($records as $record) {
                        $count->lines()->create([
                            'custody_record_id' => $record->id,
                            'expected_quantity' => $this->records->openQuantity($record),
                        ]);
                    }

                    return $count;
                });
            } catch (UniqueConstraintViolationException) {
                continue;
            }

            InventoryCountDue::dispatch($count->id);
            $opened++;
        }

        $next = CarbonImmutable::parse($schedule->next_due_on->toDateString());

        while ($next->lessThanOrEqualTo($today)) {
            $next = $schedule->frequency->next($next);
        }

        $schedule->update(['next_due_on' => $next->toDateString()]);

        return $opened;
    }
}
