<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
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
use Modules\Custody\Models\Room;
use Modules\Custody\Services\CustodyRecords;

/**
 * The daily count job (K7, C3, C4), idempotent:
 *  1. for each active schedule due (next_due_on ≤ today), opens a count for each department concerned (the
 *     schedule's department, or every department holding open shared custody) that has room-less open shared
 *     custody and no open room-less count yet; its lines = that custody (expected = open quantity). R7: plus one
 *     count per active room of the department (a room schedule: that room only), even when empty, without an open
 *     count of that room; its lines = the room's custody, pre-filled with the recorded quantity and condition. Then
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

    /**
     * R7: what a schedule counts, as [department, room|null] pairs: a room schedule its room; a department schedule (or
     * the all-departments one) every active room of the department plus the department's room-less shared custody.
     *
     * @return list<array{0: string, 1: string|null}>
     */
    private function targets(InventoryCountSchedule $schedule): array
    {
        if ($schedule->room_id !== null) {
            $room = Room::query()->whereKey($schedule->room_id)->where('is_active', true)->first();

            return $room instanceof Room ? [[$room->department_id, $room->id]] : [];
        }

        $departmentIds = $schedule->department_id !== null
            ? [$schedule->department_id]
            : CustodyRecord::query()->where('status', CustodyStatus::Open)->where('holder_type', HolderType::Department)
                ->distinct()->pluck('holder_department_id')->filter()
                ->merge(Room::query()->where('is_active', true)->distinct()->pluck('department_id'))
                ->unique()->values()->all();
        $targets = [];

        foreach ($departmentIds as $departmentId) {
            $departmentId = (string) $departmentId;
            $targets[] = [$departmentId, null];

            foreach (Room::query()->where('department_id', $departmentId)->where('is_active', true)->orderBy('name_ar')->orderBy('id')->pluck('id') as $roomId) {
                $targets[] = [$departmentId, (string) $roomId];
            }
        }

        return $targets;
    }

    private function openForSchedule(string $scheduleId, CarbonImmutable $today): int
    {
        $schedule = InventoryCountSchedule::query()->lockForUpdate()->findOrFail($scheduleId);

        if (! $schedule->is_active || $schedule->next_due_on->toDateString() > $today->toDateString()) {
            return 0; // handled meanwhile
        }

        $opened = 0;

        foreach ($this->targets($schedule) as [$departmentId, $roomId]) {
            $alreadyOpen = InventoryCount::query()->where('status', CountStatus::Open)
                ->when($roomId === null, fn (Builder $q) => $q->where('department_id', $departmentId)->whereNull('room_id'))
                ->when($roomId !== null, fn (Builder $q) => $q->where('room_id', $roomId))
                ->exists();
            $records = CustodyRecord::query()->where('status', CustodyStatus::Open)->where('holder_type', HolderType::Department)
                ->when($roomId === null, fn (Builder $q) => $q->where('holder_department_id', $departmentId)->whereNull('room_id'))
                ->when($roomId !== null, fn (Builder $q) => $q->where('room_id', $roomId))
                ->orderBy('opened_at')->orderBy('id')
                ->get();

            // A room is counted even when empty (its form is signed); room-less custody only when there is some.
            if ($alreadyOpen || ($roomId === null && $records->isEmpty())) {
                continue;
            }

            try {
                // A savepoint: a concurrent run that opened the same count (partial unique indexes "one open room-less
                // count per department" / "one open count per room") only rolls back this one, not the whole schedule.
                $count = DB::transaction(function () use ($schedule, $departmentId, $roomId, $records): InventoryCount {
                    $count = InventoryCount::query()->create([
                        'schedule_id' => $schedule->id,
                        'department_id' => $departmentId,
                        'room_id' => $roomId,
                        'due_on' => $schedule->next_due_on->toDateString(),
                        'status' => CountStatus::Open,
                    ]);

                    foreach ($records as $record) {
                        $expected = $this->records->openQuantity($record);
                        // R6: a room count starts as the room's record (quantity and condition); the responsible
                        // corrects what differs, then signs.
                        $count->lines()->create($roomId === null
                            ? ['custody_record_id' => $record->id, 'expected_quantity' => $expected]
                            : ['custody_record_id' => $record->id, 'expected_quantity' => $expected, 'counted_quantity' => $expected, 'condition' => $record->condition?->value]);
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
